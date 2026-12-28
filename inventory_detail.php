<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    // 1. ดึงข้อมูลสินค้า + ยอดคงเหลือแยกตามทุกสาขาที่มีสิทธิ์
    if ($action === 'getSkuBranchStock') {
        try {
            $sku      = trim($_POST['sku'] ?? '');
            $userId   = trim($_POST['userId'] ?? ($_SESSION['userId'] ?? ''));
            $username = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
            $fullName = trim($_POST['name'] ?? ($_SESSION['name'] ?? ''));

            if ($sku === '') {
                throw new Exception("ไม่พบรหัสสินค้า (SKU)");
            }

            $userBranchArray = [];
            $userRole = strtolower(trim($_SESSION['role'] ?? 'staff'));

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

            // ดึงข้อมูลสาขาที่เปิดใช้งานและผู้ใช้มีสิทธิ์
            $branches = [];
            $resBranch = $conn->query("SELECT branch_id, branch_name, status FROM branches ORDER BY branch_id ASC");
            if (!$resBranch) {
                throw new Exception("เกิดข้อผิดพลาดในการดึงข้อมูลสาขา: " . $conn->error);
            }
            while ($b = $resBranch->fetch_assoc()) {
                $bId     = trim((string)($b['branch_id'] ?? ''));
                $bName   = trim((string)($b['branch_name'] ?? $bId));
                $bStatus = trim((string)($b['status'] ?? 'เปิด'));
                if ($bId === '') continue;

                if (($userRole === 'superadmin' || in_array($bId, $userBranchArray, true)) && $bStatus !== 'ปิด') {
                    $branches[] = [
                        'branch_id'   => $bId,
                        'branch_name' => $bName,
                        'qty'         => 0
                    ];
                }
            }

            // ดึงข้อมูลสต๊อกทั้งหมดของ SKU นี้
            $productInfo = null;
            $qtyByBranch = [];

            $stmtStock = $conn->prepare("SELECT * FROM stocks WHERE sku = ? ORDER BY id DESC");
            if (!$stmtStock) {
                throw new Exception("SQL Error: " . $conn->error);
            }
            $stmtStock->bind_param("s", $sku);
            $stmtStock->execute();
            $resStock = $stmtStock->get_result();

            while ($s = $resStock->fetch_assoc()) {
                if ($productInfo === null) {
                    $productInfo = [
                        'sku'         => trim((string)($s['sku'] ?? '')),
                        'name'        => trim((string)($s['product_name'] ?? '')),
                        'category'    => trim((string)($s['category'] ?? '')),
                        'description' => trim((string)($s['description'] ?? '')),
                        'barcode'     => trim((string)($s['barcode'] ?? '')),
                        'price'       => (float)($s['price'] ?? 0),
                        'commission'  => $isAdminRole ? (float)($s['commission'] ?? 0) : null,
                        'image_url'   => trim((string)($s['image_url'] ?? ''))
                    ];
                }
                $bId = trim((string)($s['branch_id'] ?? ''));
                if (!isset($qtyByBranch[$bId])) {
                    $qtyByBranch[$bId] = 0;
                }
                $qtyByBranch[$bId] += (float)($s['qty'] ?? 0);
            }
            $stmtStock->close();

            if ($productInfo === null) {
                throw new Exception("ไม่พบข้อมูลสินค้ารหัส {$sku}");
            }

            $totalStock = 0;
            foreach ($branches as &$br) {
                $bId = $br['branch_id'];
                $br['qty'] = isset($qtyByBranch[$bId]) ? $qtyByBranch[$bId] : 0;
                $totalStock += $br['qty'];
            }
            unset($br);

            echo json_encode([
                'success'     => true,
                'product'     => $productInfo,
                'branches'    => $branches,
                'totalStock'  => $totalStock,
                'isAdminRole' => $isAdminRole
            ]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 2. อัปเดตยอดสต๊อกแยกตามสาขา (สำหรับ Admin / Superadmin)
    if ($action === 'updateSkuBranchStock') {
        try {
            $sku         = trim($_POST['sku'] ?? '');
            $updatesJson = $_POST['updates'] ?? '[]';
            $updates     = json_decode($updatesJson, true);

            if ($sku === '' || !is_array($updates)) {
                throw new Exception("ข้อมูลไม่ถูกต้อง");
            }

            // ดึงข้อมูลพื้นฐานของ SKU นี้เพื่อใช้ตอน INSERT หากสาขานั้นยังไม่มีแถว
            $stmtBase = $conn->prepare("SELECT * FROM stocks WHERE sku = ? ORDER BY id DESC LIMIT 1");
            $stmtBase->bind_param("s", $sku);
            $stmtBase->execute();
            $baseRow = $stmtBase->get_result()->fetch_assoc();
            $stmtBase->close();

            if (!$baseRow) {
                throw new Exception("ไม่พบข้อมูลสินค้าต้นทาง");
            }

            $conn->begin_transaction();

            foreach ($updates as $u) {
                $branchId = trim((string)($u['branch_id'] ?? ''));
                $newQty   = (int)($u['qty'] ?? 0);
                if ($branchId === '') continue;

                // ตรวจสอบว่ามีแถวของ sku + branch_id นี้อยู่แล้วหรือไม่
                $stmtChk = $conn->prepare("SELECT id FROM stocks WHERE sku = ? AND branch_id = ? ORDER BY id ASC");
                $stmtChk->bind_param("ss", $sku, $branchId);
                $stmtChk->execute();
                $resChk = $stmtChk->get_result();
                $existingIds = [];
                while ($r = $resChk->fetch_assoc()) {
                    $existingIds[] = (int)$r['id'];
                }
                $stmtChk->close();

                if (count($existingIds) > 0) {
                    $firstId = $existingIds[0];
                    $stmtUpd = $conn->prepare("UPDATE stocks SET qty = ? WHERE id = ?");
                    $stmtUpd->bind_param("ii", $newQty, $firstId);
                    $stmtUpd->execute();
                    $stmtUpd->close();

                    // หากมีแถวซ้ำในสาขาเดียวกัน ให้เซ็ตแถวที่เหลือเป็น 0 เพื่อไม่ให้ยอดรวมเบิ้ล
                    if (count($existingIds) > 1) {
                        for ($i = 1; $i < count($existingIds); $i++) {
                            $otherId = $existingIds[$i];
                            $zero = 0;
                            $stmtZ = $conn->prepare("UPDATE stocks SET qty = ? WHERE id = ?");
                            $stmtZ->bind_param("ii", $zero, $otherId);
                            $stmtZ->execute();
                            $stmtZ->close();
                        }
                    }
                } else {
                    // ถ้าสาขานี้ยังไม่เคยมี SKU นี้ และกรอกจำนวน > 0 ให้เพิ่มแถวใหม่
                    if ($newQty > 0) {
                        $cat   = (string)($baseRow['category'] ?? '');
                        $name  = (string)($baseRow['product_name'] ?? '');
                        $desc  = (string)($baseRow['description'] ?? '');
                        $lot   = (string)($baseRow['lot'] ?? '');
                        $exp   = !empty($baseRow['exp_date']) ? $baseRow['exp_date'] : null;
                        $price = (float)($baseRow['price'] ?? 0);
                        $comm  = (float)($baseRow['commission'] ?? 0);
                        $bar   = (string)($baseRow['barcode'] ?? '');
                        $img   = (string)($baseRow['image_url'] ?? '');

                        $stmtIns = $conn->prepare("INSERT INTO stocks (sku, branch_id, category, product_name, description, lot, exp_date, qty, price, commission, barcode, image_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $stmtIns->bind_param("sssssssiddds", $sku, $branchId, $cat, $name, $desc, $lot, $exp, $newQty, $price, $comm, $bar, $img);
                        $stmtIns->execute();
                        $stmtIns->close();
                    }
                }
            }

            $conn->commit();
            echo json_encode(['success' => true, 'message' => 'อัปเดตยอดสต๊อกแยกตามสาขาเรียบร้อยแล้ว']);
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

$skuParam = trim($_GET['sku'] ?? '');
?>
<!DOCTYPE html>
<html lang="th">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>StockFlow - ยอดสต๊อกแยกตามสาขา</title>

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
    body {
        font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        background-color: #F4F6F9;
        padding-top: env(safe-area-inset-top);
        padding-bottom: env(safe-area-inset-bottom);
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

    <!-- Overlay สำหรับมือถือ -->
    <div id="sidebarOverlay"
        class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden backdrop-blur-[1px] transition-opacity"
        onclick="toggleSidebar()"></div>

    <!-- Sidebar -->
    <aside id="sidebar"
        class="fixed lg:relative inset-y-0 left-0 w-64 sm:w-72 lg:w-64 bg-sidebar text-white flex flex-col justify-between z-50 transform -translate-x-full lg:translate-x-0 transition-transform duration-300 ease-in-out shrink-0 overflow-y-auto">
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
                <button aria-label="ปิดเมนู" class="lg:hidden text-gray-400 hover:text-white p-1"
                    onclick="toggleSidebar()">
                    <i class='bx bx-x text-3xl'></i>
                </button>
            </div>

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

                    <div id="adminSidebarMenu" class="hidden flex-col space-y-1">
                        <p class="text-xs text-gray-500 mb-2 px-3 mt-4 pt-3 border-t border-white/10">สำหรับผู้ดูแลระบบ</p>
                        <a href="managetime.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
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

    <!-- Main Content -->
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
                <a href="inventory.php"
                    class="inline-flex items-center text-sm font-medium hover:text-primary transition shrink-0">
                    <i class='bx bx-arrow-back text-lg'></i>
                </a>
                <h2 class="text-base sm:text-xl font-semibold truncate ml-1">ยอดสต๊อกแยกตามสาขา</h2>
            </div>

            <div class="text-gray-600 font-medium tracking-wide text-xs sm:text-sm font-mono bg-gray-100 px-3 py-1.5 rounded-lg shrink-0"
                id="currentTime">--:--:--</div>
        </header>

        <!-- Content -->
        <div class="flex-1 p-3 sm:p-6 lg:p-8 overflow-y-auto space-y-5">

            <!-- Product Info Card -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 sm:p-6 flex flex-col sm:flex-row items-start sm:items-center gap-4 sm:gap-6">
                <div class="w-20 h-20 sm:w-24 sm:h-24 rounded-xl border border-gray-200 bg-gray-50 flex items-center justify-center overflow-hidden shrink-0">
                    <img id="pImage" src="" alt="รูปสินค้า" class="w-full h-full object-cover hidden">
                    <i id="pImagePlaceholder" class='bx bx-image text-4xl text-gray-300'></i>
                </div>

                <div class="flex-1 min-w-0 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-xs font-mono bg-indigo-50 text-primary px-2.5 py-0.5 rounded-md font-semibold" id="pSku">-</span>
                        <span class="text-xs bg-gray-100 text-gray-600 px-2.5 py-0.5 rounded-md" id="pCategory">-</span>
                    </div>
                    <h3 class="text-lg sm:text-xl font-bold text-gray-800 break-words" id="pName">กำลังโหลด...</h3>
                    <p class="text-xs sm:text-sm text-gray-500" id="pDesc"></p>
                    <div class="flex flex-wrap gap-4 pt-1 text-xs sm:text-sm text-gray-600">
                        <span>บาร์โค้ด: <b id="pBarcode" class="text-gray-800">-</b></span>
                        <span>ราคาขาย: <b id="pPrice" class="text-gray-800">฿0.00</b></span>
                    </div>
                </div>

                <div class="w-full sm:w-auto bg-indigo-50 border border-indigo-100 rounded-xl px-5 py-3 text-center sm:text-right shrink-0">
                    <p class="text-xs text-indigo-600 font-medium">คงเหลือรวมทุกสาขา</p>
                    <p class="text-2xl sm:text-3xl font-bold text-primary" id="pTotalStock">0</p>
                </div>
            </div>

            <!-- Branch Stock Table Card -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                <div class="px-4 sm:px-6 py-4 border-b border-gray-100 flex items-center justify-between gap-3">
                    <h4 class="text-base sm:text-lg font-semibold text-gray-800 flex items-center gap-2">
                        <i class='bx bx-store-alt text-primary text-xl'></i> รายการคงเหลือแต่ละสาขา
                    </h4>
                    <button id="saveStockBtn" onclick="saveBranchStocks()"
                        class="hidden items-center gap-1.5 bg-primary hover:bg-indigo-600 text-white text-xs sm:text-sm font-medium px-4 py-2 rounded-xl shadow-sm transition">
                        <i class='bx bx-save text-lg'></i> บันทึกยอดคงเหลือ
                    </button>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse">
                        <thead class="bg-gray-50 text-xs sm:text-sm text-gray-600 border-b border-gray-200">
                            <tr>
                                <th class="py-3.5 px-4 sm:px-6 font-semibold">ร้านค้า / สาขา</th>
                                <th class="py-3.5 px-4 sm:px-6 font-semibold w-48 sm:w-64">จำนวน</th>
                            </tr>
                        </thead>
                        <tbody id="branchStockBody" class="divide-y divide-gray-100 text-sm"></tbody>
                    </table>
                </div>

                <div id="emptyBranchState" class="hidden py-10 text-center text-gray-400">
                    <i class='bx bx-store text-4xl mb-2 opacity-50'></i>
                    <p class="text-sm">ไม่พบข้อมูลสาขาที่คุณมีสิทธิ์เข้าถึง</p>
                </div>
            </div>

        </div>
    </main>

    <script>
    const currentSku = <?php echo json_encode($skuParam); ?>;
    let currentUserSession = null;
    let isAdminUser = false;

    function updateClock() {
        const el = document.getElementById('currentTime');
        if (el) el.innerText = new Date().toLocaleTimeString('th-TH');
    }
    setInterval(updateClock, 1000);
    updateClock();

    function toggleSidebar() {
        document.getElementById('sidebar').classList.toggle('-translate-x-full');
        document.getElementById('sidebarOverlay').classList.toggle('hidden');
    }

    function logout() {
        localStorage.removeItem('clinicSession');
        window.location.href = "index.php";
    }

    function hideInitialLoader() {
        const overlay = document.getElementById('loadingOverlay');
        if (overlay) {
            overlay.classList.add('hidden');
            overlay.classList.remove('flex');
        }
    }

    function showLoginRequiredAlert() {
        hideInitialLoader();
        Swal.fire({
            icon: 'warning',
            title: 'กรุณาเข้าสู่ระบบ',
            text: 'คุณต้องเข้าสู่ระบบก่อนใช้งานหน้านี้',
            confirmButtonText: 'ไปหน้าเข้าสู่ระบบ',
            confirmButtonColor: '#5B4EFA',
            heightAuto: false,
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
        hideInitialLoader();
        Swal.fire({
            icon: 'info',
            title: 'เซสชั่นหมดอายุ',
            text: 'กรุณาเข้าสู่ระบบใหม่อีกครั้ง',
            confirmButtonText: 'ไปหน้าเข้าสู่ระบบ',
            confirmButtonColor: '#5B4EFA',
            heightAuto: false,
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

    function checkSession() {
        const sessionStr = localStorage.getItem('clinicSession');
        if (!sessionStr) {
            showLoginRequiredAlert();
            return false;
        }
        try {
            const session = JSON.parse(sessionStr);
            if (new Date().getTime() > session.expiry) {
                localStorage.removeItem('clinicSession');
                showSessionExpiredAlert();
                return false;
            }
            currentUserSession = session.user;
            document.getElementById('staffNameDisplay').innerText = currentUserSession.name || '-';
            document.getElementById('staffRoleDisplay').innerText = (currentUserSession.role || '').toUpperCase();

            const role = (currentUserSession.role || '').toLowerCase();
            isAdminUser = (role === 'admin' || role === 'superadmin');
            if (isAdminUser) {
                document.getElementById('adminSidebarMenu').classList.remove('hidden');
                document.getElementById('adminSidebarMenu').classList.add('flex');
                const stockMenu = document.getElementById('adminStockMenu');
                if (stockMenu) stockMenu.classList.remove('hidden');
                document.getElementById('saveStockBtn').classList.remove('hidden');
                document.getElementById('saveStockBtn').classList.add('flex');
            }
            return true;
        } catch (e) {
            localStorage.removeItem('clinicSession');
            showLoginRequiredAlert();
            return false;
        }
    }

    async function loadDetailData() {
        if (!currentSku) {
            Swal.fire({
                icon: 'warning',
                title: 'ไม่พบรหัสสินค้า',
                text: 'กรุณาเลือกรายการสินค้าจากหน้าสต๊อกสินค้า',
                confirmButtonColor: '#5B4EFA'
            }).then(() => window.location.href = 'inventory.php');
            return;
        }

        const overlay = document.getElementById('loadingOverlay');
        overlay.classList.remove('hidden');
        overlay.classList.add('flex');

        try {
            const formData = new URLSearchParams();
            formData.append('action', 'getSkuBranchStock');
            formData.append('sku', currentSku);
            formData.append('userId', currentUserSession.userId || '');
            formData.append('username', currentUserSession.username || '');
            formData.append('name', currentUserSession.name || '');

            const res = await fetch('inventory_detail.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData
            }).then(r => r.json());

            overlay.classList.add('hidden');
            overlay.classList.remove('flex');

            if (!res.success) {
                Swal.fire({
                    icon: 'error',
                    title: 'เกิดข้อผิดพลาด',
                    text: res.message,
                    confirmButtonColor: '#5B4EFA'
                });
                return;
            }

            const p = res.product;
            document.getElementById('pSku').innerText = p.sku;
            document.getElementById('pCategory').innerText = p.category || 'ไม่ระบุหมวดหมู่';
            document.getElementById('pName').innerText = p.name;
            document.getElementById('pDesc').innerText = p.description || '';
            document.getElementById('pBarcode').innerText = p.barcode || '-';
            document.getElementById('pPrice').innerText = '฿' + Number(p.price).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            document.getElementById('pTotalStock').innerText = Number(res.totalStock).toLocaleString('th-TH');

            const imgEl = document.getElementById('pImage');
            const phEl = document.getElementById('pImagePlaceholder');
            if (p.image_url) {
                imgEl.src = p.image_url;
                imgEl.classList.remove('hidden');
                phEl.classList.add('hidden');
            } else {
                imgEl.classList.add('hidden');
                phEl.classList.remove('hidden');
            }

            const tbody = document.getElementById('branchStockBody');
            const emptyState = document.getElementById('emptyBranchState');
            tbody.innerHTML = '';

            if (!res.branches || res.branches.length === 0) {
                emptyState.classList.remove('hidden');
            } else {
                emptyState.classList.add('hidden');
                res.branches.forEach(b => {
                    const tr = document.createElement('tr');
                    tr.className = "hover:bg-gray-50 transition";

                    const inputHtml = res.isAdminRole
                        ? `<input type="number" min="0" step="1" data-branch-id="${b.branch_id}" value="${b.qty}" oninput="recalcTotal()"
                               class="branch-qty-input w-full border border-gray-300 rounded-lg px-3 py-2 text-sm text-gray-800 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary">`
                        : `<div class="w-full border border-gray-200 bg-gray-50 rounded-lg px-3 py-2 text-sm text-gray-700 font-medium">${Number(b.qty).toLocaleString('th-TH')}</div>`;

                    tr.innerHTML = `
                        <td class="py-3.5 px-4 sm:px-6 text-gray-800 font-medium">
                            ${b.branch_name}
                            <span class="text-xs text-gray-400 font-mono ml-1">(${b.branch_id})</span>
                        </td>
                        <td class="py-2.5 px-4 sm:px-6">${inputHtml}</td>
                    `;
                    tbody.appendChild(tr);
                });
            }
        } catch (err) {
            overlay.classList.add('hidden');
            overlay.classList.remove('flex');
            Swal.fire({
                icon: 'error',
                title: 'ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ได้',
                text: err.message,
                confirmButtonColor: '#5B4EFA'
            });
        }
    }

    function recalcTotal() {
        let total = 0;
        document.querySelectorAll('.branch-qty-input').forEach(inp => {
            const val = parseFloat(inp.value || 0);
            if (!isNaN(val)) total += val;
        });
        document.getElementById('pTotalStock').innerText = total.toLocaleString('th-TH');
    }

    async function saveBranchStocks() {
        const updates = [];
        document.querySelectorAll('.branch-qty-input').forEach(inp => {
            updates.push({
                branch_id: inp.dataset.branchId,
                qty: parseInt(inp.value || '0', 10)
            });
        });

        const overlay = document.getElementById('loadingOverlay');
        document.getElementById('loadingText').innerText = 'กำลังบันทึกข้อมูล...';
        overlay.classList.remove('hidden');
        overlay.classList.add('flex');

        try {
            const formData = new URLSearchParams();
            formData.append('action', 'updateSkuBranchStock');
            formData.append('sku', currentSku);
            formData.append('updates', JSON.stringify(updates));

            const res = await fetch('inventory_detail.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData
            }).then(r => r.json());

            overlay.classList.add('hidden');
            overlay.classList.remove('flex');

            if (res.success) {
                await Swal.fire({
                    icon: 'success',
                    title: 'สำเร็จ',
                    text: res.message,
                    confirmButtonColor: '#5B4EFA'
                });
                loadDetailData();
            } else {
                Swal.fire({
                    icon: 'error',
                    title: 'เกิดข้อผิดพลาด',
                    text: res.message,
                    confirmButtonColor: '#5B4EFA'
                });
            }
        } catch (err) {
            overlay.classList.add('hidden');
            overlay.classList.remove('flex');
            Swal.fire({
                icon: 'error',
                title: 'เกิดข้อผิดพลาด',
                text: err.message,
                confirmButtonColor: '#5B4EFA'
            });
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (!checkSession()) return;
        setInterval(checkSession, 60000);
        loadDetailData();
    });
    </script>
</body>

</html>
