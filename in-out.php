<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API (รับค่า POST จากหน้า in-out.php เอง) =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    // 1. ดึงประวัติการขายทั้งหมดตามสิทธิ์สาขาของผู้ใช้
    if ($action === 'getSalesHistory') {
        try {
            $userId   = trim($_POST['userId'] ?? ($_SESSION['userId'] ?? ''));
            $username = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
            $fullName = trim($_POST['name'] ?? ($_SESSION['name'] ?? ''));

            $isRealAdmin     = false;
            $allowedBranches = [];
            $staffMap        = [];

            // 1.1 ตรวจสอบสิทธิ์และสร้าง Map ชื่อพนักงานจากตาราง users
            $resUsers = $conn->query("SELECT user_id, user_code, username, full_name, userrole, branches FROM users");
            if (!$resUsers) {
                throw new Exception("เกิดข้อผิดพลาดในการดึงข้อมูลผู้ใช้: " . $conn->error);
            }

            $sUser = strtolower($username !== '' ? $username : $userId);
            $sId   = strtolower($userId);
            $sName = strtolower($fullName);

            while ($u = $resUsers->fetch_assoc()) {
                $colCode = strtolower(trim((string)($u['user_code'] ?? '')));
                $colId   = strtolower(trim((string)($u['user_id'] ?? '')));
                $colUser = strtolower(trim((string)($u['username'] ?? '')));
                $colName = trim((string)($u['full_name'] ?? ''));
                $displayName = $colName !== '' ? $colName : trim((string)($u['username'] ?? 'ไม่ระบุ'));

                if ($colCode !== '') $staffMap[$colCode] = $displayName;
                if ($colId !== '')   $staffMap[$colId]   = $displayName;
                if ($colUser !== '') $staffMap[$colUser] = $displayName;
                if ($colName !== '') $staffMap[strtolower($colName)] = $displayName;

                // ตรวจสอบผู้ใช้งานปัจจุบัน
                $isMatch = ($sId !== '' && ($colCode === $sId || $colId === $sId))
                        || ($sUser !== '' && ($colUser === $sUser || $colCode === $sUser))
                        || ($sName !== '' && (strtolower($colName) === $sName || $colUser === $sName));

                if ($isMatch) {
                    $role = strtolower(trim((string)($u['userrole'] ?? '')));
                    if ($role === 'admin' || $role === 'superadmin') {
                        $isRealAdmin = true;
                    }
                    $branchStr = trim((string)($u['branches'] ?? ''));
                    if ($branchStr !== '') {
                        $allowedBranches = array_map('trim', explode(',', $branchStr));
                    }
                }
            }

            // 1.2 ดึงข้อมูลสาขาจากตาราง branches
            $branches  = [];
            $branchMap = [];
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

                if (in_array($bId, $allowedBranches, true)) {
                    $branches[] = [
                        'id'     => $bId,
                        'name'   => $bName,
                        'status' => $bStatus
                    ];
                }
            }

            // 1.3 ดึงประวัติการขายจากตาราง sales_history
            $resSales = $conn->query("SELECT * FROM sales_history ORDER BY created_at DESC");
            if (!$resSales) {
                throw new Exception("เกิดข้อผิดพลาดในการดึงประวัติการขาย: " . $conn->error);
            }

            $thaiMonths  = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
            $historyList = [];
            while ($row = $resSales->fetch_assoc()) {
                $txId = trim((string)($row['tx_id'] ?? ''));
                if ($txId === '') continue;

                $branchId = trim((string)($row['branch_id'] ?? ''));
                if (!in_array($branchId, $allowedBranches, true)) continue;

                $datetimeRaw = trim((string)($row['created_at'] ?? ''));
                $timestamp   = strtotime($datetimeRaw);
                $datetimeStr = ($timestamp !== false) ? date('d/m/Y H:i:s', $timestamp) : ($datetimeRaw !== '' ? $datetimeRaw : '-');
                $poDateStr   = ($timestamp !== false) ? (date('j', $timestamp) . ' ' . $thaiMonths[(int)date('n', $timestamp)] . ' ' . date('Y', $timestamp)) : $datetimeStr;

                $branchDisplayName = $branchMap[$branchId] ?? $branchId;

                $rawStaff = trim((string)($row['user_code'] ?? ($row['staff_id'] ?? 'ไม่ระบุ')));
                if ($rawStaff === '') $rawStaff = 'ไม่ระบุ';
                $displayStaff = $staffMap[strtolower($rawStaff)] ?? $rawStaff;

                $cartJson = (string)($row['items_json'] ?? ($row['cart_json'] ?? '[]'));

                $historyList[] = [
                    'txId'       => $txId,
                    'datetime'   => $datetimeStr,
                    'poDate'     => $poDateStr,
                    'branch'     => $branchId,
                    'branchName' => $branchDisplayName,
                    'staff'      => $displayStaff,
                    'subtotal'   => (float)($row['subtotal'] ?? 0),
                    'discount'   => (float)($row['discount'] ?? 0),
                    'netTotal'   => (float)($row['net_total'] ?? 0),
                    'commission' => (float)($row['commission'] ?? 0),
                    'cartStr'    => $cartJson,
                    'timestamp'  => $timestamp ?: 0
                ];
            }

            usort($historyList, fn($a, $b) => $b['timestamp'] <=> $a['timestamp']);

            echo json_encode([
                'success'  => true,
                'data'     => $historyList,
                'branches' => $branches,
                'isAdmin'  => $isRealAdmin
            ]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 2. ลบประวัติการขาย และคืนสต๊อกสินค้า
    if ($action === 'deleteSalesRecord') {
        $txId    = trim($_POST['txId'] ?? '');
        $branch  = trim($_POST['branch'] ?? '');
        $cartStr = $_POST['cartStr'] ?? '[]';

        if ($txId === '') {
            echo json_encode(['success' => false, 'message' => 'ไม่พบรหัสรายการขาย']);
            exit;
        }

        $conn->begin_transaction();
        try {
            $stmtCheck = $conn->prepare("SELECT tx_id, branch_id, items_json FROM sales_history WHERE tx_id = ? FOR UPDATE");
            if (!$stmtCheck) throw new Exception($conn->error);
            $stmtCheck->bind_param("s", $txId);
            $stmtCheck->execute();
            $resCheck = $stmtCheck->get_result();
            $existingTx = $resCheck->fetch_assoc();
            $stmtCheck->close();

            if (!$existingTx) {
                throw new Exception("ไม่พบข้อมูลรายการขายนี้ หรือรายการถูกลบไปแล้ว");
            }

            $targetBranch = $branch !== '' ? $branch : trim((string)$existingTx['branch_id']);
            $cart = json_decode($existingTx['items_json'] ?: $cartStr, true);

            if (is_array($cart)) {
                $stmtFindStock = $conn->prepare("SELECT id, qty FROM stocks WHERE sku = ? AND branch_id = ? ORDER BY id ASC LIMIT 1 FOR UPDATE");
                $stmtAddStock  = $conn->prepare("UPDATE stocks SET qty = qty + ? WHERE id = ?");

                foreach ($cart as $item) {
                    $sku = trim((string)($item['sku'] ?? ''));
                    $qtyToReturn = (float)($item['qty'] ?? 0);
                    if ($sku === '' || $qtyToReturn <= 0) continue;

                    $stmtFindStock->bind_param("ss", $sku, $targetBranch);
                    $stmtFindStock->execute();
                    $resStock = $stmtFindStock->get_result();
                    if ($stockRow = $resStock->fetch_assoc()) {
                        $stockId = (int)$stockRow['id'];
                        $stmtAddStock->bind_param("di", $qtyToReturn, $stockId);
                        $stmtAddStock->execute();
                    }
                }
                $stmtFindStock->close();
                $stmtAddStock->close();
            }

            $stmtDel = $conn->prepare("DELETE FROM sales_history WHERE tx_id = ?");
            $stmtDel->bind_param("s", $txId);
            $stmtDel->execute();
            $stmtDel->close();

            $conn->commit();
            echo json_encode(['success' => true]);
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 3. อัปเดตประวัติการขาย (แก้ไขจำนวน/ส่วนลด) และปรับสต๊อกตามส่วนต่าง
    if ($action === 'updateSalesRecord') {
        $data = json_decode($_POST['payload'] ?? '{}', true);
        $txId       = trim((string)($data['txId'] ?? ''));
        $branch     = trim((string)($data['branch'] ?? ''));
        $oldCart    = $data['oldCart'] ?? [];
        $newCart    = $data['newCart'] ?? [];
        $subtotal   = (float)($data['subtotal'] ?? 0);
        $discount   = (float)($data['discount'] ?? 0);
        $netTotal   = (float)($data['netTotal'] ?? 0);
        $commission = (float)($data['commission'] ?? 0);

        if ($txId === '') {
            echo json_encode(['success' => false, 'message' => 'ไม่พบรหัสรายการขาย']);
            exit;
        }

        $conn->begin_transaction();
        try {
            $stmtCheck = $conn->prepare("SELECT tx_id FROM sales_history WHERE tx_id = ? FOR UPDATE");
            if (!$stmtCheck) throw new Exception($conn->error);
            $stmtCheck->bind_param("s", $txId);
            $stmtCheck->execute();
            if (!$stmtCheck->get_result()->fetch_assoc()) {
                $stmtCheck->close();
                throw new Exception("ไม่พบข้อมูลรายการขาย โปรดรีเฟรชหน้าจอ");
            }
            $stmtCheck->close();

            $stockDiff = [];
            foreach ($oldCart as $item) {
                $sku = trim((string)($item['sku'] ?? ''));
                if ($sku !== '') {
                    $stockDiff[$sku] = ($stockDiff[$sku] ?? 0) + (float)($item['qty'] ?? 0);
                }
            }
            foreach ($newCart as $item) {
                $sku = trim((string)($item['sku'] ?? ''));
                if ($sku !== '') {
                    $stockDiff[$sku] = ($stockDiff[$sku] ?? 0) - (float)($item['qty'] ?? 0);
                }
            }

            foreach ($stockDiff as $sku => $diff) {
                if (abs($diff) < 0.0001) continue;

                if ($diff > 0) {
                    $stmtFind = $conn->prepare("SELECT id FROM stocks WHERE sku = ? AND branch_id = ? ORDER BY id ASC LIMIT 1 FOR UPDATE");
                    $stmtFind->bind_param("ss", $sku, $branch);
                    $stmtFind->execute();
                    $row = $stmtFind->get_result()->fetch_assoc();
                    $stmtFind->close();

                    if ($row) {
                        $stockId = (int)$row['id'];
                        $stmtUpd = $conn->prepare("UPDATE stocks SET qty = qty + ? WHERE id = ?");
                        $stmtUpd->bind_param("di", $diff, $stockId);
                        $stmtUpd->execute();
                        $stmtUpd->close();
                    }
                } else {
                    $deductAmount = abs($diff);
                    $stmtBatch = $conn->prepare("
                        SELECT id, qty FROM stocks 
                        WHERE sku = ? AND branch_id = ? AND qty > 0 
                        ORDER BY CASE WHEN exp_date IS NULL THEN 1 ELSE 0 END, exp_date ASC, id ASC 
                        FOR UPDATE
                    ");
                    $stmtBatch->bind_param("ss", $sku, $branch);
                    $stmtBatch->execute();
                    $resBatch = $stmtBatch->get_result();

                    $batches = [];
                    $totalAvailable = 0;
                    while ($b = $resBatch->fetch_assoc()) {
                        $batches[] = $b;
                        $totalAvailable += (float)$b['qty'];
                    }
                    $stmtBatch->close();

                    if ($totalAvailable < $deductAmount) {
                        throw new Exception("สต๊อกในสาขาไม่เพียงพอสำหรับการเพิ่มจำนวนสินค้า " . $sku);
                    }

                    $stmtUpd = $conn->prepare("UPDATE stocks SET qty = ? WHERE id = ?");
                    foreach ($batches as $batch) {
                        if ($deductAmount <= 0) break;
                        $bQty = (float)$batch['qty'];
                        $bId  = (int)$batch['id'];

                        if ($bQty >= $deductAmount) {
                            $newQty = $bQty - $deductAmount;
                            $stmtUpd->bind_param("di", $newQty, $bId);
                            $stmtUpd->execute();
                            $deductAmount = 0;
                        } else {
                            $newQty = 0;
                            $stmtUpd->bind_param("di", $newQty, $bId);
                            $stmtUpd->execute();
                            $deductAmount -= $bQty;
                        }
                    }
                    $stmtUpd->close();
                }
            }

            $newCartJson = json_encode(array_values($newCart), JSON_UNESCAPED_UNICODE);
            $stmtSave = $conn->prepare("
                UPDATE sales_history 
                SET subtotal = ?, discount = ?, net_total = ?, commission = ?, items_json = ? 
                WHERE tx_id = ?
            ");
            if (!$stmtSave) throw new Exception($conn->error);
            $stmtSave->bind_param("ddddss", $subtotal, $discount, $netTotal, $commission, $newCartJson, $txId);
            $stmtSave->execute();
            $stmtSave->close();

            $conn->commit();
            echo json_encode(['success' => true]);
            exit;
        } catch (Exception $e) {
            $conn->rollback();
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
    <title>StockFlow - ประวัติการขายและตัดสต๊อก</title>
    
    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    
    <!-- Google Fonts: Prompt -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    
    <!-- Boxicons -->
    <link href="https://cdn.jsdelivr.net/npm/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    
    <!-- SweetAlert2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { sans: ['"Segoe UI"', 'system-ui', '-apple-system', 'sans-serif'] },
                    colors: { sidebar: '#1E1B3A', primary: '#5B4EFA', bglight: '#F4F6F9' }
                }
            }
        }
    </script>

    <style>
        *, ::before, ::after { box-sizing: border-box; }
        html, body { max-width: 100%; overflow-x: hidden; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: #F4F6F9;
            padding-top: env(safe-area-inset-top);
            padding-bottom: env(safe-area-inset-bottom);
        }
        .content-area::-webkit-scrollbar { width: 6px; height: 6px; }
        .content-area::-webkit-scrollbar-thumb { background-color: #cbd5e1; border-radius: 4px; }
        .no-scrollbar::-webkit-scrollbar { display: none; }
        
        /* ================= การตั้งค่าสำหรับการพิมพ์ (ใบ PO แบบ A4 ไม่มี Header/Footer เบราว์เซอร์) ================= */
        @media print {
            @page { size: A4; margin: 0; }
            html, body { height: auto !important; overflow: visible !important; margin: 0; background-color: #ffffff; }
            #sidebar, #sidebarOverlay, main, #loadingOverlay, #editModal { display: none !important; }
            #receiptModal {
                position: static !important;
                display: block !important;
                background: transparent !important;
                backdrop-filter: none !important;
                padding: 12mm !important;
                width: 100% !important;
            }
            #receiptModal > div {
                box-shadow: none !important;
                border-radius: 0 !important;
                margin: 0 !important;
                width: 100% !important;
                max-width: 100% !important;
                max-height: none !important;
                overflow: visible !important;
            }
        }
    </style>
</head>
<body class="flex h-[100dvh] overflow-hidden text-gray-800 relative" onclick="closeDropdownIfClickedOutside(event)">

    <!-- Loading Overlay -->
    <div id="loadingOverlay" class="fixed inset-0 bg-white/90 z-[60] flex flex-col items-center justify-center p-4 text-center backdrop-blur-sm">
        <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
        </svg>
        <p class="text-gray-600 text-sm sm:text-base font-medium">กำลังโหลดและอัปเดตข้อมูล...</p>
    </div>

    <!-- ================= Overlay สำหรับมือถือ ================= -->
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden backdrop-blur-[1px] transition-opacity" onclick="toggleSidebar()"></div>

    <!-- ================= Sidebar ================= -->
    <aside id="sidebar" class="fixed lg:relative inset-y-0 left-0 w-64 sm:w-72 lg:w-64 bg-sidebar text-white flex flex-col justify-between z-50 transform -translate-x-full lg:translate-x-0 transition-transform duration-300 ease-in-out shrink-0 overflow-y-auto">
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
                <button aria-label="ปิดเมนู" class="lg:hidden text-gray-400 hover:text-white p-1" onclick="toggleSidebar()">
                    <i class='bx bx-x text-3xl'></i>
                </button>
            </div>

            <!-- Menu -->
            <div class="px-3 sm:px-4 mt-2">
                <p class="text-xs text-gray-500 mb-2 px-3">เมนูหลัก</p>
                <nav class="space-y-1">
                    <a href="POS.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-spreadsheet text-xl shrink-0'></i>
                        <span class="text-sm font-medium">จุดบริการขาย (POS)</span>
                    </a>
                    <a href="dashboard.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-pie-chart-alt-2 text-xl shrink-0'></i>
                        <span class="text-sm font-medium">Dashboard</span>
                    </a>
                    <a href="inventory.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-cube-alt text-xl shrink-0'></i>
                        <span class="text-sm font-medium">สต๊อกสินค้า (Inventory)</span>
                    </a>
                    <div id="adminStockMenu" class="hidden space-y-1">
                        <a href="purchase_order.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                            <i class='bx bx-barcode text-xl shrink-0'></i>
                            <span class="text-sm font-medium">การจัดการสต๊อก</span>
                        </a>
                        <div class="relative ml-5 pl-5 mt-1 space-y-1">
                            <div class="absolute left-0 top-0 bottom-4 w-px bg-white/20"></div>
                            <a href="purchase_order.php" class="relative flex items-center gap-2 py-1.5 text-sm text-gray-400 hover:text-white transition">
                                <span class="absolute -left-5 top-0 w-4 h-1/2 border-l border-b border-white/20 rounded-bl-lg"></span>
                                <span class="w-1 h-1 rounded-full bg-current shrink-0"></span>
                                <span>สั่งซื้อสินค้า / วัตถุดิบ</span>
                            </a>
                            <a href="create_purchase_order.php" class="relative flex items-center gap-2 py-1.5 text-sm text-gray-400 hover:text-white transition">
                                <span class="absolute -left-5 top-0 w-4 h-1/2 border-l border-b border-white/20 rounded-bl-lg"></span>
                                <span class="w-1 h-1 rounded-full bg-current shrink-0"></span>
                                <span>+ สร้างใบสั่งซื้อ</span>
                            </a>
                        </div>
                    </div>
                    <a href="in-out.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl bg-primary text-white shadow-lg transition">
                        <i class='bx bx-history text-xl shrink-0'></i>
                        <span class="text-sm font-medium leading-tight">ประวัติการขายและตัดสต๊อกสินค้า</span>
                    </a>
                    <a href="timein.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-time-five text-xl shrink-0'></i>
                        <span class="text-sm font-medium">บันทึกเข้ากะทำงาน</span>
                    </a>
                    
                    <div id="adminSidebarMenu" class="hidden flex-col space-y-1">
                        <p class="text-xs text-gray-500 mb-2 px-3 mt-4 pt-3 border-t border-white/10">สำหรับผู้ดูแลระบบ</p>

                        <a href="managetime.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                            <i class='bx bx-calendar-check text-xl shrink-0'></i>
                            <span class="text-sm font-medium">จัดการเข้าออกงาน (Admin)</span>
                        </a>
                        
                        <a href="managebranch.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                            <i class='bx bx-store-alt text-xl shrink-0'></i>
                            <span class="text-sm font-medium">จัดการสาขา (Admin)</span>
                        </a>
                        <a href="manageuser.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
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
            <button onclick="logout()" title="ออกจากระบบ" class="text-gray-400 hover:text-white p-2 rounded-lg hover:bg-white/10 transition cursor-pointer shrink-0">
                <i class='bx bx-log-out text-xl'></i>
            </button>
        </div>
    </aside>

    <!-- ================= Main Content ================= -->
    <main class="flex-1 flex flex-col h-[100dvh] w-full min-w-0 relative">
        
        <!-- Topbar -->
        <header class="bg-white px-4 sm:px-6 lg:px-8 py-3.5 sm:py-4 flex items-center justify-between border-b border-gray-100 shadow-sm z-20 shrink-0 gap-2">
            <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
                <button aria-label="เปิดเมนู" class="lg:hidden text-gray-600 hover:text-primary p-1 -ml-1 transition flex items-center shrink-0" onclick="toggleSidebar()">
                    <i class='bx bx-menu text-2xl sm:text-3xl'></i>
                </button>
                <h2 class="text-base sm:text-xl lg:text-2xl font-semibold truncate">ประวัติการขายและตัดสต๊อกสินค้า</h2>
            </div>
            <div class="flex items-center gap-2 sm:gap-4 shrink-0">
                <div class="text-gray-600 font-medium tracking-wide text-xs sm:text-sm md:text-base font-mono bg-gray-100 px-2.5 sm:px-3.5 py-1.5 rounded-lg" id="currentTime"></div>
            </div>
        </header>

        <!-- Page Content -->
        <div class="flex-1 p-3 sm:p-6 lg:p-8 content-area overflow-y-auto">
            
            <!-- Filter Bar -->
            <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-end gap-2.5 sm:gap-3 pb-4 w-full">
                <!-- Searchable Dropdown สาขา -->
                <div class="relative w-full sm:w-auto shrink-0">
                    <button type="button" id="branchDropdownBtn" onclick="toggleBranchDropdown(event)" class="w-full sm:w-auto h-11 sm:h-10 bg-white border border-gray-300 text-gray-700 px-3.5 rounded-xl focus:ring-primary focus:border-primary shadow-sm flex justify-between items-center text-sm transition disabled:bg-gray-100 disabled:cursor-not-allowed">
                        <span id="selectedBranchText" class="truncate">กำลังโหลด...</span>
                        <i class='bx bx-chevron-down text-lg text-gray-400 shrink-0 ml-2 leading-none'></i>
                    </button>

                    <!-- เมนู Dropdown -->
                    <div id="branchDropdownMenu" class="hidden absolute left-0 sm:left-auto sm:right-0 z-50 w-full sm:w-60 min-w-[220px] mt-1.5 bg-white border border-gray-200 rounded-xl shadow-xl">
                        <div class="p-2 border-b border-gray-100">
                            <div class="relative">
                                <i class='bx bx-search absolute left-3 top-2.5 text-gray-400'></i>
                                <input type="text" id="branchSearchInput" onkeyup="filterBranches()" class="w-full pl-9 pr-3 py-1.5 border border-gray-300 rounded-lg text-base sm:text-sm focus:outline-none focus:ring-1 focus:ring-primary" placeholder="ค้นหาสาขา...">
                            </div>
                        </div>
                        <ul id="branchList" class="max-h-52 overflow-y-auto py-1"></ul>
                    </div>
                </div>

                <!-- ช่องค้นหา -->
                <div class="relative w-full sm:w-64 md:w-72">
                    <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none">
                        <i class='bx bx-search text-gray-400 text-lg leading-none'></i>
                    </div>
                    <input type="text" id="searchInput" onkeyup="filterTable()" class="block w-full h-11 sm:h-10 pl-10 pr-3.5 text-base sm:text-sm border border-gray-300 rounded-xl focus:ring-primary focus:border-primary shadow-sm outline-none bg-white" placeholder="ค้นหา รหัส, พนักงาน, วันที่...">
                </div>
            </div>

            <!-- Table Card -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden flex flex-col min-h-[420px] sm:min-h-[500px]">
                <div class="p-4 sm:p-6 lg:p-8 border-b border-gray-100 flex flex-col sm:flex-row sm:justify-between sm:items-center gap-2">
                    <div>
                        <h3 class="text-base sm:text-xl font-semibold text-gray-800 mb-1">ตารางประวัติการขาย</h3>
                        <p class="text-xs sm:text-sm text-gray-500">แอดมินสามารถแก้ไขจำนวน หรือลบประวัติเพื่อคืนสต๊อกได้</p>
                    </div>
                </div>

                <div class="overflow-x-auto w-full flex-1">
                    <table class="w-full text-left whitespace-nowrap">
                        <thead class="text-xs text-gray-500 uppercase border-b border-gray-100 bg-gray-50">
                            <tr>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">รหัสการขาย</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">วัน/เวลา</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">สาขา/คลัง</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">พนักงาน</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-right">ยอดรวม</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-right">ยอดสุทธิ</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-right">คอมมิชชั่น</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-center">จัดการ</th>
                            </tr>
                        </thead>
                        <tbody id="historyTableBody" class="text-xs sm:text-sm divide-y divide-gray-50"></tbody>
                    </table>

                    <div id="emptyState" class="hidden h-64 flex flex-col items-center justify-center text-gray-400 px-4 text-center">
                        <i class='bx bx-history text-5xl mb-2 opacity-40'></i>
                        <p class="text-sm sm:text-base">ไม่พบประวัติการขายที่ค้นหา</p>
                    </div>
                </div>

                <div class="px-4 sm:px-6 py-3.5 sm:py-4 border-t border-gray-100 rounded-b-2xl flex flex-col sm:flex-row items-center justify-between gap-3 bg-gray-50">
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

    <!-- ================= Edit Modal ================= -->
    <div id="editModal" class="fixed inset-0 bg-black/60 hidden items-center justify-center p-3 sm:p-4 z-50 backdrop-blur-sm transition-opacity">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-2xl overflow-hidden flex flex-col max-h-[90dvh]">
            <div class="p-4 border-b flex justify-between items-center bg-gray-50 shrink-0">
                <h3 class="font-bold text-sm sm:text-base text-gray-800 flex items-center gap-2">
                    <i class='bx bx-edit text-xl text-primary shrink-0'></i> 
                    <span class="truncate">แก้ไขรายการขาย (ปรับสต๊อกอัตโนมัติ)</span>
                </h3>
                <button aria-label="ปิดหน้าต่าง" onclick="closeEditModal()" class="text-gray-500 hover:text-red-500 text-2xl p-1 shrink-0">
                    <i class='bx bx-x'></i>
                </button>
            </div>
            
            <div class="p-4 sm:p-5 overflow-y-auto no-scrollbar flex-1">
                <div class="mb-4 grid grid-cols-1 sm:grid-cols-2 gap-2 sm:gap-4 text-xs sm:text-sm bg-gray-50 p-3 rounded-xl border border-gray-100">
                    <div><span class="text-gray-500">รหัสอ้างอิง:</span> <span id="modalTxId" class="font-mono font-semibold text-primary"></span></div>
                    <div><span class="text-gray-500">สาขา:</span> <span id="modalBranch" class="font-semibold text-gray-800"></span></div>
                </div>

                <div class="border border-gray-200 rounded-xl overflow-x-auto mb-4">
                    <table class="w-full text-left text-xs sm:text-sm whitespace-nowrap">
                        <thead class="bg-gray-100 text-gray-600">
                            <tr>
                                <th class="py-2.5 px-3">รายการสินค้า</th>
                                <th class="py-2.5 px-3 text-right w-24">ราคา/ชิ้น</th>
                                <th class="py-2.5 px-3 text-center w-28">จำนวน</th>
                                <th class="py-2.5 px-3 text-right w-24">รวม</th>
                            </tr>
                        </thead>
                        <tbody id="modalItemsBody" class="divide-y divide-gray-100"></tbody>
                    </table>
                </div>

                <div class="space-y-2.5 text-xs sm:text-sm w-full sm:max-w-xs sm:ml-auto bg-gray-50 p-3.5 rounded-xl border border-gray-100">
                    <div class="flex justify-between items-center">
                        <span class="text-gray-600">ยอดรวมสุทธิ</span>
                        <span id="modalSubtotal" class="font-medium">฿0.00</span>
                    </div>
                    <div class="flex justify-between items-center">
                        <span class="text-gray-600">ส่วนลด (แก้ไขได้)</span>
                        <input type="number" id="modalDiscount" class="w-28 text-right bg-white border border-gray-300 rounded-lg px-2.5 py-1 text-base sm:text-sm outline-none focus:border-primary" min="0" step="any" onchange="calculateModalTotal()" onkeyup="calculateModalTotal()">
                    </div>
                    <div class="flex justify-between items-center pt-2 border-t border-gray-200 font-bold text-sm sm:text-base">
                        <span class="text-gray-800">ยอดชำระสุทธิ</span>
                        <span id="modalNetTotal" class="text-primary">฿0.00</span>
                    </div>
                </div>
            </div>
            
            <div class="p-4 border-t bg-gray-50 flex flex-col-reverse sm:flex-row justify-end gap-2.5 sm:gap-3 shrink-0">
                <button onclick="closeEditModal()" class="w-full sm:w-auto px-5 py-2.5 bg-gray-200 hover:bg-gray-300 text-gray-700 rounded-xl text-sm font-medium transition">ยกเลิก</button>
                <button onclick="saveEditTransaction()" class="w-full sm:w-auto px-5 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-xl text-sm font-medium transition shadow-sm">บันทึกการเปลี่ยนแปลง</button>
            </div>
        </div>
    </div>

    <!-- ================= PO / Receipt Modal (รูปแบบเดียวกับ POS.php) ================= -->
    <div id="receiptModal" class="fixed inset-0 bg-black/60 hidden items-center justify-center p-3 sm:p-4 z-50 backdrop-blur-sm transition-opacity">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-3xl max-h-[92dvh] flex flex-col overflow-hidden">
            <!-- แถบด้านบน (ซ่อนตอนพิมพ์) -->
            <div class="bg-green-500 px-5 py-3.5 flex justify-between items-center text-white shrink-0 print:hidden">
                <h3 class="font-bold flex items-center text-sm sm:text-base">
                    <i class='bx bx-receipt text-xl mr-2'></i> ออเดอร์สั่งซื้อ (PO)
                </h3>
                <button aria-label="ปิดใบเสร็จ" onclick="closeReceiptModal()" class="text-white/80 hover:text-white text-2xl leading-none">
                    <i class='bx bx-x'></i>
                </button>
            </div>

            <!-- เนื้อหาใบ PO -->
            <div class="p-5 sm:p-8 overflow-y-auto flex-1 bg-white text-gray-900 print:p-0 print:overflow-visible">
                <!-- ส่วนหัวเอกสาร ซ้าย-ขวา -->
                <div class="flex flex-col sm:flex-row justify-between items-start gap-6 mb-8">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-bold text-gray-900 tracking-tight">ออเดอร์สั่งซื้อ</h1>
                        <p class="text-sm font-semibold text-gray-700 mt-1" id="printBranchName">สาขา</p>
                        <p class="text-xs text-gray-500 mt-0.5">STOCKFLOW POS</p>
                    </div>

                    <div class="w-full sm:w-auto sm:min-w-[300px] text-xs sm:text-sm space-y-2">
                        <div class="grid grid-cols-[1fr_auto] gap-x-6 items-start">
                            <div>
                                <div class="font-semibold text-gray-800">หมายเลขใบสั่งซื้อ:</div>
                                <div class="text-[11px] italic text-gray-500">กรุณาใส่หมายเลขนี้ลงในเอกสารทั้งหมด</div>
                            </div>
                            <div class="font-mono font-semibold text-gray-900 text-right" id="printTxId">PO-000000</div>
                        </div>
                        <div class="grid grid-cols-[1fr_auto] gap-x-6">
                            <div class="font-semibold text-gray-800">วันที่เปิดใบสั่งซื้อ:</div>
                            <div class="text-gray-800 text-right" id="printDate">-</div>
                        </div>
                        <div class="grid grid-cols-[1fr_auto] gap-x-6">
                            <div class="font-semibold text-gray-800">พนักงานผู้ทำรายการ:</div>
                            <div class="text-gray-800 text-right" id="printStaff">-</div>
                        </div>
                        <div class="grid grid-cols-[1fr_auto] gap-x-6">
                            <div class="font-semibold text-gray-800">จำนวนที่สั่งซื้อทั้งหมด:</div>
                            <div class="font-semibold text-gray-900 text-right" id="printTotalQty">0</div>
                        </div>
                    </div>
                </div>

                <!-- ตารางรายการสินค้า -->
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs sm:text-sm">
                        <thead>
                            <tr class="border-b-2 border-gray-900 text-gray-800">
                                <th class="py-2.5 pr-3 font-semibold w-12">ลำดับ</th>
                                <th class="py-2.5 px-2 font-semibold">คำอธิบาย</th>
                                <th class="py-2.5 px-2 font-semibold text-right w-24">จำนวน</th>
                                <th class="py-2.5 px-2 font-semibold text-right w-28">ราคา/หน่วย (THB)</th>
                                <th class="py-2.5 pl-2 font-semibold text-right w-28">รวมทั้งสิ้น (THB)</th>
                            </tr>
                        </thead>
                        <tbody id="printItems" class="divide-y divide-gray-100 border-b-2 border-gray-900">
                            <!-- แทรกด้วย JS -->
                        </tbody>
                    </table>
                </div>

                <!-- สรุปยอดด้านล่างขวา -->
                <div class="mt-5 flex justify-end">
                    <div class="w-full sm:w-72 text-xs sm:text-sm space-y-1.5">
                        <div class="flex justify-between text-gray-700">
                            <span>ยอดรวมย่อย:</span>
                            <span id="printSubtotal" class="font-mono">0.00</span>
                        </div>
                        <div id="printDiscountArea" class="flex justify-between text-red-600 hidden">
                            <span>ส่วนลด:</span>
                            <span id="printDiscount" class="font-mono">-0.00</span>
                        </div>
                        <div class="flex justify-between font-bold text-sm sm:text-base text-gray-900 pt-2 border-t border-gray-300">
                            <span>ยอดชำระสุทธิ (THB):</span>
                            <span id="printNetTotal" class="font-mono">0.00</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ปุ่มด้านล่าง (ซ่อนตอนพิมพ์) -->
            <div class="px-5 py-4 border-t border-gray-100 bg-gray-50 flex flex-col-reverse sm:flex-row justify-end gap-2.5 shrink-0 print:hidden">
                <button onclick="closeReceiptModal()" class="w-full sm:w-auto px-5 py-2.5 border border-gray-300 bg-white rounded-xl text-gray-700 hover:bg-gray-100 text-sm font-medium transition">ปิด</button>
                <button onclick="window.print()" class="w-full sm:w-auto px-6 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-xl text-sm font-medium flex items-center justify-center transition shadow-sm">
                    <i class='bx bx-printer mr-2 text-lg'></i> พิมพ์ใบออเดอร์ (PO)
                </button>
            </div>
        </div>
    </div>

    <!-- Script -->
    <script>
        let currentUserSession = null;
        let allHistoryData = [];
        let branchListArray = [];
        let currentSelectedBranch = '';
        let currentEditItem = null; 
        let isUserAdmin = false;

        let filteredData = [];
        let currentPage = 1;
        const rowsPerPage = 10;

        async function postToSelf(action, params = {}) {
            const formData = new URLSearchParams();
            formData.append('action', action);
            for (const key in params) {
                formData.append(key, typeof params[key] === 'object' ? JSON.stringify(params[key]) : params[key]);
            }

            const response = await fetch('in-out.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData
            });

            if (!response.ok) {
                throw new Error(`HTTP error! status: ${response.status}`);
            }
            return await response.json();
        }

        function showLoginRequiredAlert() {
            showLoading(false);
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
                if (result.isConfirmed) { window.location.href = "index.php"; }
            });
        }

        function showSessionExpiredAlert() {
            showLoading(false);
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
                if (result.isConfirmed) { window.location.href = "index.php"; }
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

                const nameEl = document.getElementById('staffNameDisplay');
                const roleEl = document.getElementById('staffRoleDisplay');
                if (nameEl) nameEl.innerText = currentUserSession.name || '-';
                if (roleEl) roleEl.innerText = (currentUserSession.role || '').toUpperCase();

                if (currentUserSession.role === 'admin' || currentUserSession.role === 'superadmin') {
                    const adminMenu = document.getElementById('adminSidebarMenu');
                    if (adminMenu) {
                        adminMenu.classList.remove('hidden');
                        adminMenu.classList.add('flex');
                    }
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

        // ---------------- Dropdown สาขา ----------------
        function toggleBranchDropdown(e) {
            e.stopPropagation();
            const btn = document.getElementById('branchDropdownBtn');
            if (btn && btn.disabled) return;
            const menu = document.getElementById('branchDropdownMenu');
            menu.classList.toggle('hidden');
            if (!menu.classList.contains('hidden')) {
                document.getElementById('branchSearchInput').focus();
            }
        }

        function closeDropdownIfClickedOutside(e) {
            const menu = document.getElementById('branchDropdownMenu');
            const btn = document.getElementById('branchDropdownBtn');
            if (menu && btn && !menu.contains(e.target) && !btn.contains(e.target)) {
                menu.classList.add('hidden');
            }
        }

        function selectBranch(branchId, branchName) {
            currentSelectedBranch = branchId;
            document.getElementById('selectedBranchText').innerText = (branchId === '') ? 'ทั้งหมด (ทุกสาขา)' : branchName;
            document.getElementById('branchDropdownMenu').classList.add('hidden');
            document.getElementById('branchSearchInput').value = '';

            renderBranchDropdownList();
            filterTable();
        }

        function filterBranches() {
            const keyword = document.getElementById('branchSearchInput').value.toLowerCase();
            const listEl = document.getElementById('branchList');
            listEl.innerHTML = '';

            const filtered = branchListArray.filter(b => b.name.toLowerCase().includes(keyword));

            if (filtered.length === 0) {
                listEl.innerHTML = `<li class="px-4 py-3 text-sm text-gray-500 text-center">ไม่พบสาขา</li>`;
                return;
            }

            filtered.forEach(branch => {
                const isSelected = branch.id === currentSelectedBranch;
                const display = branch.name + (branch.status === 'ปิด' ? ' (ปิด)' : '');
                const safeName = branch.name.replace(/'/g, "\\'");

                listEl.innerHTML += `
                    <li onclick="selectBranch('${branch.id}', '${safeName}')" class="px-4 py-2.5 text-sm text-gray-700 hover:bg-indigo-50 hover:text-indigo-700 cursor-pointer flex justify-between items-center transition ${isSelected ? 'bg-indigo-50 text-indigo-700 font-medium' : ''}">
                        <span class="truncate">${display}</span>
                        ${isSelected ? "<i class='bx bx-check text-lg shrink-0'></i>" : ""}
                    </li>
                `;
            });
        }

        function renderBranchDropdownList() { filterBranches(); }

        document.addEventListener('DOMContentLoaded', () => {
            if (!checkSession()) return;

            setInterval(() => {
                const timeEl = document.getElementById('currentTime');
                if (timeEl) timeEl.innerText = new Date().toLocaleTimeString('th-TH');
            }, 1000);
            const timeEl = document.getElementById('currentTime');
            if (timeEl) timeEl.innerText = new Date().toLocaleTimeString('th-TH');

            setInterval(checkSession, 60000); 
            loadHistoryData();
        });

        async function loadHistoryData() {
            showLoading(true);
            try {
                const res = await postToSelf('getSalesHistory', {
                    userId: currentUserSession.userId || '',
                    username: currentUserSession.username || '',
                    name: currentUserSession.name || ''
                });

                await document.fonts.ready;

                showLoading(false);
                if (res.success) {
                    isUserAdmin = res.isAdmin || currentUserSession.role === 'admin' || currentUserSession.role === 'superadmin'; 
                    allHistoryData = res.data;
                    populateBranchDropdown(res.branches);
                    filterTable(); 
                } else {
                    Swal.fire({ icon: 'error', title: 'ข้อผิดพลาด', text: res.message, confirmButtonColor: '#5B4EFA' });
                }
            } catch (err) {
                await document.fonts.ready;
                showLoading(false);
                Swal.fire({ icon: 'error', title: 'เชื่อมต่อเซิร์ฟเวอร์ไม่ได้', text: err.message, confirmButtonColor: '#5B4EFA' });
            }
        }

        function populateBranchDropdown(branches) {
            const btn = document.getElementById('branchDropdownBtn');
            const textEl = document.getElementById('selectedBranchText');
            const prevSelection = currentSelectedBranch;
            branchListArray = [];

            if (branches && branches.length > 1) {
                branchListArray.push({ id: '', name: 'ทั้งหมด', status: 'เปิด' });
                if (prevSelection !== '' && branches.some(b => b.id === prevSelection)) {
                    const found = branches.find(b => b.id === prevSelection);
                    currentSelectedBranch = prevSelection;
                    textEl.innerText = found ? found.name : prevSelection;
                } else {
                    currentSelectedBranch = '';
                    textEl.innerText = 'ทั้งหมด (ทุกสาขา)';
                }
                branches.forEach(b => branchListArray.push(b));
                btn.disabled = false;
            } else if (branches && branches.length === 1) {
                currentSelectedBranch = branches[0].id;
                textEl.innerText = branches[0].name;
                branchListArray.push(branches[0]);
                btn.disabled = false;
            } else {
                currentSelectedBranch = '';
                textEl.innerText = 'ไม่มีสาขาที่ใช้งานได้';
                btn.disabled = true;
            }

            renderBranchDropdownList();
        }

        function filterTable() {
            const branchFilter = currentSelectedBranch;
            const searchKeyword = document.getElementById('searchInput').value.toLowerCase();

            filteredData = allHistoryData.filter(item => {
                const matchBranch = branchFilter === "" || item.branch === branchFilter;
                const matchSearch = item.txId.toLowerCase().includes(searchKeyword) || 
                                    item.staff.toLowerCase().includes(searchKeyword) || 
                                    item.datetime.toLowerCase().includes(searchKeyword);
                return matchBranch && matchSearch;
            });

            currentPage = 1;
            renderTableWithPagination();
        }

        function renderTableWithPagination() {
            const start = (currentPage - 1) * rowsPerPage;
            const end = start + rowsPerPage;
            const pageData = filteredData.slice(start, end);

            renderHistoryTable(pageData);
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

        function renderHistoryTable(data) {
            const tbody = document.getElementById('historyTableBody');
            const emptyState = document.getElementById('emptyState');
            tbody.innerHTML = '';

            if (!data || data.length === 0) {
                emptyState.classList.remove('hidden');
                emptyState.classList.add('flex');
            } else {
                emptyState.classList.add('hidden');
                emptyState.classList.remove('flex');
                
                data.forEach((item, index) => {
                    const tr = document.createElement('tr');
                    tr.className = "hover:bg-gray-50 transition-colors duration-150";
                    
                    let receiptBtn = `
                        <button onclick="openReceiptByIndex(${index})" class="text-green-500 hover:text-green-700 bg-green-50 px-2 py-1 rounded-lg transition" title="ดูใบออเดอร์ (PO)">
                            <i class='bx bx-receipt text-lg sm:text-xl'></i>
                        </button>
                    `;

                    let adminBtns = '';
                    if (isUserAdmin) {
                        adminBtns = `
                            <button onclick="openEditByIndex(${index})" class="text-blue-500 hover:text-blue-700 bg-blue-50 px-2 py-1 rounded-lg transition ml-1.5" title="แก้ไข">
                                <i class='bx bx-edit text-lg'></i>
                            </button>
                            <button onclick="deleteRecordByIndex(${index})" class="text-red-500 hover:text-red-700 bg-red-50 px-2 py-1 rounded-lg transition ml-1.5" title="ลบและคืนสต๊อก">
                                <i class='bx bx-trash text-lg'></i>
                            </button>
                        `;
                    }
                    
                    let actionColumn = `
                        <td class="py-3.5 px-4 sm:px-6 text-center">
                            <div class="flex justify-center items-center">
                                ${receiptBtn}
                                ${adminBtns}
                            </div>
                        </td>
                    `;
                    
                    tr.innerHTML = `
                        <td class="py-3.5 px-4 sm:px-6 text-primary font-medium font-mono text-xs">${item.txId}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-gray-600 font-mono text-xs">${item.datetime}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-gray-600">${item.branchName}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-gray-800">
                            <div class="flex items-center gap-2">
                                <div class="w-6 h-6 rounded-full bg-indigo-100 text-indigo-700 flex items-center justify-center text-xs font-bold shrink-0">${item.staff.charAt(0)}</div>
                                <span>${item.staff}</span>
                            </div>
                        </td>
                        <td class="py-3.5 px-4 sm:px-6 text-right text-gray-600">฿${item.subtotal.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-right font-bold text-gray-800">฿${item.netTotal.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-right text-green-600">฿${item.commission.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}</td>
                        ${actionColumn}
                    `;
                    tbody.appendChild(tr);
                });

                window._renderedHistory = data;
            }
        }

        function openReceiptByIndex(idx) {
            const item = window._renderedHistory[idx];
            if (!item) return;
            openReceiptModal(item.txId, item.poDate || item.datetime, item.branchName, item.staff, item.cartStr, item.subtotal, item.discount, item.netTotal);
        }

        function openEditByIndex(idx) {
            const item = window._renderedHistory[idx];
            if (!item) return;
            openEditModal(item.txId, item.branch, item.branchName, item.cartStr, item.discount, item.netTotal, item.staff);
        }

        function deleteRecordByIndex(idx) {
            const item = window._renderedHistory[idx];
            if (!item) return;
            deleteRecord(item.txId, item.cartStr, item.branch);
        }

        function deleteRecord(txId, cartStr, branch) {
            Swal.fire({
                title: 'ยืนยันการลบ?',
                text: `คุณต้องการลบรหัส ${txId} ใช่หรือไม่?`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#9ca3af',
                confirmButtonText: 'ใช่, ลบเลย',
                cancelButtonText: 'ยกเลิก'
            }).then(async (result) => {
                if (result.isConfirmed) {
                    showLoading(true);
                    try {
                        const res = await postToSelf('deleteSalesRecord', { txId, cartStr, branch });
                        if (res.success) {
                            Swal.fire({ icon: 'success', title: 'ลบสำเร็จ', text: 'คืนสต๊อกสินค้าเรียบร้อยแล้ว', timer: 1500, showConfirmButton: false });
                            loadHistoryData(); 
                        } else {
                            showLoading(false);
                            Swal.fire({ icon: 'error', title: 'ข้อผิดพลาด', text: res.message, confirmButtonColor: '#5B4EFA' });
                        }
                    } catch (err) {
                        showLoading(false);
                        Swal.fire({ icon: 'error', title: 'ข้อผิดพลาด', text: err.message, confirmButtonColor: '#5B4EFA' });
                    }
                }
            });
        }

        function openEditModal(txId, branchId, branchName, cartStr, discount, netTotal, staff) {
            let cart = [];
            try { cart = JSON.parse(cartStr); } catch(e) {}

            currentEditItem = {
                txId: txId,
                branch: branchId, 
                oldCart: JSON.parse(JSON.stringify(cart)), 
                newCart: cart, 
                discount: discount,
                staff: staff
            };

            document.getElementById('modalTxId').innerText = txId;
            document.getElementById('modalBranch').innerText = branchName; 
            document.getElementById('modalDiscount').value = discount;

            renderModalItems();
            
            const modal = document.getElementById('editModal');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        }

        function closeEditModal() {
            const modal = document.getElementById('editModal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            currentEditItem = null;
        }

        function renderModalItems() {
            const tbody = document.getElementById('modalItemsBody');
            tbody.innerHTML = '';
            
            currentEditItem.newCart.forEach((item, index) => {
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td class="py-2.5 px-3">
                        <div class="font-medium max-w-[160px] sm:max-w-[240px] truncate">${item.name}</div>
                        <div class="text-[10px] text-gray-400 font-mono">${item.sku}</div>
                    </td>
                    <td class="py-2.5 px-3 text-right">฿${parseFloat(item.price).toFixed(2)}</td>
                    <td class="py-2.5 px-3 text-center">
                        <input type="number" min="0" value="${item.qty}" class="w-16 sm:w-20 text-center border border-gray-300 rounded-lg px-1.5 py-1 text-base sm:text-sm outline-none focus:border-primary" onchange="updateModalItemQty(${index}, this.value)">
                    </td>
                    <td class="py-2.5 px-3 text-right text-primary font-medium">฿${(item.price * item.qty).toFixed(2)}</td>
                `;
                tbody.appendChild(tr);
            });
            calculateModalTotal();
        }

        function updateModalItemQty(index, newQty) {
            let qty = parseInt(newQty);
            if (isNaN(qty) || qty < 0) qty = 0;
            currentEditItem.newCart[index].qty = qty;
            renderModalItems(); 
        }

        function calculateModalTotal() {
            if (!currentEditItem) return;
            
            let subtotal = currentEditItem.newCart.reduce((sum, item) => sum + (item.price * item.qty), 0);
            let discount = parseFloat(document.getElementById('modalDiscount').value) || 0;
            
            if (discount > subtotal) discount = subtotal;
            let netTotal = subtotal - discount;

            document.getElementById('modalSubtotal').innerText = `฿${subtotal.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}`;
            document.getElementById('modalNetTotal').innerText = `฿${netTotal.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}`;
        }

        function saveEditTransaction() {
            let subtotal = currentEditItem.newCart.reduce((sum, item) => sum + (item.price * item.qty), 0);
            let discount = parseFloat(document.getElementById('modalDiscount').value) || 0;
            if (discount > subtotal) discount = subtotal;
            let netTotal = subtotal - discount;
            let commission = netTotal * 0.05; 

            const filteredNewCart = currentEditItem.newCart.filter(item => item.qty > 0);

            const payload = {
                txId: currentEditItem.txId,
                branch: currentEditItem.branch,
                staff: currentEditItem.staff,
                oldCart: currentEditItem.oldCart,
                newCart: filteredNewCart,
                subtotal: subtotal,
                discount: discount,
                netTotal: netTotal,
                commission: commission
            };

            Swal.fire({
                title: 'ยืนยันการแก้ไข?',
                text: "ระบบจะปรับสต๊อกสินค้าตามจำนวนที่เปลี่ยนแปลง",
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#5B4EFA',
                cancelButtonColor: '#9ca3af',
                confirmButtonText: 'บันทึก',
                cancelButtonText: 'ยกเลิก'
            }).then(async (result) => {
                if (result.isConfirmed) {
                    showLoading(true);
                    closeEditModal();
                    try {
                        const res = await postToSelf('updateSalesRecord', { payload });
                        if (res.success) {
                            Swal.fire({ icon: 'success', title: 'สำเร็จ', text: 'แก้ไขข้อมูลและอัปเดตสต๊อกแล้ว', timer: 1500, showConfirmButton: false });
                            loadHistoryData(); 
                        } else {
                            showLoading(false);
                            Swal.fire({ icon: 'error', title: 'ข้อผิดพลาด', text: res.message, confirmButtonColor: '#5B4EFA' });
                        }
                    } catch (err) {
                        showLoading(false);
                        Swal.fire({ icon: 'error', title: 'ข้อผิดพลาด', text: err.message, confirmButtonColor: '#5B4EFA' });
                    }
                }
            });
        }

        function showLoading(show) {
            const loader = document.getElementById('loadingOverlay');
            if (!loader) return;
            if (show) {
                loader.classList.remove('hidden');
                loader.classList.add('flex');
            } else {
                loader.classList.add('hidden');
                loader.classList.remove('flex');
            }
        }

        function formatNum(num) {
            return parseFloat(num || 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",");
        }

        function openReceiptModal(txId, poDate, branchName, staff, cartStr, subtotal, discount, netTotal) {
            document.getElementById('printTxId').innerText = txId;
            document.getElementById('printDate').innerText = poDate;
            document.getElementById('printBranchName').innerText = branchName;
            document.getElementById('printStaff').innerText = staff;
            
            const receiptItemsContainer = document.getElementById('printItems');
            receiptItemsContainer.innerHTML = '';
            
            let cart = [];
            try { cart = JSON.parse(cartStr); } catch(e) {}

            const totalQty = cart.reduce((sum, item) => sum + parseFloat(item.qty || 0), 0);
            document.getElementById('printTotalQty').innerText = totalQty.toLocaleString();
            
            cart.forEach((item, index) => {
                const totalItemPrice = (parseFloat(item.price || 0) * parseFloat(item.qty || 0));
                receiptItemsContainer.innerHTML += `
                    <tr>
                        <td class="py-2.5 pr-3 text-gray-600 align-top">${index + 1}</td>
                        <td class="py-2.5 px-2 text-gray-800 align-top">
                            <span class="font-medium">${item.name}</span>
                            <span class="text-gray-500 text-xs ml-1">(SKU: ${item.sku})</span>
                        </td>
                        <td class="py-2.5 px-2 text-right font-mono text-gray-800 align-top">${parseFloat(item.qty || 0).toLocaleString()}</td>
                        <td class="py-2.5 px-2 text-right font-mono text-gray-700 align-top">${formatNum(item.price)}</td>
                        <td class="py-2.5 pl-2 text-right font-mono font-medium text-gray-900 align-top">${formatNum(totalItemPrice)}</td>
                    </tr>
                `;
            });
            
            document.getElementById('printSubtotal').innerText = formatNum(subtotal);
            
            if (discount > 0) {
                document.getElementById('printDiscountArea').classList.remove('hidden');
                document.getElementById('printDiscount').innerText = `-${formatNum(discount)}`;
            } else {
                document.getElementById('printDiscountArea').classList.add('hidden');
            }
            
            document.getElementById('printNetTotal').innerText = formatNum(netTotal);

            const modal = document.getElementById('receiptModal');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        }

        function closeReceiptModal() {
            const modal = document.getElementById('receiptModal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }
    </script>
</body>
</html>
