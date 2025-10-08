<?php
class CartController
{
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
    }

    /* Helpers nhỏ */
    private function isLoggedIn(): bool {
        return !empty($_SESSION['user']) || !empty($_SESSION['user_id']);
    }
    private function safeRedirect(string $url): never {
        if (!headers_sent()) {
            header('Location: ' . $url);
        } else {
            echo '<script>location.href=' . json_encode($url) . ';</script>';
            echo '<noscript><meta http-equiv="refresh" content="0;url=' . htmlspecialchars($url, ENT_QUOTES) . '"></noscript>';
        }
        exit;
    }

    /** Trang giỏ hàng */
    public function index(): void
    {
        $cart  = new Cart($this->db);
        $items = $cart->items();
        $total = $cart->total();

        // tìm view theo các vị trí quen thuộc (không đổi bố cục)
        $candidates = [
            __DIR__ . '/../views/cart/index.php',
            __DIR__ . '/../cart/index.php',
            __DIR__ . '/../views/cart.php',
            __DIR__ . '/../index.php',
        ];
        foreach ($candidates as $v) {
            if (is_file($v)) { include $v; return; }
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo "Giỏ hàng\n\n"; print_r($items); echo "\nTổng: " . number_format($total) . " đ";
    }

    /** Thêm vào giỏ với kiểm tra số lượng tồn kho */
    public function add(): void
    {
        if (!$this->isLoggedIn()) {
            $this->safeRedirect('?r=login');
        }

        $id  = (int)($_POST['id']  ?? $_GET['id']  ?? 0);
        $qty = (int)($_POST['qty'] ?? $_GET['qty'] ?? 1);
        if ($id <= 0) { $this->safeRedirect('?r=cart'); }
        if ($qty <= 0) $qty = 1;

        $cart = new Cart($this->db);
        
        // Kiểm tra số lượng tồn kho
        if (!$cart->checkStock($id, $qty)) {
            $_SESSION['flash'][] = ['type' => 'error', 'text' => 'Số lượng vượt quá hàng trong kho! Vui lòng xem lại!'];
            $this->safeRedirect($_SERVER['HTTP_REFERER'] ?? '?r=products');
        }

        if ($cart->add($id, $qty)) {
            $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Đã thêm sản phẩm vào giỏ hàng!'];
        } else {
            $_SESSION['flash'][] = ['type' => 'error', 'text' => 'Không thể thêm sản phẩm vào giỏ hàng!'];
        }
        
        $ref = $_SERVER['HTTP_REFERER'] ?? '';
        $this->safeRedirect($ref ?: '?r=cart');
    }

    /** Cập nhật SL */
    public function update(): void
    {
        $id  = (int)($_POST['id']  ?? $_GET['id']  ?? 0);
        $qty = (int)($_POST['qty'] ?? $_GET['qty'] ?? 1);
        if ($id > 0) {
            $cart = new Cart($this->db);
            $cart->updateQty($id, max(0, $qty));
            $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Đã cập nhật số lượng!'];
        }
        $this->safeRedirect('?r=cart');
    }

    /** Cập nhật nhiều items cùng lúc (form bulk) */
    public function updateAll(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->safeRedirect('?r=cart');
        }

        $data = $_POST['qty'] ?? [];
        if (!is_array($data)) { $this->safeRedirect('?r=cart'); }

        $cart = new Cart($this->db);
        foreach ($data as $id => $qty) {
            $id = (int)$id;
            $qty = (int)$qty;
            if ($id > 0) {
                $cart->updateQty($id, max(0, $qty));
            }
        }
        $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Đã cập nhật giỏ hàng'];
        $this->safeRedirect('?r=cart');
    }

    /** Xoá 1 item */
    public function remove(): void
    {
        $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
        if ($id > 0) {
            $cart = new Cart($this->db);
            $cart->remove($id);
        }
        $this->safeRedirect('?r=cart');
    }

    /** Checkout (không bắt login theo yêu cầu) */
    public function checkout(): void
    {
        $cart  = new Cart($this->db);
        $items = $cart->items();
        $total = $cart->total();

        $candidates = [
            __DIR__ . '/../views/cart/checkout.php',
            __DIR__ . '/../checkout.php',
            __DIR__ . '/../views/checkout.php',
        ];
        foreach ($candidates as $v) {
            if (is_file($v)) { include $v; return; }
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo "Checkout\nTổng: " . number_format($total) . " đ";
    }

    /** Đặt hàng */
    public function submitCheckout(): void
    {
        if (!$this->isLoggedIn()) { $this->safeRedirect('?r=login'); }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->safeRedirect('?r=checkout');
        }

        $userId  = $_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0;
        $method  = trim($_POST['payment_method'] ?? 'cod');
        $address = trim($_POST['shipping_address'] ?? ($_POST['address'] ?? ''));

        $cart  = new Cart($this->db);
        $items = $cart->items();
        $total = $cart->total();

        if (empty($items)) { $this->safeRedirect('?r=cart'); }

        try {
            // Kiểm tra tồn kho trước khi checkout
            $checkStock = $this->db->prepare("SELECT id, stock FROM products WHERE id = ?");
            foreach ($items as $item) {
                $pid = (int)($item['id'] ?? $item['product_id'] ?? 0);
                $qty = (int)($item['qty'] ?? $item['quantity'] ?? 0);
                
                $checkStock->execute([$pid]);
                $product = $checkStock->fetch(PDO::FETCH_ASSOC);
                
                if (!$product || $product['stock'] < $qty) {
                    throw new Exception('Sản phẩm đã hết hàng hoặc không đủ số lượng trong kho!');
                }
            }

            $this->db->beginTransaction();

            $ins = $this->db->prepare("INSERT INTO orders (user_id, total_amount, shipping_address) VALUES (?, ?, ?)");
            $ins->execute([(int)$userId, (float)$total, $address ?: null]);
            $orderId = (int)$this->db->lastInsertId();

            $insItem = $this->db->prepare("INSERT INTO order_items (order_id, product_id, quantity, price) VALUES (?, ?, ?, ?)");
            $updateStock = $this->db->prepare("UPDATE products SET stock = stock - ? WHERE id = ?");
            
            foreach ($items as $it) {
                $pid = (int)($it['id'] ?? $it['product_id'] ?? 0);
                $q   = (int)($it['qty'] ?? $it['quantity'] ?? 0);
                if ($pid > 0 && $q > 0) {
                    $unitPrice = isset($it['price']) ? (float)$it['price'] : 0.0;
                    $insItem->execute([$orderId, $pid, $q, $unitPrice]);
                    $updateStock->execute([$q, $pid]);
                }
            }

            $this->db->commit();
            $cart->clear();

            // If user indicated they already paid (frontend confirmation), attempt verification
            $paymentConfirmed = !empty($_POST['payment_confirmed']);
            $provider = $method; // 'bank' or 'momo' or other

            // Ensure payments table exists (simple, idempotent)
            $this->db->exec("CREATE TABLE IF NOT EXISTS payments (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER, provider TEXT, account TEXT, amount REAL, provider_txn TEXT, verified INTEGER DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");

            $paymentIns = $this->db->prepare("INSERT INTO payments (order_id, provider, account, amount, provider_txn, verified) VALUES (?, ?, ?, ?, ?, ?)");

            $providerAccount = '';
            if ($provider === 'bank') $providerAccount = '0383177942';
            if ($provider === 'momo') $providerAccount = '0383177942';

            $providerTxn = null;
            $verified = 0;

            if ($paymentConfirmed) {
                // try to verify using helper
                if (file_exists(__DIR__ . '/../helpers/payment_verifier.php')) {
                    require_once __DIR__ . '/../helpers/payment_verifier.php';
                    $verify = verify_payment($provider, $providerAccount, (float)$total, $orderId);
                    if (!empty($verify['success'])) {
                        $verified = 1;
                        $providerTxn = $verify['provider_txn'] ?? null;
                    }
                }
            }

            $paymentIns->execute([$orderId, $provider, $providerAccount, (float)$total, $providerTxn, $verified]);

            if ($verified) {
                // optionally update orders table to mark paid (if you have such column)
                // try to add a paid column if missing (safe check)
                try {
                    $this->db->exec("ALTER TABLE orders ADD COLUMN paid INTEGER DEFAULT 0");
                } catch (\Throwable $inner) {
                    // ignore if column exists already
                }
                $upd = $this->db->prepare("UPDATE orders SET paid = 1 WHERE id = ?");
                $upd->execute([$orderId]);
                $_SESSION['flash'][] = ['type'=>'success','text'=>'Đặt hàng thành công và đã xác nhận thanh toán.'];
            } else {
                $_SESSION['flash'][] = ['type'=>'success','text'=>'Đặt hàng thành công. Vui lòng hoàn tất chuyển khoản hoặc quét mã và chờ xác nhận.'];
            }

            $this->safeRedirect('?r=my-orders');
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $_SESSION['flash'][] = ['type'=>'error','text'=>'Có lỗi khi đặt hàng, vui lòng thử lại.'];
            $this->safeRedirect('?r=checkout');
        }
    }
}
