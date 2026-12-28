<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API (รับค่า POST จากหน้า inventory.php เอง) =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    // 1. ดึงข้อมูลหน้า Inventory (สาขาตามสิทธิ์ + รายการสต๊อกสินค้า)
    if ($action === 'getInventoryPageData') {
        try {
            $userId   = trim($_POST['userId'] ?? ($_SESSION['userId'] ?? ''));
            $username = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
            $fullName = trim($_POST['name'] ?? ($_SESSION['name'] ?? ''));

            $userBranchArray = [];
            $userRole = strtolower(trim($_SESSION['role'] ?? 'staff'));

            // ดึงข้อมูลสิทธิ์สาขาและ role ล่าสุดจากตาราง users
            $stmtUser = $conn->prepare("SELECT userrole, branches FROM users WHERE user_code = ? OR LOWER(username) = LOWER(?) OR LOWER(full_name) = LOWER(?) LIMIT 1");
            if ($stmtUser) {
                $stmtUser->bind_param("sss", $userId, $username, $fullName);
                $stmtUser->execute();
                $resUser = $stmtUser->get_result();
                if ($uRow = $resUser->fetch_assoc()) {
                    if (!empty($uRow['userrole'])) {
                        $userRole = strtolower(trim((string)$uRow['userrole']));
                    }
                    $branchStr = trim((string)($uRow['branches'] ?? ''));
                    if ($branchStr !== '') {
                        $userBranchArray = array_map('trim', explode(',', $branchStr));
                    }
                }
                $stmtUser->close();
            }

            $isAdminRole = ($userRole === 'admin' || $userRole === 'superadmin');

            // ดึงข้อมูลสาขาทั้งหมดและจับคู่ชื่อ
            $branches = [];
            $branchMap = [];
            $allowedBranches = [];

            $resBranch = $conn->query("SELECT branch_id, branch_name, status FROM branches ORDER BY branch_id ASC");
            if (!$resBranch) {
                throw new Exception("เกิดข้อผิดพลาดในการดึงข้อมูลสาขา: " . $conn->error);
            }

            while ($b = $resBranch->fetch_assoc()) {
                $bId     = trim((string)($b['branch_id'] ?? ''));
                $bName   = trim((string)($b['branch_name'] ?? $bId));
                $bStatus = trim((string)($b['status'] ?? 'เปิด'));

                if ($bId === '') continue;
                $branchMap[$bId] = $bName;

                // แสดงเฉพาะสาขาที่ผู้ใช้มีสิทธิ์และสถานะไม่ได้ถูกปิด
                if (($userRole === 'superadmin' || in_array($bId, $userBranchArray, true)) && $bStatus !== 'ปิด') {
                    $branches[] = [
                        'id'     => $bId,
                        'name'   => $bName,
                        'status' => $bStatus
                    ];
                    $allowedBranches[] = $bId;
                }
            }

            // ดึงข้อมูลสต๊อกสินค้าจากตาราง stocks
            $inventory = [];
            $resStock = $conn->query("SELECT * FROM stocks ORDER BY id DESC");
            if (!$resStock) {
                throw new Exception("เกิดข้อผิดพลาดในการดึงข้อมูลสต๊อก: " . $conn->error);
            }

            while ($s = $resStock->fetch_assoc()) {
                $sku = trim((string)($s['sku'] ?? ''));
                if ($sku === '') continue;

                $branchIdInStock = trim((string)($s['branch_id'] ?? ''));
                if ($branchIdInStock === '' || in_array($branchIdInStock, $allowedBranches, true)) {
                    $branchDisplayName = $branchIdInStock === '' ? '-' : ($branchMap[$branchIdInStock] ?? $branchIdInStock);

                    $expRaw = trim((string)($s['exp_date'] ?? ''));
                    $expDateIso = '';
                    if ($expRaw !== '' && $expRaw !== '0000-00-00' && $expRaw !== '0000-00-00 00:00:00') {
                        if (strpos($expRaw, '/') !== false) {
                            $dt = DateTime::createFromFormat('m/d/Y H:i:s', $expRaw) ?: DateTime::createFromFormat('m/d/Y', $expRaw);
                            if ($dt) $expDateIso = $dt->format('Y-m-d');
                        } else {
                            $ts = strtotime($expRaw);
                            if ($ts !== false) $expDateIso = date('Y-m-d', $ts);
                        }
                    }

                    $inventory[] = [
                        'id'          => (int)($s['id'] ?? 0),
                        'sku'         => $sku,
                        'branchId'    => $branchIdInStock,
                        'branchName'  => $branchDisplayName,
                        'category'    => trim((string)($s['category'] ?? '')),
                        'name'        => trim((string)($s['product_name'] ?? '')),
                        'description' => trim((string)($s['description'] ?? '')),
                        'lot'         => trim((string)($s['lot'] ?? '')),
                        'exp_raw'     => $expDateIso,
                        'stock'       => (float)($s['qty'] ?? 0),
                        'price'       => (float)($s['price'] ?? 0),
                        'commission'  => $isAdminRole ? (float)($s['commission'] ?? 0) : null,
                        'barcode'     => trim((string)($s['barcode'] ?? '')),
                        'image_url'   => trim((string)($s['image_url'] ?? ''))
                    ];
                }
            }

            echo json_encode([
                'success'   => true,
                'inventory' => $inventory,
                'branches'  => $branches
            ]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 2. เพิ่มหรือแก้ไขข้อมูลสินค้า (รองรับอัปโหลดรูปภาพ + รายละเอียดสินค้า)
    if ($action === 'saveProductRecord') {
        try {
            $mode             = trim($_POST['mode'] ?? 'add');
            $recordId         = (int)($_POST['recordId'] ?? 0);
            $originalSku      = trim($_POST['originalSku'] ?? '');
            $originalBranchId = trim($_POST['originalBranchId'] ?? '');
            $pData            = json_decode($_POST['pData'] ?? '{}', true);

            $sku         = trim((string)($pData['sku'] ?? ''));
            $category    = trim((string)($pData['category'] ?? ''));
            $name        = trim((string)($pData['name'] ?? ''));
            $description = trim((string)($pData['description'] ?? ''));
            $lot         = trim((string)($pData['lot'] ?? ''));
            $expRaw      = trim((string)($pData['exp'] ?? ''));
            $expDate     = ($expRaw !== '') ? $expRaw : null;
            $stock       = (float)($pData['stock'] ?? 0);
            $price       = (float)($pData['price'] ?? 0);
            $commission  = (float)($pData['commission'] ?? 0);
            $barcode     = trim((string)($pData['barcode'] ?? ''));
            $removeImage = !empty($pData['removeImage']);

            $branch = trim((string)($pData['branch'] ?? ''));

            if ($sku === '' || $name === '') {
                echo json_encode(['success' => false, 'message' => 'กรุณากรอกรหัสสินค้า (SKU) และชื่อสินค้าให้ครบถ้วน']);
                exit;
            }

            // เพิ่มเงื่อนไขนี้
            if ($stock > 0 && $branch === '') {
                echo json_encode(['success' => false, 'message' => 'กรุณาเลือกสาขาเมื่อมีการระบุจำนวนคงเหลือ']);
                exit;
            }

            $currentImageUrl = '';
            $lookupSku = ($mode === 'edit' && $originalSku !== '') ? $originalSku : $sku;
            $stmtImg = $conn->prepare("SELECT image_url FROM stocks WHERE sku = ? AND image_url IS NOT NULL AND image_url != '' LIMIT 1");
            if ($stmtImg) {
                $stmtImg->bind_param("s", $lookupSku);
                $stmtImg->execute();
                $resImg = $stmtImg->get_result();
                if ($rowImg = $resImg->fetch_assoc()) {
                    $currentImageUrl = trim((string)($rowImg['image_url'] ?? ''));
                }
                $stmtImg->close();
            }

            $finalImageUrl = $removeImage ? '' : $currentImageUrl;

            if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
                $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
                $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, $allowedExt, true)) {
                    throw new Exception("รองรับเฉพาะไฟล์รูปภาพ (JPG, PNG, WEBP, GIF) เท่านั้น");
                }
                if ($_FILES['image']['size'] > 5 * 1024 * 1024) {
                    throw new Exception("ขนาดรูปภาพต้องไม่เกิน 5MB");
                }

                $uploadDir = __DIR__ . '/uploads/products/';
                if (!is_dir($uploadDir)) {
                    if (!mkdir($uploadDir, 0755, true)) {
                        throw new Exception("ไม่สามารถสร้างโฟลเดอร์เก็บรูปภาพได้");
                    }
                }

                $safeSku  = preg_replace('/[^a-zA-Z0-9_-]/', '', $sku ?: 'PRD');
                $fileName = 'PRD_' . $safeSku . '_' . date('Ymd_His') . '_' . mt_rand(100, 999) . '.' . $ext;
                $targetPath = $uploadDir . $fileName;

                if (!move_uploaded_file($_FILES['image']['tmp_name'], $targetPath)) {
                    throw new Exception("อัปโหลดรูปภาพไม่สำเร็จ");
                }

                if ($currentImageUrl !== '') {
                    $oldFile = __DIR__ . '/' . ltrim($currentImageUrl, '/');
                    if (is_file($oldFile)) @unlink($oldFile);
                }

                $finalImageUrl = 'uploads/products/' . $fileName;
            } elseif ($removeImage && $currentImageUrl !== '') {
                $oldFile = __DIR__ . '/' . ltrim($currentImageUrl, '/');
                if (is_file($oldFile)) @unlink($oldFile);
            }

            if ($mode === 'edit') {
                if ($recordId > 0) {
                    $sql = "UPDATE stocks 
                            SET sku = ?, branch_id = ?, category = ?, product_name = ?, description = ?, lot = ?, exp_date = ?, qty = ?, price = ?, commission = ?, barcode = ?, image_url = ?
                            WHERE id = ?";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) throw new Exception($conn->error);
                    $stmt->bind_param("sssssssdddssi", $sku, $branch, $category, $name, $description, $lot, $expDate, $stock, $price, $commission, $barcode, $finalImageUrl, $recordId);
                } else {
                    $sql = "UPDATE stocks 
                            SET sku = ?, branch_id = ?, category = ?, product_name = ?, description = ?, lot = ?, exp_date = ?, qty = ?, price = ?, commission = ?, barcode = ?, image_url = ?
                            WHERE sku = ? AND branch_id = ? LIMIT 1";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) throw new Exception($conn->error);
                    $stmt->bind_param("sssssssdddssss", $sku, $branch, $category, $name, $description, $lot, $expDate, $stock, $price, $commission, $barcode, $finalImageUrl, $originalSku, $originalBranchId);
                }

                if ($stmt->execute()) {
                    $stmt->close();
                    $stmtSyncImg = $conn->prepare("UPDATE stocks SET image_url = ? WHERE sku = ?");
                    if ($stmtSyncImg) {
                        $stmtSyncImg->bind_param("ss", $finalImageUrl, $sku);
                        $stmtSyncImg->execute();
                        $stmtSyncImg->close();
                    }
                    echo json_encode(['success' => true, 'message' => 'อัปเดตข้อมูลสำเร็จ']);
                } else {
                    $err = $stmt->error;
                    $stmt->close();
                    throw new Exception($err);
                }
                exit;
            } else {
                $sql = "INSERT INTO stocks (sku, branch_id, category, product_name, description, lot, exp_date, qty, price, commission, barcode, image_url)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                if (!$stmt) throw new Exception($conn->error);
                $stmt->bind_param("sssssssdddss", $sku, $branch, $category, $name, $description, $lot, $expDate, $stock, $price, $commission, $barcode, $finalImageUrl);

                if ($stmt->execute()) {
                    $stmt->close();
                    $stmtSyncImg = $conn->prepare("UPDATE stocks SET image_url = ? WHERE sku = ?");
                    if ($stmtSyncImg) {
                        $stmtSyncImg->bind_param("ss", $finalImageUrl, $sku);
                        $stmtSyncImg->execute();
                        $stmtSyncImg->close();
                    }
                    echo json_encode(['success' => true, 'message' => 'บันทึกสินค้าใหม่สำเร็จ']);
                } else {
                    $err = $stmt->error;
                    $stmt->close();
                    throw new Exception($err);
                }
                exit;
            }
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    if ($action === 'deleteProductRecord') {
        try {
            $recordId = (int)($_POST['recordId'] ?? 0);
            $sku      = trim($_POST['sku'] ?? '');
            $branchId = trim($_POST['branchId'] ?? '');

            $imgToDelete = [];
            if ($sku !== '' && $branchId === 'ALL') {
                $stmtGet = $conn->prepare("SELECT image_url FROM stocks WHERE sku = ?");
                $stmtGet->bind_param("s", $sku);
            } elseif ($recordId > 0) {
                $stmtGet = $conn->prepare("SELECT image_url FROM stocks WHERE id = ? LIMIT 1");
                $stmtGet->bind_param("i", $recordId);
            } else {
                $stmtGet = $conn->prepare("SELECT image_url FROM stocks WHERE sku = ? AND branch_id = ? LIMIT 1");
                $stmtGet->bind_param("ss", $sku, $branchId);
            }
            if ($stmtGet) {
                $stmtGet->execute();
                $resImg = $stmtGet->get_result();
                while ($rImg = $resImg->fetch_assoc()) {
                    $url = trim((string)($rImg['image_url'] ?? ''));
                    if ($url !== '') $imgToDelete[] = $url;
                }
                $stmtGet->close();
            }

            if ($sku !== '' && $branchId === 'ALL') {
                $stmt = $conn->prepare("DELETE FROM stocks WHERE sku = ?");
                if (!$stmt) throw new Exception($conn->error);
                $stmt->bind_param("s", $sku);
            } elseif ($recordId > 0) {
                $stmt = $conn->prepare("DELETE FROM stocks WHERE id = ?");
                if (!$stmt) throw new Exception($conn->error);
                $stmt->bind_param("i", $recordId);
            } else {
                $stmt = $conn->prepare("DELETE FROM stocks WHERE sku = ? AND branch_id = ? LIMIT 1");
                if (!$stmt) throw new Exception($conn->error);
                $stmt->bind_param("ss", $sku, $branchId);
            }

            if ($stmt->execute()) {
                $stmt->close();
                foreach ($imgToDelete as $imgPath) {
                    $filePath = __DIR__ . '/' . ltrim($imgPath, '/');
                    if (is_file($filePath)) @unlink($filePath);
                }
                echo json_encode(['success' => true, 'message' => 'ลบข้อมูลสินค้าสำเร็จ']);
            } else {
                $err = $stmt->error;
                $stmt->close();
                throw new Exception($err);
            }
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 4. นำเข้าสินค้าด้วยไฟล์ Excel / CSV
    if ($action === 'importProductsCsv') {
        try {
            if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception("กรุณาเลือกไฟล์ Excel / CSV ที่ต้องการนำเข้า");
            }

            $ext = strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION));
            if ($ext !== 'csv') {
                throw new Exception("รองรับเฉพาะไฟล์นามสกุล .csv เท่านั้น");
            }

            $defaultBranch = trim($_POST['default_branch'] ?? '');
            $tmpPath = $_FILES['csv_file']['tmp_name'];
            $rawContent = file_get_contents($tmpPath);
            if ($rawContent === false || trim($rawContent) === '') {
                throw new Exception("ไฟล์ Excel / CSV ว่างเปล่าหรือไม่สามารถอ่านไฟล์ได้");
            }

            $rawContent = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent);
            if (!mb_check_encoding($rawContent, 'UTF-8')) {
                $rawContent = mb_convert_encoding($rawContent, 'UTF-8', 'Windows-874, TIS-620, ISO-8859-1');
            }

            $handle = fopen('php://temp', 'r+');
            fwrite($handle, $rawContent);
            rewind($handle);

                        $headerRow = fgetcsv($handle);
            if (!$headerRow || count($headerRow) === 0) {
                fclose($handle);
                throw new Exception("ไม่พบหัวคอลัมน์ในไฟล์ Excel / CSV");
            }

            // ตรวจสอบแค่ว่ามีคอลัมน์อย่างน้อย 4 คอลัมน์ (A-D เพื่อให้มี SKU และ ชื่อสินค้า)
            if (count($headerRow) < 4) {
                fclose($handle);
                throw new Exception("รูปแบบไฟล์ไม่ถูกต้อง กรุณาจัดคอลัมน์ตามลำดับ A ถึง K ให้ตรงกับไฟล์ตัวอย่าง");
            }

            $validBranches = [];
            $branchNameToId = [];
            $resBr = $conn->query("SELECT branch_id, branch_name FROM branches");
            if ($resBr) {
                while ($b = $resBr->fetch_assoc()) {
                    $bId = trim((string)$b['branch_id']);
                    $bName = trim((string)$b['branch_name']);
                    $validBranches[$bId] = true;
                    $branchNameToId[strtolower($bName)] = $bId;
                }
            }

            $conn->begin_transaction();
            $sql = "INSERT INTO stocks (sku, branch_id, category, product_name, description, lot, exp_date, qty, price, commission, barcode)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                throw new Exception("SQL Error: " . $conn->error);
            }

            $inserted = 0;
            $skipped  = 0;

            // ฟังก์ชันล้างค่า Text จาก Excel เช่น ="901012073301" หรือ '901012073301 ให้เป็นข้อความล้วน
            $cleanTextVal = function($val) {
                $val = trim((string)$val);
                if (preg_match('/^="?(.*?)"?$/', $val, $m)) {
                    $val = $m[1];
                }
                if (substr($val, 0, 1) === "'") {
                    $val = substr($val, 1);
                }
                return trim($val);
            };

            while (($row = fgetcsv($handle)) !== false) {
                if (count(array_filter($row, fn($v) => trim((string)$v) !== '')) === 0) {
                    continue;
                }

                // ดึงค่าตามตำแหน่งคอลัมน์ (0=A, 1=B, 2=C, ...) แทนชื่อหัวคอลัมน์
                $getVal = function($index) use ($row, $cleanTextVal) {
                    return isset($row[$index]) ? $cleanTextVal($row[$index]) : '';
                };

                $sku         = $getVal(0); // A: SKU
                $branchRaw   = $getVal(1) ?: $defaultBranch; // B: รหัสสาขา
                $category    = $getVal(2); // C: หมวดหมู่
                $productName = $getVal(3); // D: ชื่อสินค้า
                $description = $getVal(4); // E: รายละเอียดสินค้า
                $lot         = $getVal(5); // F: Lot
                $expRaw      = $getVal(6); // G: วันหมดอายุ
                $qty         = (int)str_replace(',', '', $getVal(7) ?: '0'); // H: คงเหลือ
                $price       = (float)str_replace(',', '', $getVal(8) ?: '0'); // I: ราคาขาย
                $commission  = (float)str_replace(',', '', $getVal(9) ?: '0'); // J: คอมมิชชั่น
                $barcode     = $getVal(10); // K: บาร์โค้ด

                if ($branchRaw !== '' && !isset($validBranches[$branchRaw])) {
                    $lowerBr = strtolower($branchRaw);
                    if (isset($branchNameToId[$lowerBr])) {
                        $branchRaw = $branchNameToId[$lowerBr];
                    }
                }

                if ($sku === '' || $productName === '' || ($branchRaw === '' && $qty > 0)) {
                    $skipped++;
                    continue;
                }

                $expDate = null;
                if ($expRaw !== '') {
                    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $expRaw)) {
                        $expDate = substr($expRaw, 0, 10);
                    } elseif (strpos($expRaw, '/') !== false) {
                        $dt = DateTime::createFromFormat('d/m/Y', $expRaw) ?: DateTime::createFromFormat('m/d/Y', $expRaw);
                        if ($dt) $expDate = $dt->format('Y-m-d');
                    } else {
                        $ts = strtotime($expRaw);
                        if ($ts !== false) $expDate = date('Y-m-d', $ts);
                    }
                }

                $stmt->bind_param("sssssssidds", $sku, $branchRaw, $category, $productName, $description, $lot, $expDate, $qty, $price, $commission, $barcode);
                if ($stmt->execute()) {
                    $inserted++;
                } else {
                    $skipped++;
                }
            }

            $stmt->close();
            fclose($handle);
            $conn->commit();

            echo json_encode([
                'success'  => true,
                'inserted' => $inserted,
                'skipped'  => $skipped,
                'message'  => "นำเข้าสินค้าสำเร็จ {$inserted} รายการ" . ($skipped > 0 ? " (ข้าม {$skipped} แถวที่ข้อมูลไม่ครบ)" : "")
            ]);
            exit;
        } catch (Exception $e) {
            if ($conn->errno === 0) {
                @$conn->rollback();
            }
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    echo json_encode(['success' => false, 'message' => 'Unknown action']);
    exit;
}
?>
<!DOCTYPE html>
<html lang="th">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>StockFlow - สต๊อกสินค้า (Inventory)</title>

    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>

    <!-- Google Fonts: Prompt -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">

    <!-- Boxicons -->
    <link href="https://cdn.jsdelivr.net/npm/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">

    <!-- SweetAlert2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>


    <script>
    tailwind.config = {
        theme: {
            extend: {
                fontFamily: {
                    sans: ['"Segoe UI"', 'system-ui', '-apple-system', 'sans-serif'],
                },
                colors: {
                    sidebar: '#1E1B3A',
                    primary: '#5B4EFA',
                    bglight: '#F4F6F9'
                }
            }
        }
    }
    </script>
    <style>
    *,
    ::before,
    ::after {
        box-sizing: border-box;
    }

    html,
    body {
        max-width: 100%;
        overflow-x: hidden;
    }

    body {
        font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        background-color: #F4F6F9;
        padding-top: env(safe-area-inset-top);
        padding-bottom: env(safe-area-inset-bottom);
    }

    .content-area::-webkit-scrollbar {
        width: 6px;
        height: 6px;
    }

    .content-area::-webkit-scrollbar-thumb {
        background-color: #cbd5e1;
        border-radius: 4px;
    }
    </style>
</head>

<body class="flex h-[100dvh] overflow-hidden text-gray-800 relative">

    <!-- Loading Overlay -->
    <div id="loadingOverlay"
        class="fixed inset-0 bg-white/90 z-[60] flex flex-col items-center justify-center p-4 text-center backdrop-blur-sm">
        <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none"
            viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor"
                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
            </path>
        </svg>
        <p class="text-gray-600 text-sm sm:text-base font-medium" id="loadingText">กำลังโหลดข้อมูล...</p>
    </div>

    <!-- ================= Overlay สำหรับมือถือ ================= -->
    <div id="sidebarOverlay"
        class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden backdrop-blur-[1px] transition-opacity"
        onclick="toggleSidebar()"></div>

    <!-- ================= Sidebar ================= -->
    <aside id="sidebar"
        class="fixed lg:relative inset-y-0 left-0 w-64 sm:w-72 lg:w-64 bg-sidebar text-white flex flex-col justify-between z-50 transform -translate-x-full lg:translate-x-0 transition-transform duration-300 ease-in-out shrink-0 overflow-y-auto">
        <div>
            <!-- Logo & Close Button (Mobile) -->
            <div class="px-5 sm:px-6 py-5 sm:py-6 flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 bg-primary rounded-xl flex items-center justify-center shadow-lg shrink-0">
                        <i class='bx bx-package text-2xl'></i>
                    </div>
                    <div>
                        <h1 class="text-lg sm:text-xl font-semibold tracking-wide">StockFlow</h1>
                        <p class="text-[11px] text-gray-400">ระบบขายและจัดการสต๊อก</p>
                    </div>
                </div>
                <button aria-label="ปิดเมนู" class="lg:hidden text-gray-400 hover:text-white p-1"
                    onclick="toggleSidebar()">
                    <i class='bx bx-x text-3xl'></i>
                </button>
            </div>

            <!-- Menu -->
            <div class="px-3 sm:px-4 mt-2">
                <p class="text-xs text-gray-500 mb-2 px-3">เมนูหลัก</p>
                <nav class="space-y-1">
                    <a href="POS.php"
                        class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-spreadsheet text-xl shrink-0'></i>
                        <span class="text-sm font-medium">จุดบริการขาย (POS)</span>
                    </a>
                    <a href="dashboard.php"
                        class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-pie-chart-alt-2 text-xl shrink-0'></i>
                        <span class="text-sm font-medium">Dashboard</span>
                    </a>
                    <a href="inventory.php"
                        class="flex items-center gap-3 px-3 py-2.5 rounded-xl bg-primary text-white shadow-lg transition">
                        <i class='bx bx-cube-alt text-xl shrink-0'></i>
                        <span class="text-sm font-medium">สต๊อกสินค้า (Inventory)</span>
                    </a>

                    <div id="adminStockMenu" class="hidden space-y-1">
                        <a href="purchase_order.php"
                            class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                            <i class='bx bx-barcode text-xl shrink-0'></i>
                            <span class="text-sm font-medium">การจัดการสต๊อก</span>
                        </a>
                        <div class="relative ml-5 pl-5 mt-1 space-y-1">
                            <div class="absolute left-0 top-0 bottom-4 w-px bg-white/20"></div>
                            <a href="purchase_order.php"
                                class="relative flex items-center gap-2 py-1.5 text-sm text-gray-400 hover:text-white transition">
                                <span
                                    class="absolute -left-5 top-0 w-4 h-1/2 border-l border-b border-white/20 rounded-bl-lg"></span>
                                <span class="w-1 h-1 rounded-full bg-current shrink-0"></span>
                                <span>สั่งซื้อสินค้า / วัตถุดิบ</span>
                            </a>
                            <a href="create_purchase_order.php"
                                class="relative flex items-center gap-2 py-1.5 text-sm text-gray-400 hover:text-white transition">
                                <span
                                    class="absolute -left-5 top-0 w-4 h-1/2 border-l border-b border-white/20 rounded-bl-lg"></span>
                                <span class="w-1 h-1 rounded-full bg-current shrink-0"></span>
                                <span>+ สร้างใบสั่งซื้อ</span>
                            </a>
                        </div>
                    </div>
                    <a href="in-out.php"
                        class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-history text-xl shrink-0'></i>
                        <span class="text-sm font-medium leading-tight">ประวัติการขายและตัดสต๊อกสินค้า</span>
                    </a>
                    <a href="timein.php"
                        class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-time-five text-xl shrink-0'></i>
                        <span class="text-sm font-medium">บันทึกเข้ากะทำงาน</span>
                    </a>

                    <!-- เมนูแอดมิน -->
                    <div id="adminSidebarMenu" class="hidden flex-col space-y-1">
                        <p class="text-xs text-gray-500 mb-2 px-3 mt-4 pt-3 border-t border-white/10">สำหรับผู้ดูแลระบบ
                        </p>
                        <a href="managetime.php"
                            class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                            <i class='bx bx-calendar-check text-xl shrink-0'></i>
                            <span class="text-sm font-medium">จัดการเข้าออกงาน (Admin)</span>
                        </a>
                        <a href="managebranch.php"
                            class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                            <i class='bx bx-store-alt text-xl shrink-0'></i>
                            <span class="text-sm font-medium">จัดการสาขา (Admin)</span>
                        </a>
                        <a href="manageuser.php"
                            class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                            <i class='bx bx-group text-xl shrink-0'></i>
                            <span class="text-sm font-medium">จัดการผู้ใช้งาน (Admin)</span>
                        </a>
                    </div>
                </nav>
            </div>
        </div>

        <!-- User Profile -->
        <div class="p-4 mt-6 border-t border-white/10 flex items-center justify-between gap-2">
            <div class="flex items-center gap-3 min-w-0">
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i class='bx bx-user text-xl'></i>
                </div>
                <div class="min-w-0">
                    <p class="text-sm font-semibold truncate" id="staffNameDisplay">กำลังโหลด...</p>
                    <p class="text-xs text-gray-400 truncate" id="staffRoleDisplay">...</p>
                </div>
            </div>
            <button onclick="logout()" title="ออกจากระบบ"
                class="text-gray-400 hover:text-white p-2 rounded-lg hover:bg-white/10 transition cursor-pointer shrink-0">
                <i class='bx bx-log-out text-xl'></i>
            </button>
        </div>
    </aside>

    <!-- ================= Main Content ================= -->
    <main class="flex-1 flex flex-col h-[100dvh] w-full min-w-0 relative">

        <!-- Topbar -->
        <header
            class="bg-white px-4 sm:px-6 lg:px-8 py-3.5 sm:py-4 flex items-center justify-between border-b border-gray-100 shadow-sm z-20 shrink-0 gap-2">
            <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
                <button aria-label="เปิดเมนู"
                    class="lg:hidden text-gray-600 hover:text-primary p-1 -ml-1 transition flex items-center shrink-0"
                    onclick="toggleSidebar()">
                    <i class='bx bx-menu text-2xl sm:text-3xl'></i>
                </button>
                <h2 class="text-base sm:text-xl lg:text-2xl font-semibold truncate">สต๊อกสินค้า (Inventory)</h2>
            </div>

            <div class="flex items-center gap-2 sm:gap-4 shrink-0">
                <div class="text-gray-600 font-medium tracking-wide text-xs sm:text-sm md:text-base font-mono bg-gray-100 px-2.5 sm:px-3.5 py-1.5 rounded-lg"
                    id="currentTime">
                    --:--:--
                </div>
            </div>
        </header>

        <!-- Page Content -->
        <div class="flex-1 p-3 sm:p-6 lg:p-8 content-area overflow-y-auto">

            <!-- Table Card -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 flex flex-col">

                <!-- Card Header -->
                <div
                    class="p-4 sm:p-6 border-b border-gray-100 flex flex-col xl:flex-row xl:items-center justify-between gap-3 sm:gap-4">
                    <div>
                        <h3 class="text-base sm:text-xl font-semibold text-gray-800">ระดับสต๊อกปัจจุบัน</h3>
                        <p class="text-xs text-gray-400 mt-0.5">คลิกที่รหัสอ้างอิง (SKU) เพื่อดูยอดคงเหลือแยกตามสาขา</p>
                    </div>

                    <div
                        class="flex flex-col sm:flex-row flex-wrap items-stretch sm:items-center gap-2.5 sm:gap-3 w-full xl:w-auto">

                        <!-- ปุ่มเพิ่มสินค้า (แสดงเฉพาะ Admin / Superadmin) -->
                        <button id="addProductBtn" onclick="openAddModal()"
                            class="hidden items-center justify-center gap-2 bg-primary border border-transparent text-white h-11 sm:h-10 px-4 rounded-xl hover:bg-indigo-600 active:scale-[0.99] transition shadow-sm text-sm font-medium whitespace-nowrap">
                            <i class='bx bx-plus text-lg leading-none'></i> เพิ่มสินค้า
                        </button>

                        <!-- ปุ่มนำเข้าสินค้าด้วยไฟล์ Excel / CSV (แสดงเฉพาะ Admin / Superadmin) -->
                        <button id="importCsvBtn" onclick="openImportCsvModal()"
                            class="hidden items-center justify-center gap-2 bg-emerald-600 border border-transparent text-white h-11 sm:h-10 px-4 rounded-xl hover:bg-emerald-700 active:scale-[0.99] transition shadow-sm text-sm font-medium whitespace-nowrap">
                            <i class='bx bx-upload text-lg leading-none'></i> นำเข้าสินค้าด้วยไฟล์ Excel / CSV
                        </button>

                        <!-- Search Box -->
                        <div class="relative w-full sm:flex-1 xl:min-w-[260px]">
                            <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none">
                                <i class='bx bx-search text-gray-400 text-lg leading-none'></i>
                            </div>
                            <input type="text" id="searchInput" onkeyup="filterTable()"
                                class="block w-full h-11 sm:h-10 pl-10 pr-3.5 border border-gray-300 rounded-xl focus:ring-primary focus:border-primary shadow-sm outline-none text-base sm:text-sm"
                                placeholder="ค้นหา รหัสสินค้า/ชื่อสินค้า/บาร์โค้ด">
                        </div>
                    </div>
                </div>

                <!-- Table Area -->
                <div class="overflow-x-auto w-full min-h-[320px] sm:min-h-[400px]">
                    <table class="w-full text-left whitespace-nowrap">
                        <thead class="bg-gray-50 text-xs text-gray-500 uppercase border-b border-gray-100">
                            <tr>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider w-16 text-center">รูป</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">รหัสอ้างอิง (SKU)</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">ชื่อสินค้า / รายละเอียด</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">หมวดหมู่</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">บาร์โค้ด</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-right">คงเหลือรวม</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-right">ราคา</th>
                                <th id="commissionTh"
                                    class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-right hidden">คอมมิชชั่น
                                </th>
                                <th id="actionTh"
                                    class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-center hidden">จัดการ
                                </th>
                            </tr>
                        </thead>
                        <tbody id="inventoryTableBody" class="text-xs sm:text-sm divide-y divide-gray-50"></tbody>
                    </table>

                    <!-- Empty State -->
                    <div id="emptyState"
                        class="hidden py-12 px-4 flex flex-col items-center justify-center text-gray-400 text-center">
                        <i class='bx bx-box text-5xl mb-3 opacity-50'></i>
                        <p class="text-sm sm:text-base">ไม่พบข้อมูลสินค้าที่ค้นหา</p>
                    </div>
                </div>

                <!-- Pagination Controls -->
                <div
                    class="px-4 sm:px-6 py-3.5 sm:py-4 border-t border-gray-100 rounded-b-2xl flex flex-col sm:flex-row items-center justify-between gap-3 bg-gray-50">
                    <div class="text-xs sm:text-sm text-gray-500 text-center sm:text-left" id="pageInfo">
                        แสดง 0 ถึง 0 จากทั้งหมด 0 รายการ
                    </div>
                    <div class="flex gap-2 w-full sm:w-auto justify-center sm:justify-end">
                        <button onclick="prevPage()" id="prevBtn"
                            class="flex-1 sm:flex-none px-4 py-2 sm:py-1.5 border border-gray-300 bg-white rounded-lg text-xs sm:text-sm text-gray-600 hover:bg-gray-100 disabled:opacity-50 disabled:cursor-not-allowed shadow-sm transition">ก่อนหน้า</button>
                        <button onclick="nextPage()" id="nextBtn"
                            class="flex-1 sm:flex-none px-4 py-2 sm:py-1.5 border border-gray-300 bg-white rounded-lg text-xs sm:text-sm text-gray-600 hover:bg-gray-100 disabled:opacity-50 disabled:cursor-not-allowed shadow-sm transition">ถัดไป</button>
                    </div>
                </div>

            </div>
        </div>
    </main>

    <!-- ================= Modal นำเข้าสินค้าด้วยไฟล์ Excel / CSV ================= -->
    <div id="importCsvModal"
        class="hidden fixed inset-0 bg-black/50 z-[70] flex items-center justify-center p-3 sm:p-4 backdrop-blur-sm">
        <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-lg shadow-2xl relative max-h-[90dvh] overflow-y-auto">
            <button type="button" aria-label="ปิดหน้าต่าง" onclick="closeImportCsvModal()"
                class="absolute top-4 right-4 text-gray-400 hover:text-gray-600 p-1">
                <i class='bx bx-x text-2xl sm:text-3xl'></i>
            </button>
            <h2 class="text-lg sm:text-xl font-bold mb-1 text-gray-800 flex items-center gap-2 pr-8">
                <i class='bx bx-upload text-emerald-600'></i> นำเข้าสินค้าด้วยไฟล์ Excel / CSV
            </h2>
            <p class="text-xs sm:text-sm text-gray-500 mb-4">เพิ่มรายการสินค้าจำนวนมากเข้าสู่ตารางสต๊อกในครั้งเดียว</p>

            <div class="bg-gray-50 border border-gray-200 rounded-xl p-3.5 mb-4 text-xs">
                <div class="flex items-center justify-between gap-2 mb-2">
                    <span class="font-semibold text-gray-700">หัวคอลัมน์ที่รองรับในไฟล์ Excel / CSV:</span>
                    <button type="button" onclick="downloadCsvTemplate()"
                        class="text-emerald-600 hover:text-emerald-700 font-medium flex items-center gap-1 hover:underline">
                        <i class='bx bx-download text-base'></i> ดาวน์โหลดไฟล์ตัวอย่าง
                    </button>
                </div>
                <p class="text-[11px] text-gray-400 mt-1.5">* จำเป็นต้องกรอก <b>รหัสอ้างอิง (SKU)</b> และ
                    <b>ชื่อสินค้า</b> (สามารถปล่อยว่าง <b>รหัสสาขา</b> ได้)
                </p>
            </div>

            <form id="importCsvForm" class="space-y-4">
                <div>
                    <label class="text-xs sm:text-sm text-gray-600 mb-1 block">เลือกไฟล์ Excel / CSV (.xlsx, .xls, .csv)
                        *</label>
                    <input type="file" id="csvFileInput" accept=".xlsx,.xls,.csv" required
                        class="block w-full text-xs sm:text-sm text-gray-500 border border-gray-300 rounded-xl p-2 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-medium file:bg-emerald-50 file:text-emerald-700 hover:file:bg-emerald-100 cursor-pointer">
                </div>

                <div class="pt-2 flex flex-col-reverse sm:flex-row justify-end gap-2.5">
                    <button type="button" onclick="closeImportCsvModal()"
                        class="w-full sm:w-auto px-5 py-2.5 bg-gray-100 text-gray-700 font-medium text-sm rounded-xl hover:bg-gray-200 transition">ยกเลิก</button>
                    <button type="submit"
                        class="w-full sm:w-auto px-5 py-2.5 bg-emerald-600 text-white font-medium text-sm rounded-xl hover:bg-emerald-700 transition shadow-md flex items-center justify-center gap-1.5">
                        <i class='bx bx-check-circle text-lg'></i> เริ่มนำเข้าข้อมูล
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ================= Modal ดูรูปภาพและรายละเอียดสินค้า ================= -->
    <div id="imagePreviewModal"
        class="hidden fixed inset-0 bg-black/75 z-[80] flex items-center justify-center p-4 backdrop-blur-sm"
        onclick="closeImagePreview()">
        <div class="bg-white rounded-2xl w-full max-w-md overflow-hidden shadow-2xl" onclick="event.stopPropagation()">
            <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between gap-2">
                <div class="min-w-0">
                    <h3 class="text-base sm:text-lg font-bold text-gray-800 truncate" id="previewModalTitle">ชื่อสินค้า
                    </h3>
                    <p class="text-xs text-gray-400 font-mono" id="previewModalSku"></p>
                </div>
                <button type="button" aria-label="ปิดรูปภาพ" onclick="closeImagePreview()"
                    class="text-gray-400 hover:text-gray-600 p-1 shrink-0">
                    <i class='bx bx-x text-2xl sm:text-3xl'></i>
                </button>
            </div>
            <div class="bg-gray-100 flex items-center justify-center max-h-[55dvh] overflow-hidden">
                <img id="previewModalImg" src="" alt="รูปสินค้า" class="w-full h-auto max-h-[55dvh] object-contain">
            </div>
            <div id="previewModalDescWrap" class="p-4 border-t border-gray-100 bg-white hidden">
                <p class="text-xs font-medium text-gray-400 mb-1">รายละเอียดสินค้า</p>
                <p id="previewModalDesc" class="text-sm text-gray-700 whitespace-pre-line break-words"></p>
            </div>
            <div class="p-4 bg-gray-50 flex justify-end border-t border-gray-100">
                <button type="button" onclick="closeImagePreview()"
                    class="w-full sm:w-auto px-5 py-2 bg-primary hover:bg-indigo-700 text-white rounded-xl text-sm font-medium transition">
                    ปิดหน้าต่าง
                </button>
            </div>
        </div>
    </div>

    <!-- ================= Alert Modal ================= -->
    <div id="alertModal"
        class="hidden fixed inset-0 bg-black/50 z-[100] flex items-center justify-center p-4 backdrop-blur-sm transition-opacity">
        <div
            class="bg-white rounded-2xl p-6 w-full max-w-[340px] sm:max-w-sm shadow-xl text-center transform transition-transform duration-200">
            <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-blue-100 mb-4">
                <i class='bx bx-info-circle text-blue-600 text-3xl'></i>
            </div>
            <h3 class="text-lg leading-6 font-semibold text-gray-900 mb-2" id="alertTitle">แจ้งเตือน</h3>
            <div class="mt-2">
                <p class="text-sm text-gray-500 break-words" id="alertMessage">ข้อความแจ้งเตือน</p>
            </div>
            <div class="mt-6">
                <button type="button" onclick="closeAlert()"
                    class="w-full inline-flex justify-center rounded-xl border border-transparent shadow-sm px-4 py-2.5 bg-primary text-sm sm:text-base font-medium text-white hover:bg-indigo-600 focus:outline-none transition">
                    ตกลง
                </button>
            </div>
        </div>
    </div>

    <!-- ================= Confirm Modal ================= -->
    <div id="confirmModal"
        class="hidden fixed inset-0 bg-black/50 z-[100] flex items-center justify-center p-4 backdrop-blur-sm transition-opacity">
        <div
            class="bg-white rounded-2xl p-6 w-full max-w-[340px] sm:max-w-sm shadow-xl text-center transform transition-transform duration-200">
            <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-red-100 mb-4">
                <i class='bx bx-error-circle text-red-600 text-3xl'></i>
            </div>
            <h3 class="text-lg leading-6 font-semibold text-gray-900 mb-2" id="confirmTitle">ยืนยันการดำเนินการ</h3>
            <div class="mt-2">
                <p class="text-sm text-gray-500 whitespace-pre-line break-words" id="confirmMessage">คุณแน่ใจหรือไม่?
                </p>
            </div>
            <div class="mt-6 flex gap-3 w-full">
                <button type="button" id="confirmCancelBtn"
                    class="w-full inline-flex justify-center rounded-xl border border-gray-300 shadow-sm px-4 py-2.5 bg-white text-sm sm:text-base font-medium text-gray-700 hover:bg-gray-50 focus:outline-none transition">
                    ยกเลิก
                </button>
                <button type="button" id="confirmOkBtn"
                    class="w-full inline-flex justify-center rounded-xl border border-transparent shadow-sm px-4 py-2.5 bg-red-600 text-sm sm:text-base font-medium text-white hover:bg-red-700 focus:outline-none transition">
                    ยืนยันลบ
                </button>
            </div>
        </div>
    </div>

    <!-- ================= Modal เพิ่ม/แก้ไขสินค้า ================= -->
    <div id="productModal"
        class="hidden fixed inset-0 bg-black/50 z-[60] flex items-center justify-center p-3 sm:p-4 backdrop-blur-sm transition-opacity">
        <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-xl shadow-xl relative max-h-[90dvh] overflow-y-auto">
            <button type="button" aria-label="ปิดหน้าต่าง" onclick="closeModal()"
                class="absolute top-4 right-4 text-gray-400 hover:text-gray-600 p-1">
                <i class='bx bx-x text-2xl sm:text-3xl'></i>
            </button>
            <h2 class="text-lg sm:text-xl font-bold mb-4 sm:mb-5 text-gray-800 flex items-center gap-2 pr-8">
                <i class='bx bx-box text-primary'></i> <span id="modalTitleText">เพิ่มสินค้า</span>
            </h2>

            <form id="productForm">
                <input type="hidden" id="modalMode" value="add">
                <input type="hidden" id="recordId" value="0">
                <input type="hidden" id="originalSku" value="">
                <input type="hidden" id="originalBranchId" value="">
                <input type="hidden" id="removeImageFlag" value="0">

                <div class="space-y-3.5 sm:space-y-4">
                    <div>
                        <label class="text-xs sm:text-sm text-gray-600 mb-1.5 block">รูปภาพสินค้า</label>
                        <div class="flex items-center gap-4">
                            <div
                                class="w-16 h-16 rounded-xl border border-gray-200 bg-gray-50 flex items-center justify-center overflow-hidden shrink-0">
                                <img id="m_image_preview" src="" alt="Preview"
                                    class="w-full h-full object-cover hidden">
                                <i id="m_image_placeholder" class='bx bx-image text-2xl text-gray-300'></i>
                            </div>
                            <div class="flex-1 min-w-0">
                                <input type="file" id="m_image" accept="image/*" onchange="previewSelectedImage(this)"
                                    class="block w-full text-xs sm:text-sm text-gray-500 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-medium file:bg-indigo-50 file:text-primary hover:file:bg-indigo-100 cursor-pointer">
                                <div class="flex items-center justify-between mt-1">
                                    <p class="text-[11px] text-gray-400">รองรับ JPG, PNG, WEBP (ไม่เกิน 5MB)</p>
                                    <button type="button" id="m_remove_image_btn" onclick="clearSelectedImage()"
                                        class="hidden text-xs text-red-500 hover:underline">ลบรูป</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 sm:gap-4">
                        <div>
                            <label class="text-xs sm:text-sm text-gray-600 mb-1 block">รหัสสินค้า (SKU) *</label>
                            <input type="text" id="m_sku"
                                class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm"
                                required>
                        </div>
                        <div>
                            <label class="text-xs sm:text-sm text-gray-600 mb-1 block">บาร์โค้ด</label>
                            <input type="text" id="m_barcode"
                                class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm">
                        </div>
                    </div>

                    <div>
                        <label class="text-xs sm:text-sm text-gray-600 mb-1 block">ชื่อสินค้า *</label>
                        <input type="text" id="m_name"
                            class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm"
                            required>
                    </div>

                    <div>
                        <label class="text-xs sm:text-sm text-gray-600 mb-1 block">รายละเอียดสินค้า</label>
                        <textarea id="m_description" rows="2"
                            class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm resize-none"
                            placeholder="ระบุรายละเอียดสินค้าเพิ่มเติม (ถ้ามี)..."></textarea>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 sm:gap-4">
                        <div id="m_branch_wrapper">
                            <label class="text-xs sm:text-sm text-gray-600 mb-1 block">สาขาที่ผูก</label>
                            <select id="m_branch" onchange="onModalBranchChange()"
                                class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm"></select>
                            <p id="m_branch_error" class="hidden text-xs text-red-500 mt-1">*
                                กรุณาเลือกสาขาเมื่อมีการระบุจำนวนคงเหลือ</p>
                        </div>

                        <div id="m_category_wrapper">
                            <label class="text-xs sm:text-sm text-gray-600 mb-1 block">หมวดหมู่</label>
                            <input type="text" id="m_category"
                                class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 sm:gap-4">
                        <div>
                            <label class="text-xs sm:text-sm text-gray-600 mb-1 block">Lot</label>
                            <input type="text" id="m_lot"
                                class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm">
                        </div>
                        <div>
                            <label class="text-xs sm:text-sm text-gray-600 mb-1 block">วันหมดอายุ</label>
                            <input type="date" id="m_exp"
                                class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3.5 sm:gap-4">
                        <div>
                            <label class="text-xs sm:text-sm text-gray-600 mb-1 block">คงเหลือ *</label>
                            <input type="number" step="any" id="m_stock" oninput="validateBranchStock()"
                                class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm"
                                required>
                        </div>

                        <div>
                            <label class="text-xs sm:text-sm text-gray-600 mb-1 block">ราคาขาย *</label>
                            <input type="number" step="any" id="m_price"
                                class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm"
                                required>
                        </div>
                        <div>
                            <label class="text-xs sm:text-sm text-gray-600 mb-1 block">คอมมิชชั่น/ชิ้น *</label>
                            <input type="number" step="any" id="m_commission"
                                class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm"
                                value="0" required>
                        </div>
                    </div>
                </div>

                <div class="mt-6 sm:mt-8 flex flex-col-reverse sm:flex-row justify-end gap-2.5 sm:gap-3">
                    <button type="button" onclick="closeModal()"
                        class="w-full sm:w-auto px-5 py-2.5 bg-gray-100 text-gray-700 font-medium text-sm sm:text-base rounded-xl hover:bg-gray-200 transition">ยกเลิก</button>
                    <button type="submit"
                        class="w-full sm:w-auto px-5 py-2.5 bg-primary text-white font-medium text-sm sm:text-base rounded-xl hover:bg-indigo-600 transition shadow-md">บันทึกข้อมูล</button>
                </div>
            </form>
        </div>
    </div>

    <script>
    let currentUserSession = null;
    let allInventory = [];
    let allBranches = [];
    let filteredData = [];

    let currentPage = 1;
    const rowsPerPage = 10;

    async function postToSelf(action, params = {}) {
        const formData = new URLSearchParams();
        formData.append('action', action);
        for (const key in params) {
            formData.append(key, typeof params[key] === 'object' ? JSON.stringify(params[key]) : params[key]);
        }

        const response = await fetch('inventory.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body: formData
        });

        if (!response.ok) {
            throw new Error(`HTTP error! status: ${response.status}`);
        }
        return await response.json();
    }

    function showAlert(message, title = "แจ้งเตือน") {
        document.getElementById('alertTitle').innerText = title;
        document.getElementById('alertMessage').innerText = message;
        document.getElementById('alertModal').classList.remove('hidden');
        document.getElementById('alertModal').classList.add('flex');
    }

    function closeAlert() {
        document.getElementById('alertModal').classList.add('hidden');
        document.getElementById('alertModal').classList.remove('flex');
    }

    function showConfirm(message, title = "ยืนยันการดำเนินการ") {
        return new Promise((resolve) => {
            document.getElementById('confirmTitle').innerText = title;
            document.getElementById('confirmMessage').innerText = message;

            const modal = document.getElementById('confirmModal');
            modal.classList.remove('hidden');
            modal.classList.add('flex');

            const okBtn = document.getElementById('confirmOkBtn');
            const cancelBtn = document.getElementById('confirmCancelBtn');

            const newOkBtn = okBtn.cloneNode(true);
            const newCancelBtn = cancelBtn.cloneNode(true);
            okBtn.parentNode.replaceChild(newOkBtn, okBtn);
            cancelBtn.parentNode.replaceChild(newCancelBtn, cancelBtn);

            newOkBtn.addEventListener('click', () => {
                modal.classList.add('hidden');
                modal.classList.remove('flex');
                resolve(true);
            });

            newCancelBtn.addEventListener('click', () => {
                modal.classList.add('hidden');
                modal.classList.remove('flex');
                resolve(false);
            });
        });
    }

    function showLoginRequiredAlert() {
        document.getElementById('loadingOverlay').classList.add('hidden');
        document.getElementById('loadingOverlay').classList.remove('flex');
        Swal.fire({
            icon: 'warning',
            title: 'กรุณาเข้าสู่ระบบ',
            text: 'คุณต้องเข้าสู่ระบบก่อนใช้งานหน้านี้',
            confirmButtonText: 'ไปหน้าเข้าสู่ระบบ',
            confirmButtonColor: '#5B4EFA',
            allowOutsideClick: false,
            allowEscapeKey: false,
            backdrop: 'rgba(15, 23, 42, 0.75)',
            customClass: {
                container: 'backdrop-blur-md'
            }
        }).then((result) => {
            if (result.isConfirmed) {
                window.location.href = "index.php";
            }
        });
    }

    function showSessionExpiredAlert() {
        document.getElementById('loadingOverlay').classList.add('hidden');
        document.getElementById('loadingOverlay').classList.remove('flex');
        Swal.fire({
            icon: 'info',
            title: 'เซสชั่นหมดอายุ',
            text: 'กรุณาเข้าสู่ระบบใหม่อีกครั้ง',
            confirmButtonText: 'ไปหน้าเข้าสู่ระบบ',
            confirmButtonColor: '#5B4EFA',
            allowOutsideClick: false,
            allowEscapeKey: false,
            backdrop: 'rgba(15, 23, 42, 0.75)',
            customClass: {
                container: 'backdrop-blur-md'
            }
        }).then((result) => {
            if (result.isConfirmed) {
                window.location.href = "index.php";
            }
        });
    }

    function logout() {
        localStorage.removeItem('clinicSession');
        window.location.href = "index.php";
    }

    function checkSession() {
        const sessionStr = localStorage.getItem('clinicSession');
        if (!sessionStr) {
            showLoginRequiredAlert();
            return false;
        }

        try {
            const session = JSON.parse(sessionStr);
            const now = new Date().getTime();

            if (now > session.expiry) {
                localStorage.removeItem('clinicSession');
                showSessionExpiredAlert();
                return false;
            }

            currentUserSession = session.user;
            document.getElementById('staffNameDisplay').innerText = currentUserSession.name || '-';
            document.getElementById('staffRoleDisplay').innerText = (currentUserSession.role || '').toUpperCase();

            const role = (currentUserSession.role || '').toLowerCase();
            const isManageable = (role === 'admin' || role === 'superadmin');
            if (isManageable) {
                document.getElementById('adminSidebarMenu').classList.remove('hidden');
                document.getElementById('adminSidebarMenu').classList.add('flex');

                document.getElementById('addProductBtn').classList.remove('hidden');
                document.getElementById('addProductBtn').classList.add('flex');

                document.getElementById('importCsvBtn').classList.remove('hidden');
                document.getElementById('importCsvBtn').classList.add('flex');

                document.getElementById('commissionTh').classList.remove('hidden');
                document.getElementById('actionTh').classList.remove('hidden');

                const stockMenu = document.getElementById('adminStockMenu');
                if (stockMenu) stockMenu.classList.remove('hidden');
            }

            return true;
        } catch (e) {
            localStorage.removeItem('clinicSession');
            showLoginRequiredAlert();
            return false;
        }
    }

    function toggleSidebar() {
        document.getElementById('sidebar').classList.toggle('-translate-x-full');
        document.getElementById('sidebarOverlay').classList.toggle('hidden');
    }

    function updateClock() {
        const timeEl = document.getElementById('currentTime');
        if (timeEl) timeEl.innerText = new Date().toLocaleTimeString('th-TH');
    }
    setInterval(updateClock, 1000);
    updateClock();

    document.addEventListener('DOMContentLoaded', () => {
        if (!checkSession()) return;
        setInterval(checkSession, 60000);
        loadInventoryData();
    });

    // ==========================================
    // ระบบจัดการตาราง และ รวมยอดสต๊อกตาม SKU
    // ==========================================
    async function loadInventoryData() {
        const overlay = document.getElementById('loadingOverlay');
        document.getElementById('loadingText').innerText = 'กำลังโหลดข้อมูล...';
        overlay.classList.remove('hidden');
        overlay.classList.add('flex');

        try {
            const res = await postToSelf('getInventoryPageData', {
                userId: currentUserSession.userId || '',
                username: currentUserSession.username || '',
                name: currentUserSession.name || ''
            });

            await document.fonts.ready;

            overlay.classList.add('hidden');
            overlay.classList.remove('flex');

            if (res.success) {
                allInventory = res.inventory;
                allBranches = res.branches;
                filterTable();
            } else {
                showAlert("เกิดข้อผิดพลาดในการโหลดข้อมูล: " + res.message, "ข้อผิดพลาด");
            }
        } catch (err) {
            await document.fonts.ready;
            overlay.classList.add('hidden');
            overlay.classList.remove('flex');
            showAlert("ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ได้: " + err.message, "ข้อผิดพลาด");
        }
    }

    function filterTable() {
        const searchTerm = document.getElementById('searchInput').value.toLowerCase();

        // 1. กรองตามคำค้นหา
        const matchedItems = allInventory.filter(item => {
            return item.sku.toLowerCase().includes(searchTerm) ||
                item.name.toLowerCase().includes(searchTerm) ||
                (item.description && item.description.toLowerCase().includes(searchTerm)) ||
                item.barcode.toLowerCase().includes(searchTerm) ||
                item.category.toLowerCase().includes(searchTerm);
        });

        // 2. รวมกลุ่มตาม SKU และคำนวณ SUM ของ qty (stock) ทุกสาขา ให้ขึ้นแค่ 1 แถว
        const groupedMap = new Map();
        matchedItems.forEach(item => {
            const key = item.sku;
            if (!groupedMap.has(key)) {
                groupedMap.set(key, {
                    ...item,
                    stock: parseFloat(item.stock || 0),
                    branchCount: 1
                });
            } else {
                const existing = groupedMap.get(key);
                existing.stock += parseFloat(item.stock || 0);
                existing.branchCount += 1;
                if (!existing.image_url && item.image_url) {
                    existing.image_url = item.image_url;
                }
                if (!existing.description && item.description) {
                    existing.description = item.description;
                }
            }
        });

        filteredData = Array.from(groupedMap.values());
        currentPage = 1;
        renderTableWithPagination();
    }

    function renderTableWithPagination() {
        const start = (currentPage - 1) * rowsPerPage;
        const end = start + rowsPerPage;
        const pageData = filteredData.slice(start, end);

        renderTable(pageData);
        renderPaginationControls();
    }

    function renderPaginationControls() {
        const totalItems = filteredData.length;
        const totalPages = Math.ceil(totalItems / rowsPerPage);

        const startItem = totalItems === 0 ? 0 : ((currentPage - 1) * rowsPerPage) + 1;
        const endItem = Math.min(currentPage * rowsPerPage, totalItems);

        document.getElementById('pageInfo').innerText =
            `แสดง ${startItem} ถึง ${endItem} จากทั้งหมด ${totalItems} รายการ`;

        document.getElementById('prevBtn').disabled = currentPage === 1;
        document.getElementById('nextBtn').disabled = currentPage === totalPages || totalPages === 0;
    }

    function prevPage() {
        if (currentPage > 1) {
            currentPage--;
            renderTableWithPagination();
        }
    }

    function nextPage() {
        const totalPages = Math.ceil(filteredData.length / rowsPerPage);
        if (currentPage < totalPages) {
            currentPage++;
            renderTableWithPagination();
        }
    }

    function renderTable(data) {
        const tbody = document.getElementById('inventoryTableBody');
        const emptyState = document.getElementById('emptyState');
        tbody.innerHTML = '';

        if (data.length === 0) {
            emptyState.classList.remove('hidden');
            emptyState.classList.add('flex');
        } else {
            emptyState.classList.add('hidden');
            emptyState.classList.remove('flex');

            const role = (currentUserSession.role || '').toLowerCase();
            const isManageable = (role === 'admin' || role === 'superadmin');

            data.forEach(item => {
                const tr = document.createElement('tr');
                tr.className = "hover:bg-gray-50 transition-colors duration-150";
                const stockColor = item.stock <= 0 ? 'text-red-500' : 'text-green-500';

                const thumbHtml = item.image_url ?
                    `<img src="${item.image_url}" alt="${item.name}" onclick="openImagePreview(${item.id})" class="w-10 h-10 rounded-lg object-cover border border-gray-200 cursor-pointer hover:opacity-80 transition mx-auto shadow-sm" title="คลิกเพื่อดูรูปขนาดใหญ่">` :
                    `<div class="w-10 h-10 rounded-lg bg-gray-100 text-gray-300 flex items-center justify-center mx-auto"><i class='bx bx-image text-xl'></i></div>`;

                const descHtml = item.description ?
                    `<div class="text-[11px] text-gray-400 truncate max-w-[200px] sm:max-w-[260px]" title="${item.description.replace(/"/g, '&quot;')}">${item.description}</div>` :
                    '';

                let commissionTd = '';
                if (isManageable) {
                    const commVal = parseFloat(item.commission || 0);
                    commissionTd =
                        `<td class="py-3.5 px-4 sm:px-6 text-right text-green-600 font-medium">฿${commVal.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}</td>`;
                }

                let actionTd = '';
                if (isManageable) {
                    const safeSku = item.sku.replace(/'/g, "\\'");
                    actionTd = `
                        <td class="py-3.5 px-4 sm:px-6 text-center whitespace-nowrap">
                            <button onclick="openEditModal(${item.id})" class="text-blue-500 hover:text-blue-700 bg-blue-50 px-2.5 py-1.5 rounded-lg transition shadow-sm mr-1.5" title="แก้ไข">
                                <i class='bx bx-edit text-lg'></i>
                            </button>
                            <button onclick="deleteProduct(${item.id}, '${safeSku}', 'ALL')" class="text-red-500 hover:text-red-700 bg-red-50 px-2.5 py-1.5 rounded-lg transition shadow-sm" title="ลบ">
                                <i class='bx bx-trash text-lg'></i>
                            </button>
                        </td>`;
                }

                const encodedSku = encodeURIComponent(item.sku);

                tr.innerHTML = `
                        <td class="py-2.5 px-4 sm:px-6 text-center">${thumbHtml}</td>
                        <td class="py-3.5 px-4 sm:px-6 font-mono text-xs">
                            <a href="inventory_detail.php?sku=${encodedSku}"
                               class="text-blue-600 hover:text-blue-800 underline font-semibold transition inline-flex items-center gap-1"
                               title="คลิกเพื่อดูยอดคงเหลือแยกตามแต่ละสาขา">
                                ${item.sku}
                            </a>
                        </td>
                        <td class="py-3.5 px-4 sm:px-6">
                            <div class="font-medium text-gray-800">${item.name}</div>
                            ${descHtml}
                        </td>
                        <td class="py-3.5 px-4 sm:px-6 text-gray-500">${item.category}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-gray-500">${item.barcode}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-right font-bold ${stockColor}">${item.stock.toLocaleString()}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-right text-gray-600">฿${item.price.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}</td>
                        ${commissionTd}
                        ${actionTd}
                    `;
                tbody.appendChild(tr);
            });
        }
    }

    // ==========================================
    // ระบบนำเข้าสินค้าด้วยไฟล์ Excel / CSV
    // ==========================================
    function openImportCsvModal() {
        document.getElementById('csvFileInput').value = '';
        const modal = document.getElementById('importCsvModal');
        modal.classList.remove('hidden');
        modal.classList.add('flex');
    }

    function closeImportCsvModal() {
        const modal = document.getElementById('importCsvModal');
        modal.classList.add('hidden');
        modal.classList.remove('flex');
    }

    function downloadCsvTemplate() {
        const defaultB = (allBranches[0] && allBranches[0].id) ? allBranches[0].id : 'B-001';
        const csvLines = [
            'sku,รหัสสาขา,หมวดหมู่,ชื่อสินค้า,รายละเอียดสินค้า,lot,วันหมดอายุ,คงเหลือ,ราคาขาย,คอมมิชชั่น,บาร์โค้ด',
            `901012073301,${defaultB},สกินแคร์,ครีมบำรุงผิวหน้า,ขนาด 50ml สูตรอ่อนโยน,LOT2601,2027-12-31,20,590.00,30.00,901012073301`,
            `903012070602,${defaultB},วิตามิน,วิตามินซี 1000mg,กระปุก 60 เม็ด,LOT2602,2027-06-30,15,350.00,20.00,903012070602`
        ];
        const blob = new Blob(['\uFEFF' + csvLines.join('\n')], {
            type: 'text/csv;charset=utf-8;'
        });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'template_import_stocks.csv';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    }

    document.getElementById('importCsvForm').addEventListener('submit', async function(e) {
        e.preventDefault();
        const fileInput = document.getElementById('csvFileInput');
        if (!fileInput.files || !fileInput.files[0]) {
            showAlert('กรุณาเลือกไฟล์ Excel หรือ CSV ก่อนนำเข้า', 'แจ้งเตือน');
            return;
        }

        const file = fileInput.files[0];
        const ext = file.name.split('.').pop().toLowerCase();

        const overlay = document.getElementById('loadingOverlay');
        document.getElementById('loadingText').innerText = 'กำลังนำเข้าข้อมูลจากไฟล์...';
        overlay.classList.remove('hidden');
        overlay.classList.add('flex');

        try {
            let fileToUpload = file;

            // ถ้าเป็นไฟล์ Excel ให้แปลงเป็น CSV อัตโนมัติ
            if (ext === 'xlsx' || ext === 'xls') {
                const buffer = await file.arrayBuffer();
                const workbook = XLSX.read(buffer, {
                    type: 'array'
                });
                const worksheet = workbook.Sheets[workbook.SheetNames[0]];
                const csvContent = XLSX.utils.sheet_to_csv(worksheet, {
                    raw: false
                });
                const csvBlob = new Blob(['\uFEFF' + csvContent], {
                    type: 'text/csv;charset=utf-8;'
                });
                fileToUpload = new File([csvBlob], file.name.replace(/\.(xlsx|xls)$/i, '.csv'), {
                    type: 'text/csv'
                });
            }

            const formData = new FormData();
            formData.append('action', 'importProductsCsv');
            formData.append('default_branch', '');
            formData.append('csv_file', fileToUpload);

            const response = await fetch('inventory.php', {
                method: 'POST',
                body: formData
            });
            const res = await response.json();

            if (res.success) {
                closeImportCsvModal();
                await loadInventoryData();
                showAlert(res.message, 'นำเข้าสำเร็จ');
            } else {
                overlay.classList.add('hidden');
                overlay.classList.remove('flex');
                showAlert('เกิดข้อผิดพลาด: ' + res.message, 'ข้อผิดพลาด');
            }
        } catch (err) {
            overlay.classList.add('hidden');
            overlay.classList.remove('flex');
            showAlert('เกิดข้อผิดพลาดในการเชื่อมต่อ: ' + err.message, 'ข้อผิดพลาด');
        }
    });

    // ==========================================
    // ดูรูปภาพขนาดใหญ่
    // ==========================================
    function openImagePreview(recordId) {
        const item = allInventory.find(i => i.id === recordId);
        if (!item || !item.image_url) return;

        document.getElementById('previewModalTitle').innerText = item.name;
        document.getElementById('previewModalSku').innerText = `SKU: ${item.sku}`;
        document.getElementById('previewModalImg').src = item.image_url;

        const descWrap = document.getElementById('previewModalDescWrap');
        const descEl = document.getElementById('previewModalDesc');
        if (item.description) {
            descEl.innerText = item.description;
            descWrap.classList.remove('hidden');
        } else {
            descWrap.classList.add('hidden');
        }

        const modal = document.getElementById('imagePreviewModal');
        modal.classList.remove('hidden');
        modal.classList.add('flex');
    }

    function closeImagePreview() {
        const modal = document.getElementById('imagePreviewModal');
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        document.getElementById('previewModalImg').src = '';
    }

    // ==========================================
    // ระบบเพิ่ม / แก้ไข / ลบ สินค้า
    // ==========================================
    function previewSelectedImage(input) {
        const preview = document.getElementById('m_image_preview');
        const placeholder = document.getElementById('m_image_placeholder');
        const removeBtn = document.getElementById('m_remove_image_btn');

        if (input.files && input.files[0]) {
            const reader = new FileReader();
            reader.onload = function(e) {
                preview.src = e.target.result;
                preview.classList.remove('hidden');
                placeholder.classList.add('hidden');
                removeBtn.classList.remove('hidden');
                document.getElementById('removeImageFlag').value = '0';
            };
            reader.readAsDataURL(input.files[0]);
        }
    }

    function clearSelectedImage() {
        document.getElementById('m_image').value = '';
        document.getElementById('m_image_preview').src = '';
        document.getElementById('m_image_preview').classList.add('hidden');
        document.getElementById('m_image_placeholder').classList.remove('hidden');
        document.getElementById('m_remove_image_btn').classList.add('hidden');
        document.getElementById('removeImageFlag').value = '1';
    }

    function populateModalBranches() {
        const mBranch = document.getElementById('m_branch');
        mBranch.innerHTML = '<option value="">-- ไม่ระบุสาขา --</option>';
        allBranches.forEach(b => {
            let statusTag = b.status === 'ปิด' ? ' (ปิด)' : '';
            mBranch.innerHTML += `<option value="${b.id}">${b.name}${statusTag}</option>`;
        });
    }

    function openAddModal() {
        document.getElementById('modalTitleText').innerText = 'เพิ่มสินค้า';
        document.getElementById('modalMode').value = 'add';
        document.getElementById('recordId').value = '0';
        document.getElementById('productForm').reset();
        clearSelectedImage();
        document.getElementById('removeImageFlag').value = '0';
        populateModalBranches();

        document.getElementById('m_branch_wrapper').classList.remove('hidden');
        document.getElementById('m_branch').value = '';
        document.getElementById('m_stock').value = 0;
        document.getElementById('m_category_wrapper').classList.remove('sm:col-span-2');

        document.getElementById('productModal').classList.remove('hidden');
        validateBranchStock();
    }

    function openEditModal(recordId) {
        const item = allInventory.find(i => i.id === recordId);
        if (!item) return;

        document.getElementById('modalTitleText').innerText = 'แก้ไขข้อมูลสินค้า';
        document.getElementById('modalMode').value = 'edit';
        document.getElementById('recordId').value = item.id;
        document.getElementById('originalSku').value = item.sku;
        document.getElementById('originalBranchId').value = item.branchId;
        document.getElementById('m_image').value = '';
        document.getElementById('removeImageFlag').value = '0';

        // นำ dropdown สาขากลับมาแสดงในโหมดแก้ไข
        populateModalBranches();
        document.getElementById('m_branch_wrapper').classList.remove('hidden');
        document.getElementById('m_category_wrapper').classList.remove('sm:col-span-2');

        document.getElementById('m_sku').value = item.sku;
        document.getElementById('m_name').value = item.name;
        document.getElementById('m_description').value = item.description || '';
        document.getElementById('m_branch').value = item.branchId || '';
        document.getElementById('m_category').value = item.category;
        document.getElementById('m_lot').value = item.lot;
        document.getElementById('m_exp').value = item.exp_raw || "";
        document.getElementById('m_barcode').value = item.barcode;
        document.getElementById('m_stock').value = item.stock;
        document.getElementById('m_price').value = item.price;
        document.getElementById('m_commission').value = item.commission ?? 0;

        const preview = document.getElementById('m_image_preview');
        const placeholder = document.getElementById('m_image_placeholder');
        const removeBtn = document.getElementById('m_remove_image_btn');

        const masterImg = item.image_url || (allInventory.find(i => i.sku === item.sku && i.image_url)?.image_url ||
        '');
        if (masterImg) {
            preview.src = masterImg;
            preview.classList.remove('hidden');
            placeholder.classList.add('hidden');
            removeBtn.classList.remove('hidden');
        } else {
            preview.src = '';
            preview.classList.add('hidden');
            placeholder.classList.remove('hidden');
            removeBtn.classList.add('hidden');
        }

        document.getElementById('productModal').classList.remove('hidden');
        validateBranchStock();
    }

    function onModalBranchChange() {
        const mode = document.getElementById('modalMode').value;
        if (mode !== 'edit') {
            validateBranchStock();
            return;
        }

        const sku = document.getElementById('originalSku').value;
        const selectedBranch = document.getElementById('m_branch').value;
        const prevBranch = document.getElementById('originalBranchId').value;
        const currentStock = parseFloat(document.getElementById('m_stock').value) || 0;
        const keepTypedStock = (prevBranch === '' && currentStock > 0);

        // 1. หารายการของ SKU นี้ในสาขาที่เลือก
        const matchedItems = allInventory.filter(i => i.sku === sku && i.branchId === selectedBranch);

        if (matchedItems.length > 0) {
            // ถ้ามีข้อมูลของสาขานั้นอยู่แล้ว -> แสดงข้อมูลของสาขานั้นๆ (UPDATE)
            const totalQty = matchedItems.reduce((sum, i) => sum + parseFloat(i.stock || 0), 0);
            const firstItem = matchedItems[0];

            document.getElementById('recordId').value = firstItem.id;
            document.getElementById('originalBranchId').value = selectedBranch;
            if (!keepTypedStock) document.getElementById('m_stock').value = totalQty;
            document.getElementById('m_lot').value = firstItem.lot || '';
            document.getElementById('m_exp').value = firstItem.exp_raw || '';
            document.getElementById('m_price').value = firstItem.price;
            document.getElementById('m_commission').value = firstItem.commission ?? 0;
        } else {
            // 2. ถ้าสาขานั้นยังไม่มีข้อมูล -> เช็กก่อนว่ามีแถวที่ branch_id ว่างอยู่ไหม
            const blankBranchItem = allInventory.find(i => i.sku === sku && (!i.branchId || i.branchId.trim() === ''));

            if (blankBranchItem) {
                // มีแถวที่สาขาเคยว่าง -> ใช้ recordId เดิมเพื่อ UPDATE ใส่สาขาให้แถวนั้นแทนการ INSERT
                document.getElementById('recordId').value = blankBranchItem.id;
                document.getElementById('originalBranchId').value = '';
                if (!keepTypedStock) document.getElementById('m_stock').value = blankBranchItem.stock;
                // คงค่า Lot และวันหมดอายุเดิมไว้ถ้ามี
                if (blankBranchItem.lot) document.getElementById('m_lot').value = blankBranchItem.lot;
                if (blankBranchItem.exp_raw) document.getElementById('m_exp').value = blankBranchItem.exp_raw;
            } else {
                // ไม่มีทั้งสาขาที่เลือก และไม่มีแถวสาขาว่าง -> เตรียม INSERT แถวใหม่ (recordId = 0)
                document.getElementById('recordId').value = '0';
                document.getElementById('originalBranchId').value = selectedBranch;
                if (!keepTypedStock) document.getElementById('m_stock').value = 0;
                // ไม่ล้างค่า m_lot และ m_exp เพื่อให้คงค่าเดิมที่มีอยู่
            }
        }

        validateBranchStock();
    }

    function closeModal() {
        document.getElementById('productModal').classList.add('hidden');
    }

    function validateBranchStock() {
        const stockVal = parseFloat(document.getElementById('m_stock').value) || 0;
        const branchEl = document.getElementById('m_branch');
        const errEl = document.getElementById('m_branch_error');

        if (stockVal > 0 && branchEl.value === '') {
            errEl.classList.remove('hidden');
            branchEl.classList.remove('border-gray-300');
            branchEl.classList.add('border-red-500');
            return false;
        } else {
            errEl.classList.add('hidden');
            branchEl.classList.remove('border-red-500');
            branchEl.classList.add('border-gray-300');
            return true;
        }
    }

    document.getElementById('productForm').addEventListener('submit', async function(e) {
        e.preventDefault();

        if (!validateBranchStock()) {
            document.getElementById('m_branch').focus();
            return;
        }

        let mode = document.getElementById('modalMode').value;
        const recordId = document.getElementById('recordId').value;
        if (mode === 'edit' && recordId === '0') {
            mode = 'add';
        }

        const pData = {
            sku: document.getElementById('m_sku').value,
            branch: document.getElementById('m_branch').value,
            category: document.getElementById('m_category').value,
            name: document.getElementById('m_name').value,
            description: document.getElementById('m_description').value,
            lot: document.getElementById('m_lot').value,
            exp: document.getElementById('m_exp').value,
            stock: document.getElementById('m_stock').value,
            price: document.getElementById('m_price').value,
            commission: document.getElementById('m_commission').value,
            barcode: document.getElementById('m_barcode').value,
            removeImage: document.getElementById('removeImageFlag').value === '1'
        };

        const formData = new FormData();
        formData.append('action', 'saveProductRecord');
        formData.append('mode', mode);
        formData.append('recordId', document.getElementById('recordId').value);
        formData.append('originalSku', document.getElementById('originalSku').value);
        formData.append('originalBranchId', document.getElementById('originalBranchId').value);
        formData.append('pData', JSON.stringify(pData));

        const imageInput = document.getElementById('m_image');
        if (imageInput.files && imageInput.files[0]) {
            formData.append('image', imageInput.files[0]);
        }

        const overlay = document.getElementById('loadingOverlay');
        document.getElementById('loadingText').innerText = 'กำลังบันทึกข้อมูล...';
        overlay.classList.remove('hidden');
        overlay.classList.add('flex');

        try {
            const response = await fetch('inventory.php', {
                method: 'POST',
                body: formData
            });
            const res = await response.json();

            if (res.success) {
                closeModal();
                await loadInventoryData();
                showAlert("บันทึกข้อมูลเรียบร้อยแล้ว", "สำเร็จ");
            } else {
                overlay.classList.add('hidden');
                overlay.classList.remove('flex');
                showAlert('เกิดข้อผิดพลาด: ' + res.message, "ข้อผิดพลาด");
            }
        } catch (err) {
            overlay.classList.add('hidden');
            overlay.classList.remove('flex');
            showAlert('เกิดข้อผิดพลาดในการเชื่อมต่อ: ' + err.message, "ข้อผิดพลาด");
        }
    });

    async function deleteProduct(recordId, sku, branchId) {
        const msg = branchId === 'ALL' ?
            `ยืนยันการลบสินค้ารหัส:\n${sku}\nจากทุกสาขาหรือไม่?\n\nการกระทำนี้ไม่สามารถกู้คืนได้` :
            `ยืนยันการลบสินค้ารหัส:\n${sku} ?\n\nการกระทำนี้ไม่สามารถกู้คืนได้`;
        const isConfirmed = await showConfirm(msg);
        if (isConfirmed) {
            const overlay = document.getElementById('loadingOverlay');
            document.getElementById('loadingText').innerText = 'กำลังลบข้อมูล...';
            overlay.classList.remove('hidden');
            overlay.classList.add('flex');

            try {
                const res = await postToSelf('deleteProductRecord', {
                    recordId,
                    sku,
                    branchId
                });
                if (res.success) {
                    await loadInventoryData();
                    showAlert("ลบข้อมูลสินค้าเรียบร้อยแล้ว", "สำเร็จ");
                } else {
                    overlay.classList.add('hidden');
                    overlay.classList.remove('flex');
                    showAlert('เกิดข้อผิดพลาด: ' + res.message, "ข้อผิดพลาด");
                }
            } catch (err) {
                overlay.classList.add('hidden');
                overlay.classList.remove('flex');
                showAlert('เกิดข้อผิดพลาดในการเชื่อมต่อ: ' + err.message, "ข้อผิดพลาด");
            }
        }
    }
    </script>
</body>

</html>