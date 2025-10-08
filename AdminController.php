<?php
class AdminController {
  public function __construct(private PDO $db) {}
  private function guard(){ 
    if(($_SESSION['user']['role']??'user')!=='admin'){ 
      header('Location:/'); 
      exit; 
    } 
    
    // Make database connection available to views
    global $db;
    $db = $this->db;
  }

  public function dashboard(){ $this->guard();
    $rev = $this->db->query("SELECT COALESCE(SUM(total_amount),0) revenue FROM orders")->fetch();
    $byS = $this->db->query("SELECT status, COUNT(*) c FROM orders GROUP BY status")->fetchAll();
    $stock = $this->db->query("SELECT COALESCE(SUM(stock),0) s FROM products")->fetch();
    include __DIR__.'/../views/admin/dashboard.php';
  }
  
  public function stats() { 
    $this->guard();
    $db = $this->db;
    
    $endDate = $_GET['end'] ?? date('Y-m-d');
    $startDate = $_GET['start'] ?? date('Y-m-d', strtotime("$endDate -7 days"));
    
    // Validate dates
    if (!strtotime($startDate) || !strtotime($endDate)) {
      $endDate = date('Y-m-d');
      $startDate = date('Y-m-d', strtotime("$endDate -7 days"));
    }
    
    // Make sure start date is before end date
    if ($startDate > $endDate) {
      $temp = $startDate;
      $startDate = $endDate;
      $endDate = $temp;
    }
    
    $today = date('Y-m-d');
    $sevenDaysAgo = $startDate;
    $fourteenDaysAgo = date('Y-m-d', strtotime("$startDate -7 days"));
    
    include __DIR__.'/../views/admin/dashboard/stats.php';
  }

  // Export sales details as CSV for given date range
  public function exportStats() {
    $this->guard();
    $db = $this->db;

    $endDate = $_GET['end'] ?? date('Y-m-d');
    $startDate = $_GET['start'] ?? date('Y-m-d', strtotime("$endDate -7 days"));
    if (!strtotime($startDate) || !strtotime($endDate)) {
      $endDate = date('Y-m-d');
      $startDate = date('Y-m-d', strtotime("$endDate -7 days"));
    }
    if ($startDate > $endDate) { $t=$startDate;$startDate=$endDate;$endDate=$t; }

    // Query detailed order items grouped by order date
    $sql = "SELECT DATE(o.order_date) as sale_date, o.id as order_id, o.user_id, oi.product_id, p.name as product_name, oi.quantity, oi.price
            FROM orders o
            JOIN order_items oi ON oi.order_id = o.id
            LEFT JOIN products p ON p.id = oi.product_id
            WHERE DATE(o.order_date) BETWEEN ? AND ?
            ORDER BY DATE(o.order_date) ASC, o.id ASC";

    $stmt = $db->prepare($sql);
    $stmt->execute([$startDate, $endDate]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Try to use an Excel template (cautrucxuat_baocao_excel.xlsx) with PhpSpreadsheet if available.
    // If library or template isn't available, fall back to CSV export below.
    $templatePath = __DIR__ . '/../Cautrucxuat_baocao_excel.xlsx';
    if (class_exists('\PhpOffice\PhpSpreadsheet\IOFactory') && is_file($templatePath)) {
      try {
        // Load template
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();

        // Determine start row (assume header is in row 1)
        $startRow = 2;
        $rowIndex = $startRow;

        // Fill detail rows: columns A..H -> Ngày, Mã Đơn, User ID, Product ID, Tên sản phẩm, Số lượng, Giá, Thành tiền
        foreach ($rows as $r) {
          $sheet->setCellValue('A' . $rowIndex, $r['sale_date']);
          $sheet->setCellValue('B' . $rowIndex, $r['order_id']);
          $sheet->setCellValue('C' . $rowIndex, (int)($r['user_id'] ?? 0));
          $sheet->setCellValue('D' . $rowIndex, (int)($r['product_id'] ?? 0));
          $sheet->setCellValue('E' . $rowIndex, $r['product_name'] ?? '');
          $sheet->setCellValue('F' . $rowIndex, (int)($r['quantity'] ?? 0));
          // Prices as numbers (so Excel can compute)
          $sheet->setCellValue('G' . $rowIndex, (float)($r['price'] ?? 0));
          $sheet->setCellValue('H' . $rowIndex, (float)($r['quantity'] ?? 0) * (float)($r['price'] ?? 0));
          $rowIndex++;
        }

        // Fill per-day totals at the right side (assume columns J=10 (J) and K)
        $totRow = 2;
        foreach ($dayTotals as $d => $sum) {
          $sheet->setCellValue('J' . $totRow, $d);
          $sheet->setCellValue('K' . $totRow, (float)$sum);
          $totRow++;
        }

        // Save to archive path (.xlsx)
        $archiveDir = __DIR__ . '/../public/reports/';
        if (!is_dir($archiveDir)) @mkdir($archiveDir, 0755, true);
        $timestamp = date('Ymd_His');
        $archiveFilename = "archived_sales_{$startDate}_to_{$endDate}_{$timestamp}.xlsx";
        $archivePath = $archiveDir . $archiveFilename;

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($archivePath);

        // Stream the saved file to client
        if (is_file($archivePath)) {
          header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
          header('Content-Disposition: attachment; filename="' . "sales_{$startDate}_to_{$endDate}.xlsx" . '"');
          header('Content-Length: ' . filesize($archivePath));
          readfile($archivePath);
          exit;
        }
      } catch (Throwable $e) {
        // Fall through to CSV fallback if anything goes wrong with spreadsheet path
        error_log('Spreadsheet export error: ' . $e->getMessage());
      }
    }

    // Prepare CSV (write to temp stream first so we can both save a copy and stream to client)
    $fh = fopen('php://temp', 'r+');
    // UTF-8 BOM for Excel compatibility
    fwrite($fh, "\xEF\xBB\xBF");
  // Header row: Ngày, Mã Đơn, User ID, ID sản phẩm, Tên Sản phẩm, Số lượng, Giá, Thành tiền
  fputcsv($fh, ['Ngày','Mã Đơn','User ID','ID sản phẩm','Tên Sản phẩm','Số lượng','Giá','Thành tiền']);

    $dayTotals = [];
    $orderIds = [];
    $totalProducts = 0;
    foreach ($rows as $r) {
      $sale_date = $r['sale_date'];
      $qty = (int)$r['quantity'];
      $price = (float)$r['price'];
      $lineTotal = $qty * $price;

      // Write row in requested order (prices formatted as before for human readability)
      fputcsv($fh, [
        $sale_date,
        $r['order_id'],
        $r['user_id'],
        $r['product_id'],
        $r['product_name'],
        $qty,
        number_format($price,0,',','.'),
        number_format($lineTotal,0,',','.')
      ]);

      if (!isset($dayTotals[$sale_date])) $dayTotals[$sale_date] = 0;
      $dayTotals[$sale_date] += $lineTotal;
      $orderIds[$r['order_id']] = true;
      $totalProducts += $qty;
    }

    // Add two blank lines then per-day totals table with header: Ngày | Tổng ngày
    fputcsv($fh, []);
    fputcsv($fh, []);
    fputcsv($fh, ['Ngày','Tổng ngày']);
    foreach ($dayTotals as $d => $sum) {
      fputcsv($fh, [$d, number_format($sum,0,',','.')] );
    }

    // Rewind and capture CSV content
    rewind($fh);
    $csvContent = stream_get_contents($fh);

    // --- Save an archived copy with an added summary header ---
    try {
      $archiveDir = __DIR__ . '/../public/reports/';
      if (!is_dir($archiveDir)) @mkdir($archiveDir, 0755, true);

      $timestamp = date('Ymd_His');
      $archiveFilename = "archived_sales_{$startDate}_to_{$endDate}_{$timestamp}.csv";
      $archivePath = $archiveDir . $archiveFilename;

      // Build a human-readable summary to prepend to archived file
      $totalRevenue = array_sum($dayTotals);
      $totalOrders = count($orderIds);

      $summaryLines = [];
      $summaryLines[] = ["Báo cáo thống kê bán hàng"];
      $summaryLines[] = ["Khoảng: {$startDate} -> {$endDate}"];
      $summaryLines[] = ["Tổng đơn: {$totalOrders}"];
      $summaryLines[] = ["Tổng sản phẩm bán ra: {$totalProducts}"];
      $summaryLines[] = ["Tổng doanh thu: " . number_format($totalRevenue,0,',','.')] ;
      $summaryLines[] = [];

      // Write summary + CSV content into archive (ensure BOM)
      $archiveFh = fopen($archivePath, 'w');
      if ($archiveFh) {
        // BOM
        fwrite($archiveFh, "\xEF\xBB\xBF");
        // write summary lines as CSV-like rows
        foreach ($summaryLines as $row) {
          fputcsv($archiveFh, $row);
        }
        // append the generated CSV (skip its BOM because we already wrote one)
        // remove BOM from captured content if present
        $content = $csvContent;
        if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
          $content = substr($content, 3);
        }
        fwrite($archiveFh, $content);
        fclose($archiveFh);
      } else {
        // fallback: try file_put_contents
        @file_put_contents($archivePath, $csvContent);
      }
    } catch (Throwable $e) {
      // Do not block download if archive fails; log for admin
      error_log('Failed to write export archive: ' . $e->getMessage());
    }

    // --- Stream CSV to client (download) ---
    $filename = "sales_{$startDate}_to_{$endDate}.xls"; // keep .xls for Excel auto-open behavior
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    // Output the CSV content
    echo $csvContent;
    fclose($fh);
    exit;
  }

  // PRODUCTS
  public function products(){ 
    $this->guard();
    $db = $this->db;
    $rows=$this->db->query("SELECT p.*, c.name category FROM products p LEFT JOIN categories c ON c.id=p.category_id ORDER BY p.id DESC")->fetchAll();
    include __DIR__.'/../views/admin/products/index.php';
  }
  public function productForm(){ $this->guard();
    $id=(int)($_GET['id']??0);
    $p = $id ? (new Product($this->db))->find($id) : null;
    $cats=(new Category($this->db))->all();
    include __DIR__.'/../views/admin/products/form.php';
  }
  public function productSave(){ 
    $this->guard();
    try {
      $data = $_POST;

      // Ensure upload dir exists
      $upload_dir = __DIR__ . '/../public/uploads/products/';
      if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);

      $uploadedFile = '';
      // Handle image upload or URL
      if (!empty($_FILES['image']['tmp_name']) || !empty($_FILES['image']['name'])) {
        // Handle uploaded file
        $file = $_FILES['image'];
        if (!isset($file['error']) || is_array($file['error'])) {
          throw new Exception('Dữ liệu file không hợp lệ');
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
          $errMsg = match($file['error']) {
            UPLOAD_ERR_INI_SIZE => 'Kích thước file vượt quá giới hạn server',
            UPLOAD_ERR_FORM_SIZE => 'Kích thước file vượt quá giới hạn form',
            UPLOAD_ERR_PARTIAL => 'File upload bị gián đoạn',
            UPLOAD_ERR_NO_FILE => 'Không có file được gửi',
            UPLOAD_ERR_NO_TMP_DIR => 'Thiếu thư mục tạm trên server',
            UPLOAD_ERR_CANT_WRITE => 'Không thể ghi file lên đĩa',
            UPLOAD_ERR_EXTENSION => 'Tiện ích mở rộng ngăn upload file',
            default => 'Lỗi upload file (mã ' . $file['error'] . ')',
          };
          throw new Exception($errMsg);
        }

        if (!is_uploaded_file($file['tmp_name'])) {
          throw new Exception('File uploaded không hợp lệ');
        }

        $ext = pathinfo($file['name'], PATHINFO_EXTENSION) ?: 'jpg';
        $uploadedFile = uniqid() . '.' . $ext;
        $target_path = $upload_dir . $uploadedFile;

        if (!@move_uploaded_file($file['tmp_name'], $target_path)) {
          throw new Exception('Không thể lưu file ảnh lên thư mục đích');
        }
      } elseif (!empty($_POST['image_url'])) {
        $url = trim($_POST['image_url']);
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
          // If not a URL, treat as filename
          $uploadedFile = $url;
        } else {
          $ext = pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'jpg';
          $uploadedFile = uniqid() . '.' . $ext;
          $target_path = $upload_dir . $uploadedFile;

          $image_content = @file_get_contents($url);
          if ($image_content === false || !file_put_contents($target_path, $image_content)) {
            throw new Exception('Không thể tải ảnh từ URL');
          }
        }
      }

      if ($uploadedFile) {
        $data['image'] = $uploadedFile;
      }

      // Coerce numeric values and set sensible defaults
      $data['price'] = isset($data['price']) ? floatval($data['price']) : 0.0;
      $data['stock'] = isset($data['stock']) ? intval($data['stock']) : 0;
      $data['category_id'] = !empty($data['category_id']) ? (int)$data['category_id'] : null;

      // Validate required fields
      if (empty(trim((string)($data['name'] ?? '')))) {
        // cleanup uploaded file if present
        if ($uploadedFile && is_file($upload_dir . $uploadedFile)) @unlink($upload_dir . $uploadedFile);
        throw new Exception('Vui lòng nhập tên sản phẩm');
      }
      if ($data['price'] < 0) {
        if ($uploadedFile && is_file($upload_dir . $uploadedFile)) @unlink($upload_dir . $uploadedFile);
        throw new Exception('Giá sản phẩm không hợp lệ');
      }
      if ($data['stock'] < 0) {
        if ($uploadedFile && is_file($upload_dir . $uploadedFile)) @unlink($upload_dir . $uploadedFile);
        throw new Exception('Số lượng tồn kho không hợp lệ');
      }

      // Save product (allow category_id = NULL)
      $id = (new Product($this->db))->save($data);
      echo json_encode(['success' => true, 'id' => $id]);
    } catch (Exception $e) {
      http_response_code(400);
      echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
  }
  public function productDelete(){ 
    $this->guard();
    try {
      $id = (int)($_POST['id'] ?? 0);
      if (!$id) throw new Exception('ID sản phẩm không hợp lệ');
      
      // Get product image before deleting
      $product = (new Product($this->db))->find($id);
      if ($product && $product['image']) {
        $image_path = __DIR__ . '/../public/uploads/products/' . $product['image'];
        if (is_file($image_path)) {
          unlink($image_path);
        }
      }
      
      (new Product($this->db))->delete($id);
      echo json_encode(['success' => true]);
    } catch (Exception $e) {
      http_response_code(400);
      echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
  }

  // CATEGORIES
  public function categories() { 
    try {
      $this->guard();
      $db = $this->db;
      $cats = (new Category($this->db))->all();
      include __DIR__.'/../views/admin/categories/index.php';
    } catch (Exception $e) {
      die("Lỗi: " . $e->getMessage());
    }
  }

  public function categorySave() {
    try {
      $this->guard();
      
      // Validate input
      if (empty($_POST['name'])) {
        throw new Exception('Vui lòng nhập tên danh mục');
      }

      $category = new Category($this->db);
      $id = $category->save($_POST);

      echo json_encode([
        'success' => true,
        'id' => $id,
        'message' => !empty($_POST['id']) ? 'Cập nhật danh mục thành công' : 'Thêm danh mục thành công'
      ]);
    } catch (Exception $e) {
      http_response_code(400);
      echo json_encode([
        'success' => false, 
        'message' => $e->getMessage()
      ]);
    }
  }

  public function categoryDelete() {
    try {
      $this->guard();
      
      $id = (int)($_POST['id'] ?? 0);
      if (!$id) {
        throw new Exception('ID danh mục không hợp lệ');
      }

      $category = new Category($this->db);
      $category->delete($id);

      echo json_encode([
        'success' => true,
        'message' => 'Xóa danh mục thành công'
      ]);
    } catch (Exception $e) {
      http_response_code(400);
      echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
      ]);
    }
  }

  // ORDERS / USERS / REVIEWS (tối giản)
  public function orders(){ 
    $this->guard(); 
    $db = $this->db;
    $rows=(new Order($this->db))->all(); 
    include __DIR__.'/../views/admin/orders/index.php'; 
  }
  public function orderView(){ 
    $this->guard();
    $id = (int)($_GET['id']??0);
    $db = $this->db; // Thêm dòng này
    $items = (new Order($this->db))->items($id);
    include __DIR__.'/../views/admin/orders/view.php'; 
  }
  
  public function orderUpdateStatus() {
    $this->guard();
    try {
      $id = (int)($_POST['id'] ?? 0);
      $status = $_POST['status'] ?? '';
      
      if (!$id || !$status) {
        throw new Exception('Thông tin không hợp lệ');
      }
      
      $success = (new Order($this->db))->updateStatus($id, $status);
      if (!$success) {
        throw new Exception('Không thể cập nhật trạng thái');
      }
      
      echo json_encode(['success' => true]);
    } catch (Exception $e) {
      http_response_code(400);
      echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
  }

  public function users() { 
    $this->guard();
    try {
      $rows = $this->db->query(
        "SELECT id, username, email, role, created_at 
         FROM users 
         ORDER BY id DESC"
      )->fetchAll();
      include __DIR__.'/../views/admin/users/index.php';
    } catch (Exception $e) {
      die("Lỗi: " . $e->getMessage());
    }
  }

  public function userSave() {
    $this->guard();
    try {
      $user = new User($this->db);
      $id = $user->save($_POST);
      echo json_encode(['success' => true, 'id' => $id]);
    } catch (Exception $e) {
      http_response_code(400);
      echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
  }

  public function userDelete() {
    $this->guard();
    try {
      $id = (int)($_POST['id'] ?? 0);
      
      // Prevent deleting self
      if ($id === (int)($_SESSION['user']['id'] ?? 0)) {
        throw new Exception('Không thể xóa tài khoản của chính mình');
      }

      $user = new User($this->db);
      $success = $user->delete($id);
      
      if (!$success) {
        throw new Exception('Không tìm thấy người dùng');
      }

      echo json_encode(['success' => true]);
    } catch (Exception $e) {
      http_response_code(400);
      echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
  }

  public function userUpdateRole() {
    $this->guard();
    try {
      $id = (int)($_POST['id'] ?? 0);
      $role = $_POST['role'] ?? '';
      
      // Prevent changing own role
      if ($id === (int)($_SESSION['user']['id'] ?? 0)) {
        throw new Exception('Không thể thay đổi quyền của chính mình');
      }

      $user = new User($this->db);
      $success = $user->updateRole($id, $role);
      
      if (!$success) {
        throw new Exception('Không tìm thấy người dùng');
      }

      echo json_encode(['success' => true]);
    } catch (Exception $e) {
      http_response_code(400);
      echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
  }
  

  public function reviews(){ 
    $this->guard(); 
    $db = $this->db;
    $rows = $this->db->query(
      "SELECT r.*, p.name AS product 
       FROM reviews r 
       JOIN products p ON p.id=r.product_id 
       ORDER BY r.created_at DESC"
    )->fetchAll(); 
    include __DIR__.'/../views/admin/reviews/index.php'; 
  }
  
  public function reviewDelete() {
    $this->guard();
    try {
      $json = file_get_contents('php://input');
      $data = json_decode($json, true);
      
      if (!isset($data['ids']) || !is_array($data['ids'])) {
        throw new Exception('ID không hợp lệ');
      }
      
      $ids = array_map('intval', $data['ids']);
      if (empty($ids)) {
        throw new Exception('Không có đánh giá nào được chọn');
      }
      
      (new Review($this->db))->deleteMultiple($ids);
      echo json_encode(['success' => true]);
    } catch (Exception $e) {
      http_response_code(400);
      echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
  }
}
