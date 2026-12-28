<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= ตั้งค่าชื่อตารางใน MySQL (ปรับให้ตรงกับ DB ของคุณ) =================
$TBL_USERS    = 'users';         // ตารางผู้ใช้งาน
$TBL_BRANCHES = 'branches';      // ตารางสาขา
$TBL_STOCK = 'stocks'; // เปลี่ยนจาก 'stock' เป็น 'stocks'
$TBL_SALES    = 'sales_history'; // ตารางประวัติการขาย

// ================= BACKEND API =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    // ฟังก์ชันตรวจสอบว่ามีตารางอยู่ในฐานข้อมูลหรือไม่
    function tableExists($conn, $tableName) {
        $safeName = $conn->real_escape_string($tableName);
        $res = $conn->query("SHOW TABLES LIKE '$safeName'");
        return ($res && $res->num_rows > 0);
    }

    // ฟังก์ชันช่วยดึงค่าจากคอลัมน์ที่เป็นไปได้หลายชื่อ (ป้องกัน Error Unknown column)
    function pickCol($row, $candidates, $default = '') {
        foreach ($candidates as $col) {
            if (array_key_exists($col, $row) && $row[$col] !== null && $row[$col] !== '') {
                return $row[$col];
            }
        }
        return $default;
    }

    // ฟังก์ชันดึงสิทธิ์สาขาของผู้ใช้
    function getAllowedBranches($conn, $tblUsers, $username, $fullName) {
        $allowed = [];
        if (!tableExists($conn, $tblUsers)) return $allowed;

        $sql = "SELECT branches FROM `$tblUsers` 
                WHERE LOWER(user_code) = LOWER(?) 
                   OR LOWER(username) = LOWER(?) 
                   OR LOWER(full_name) = LOWER(?) 
                LIMIT 1";
        if ($stmt = $conn->prepare($sql)) {
            $stmt->bind_param("sss", $username, $username, $fullName);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $branchStr = trim($row['branches'] ?? '');
                if ($branchStr !== '') {
                    $allowed = array_map('trim', explode(',', $branchStr));
                }
            }
            $stmt->close();
        }
        return $allowed;
    }

    // 1. ดึงรายชื่อสาขาไปแสดงใน Dropdown
    if ($action === 'get_branches') {
        try {
            $username = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
            $fullName = trim($_POST['name'] ?? ($_SESSION['name'] ?? ''));
            $allowedBranches = getAllowedBranches($conn, $TBL_USERS, $username, $fullName);

            $branches = [];
            if (tableExists($conn, $TBL_BRANCHES)) {
                $result = $conn->query("SELECT * FROM `$TBL_BRANCHES`");
                if ($result) {
                    while ($row = $result->fetch_assoc()) {
                        $bId     = trim((string)pickCol($row, ['branch_id', 'id', 'code']));
                        $bName   = trim((string)pickCol($row, ['branch_name', 'name', 'title'], $bId));
                        $bStatus = strtolower(trim((string)pickCol($row, ['status', 'branch_status'], 'เปิด')));

                        if ($bId !== '' && in_array($bId, $allowedBranches, true)) {
                            $branches[] = [
                                'id'     => $bId,
                                'name'   => $bName,
                                'status' => $bStatus
                            ];
                        }
                    }
                }
            } else {
                foreach ($allowedBranches as $bId) {
                    if ($bId !== '') {
                        $branches[] = ['id' => $bId, 'name' => $bId, 'status' => 'เปิด'];
                    }
                }
            }

            echo json_encode(['success' => true, 'data' => $branches]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 2. ดึงข้อมูลสรุป Dashboard ตามสาขาที่เลือกจาก Dropdown และช่วงวันที่
    if ($action === 'get_dashboard_data') {
        try {
            $branchFilter = trim($_POST['branch'] ?? '');
            $startDateStr = trim($_POST['startDate'] ?? '');
            $endDateStr   = trim($_POST['endDate'] ?? '');
            $username     = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
            $fullName     = trim($_POST['name'] ?? ($_SESSION['name'] ?? ''));

            $allowedBranches = getAllowedBranches($conn, $TBL_USERS, $username, $fullName);

            // Map รหัสอ้างอิงผู้ใช้ -> ชื่อ-นามสกุล
            $staffNameMap = [];
            if (tableExists($conn, $TBL_USERS) && ($resUsers = $conn->query("SELECT * FROM `$TBL_USERS`"))) {
                while ($u = $resUsers->fetch_assoc()) {
                    $uUsername   = trim((string)($u['username'] ?? ''));
                    $uFullName   = trim((string)($u['full_name'] ?? ''));
                    $displayName = $uFullName !== '' ? $uFullName : $uUsername;

                    if (!empty($u['user_code'])) $staffNameMap[trim((string)$u['user_code'])] = $displayName;
                    if (!empty($u['user_id']))   $staffNameMap[trim((string)$u['user_id'])]   = $displayName;
                    if (!empty($u['id']))        $staffNameMap[trim((string)$u['id'])]        = $displayName;
                    if ($uUsername !== '')       $staffNameMap[$uUsername]                    = $displayName;
                }
            }

            // Map รหัสสาขา -> ชื่อสาขา
            $branchMap = [];
            if (tableExists($conn, $TBL_BRANCHES) && ($resBranches = $conn->query("SELECT * FROM `$TBL_BRANCHES`"))) {
                while ($b = $resBranches->fetch_assoc()) {
                    $bId   = trim((string)pickCol($b, ['branch_id', 'id', 'code']));
                    $bName = trim((string)pickCol($b, ['branch_name', 'name', 'title'], $bId));
                    if ($bId !== '') {
                        $branchMap[$bId] = $bName;
                    }
                }
            }

            // กำหนดช่วงเวลาเริ่มต้น - สิ้นสุด
            if ($startDateStr !== '' && $endDateStr !== '') {
                $startTs = strtotime($startDateStr . ' 00:00:00');
                $endTs   = strtotime($endDateStr . ' 23:59:59');
            } else {
                $startTs = strtotime(date('Y-m-01 00:00:00'));
                $endTs   = strtotime(date('Y-m-d 23:59:59'));
            }

            $totalSales     = 0.0;
            $itemsSold      = 0;
            $pendingComm    = 0.0;
            $lowStockCount  = 0;
            $recentSales    = [];
            $staffSales     = [];
            $salesTrendMap  = [];
            $categorySales  = [];
            $skuCategoryMap = [];

            // ประมวลผลสต๊อกสินค้า (รองรับชื่อคอลัมน์หลากหลาย)
            if (tableExists($conn, $TBL_STOCK) && ($resStock = $conn->query("SELECT * FROM `$TBL_STOCK`"))) {
                while ($s = $resStock->fetch_assoc()) {
                    $sku      = trim((string)pickCol($s, ['sku', 'product_code', 'item_code', 'id']));
                    $branchId = trim((string)pickCol($s, ['branch_id', 'branch', 'branch_code']));

                    if (!in_array($branchId, $allowedBranches, true)) continue;
                    if ($branchFilter !== '' && $branchId !== $branchFilter) continue;

                    $cat = trim((string)pickCol($s, ['category', 'type', 'group_name'], 'อื่นๆ')) ?: 'อื่นๆ';
                    $qty = (float)pickCol($s, ['qty', 'quantity', 'stock_qty', 'amount', 'balance'], 0);

                    if ($sku !== '') $skuCategoryMap[$sku] = $cat;
                    if ($qty <= 15) $lowStockCount++;
                }
            }

            // ประมวลผลประวัติการขาย (รองรับชื่อคอลัมน์หลากหลาย ไม่พังแม้ชื่อคอลัมน์ต่างกัน)
            if (tableExists($conn, $TBL_SALES) && ($resSales = $conn->query("SELECT * FROM `$TBL_SALES`"))) {
                while ($sale = $resSales->fetch_assoc()) {
                    $txId     = (string)pickCol($sale, ['tx_id', 'sale_id', 'order_id', 'invoice_no', 'id'], '-');
                    $dateRaw  = (string)pickCol($sale, ['created_at', 'sale_date', 'date_time', 'timestamp', 'date']);
                    $branchId = trim((string)pickCol($sale, ['branch_id', 'branch', 'branch_code']));

                    if (!in_array($branchId, $allowedBranches, true)) continue;
                    if ($branchFilter !== '' && $branchId !== $branchFilter) continue;

                    $rawStaff = trim((string)pickCol($sale, ['staff_id', 'user_code', 'user_id', 'staff', 'staff_name', 'seller', 'employee_id', 'created_by', 'username'], 'ไม่ระบุ')) ?: 'ไม่ระบุ';
                    $staff    = $staffNameMap[$rawStaff] ?? $rawStaff;

                    $netTotal = (float)pickCol($sale, ['net_total', 'total_amount', 'grand_total', 'total', 'amount'], 0);
                    $comm     = (float)pickCol($sale, ['commission', 'comm', 'staff_commission'], 0);
                    $cartStr  = (string)pickCol($sale, ['cart_json', 'items_json', 'cart', 'items', 'products'], '[]');

                    $txTs = false;
                    if ($dateRaw !== '' && strpos($dateRaw, '/') !== false) {
                        $dt = DateTime::createFromFormat('d/m/Y H:i:s', $dateRaw) ?: DateTime::createFromFormat('d/m/Y H:i', $dateRaw);
                        if ($dt) $txTs = $dt->getTimestamp();
                    }
                    if ($txTs === false && $dateRaw !== '') {
                        $txTs = strtotime($dateRaw);
                    }
                    if ($txTs === false) continue;

                    $branchDisplayName = $branchMap[$branchId] ?? $branchId;

                    $recentSales[] = [
                        'id'         => $txId,
                        'time'       => date('d/m/Y H:i', $txTs),
                        'timestamp'  => $txTs,
                        'branchName' => $branchDisplayName,
                        'staff'      => $staff,
                        'total'      => $netTotal
                    ];

                    if ($txTs >= $startTs && $txTs <= $endTs) {
                        $totalSales  += $netTotal;
                        $pendingComm += $comm;

                        if (!isset($staffSales[$staff])) $staffSales[$staff] = 0.0;
                        $staffSales[$staff] += $netTotal;

                        $dateKey = date('Y-m-d', $txTs);
                        if (!isset($salesTrendMap[$dateKey])) $salesTrendMap[$dateKey] = 0.0;
                        $salesTrendMap[$dateKey] += $netTotal;

                        $cart = json_decode($cartStr, true);
                        if (is_array($cart)) {
                            foreach ($cart as $item) {
                                $qty       = (int)($item['qty'] ?? ($item['quantity'] ?? 0));
                                $price     = (float)($item['price'] ?? 0);
                                $itemTotal = $price * $qty;
                                $itemsSold += $qty;

                                $itemSku = trim((string)($item['sku'] ?? ($item['code'] ?? '')));
                                $cat     = $skuCategoryMap[$itemSku] ?? ($item['category'] ?? 'อื่นๆ');
                                if (!isset($categorySales[$cat])) $categorySales[$cat] = 0.0;
                                $categorySales[$cat] += $itemTotal;
                            }
                        }
                    }
                }
            }

            // เรียงรายการขายล่าสุด 5 รายการ
            usort($recentSales, fn($a, $b) => $b['timestamp'] <=> $a['timestamp']);
            $recentSales = array_slice($recentSales, 0, 5);

            // จัดอันดับพนักงานขายยอดเยี่ยม 3 อันดับแรก
            $topStaff = [];
            foreach ($staffSales as $name => $salesVal) {
                $topStaff[] = ['name' => $name, 'sales' => $salesVal];
            }
            usort($topStaff, fn($a, $b) => $b['sales'] <=> $a['sales']);
            $topStaff = array_slice($topStaff, 0, 3);

            // กราฟหมวดหมู่
            $catLabels = array_keys($categorySales);
            $catData   = array_values($categorySales);
            if (empty($catLabels)) {
                $catLabels = ['ไม่มีข้อมูลการขาย'];
                $catData   = [1];
            }

            // กราฟแนวโน้มยอดขาย
            $trendLabels = [];
            $trendData   = [];
            $diffDays    = (int)ceil(($endTs - $startTs) / 86400);

            if ($diffDays <= 31 && $startTs <= $endTs) {
                for ($curTs = $startTs; $curTs <= $endTs; $curTs = strtotime('+1 day', $curTs)) {
                    $key           = date('Y-m-d', $curTs);
                    $trendLabels[] = date('d/m', $curTs);
                    $trendData[]   = $salesTrendMap[$key] ?? 0;
                }
            } else {
                ksort($salesTrendMap);
                foreach ($salesTrendMap as $key => $val) {
                    $parts         = explode('-', $key);
                    $trendLabels[] = ($parts[2] ?? '') . '/' . ($parts[1] ?? '');
                    $trendData[]   = $val;
                }
            }

            if (empty($trendLabels)) {
                $trendLabels = ['ไม่มีข้อมูล'];
                $trendData   = [0];
            }

            echo json_encode([
                'success' => true,
                'data' => [
                    'summary' => [
                        'totalSales'    => $totalSales,
                        'itemsSold'     => $itemsSold,
                        'lowStockCount' => $lowStockCount,
                        'pendingComm'   => $pendingComm
                    ],
                    'recentSales' => $recentSales,
                    'topStaff'    => $topStaff,
                    'charts' => [
                        'trend'      => ['labels' => $trendLabels, 'data' => $trendData],
                        'categories' => ['labels' => $catLabels, 'data' => $catData]
                    ]
                ]
            ]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>StockFlow - Dashboard</title>
    
    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    
    <!-- Google Fonts: Prompt -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    
    <!-- Boxicons (เปลี่ยนเป็น jsDelivr เพื่อความเร็วและเสถียร) -->
    <link href="https://cdn.jsdelivr.net/npm/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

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
        input[type="date"]::-webkit-calendar-picker-indicator { cursor: pointer; opacity: 0.6; transition: 0.2s; }
        input[type="date"]::-webkit-calendar-picker-indicator:hover { opacity: 1; }
    </style>
</head>
<body class="flex h-[100dvh] overflow-hidden text-gray-800 relative">

    <!-- Loading Overlay (บังทั้งหน้าจอรวม Sidebar ระหว่างรอโหลดข้อมูลและไอคอน) -->
    <div id="loadingOverlay" class="fixed inset-0 bg-white/90 z-[60] flex flex-col items-center justify-center p-4 text-center backdrop-blur-sm">
        <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
        </svg>
        <p class="text-gray-600 text-sm sm:text-base font-medium" id="loadingText">กำลังโหลดข้อมูลภาพรวม...</p>
    </div>

    <!-- ================= Overlay (Mobile Sidebar) ================= -->
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden backdrop-blur-[1px] transition-opacity" onclick="toggleSidebar()"></div>

    <!-- ================= Sidebar ================= -->
    <aside id="sidebar" class="fixed lg:relative inset-y-0 left-0 w-64 sm:w-72 lg:w-64 bg-sidebar text-white flex flex-col justify-between z-50 transform -translate-x-full lg:translate-x-0 transition-transform duration-300 ease-in-out shrink-0 overflow-y-auto">
        <div>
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

            <div class="px-3 sm:px-4 mt-2">
                <p class="text-xs text-gray-500 mb-2 px-3">เมนูหลัก</p>
                <nav class="space-y-1">
                    <a href="POS.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-spreadsheet text-xl shrink-0'></i>
                        <span class="text-sm font-medium">จุดบริการขาย (POS)</span>
                    </a>
                    <a href="dashboard.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl bg-primary text-white shadow-lg transition">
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
                    <a href="in-out.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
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

        <!-- Header -->
        <header class="bg-white px-4 sm:px-6 lg:px-8 py-3.5 sm:py-4 flex items-center justify-between border-b border-gray-100 shadow-sm z-20 shrink-0">
            <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
                <button aria-label="เปิดเมนู" class="lg:hidden text-gray-600 hover:text-primary p-1 -ml-1 transition flex items-center" onclick="toggleSidebar()">
                    <i class='bx bx-menu text-2xl sm:text-3xl'></i>
                </button>
                <h2 class="text-lg sm:text-xl lg:text-2xl font-semibold truncate">Dashboard</h2>
            </div>
            <div class="flex items-center gap-2 sm:gap-4 shrink-0">
                <div class="text-gray-600 font-medium tracking-wide text-xs sm:text-sm md:text-base font-mono bg-gray-100 px-2.5 sm:px-3.5 py-1.5 rounded-lg" id="currentTime"></div>
            </div>
        </header>

        <!-- Dashboard Content -->
        <div class="flex-1 p-4 sm:p-6 lg:p-8 content-area overflow-y-auto" onclick="closeDropdownIfClickedOutside(event)">
            
            <!-- Filters & Dropdown Section -->
            <div class="flex flex-col 2xl:flex-row 2xl:items-center justify-between gap-3 sm:gap-4 mb-5 sm:mb-6">
                <div>
                    <h3 class="text-base sm:text-lg font-semibold text-gray-700 flex flex-wrap items-center gap-1.5">
                        <span>สรุปภาพรวม</span>
                        <span id="summaryTitleText" class="text-primary text-xs sm:text-sm md:text-base font-medium"></span>
                    </h3>
                </div>
                
                <div class="flex flex-col lg:flex-row items-stretch lg:items-center gap-3 w-full 2xl:w-auto">
                    <!-- Date Range Filter (เลือกวันที่) -->
                    <div class="grid grid-cols-1 sm:grid-cols-[1fr_1fr_auto] items-center gap-2 w-full lg:w-auto bg-white border border-gray-200 p-2 rounded-xl shadow-sm">
                        <div class="flex items-center gap-2 w-full">
                            <span class="text-xs text-gray-500 pl-1.5 shrink-0">ตั้งแต่:</span>
                            <input type="date" id="startDate" class="bg-gray-50 border border-gray-200 text-gray-700 py-1.5 px-2.5 rounded-lg text-base sm:text-sm outline-none w-full focus:border-primary focus:ring-1 focus:ring-primary transition">
                        </div>
                        <div class="flex items-center gap-2 w-full">
                            <span class="text-xs text-gray-500 pl-1.5 shrink-0">ถึง:</span>
                            <input type="date" id="endDate" class="bg-gray-50 border border-gray-200 text-gray-700 py-1.5 px-2.5 rounded-lg text-base sm:text-sm outline-none w-full focus:border-primary focus:ring-1 focus:ring-primary transition">
                        </div>
                        <button onclick="loadDashboardData()" class="bg-primary text-white px-4 py-2 sm:py-1.5 rounded-lg text-sm hover:bg-indigo-700 active:scale-[0.99] transition w-full sm:w-auto font-medium">
                            ค้นหา
                        </button>
                    </div>

                    <!-- Searchable Dropdown สาขา -->
                    <div class="relative w-full lg:w-60 xl:w-64 shrink-0">
                        <button type="button" id="branchDropdownBtn" onclick="toggleBranchDropdown(event)" class="w-full bg-white border border-gray-300 text-gray-700 py-2.5 px-3.5 rounded-xl focus:ring-primary focus:border-primary shadow-sm flex justify-between items-center text-sm transition">
                            <span id="selectedBranchText" class="truncate">กำลังโหลด...</span>
                            <i class='bx bx-chevron-down text-lg text-gray-400 shrink-0 ml-2'></i>
                        </button>

                        <!-- เมนู Dropdown -->
                        <div id="branchDropdownMenu" class="hidden absolute left-0 sm:left-auto sm:right-0 z-30 w-full mt-1.5 bg-white border border-gray-200 rounded-xl shadow-xl">
                            <div class="p-2 border-b border-gray-100">
                                <div class="relative">
                                    <i class='bx bx-search absolute left-3 top-2.5 text-gray-400'></i>
                                    <input type="text" id="branchSearchInput" onkeyup="filterBranches()" class="w-full pl-9 pr-3 py-1.5 border border-gray-300 rounded-lg text-base sm:text-sm focus:outline-none focus:ring-1 focus:ring-primary" placeholder="ค้นหาสาขา...">
                                </div>
                            </div>
                            <ul id="branchList" class="max-h-52 overflow-y-auto py-1">
                                <!-- รายชื่อสาขาจะถูกสร้างด้วย JS -->
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Stats Cards -->
            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3.5 sm:gap-5 lg:gap-6 mb-5 sm:mb-6">
                <div class="bg-white p-4 sm:p-5 lg:p-6 rounded-2xl shadow-sm border border-gray-100 flex items-center gap-3.5 sm:gap-4 min-w-0">
                    <div class="w-11 h-11 sm:w-12 sm:h-12 lg:w-14 lg:h-14 rounded-2xl bg-green-50 text-green-500 flex items-center justify-center text-xl lg:text-2xl shrink-0">
                        <i class='bx bx-trending-up'></i>
                    </div>
                    <div class="min-w-0">
                        <p class="text-xs sm:text-sm text-gray-500 mb-0.5 sm:mb-1 truncate" id="label-sales">ยอดขาย (บาท)</p>
                        <h4 class="text-lg sm:text-xl lg:text-2xl font-bold text-gray-800 truncate" id="val-totalSales">฿0.00</h4>
                    </div>
                </div>

                <div class="bg-white p-4 sm:p-5 lg:p-6 rounded-2xl shadow-sm border border-gray-100 flex items-center gap-3.5 sm:gap-4 min-w-0">
                    <div class="w-11 h-11 sm:w-12 sm:h-12 lg:w-14 lg:h-14 rounded-2xl bg-blue-50 text-blue-500 flex items-center justify-center text-xl lg:text-2xl shrink-0">
                        <i class='bx bx-shopping-bag'></i>
                    </div>
                    <div class="min-w-0">
                        <p class="text-xs sm:text-sm text-gray-500 mb-0.5 sm:mb-1 truncate">สินค้าที่ขายได้ (ชิ้น)</p>
                        <h4 class="text-lg sm:text-xl lg:text-2xl font-bold text-gray-800 truncate" id="val-itemsSold">0</h4>
                    </div>
                </div>

                <div class="bg-white p-4 sm:p-5 lg:p-6 rounded-2xl shadow-sm border border-gray-100 flex items-center gap-3.5 sm:gap-4 min-w-0">
                    <div class="w-11 h-11 sm:w-12 sm:h-12 lg:w-14 lg:h-14 rounded-2xl bg-red-50 text-red-500 flex items-center justify-center text-xl lg:text-2xl shrink-0">
                        <i class='bx bx-error'></i>
                    </div>
                    <div class="min-w-0">
                        <p class="text-xs sm:text-sm text-gray-500 mb-0.5 sm:mb-1 truncate">สินค้าใกล้หมดสต๊อก</p>
                        <h4 class="text-lg sm:text-xl lg:text-2xl font-bold text-gray-800 truncate" id="val-lowStock">0</h4>
                    </div>
                </div>

                <div class="bg-white p-4 sm:p-5 lg:p-6 rounded-2xl shadow-sm border border-gray-100 flex items-center gap-3.5 sm:gap-4 min-w-0">
                    <div class="w-11 h-11 sm:w-12 sm:h-12 lg:w-14 lg:h-14 rounded-2xl bg-purple-50 text-purple-500 flex items-center justify-center text-xl lg:text-2xl shrink-0">
                        <i class='bx bx-dollar-circle'></i>
                    </div>
                    <div class="min-w-0">
                        <p class="text-xs sm:text-sm text-gray-500 mb-0.5 sm:mb-1 truncate">คอมมิชชันรอจ่าย</p>
                        <h4 class="text-lg sm:text-xl lg:text-2xl font-bold text-gray-800 truncate" id="val-pendingComm">฿0.00</h4>
                    </div>
                </div>
            </div>

            <!-- Main Grids -->
            <div class="grid grid-cols-1 xl:grid-cols-3 gap-4 sm:gap-6 mb-5 sm:mb-6">
                <!-- Recent Sales Table -->
                <div class="bg-white p-4 sm:p-6 rounded-2xl shadow-sm border border-gray-100 xl:col-span-2 overflow-hidden flex flex-col">
                    <div class="flex items-center justify-between gap-2 mb-4">
                        <h3 class="text-base sm:text-lg font-semibold text-gray-700">รายการขายล่าสุด</h3>
                        <a href="in-out.php" class="text-xs sm:text-sm text-primary hover:underline shrink-0">ดูประวัติทั้งหมด</a>
                    </div>
                    <div class="overflow-x-auto -mx-4 px-4 sm:mx-0 sm:px-0 flex-1">
                        <table class="w-full text-xs sm:text-sm text-left whitespace-nowrap">
                            <thead class="text-xs text-gray-400 uppercase border-b border-gray-100">
                                <tr>
                                    <th class="py-3 px-2 font-medium">รหัส</th>
                                    <th class="py-3 px-2 font-medium">เวลา</th>
                                    <th class="py-3 px-2 font-medium">สาขา/คลัง</th>
                                    <th class="py-3 px-2 font-medium">พนักงาน</th>
                                    <th class="py-3 px-2 text-right font-medium">ยอดรวม</th>
                                </tr>
                            </thead>
                            <tbody id="recentSalesTbody">
                                <!-- Data injected here -->
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Top Salesperson -->
                <div class="bg-white p-4 sm:p-6 rounded-2xl shadow-sm border border-gray-100">
                    <h3 class="text-base sm:text-lg font-semibold text-gray-700 mb-4">พนักงานขายยอดเยี่ยม</h3>
                    <div class="space-y-3" id="topStaffContainer">
                        <!-- Data injected here -->
                    </div>
                </div>
            </div>

            <!-- Charts Section -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 sm:gap-6 pb-8">
                <div class="bg-white p-4 sm:p-6 rounded-2xl shadow-sm border border-gray-100 min-w-0">
                    <h3 class="text-base sm:text-lg font-semibold text-gray-700 mb-4">แนวโน้มยอดขาย</h3>
                    <div class="h-56 sm:h-64 w-full relative">
                        <canvas id="salesTrendChart"></canvas>
                    </div>
                </div>
                <div class="bg-white p-4 sm:p-6 rounded-2xl shadow-sm border border-gray-100 min-w-0">
                    <h3 class="text-base sm:text-lg font-semibold text-gray-700 mb-4">สัดส่วนยอดขายตามหมวดหมู่</h3>
                    <div class="h-64 sm:h-64 w-full flex justify-center items-center relative">
                        <canvas id="categoryChart"></canvas>
                    </div>
                </div>
            </div>

        </div>
    </main>

    <!-- Scripts -->
    <script>
        let currentUserSession = null;
        let lineChartInstance = null;
        let doughnutChartInstance = null;
        let branchListArray = [];
        let currentSelectedBranch = '';

        function showLoginRequiredAlert() {
            const overlay = document.getElementById('loadingOverlay');
            overlay.classList.add('hidden');
            overlay.classList.remove('flex');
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
            const overlay = document.getElementById('loadingOverlay');
            overlay.classList.add('hidden');
            overlay.classList.remove('flex');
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
                document.getElementById('staffNameDisplay').innerText = currentUserSession.name || '-';
                document.getElementById('staffRoleDisplay').innerText = (currentUserSession.role || '').toUpperCase();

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

        window.addEventListener('resize', () => {
            if (doughnutChartInstance) {
                const newPos = window.innerWidth < 640 ? 'bottom' : 'right';
                if (doughnutChartInstance.options.plugins.legend.position !== newPos) {
                    doughnutChartInstance.options.plugins.legend.position = newPos;
                    doughnutChartInstance.update();
                }
            }
        });

        document.addEventListener('DOMContentLoaded', () => {
            if (!checkSession()) return;

            setInterval(() => {
                document.getElementById('currentTime').innerText = new Date().toLocaleTimeString('th-TH');
            }, 1000);
            document.getElementById('currentTime').innerText = new Date().toLocaleTimeString('th-TH');

            let today = new Date();
            let firstDay = new Date(today.getFullYear(), today.getMonth(), 1);
            
            document.getElementById('startDate').value = firstDay.toLocaleDateString('en-CA');
            document.getElementById('endDate').value = today.toLocaleDateString('en-CA');
            setInterval(checkSession, 60000);

            initDashboard();
        });

        // ---------------- Dropdown สาขา ----------------
        function toggleBranchDropdown(e) {
            e.stopPropagation();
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
            loadDashboardData();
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
                
                listEl.innerHTML += `
                    <li onclick="selectBranch('${branch.id}', '${branch.name.replace(/'/g, "\\'")}')" class="px-4 py-2.5 text-sm text-gray-700 hover:bg-indigo-50 hover:text-indigo-700 cursor-pointer flex justify-between items-center transition ${isSelected ? 'bg-indigo-50 text-indigo-700 font-medium' : ''}">
                        <span class="truncate">${display}</span>
                        ${isSelected ? "<i class='bx bx-check text-lg shrink-0'></i>" : ""}
                    </li>
                `;
            });
        }

        function renderBranchDropdownList() { filterBranches(); }

        // ---------------- Data Loading System ----------------
        async function initDashboard() {
            document.getElementById('loadingText').innerText = 'กำลังโหลดข้อมูลสาขา...';
            
            const formData = new URLSearchParams();
            formData.append('action', 'get_branches');
            formData.append('username', currentUserSession.username || '');
            formData.append('name', currentUserSession.name || '');

            try {
                const response = await fetch('dashboard.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: formData
                });
                const res = await response.json();

                if (res.success) {
                    branchListArray = [];
                    if (res.data && res.data.length > 1) {
                        branchListArray.push({ id: '', name: 'ทั้งหมด', status: 'เปิด' });
                        currentSelectedBranch = '';
                        document.getElementById('selectedBranchText').innerText = 'ทั้งหมด (ทุกสาขา)';
                    } else if (res.data && res.data.length === 1) {
                        currentSelectedBranch = res.data[0].id;
                        document.getElementById('selectedBranchText').innerText = res.data[0].name;
                    } else {
                        document.getElementById('selectedBranchText').innerText = 'ไม่มีสาขาที่ใช้งานได้';
                        document.getElementById('branchDropdownBtn').disabled = true;
                    }

                    if (res.data) {
                        res.data.forEach(b => branchListArray.push(b));
                    }
                    renderBranchDropdownList();
                }
            } catch (err) {
                console.error('Error loading branches:', err);
            }

            loadDashboardData();
        }

        async function loadDashboardData() {
            const startDateStr = document.getElementById('startDate').value;
            const endDateStr   = document.getElementById('endDate').value;

            if (startDateStr && endDateStr) {
                const [sY, sM, sD] = startDateStr.split('-');
                const [eY, eM, eD] = endDateStr.split('-');
                document.getElementById('summaryTitleText').innerText = `(${sD}/${sM}/${sY} ถึง ${eD}/${eM}/${eY})`;
            }

            const overlay = document.getElementById('loadingOverlay');
            document.getElementById('loadingText').innerText = 'กำลังประมวลผลยอดขาย...';
            overlay.classList.remove('hidden');
            overlay.classList.add('flex');

            const formData = new URLSearchParams();
            formData.append('action', 'get_dashboard_data');
            formData.append('branch', currentSelectedBranch);
            formData.append('startDate', startDateStr);
            formData.append('endDate', endDateStr);
            formData.append('username', currentUserSession.username || '');
            formData.append('name', currentUserSession.name || '');

            try {
                const response = await fetch('dashboard.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: formData
                });
                const res = await response.json();

                // รอให้ฟอนต์และไอคอน Boxicons โหลดเสร็จก่อนปิดหน้า Loading
                await document.fonts.ready;

                overlay.classList.add('hidden');
                overlay.classList.remove('flex');

                if (res.success) {
                    renderDashboard(res.data);
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'เกิดข้อผิดพลาด',
                        text: res.message,
                        confirmButtonColor: '#5B4EFA'
                    });
                }
            } catch (err) {
                await document.fonts.ready;
                overlay.classList.add('hidden');
                overlay.classList.remove('flex');
                Swal.fire({
                    icon: 'error',
                    title: 'เชื่อมต่อเซิร์ฟเวอร์ไม่ได้',
                    text: err.message || 'กรุณาลองใหม่อีกครั้ง',
                    confirmButtonColor: '#5B4EFA'
                });
            }
        }

        function renderDashboard(data) {
            document.getElementById('val-totalSales').innerText  = `฿${data.summary.totalSales.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}`;
            document.getElementById('val-itemsSold').innerText   = data.summary.itemsSold.toLocaleString();
            document.getElementById('val-lowStock').innerText    = data.summary.lowStockCount.toLocaleString();
            document.getElementById('val-pendingComm').innerText = `฿${data.summary.pendingComm.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}`;

            const tbody = document.getElementById('recentSalesTbody');
            tbody.innerHTML = '';
            if (data.recentSales.length === 0) {
                tbody.innerHTML = `<tr><td colspan="5" class="py-6 text-center text-gray-400">ยังไม่มีประวัติการขายในระบบ</td></tr>`;
            } else {
                data.recentSales.forEach(sale => {
                    const initial = sale.staff ? sale.staff.charAt(0) : '?';
                    tbody.innerHTML += `
                        <tr class="border-b border-gray-50 hover:bg-gray-50 transition">
                            <td class="py-3 px-2 font-medium font-mono text-xs text-primary">${sale.id}</td>
                            <td class="py-3 px-2 text-gray-500">${sale.time}</td>
                            <td class="py-3 px-2 text-gray-500 truncate max-w-[120px]">${sale.branchName}</td>
                            <td class="py-3 px-2">
                                <div class="flex items-center gap-2">
                                    <div class="w-6 h-6 rounded-full bg-indigo-100 text-indigo-700 flex items-center justify-center text-xs font-bold shrink-0">${initial}</div>
                                    <span class="truncate max-w-[100px] sm:max-w-[140px] block">${sale.staff}</span>
                                </div>
                            </td>
                            <td class="py-3 px-2 text-right font-semibold text-green-500">฿${sale.total.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}</td>
                        </tr>
                    `;
                });
            }

            const staffContainer = document.getElementById('topStaffContainer');
            staffContainer.innerHTML = '';
            const rankColors = ['text-yellow-400', 'text-gray-400', 'text-orange-400'];
            
            if (data.topStaff.length === 0) {
                staffContainer.innerHTML = `<p class="text-center text-gray-400 py-6 text-sm">ยังไม่มีข้อมูลยอดขายในช่วงเวลานี้</p>`;
            } else {
                data.topStaff.forEach((staff, index) => {
                    const initial = staff.name ? staff.name.charAt(0) : '?';
                    const starColor = rankColors[index] || 'text-gray-300';
                    staffContainer.innerHTML += `
                        <div class="flex items-center justify-between gap-3 p-3 bg-gray-50 rounded-xl">
                            <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
                                <i class='bx bxs-star ${starColor} text-lg sm:text-xl shrink-0'></i>
                                <div class="w-8 h-8 rounded-full bg-indigo-100 text-indigo-700 flex items-center justify-center text-sm font-bold shrink-0">${initial}</div>
                                <span class="font-medium text-xs sm:text-sm text-gray-800 truncate">${staff.name}</span>
                            </div>
                            <span class="font-semibold text-xs sm:text-sm text-primary shrink-0">฿${staff.sales.toLocaleString()}</span>
                        </div>
                    `;
                });
            }

            renderCharts(data.charts);
        }

        function renderCharts(chartData) {
            if (lineChartInstance) lineChartInstance.destroy();
            if (doughnutChartInstance) doughnutChartInstance.destroy();

            const ctxLine = document.getElementById('salesTrendChart').getContext('2d');
            lineChartInstance = new Chart(ctxLine, {
                type: 'line',
                data: {
                    labels: chartData.trend.labels,
                    datasets: [{
                        label: 'ยอดขาย (บาท)',
                        data: chartData.trend.data,
                        borderColor: '#5B4EFA',
                        backgroundColor: 'rgba(91, 78, 250, 0.1)',
                        borderWidth: 2,
                        pointBackgroundColor: '#fff',
                        pointBorderColor: '#5B4EFA',
                        pointBorderWidth: 2,
                        pointRadius: 3.5,
                        fill: true,
                        tension: 0.4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: function(context) { return ' ฿' + context.raw.toLocaleString(); }
                            }
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                font: { size: 11, family: "'Segoe UI', system-ui, -apple-system, sans-serif" },
                                callback: function(value) { return value >= 1000 ? (value / 1000) + 'k' : value; }
                            },
                            grid: { borderDash: [5, 5], color: '#f3f4f6' }
                        },
                        x: {
                            ticks: { font: { size: 11, family: "'Segoe UI', system-ui, -apple-system, sans-serif" } },
                            grid: { display: false }
                        }
                    }
                }
            });

            const ctxDoughnut = document.getElementById('categoryChart').getContext('2d');
            const bgColors = ['#5B4EFA', '#3B82F6', '#10B981', '#F59E0B', '#EC4899', '#8B5CF6'];
            
            doughnutChartInstance = new Chart(ctxDoughnut, {
                type: 'doughnut',
                data: {
                    labels: chartData.categories.labels,
                    datasets: [{
                        data: chartData.categories.data,
                        backgroundColor: bgColors,
                        borderWidth: 0,
                        hoverOffset: 4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '70%',
                    plugins: {
                        legend: {
                            position: window.innerWidth < 640 ? 'bottom' : 'right',
                            labels: {
                                usePointStyle: true,
                                padding: 16,
                                font: { size: 12, family: "'Segoe UI', system-ui, -apple-system, sans-serif" }
                            }
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) { return ' ฿' + context.raw.toLocaleString(); }
                            }
                        }
                    }
                }
            });
        }
    </script>
</body>
</html>
