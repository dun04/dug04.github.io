<?php
/**
 * helpers/excel_helper.php
 *
 * Small helper for reading and writing spreadsheet files.
 * - If phpoffice/phpspreadsheet is installed it will use it for XLSX read/write.
 * - Otherwise it falls back to simple CSV read/write behavior.
 *
 * Functions:
 * - excel_write_report(array $rows, string $outPath, string|null $templatePath = null, int $startRow = 7)
 * - excel_read_file(string $filePath, int $sheetIndex = 0, int $headerRow = 1)
 */

if (!function_exists('excel_write_report')) {
    function excel_write_report(array $rows, string $outPath, string $templatePath = null, int $startRow = 7, array $cellMappings = []): array
    {
        // Ensure directory exists
        $dir = dirname($outPath);
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
                return ['success' => false, 'error' => 'Failed to create directory: ' . $dir];
            }
        }

        // If PhpSpreadsheet available and template provided or output extension is xlsx, try XLSX path
        if (class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
            try {
                // Lazy load IOFactory
                $ioFactory = '\PhpOffice\PhpSpreadsheet\IOFactory';

                if ($templatePath && file_exists($templatePath)) {
                    $spreadsheet = $ioFactory::load($templatePath);
                } else {
                    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
                    $spreadsheet->getActiveSheet()->setTitle('Report');
                }

                $sheet = $spreadsheet->getActiveSheet();

                if (empty($rows)) {
                    // Nothing to write, still save empty file
                    $writer = $ioFactory::createWriter($spreadsheet, 'Xlsx');
                    $writer->save($outPath);
                    return ['success' => true, 'path' => $outPath];
                }

                // Determine columns from first row keys (associative) or numeric indices
                $first = reset($rows);
                $headers = [];
                if (is_array($first) && array_values($first) !== $first) {
                    // associative
                    $headers = array_keys($first);
                } else {
                    // numeric-indexed: use numeric columns
                    $headers = array_map(function ($i) { return (string)$i; }, array_keys($first));
                }

                // Helper: column index -> letter
                $colLetter = function ($index) {
                    $letters = '';
                    while ($index > 0) {
                        $mod = ($index - 1) % 26;
                        $letters = chr(65 + $mod) . $letters;
                        $index = (int)(($index - $mod) / 26);
                    }
                    return $letters;
                };

                $rowIndex = $startRow;

                // If template doesn't include headers, write headers at startRow-1
                $maybeHeaderCell = $sheet->getCellByColumnAndRow(1, $startRow - 1)->getValue();
                $hasHeader = $maybeHeaderCell !== null && $maybeHeaderCell !== '';

                if (!$hasHeader) {
                    $c = 1;
                    foreach ($headers as $h) {
                        $sheet->setCellValue($colLetter($c) . ($startRow - 1), $h);
                        $c++;
                    }
                }

                foreach ($rows as $r) {
                    $c = 1;
                    // If row is associative, use headers order
                    if (is_array($r) && array_values($r) !== $r) {
                        foreach ($headers as $key) {
                            $val = array_key_exists($key, $r) ? $r[$key] : '';
                            $sheet->setCellValue($colLetter($c) . $rowIndex, $val);
                            $c++;
                        }
                    } else {
                        foreach ($r as $val) {
                            $sheet->setCellValue($colLetter($c) . $rowIndex, $val);
                            $c++;
                        }
                    }
                    $rowIndex++;
                }

                // Auto-size columns for readability (best-effort)
                for ($i = 1; $i <= count($headers); $i++) {
                    $sheet->getColumnDimension($colLetter($i))->setAutoSize(true);
                }

                // Apply cell mappings if provided (only when using PhpSpreadsheet/template)
                if (!empty($cellMappings) && is_array($cellMappings)) {
                    foreach ($cellMappings as $cell => $value) {
                        try {
                            $sheet->setCellValue($cell, $value);
                        } catch (\Throwable $e) {
                            // ignore invalid cell names, continue
                        }
                    }
                }

                // Save
                $writer = $ioFactory::createWriter($spreadsheet, 'Xlsx');
                $writer->save($outPath);

                return ['success' => true, 'path' => $outPath];
            } catch (\Throwable $e) {
                // If anything goes wrong with PhpSpreadsheet, fall back to CSV
                // continue to CSV fallback
            }
        }

        // CSV fallback
        try {
            $fp = fopen($outPath, 'w');
            if ($fp === false) {
                return ['success' => false, 'error' => 'Cannot open file for writing: ' . $outPath];
            }

            // Write UTF-8 BOM for Excel compatibility
            fwrite($fp, "\xEF\xBB\xBF");

            if (!empty($rows)) {
                $first = reset($rows);
                if (is_array($first) && array_values($first) !== $first) {
                    // associative, write header
                    fputcsv($fp, array_keys($first));
                }
            }

            foreach ($rows as $r) {
                if (is_array($r)) {
                    if (array_values($r) === $r) {
                        fputcsv($fp, $r);
                    } else {
                        // associative: ensure same column order as header
                        fputcsv($fp, array_values($r));
                    }
                } else {
                    fputcsv($fp, [$r]);
                }
            }

            fclose($fp);
            return ['success' => true, 'path' => $outPath];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}

if (!function_exists('excel_read_file')) {
    function excel_read_file(string $filePath, int $sheetIndex = 0, int $headerRow = 1): array
    {
        if (!file_exists($filePath)) {
            return ['success' => false, 'error' => 'File not found: ' . $filePath];
        }

        // Try PhpSpreadsheet first
        if (class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) {
            try {
                $ioFactory = '\PhpOffice\PhpSpreadsheet\IOFactory';
                $reader = $ioFactory::createReaderForFile($filePath);
                $reader->setReadDataOnly(true);
                $spreadsheet = $reader->load($filePath);
                $sheet = $spreadsheet->getSheet($sheetIndex);

                $rows = [];
                $highestRow = $sheet->getHighestRow();
                $highestColumn = $sheet->getHighestColumn();
                $highestColumnIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestColumn);

                // Read header
                $headers = [];
                for ($c = 1; $c <= $highestColumnIndex; $c++) {
                    $headers[] = (string)$sheet->getCellByColumnAndRow($c, $headerRow)->getValue();
                }

                for ($r = $headerRow + 1; $r <= $highestRow; $r++) {
                    $row = [];
                    for ($c = 1; $c <= $highestColumnIndex; $c++) {
                        $val = $sheet->getCellByColumnAndRow($c, $r)->getValue();
                        $row[$headers[$c - 1] ?? ($c - 1)] = $val;
                    }
                    $rows[] = $row;
                }

                return ['success' => true, 'rows' => $rows, 'headers' => $headers];
            } catch (\Throwable $e) {
                // fall back to CSV
            }
        }

        // CSV fallback
        $rows = [];
        if (($handle = fopen($filePath, 'r')) !== false) {
            $lineIndex = 0;
            $headers = [];
            while (($data = fgetcsv($handle)) !== false) {
                // Skip BOM on first field
                if ($lineIndex === 0 && isset($data[0])) {
                    $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', $data[0]);
                }

                if ($lineIndex + 1 == $headerRow) {
                    $headers = $data;
                } elseif ($lineIndex + 1 > $headerRow) {
                    $row = [];
                    foreach ($data as $i => $v) {
                        $key = $headers[$i] ?? $i;
                        $row[$key] = $v;
                    }
                    $rows[] = $row;
                }

                $lineIndex++;
            }
            fclose($handle);
            return ['success' => true, 'rows' => $rows, 'headers' => $headers];
        }

        return ['success' => false, 'error' => 'Unable to read file'];
    }
}

// end of file
