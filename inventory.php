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

            // ดึงข้อมูลสิทธิ์สาขาล่าสุดจากตาราง users
            $stmtUser = $conn->prepare("SELECT branches FROM users WHERE user_code = ? OR LOWER(username) = LOWER(?) OR LOWER(full_name) = LOWER(?) LIMIT 1");
            if ($stmtUser) {
                $stmtUser->bind_param("sss", $userId, $username, $fullName);
                $stmtUser->execute();
                $resUser = $stmtUser->get_result();
                if ($uRow = $resUser->fetch_assoc()) {
                    $branchStr = trim((string)($uRow['branches'] ?? ''));
                    if ($branchStr !== '') {
                        $userBranchArray = array_map('trim', explode(',', $branchStr));
                    }
                }
                $stmtUser->close();
            }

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
                if (in_array($bId, $userBranchArray, true) && $bStatus !== 'ปิด') {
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
                if (in_array($branchIdInStock, $allowedBranches, true)) {
                    $branchDisplayName = $branchMap[$branchIdInStock] ?? $branchIdInStock;

                    // จัดการรูปแบบวันหมดอายุให้ส่งกลับไปใช้งานใน input type="date" ได้สะดวก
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
                        'id'         => (int)($s['id'] ?? 0),
                        'sku'        => $sku,
                        'branchId'   => $branchIdInStock,
                        'branchName' => $branchDisplayName,
                        'category'   => trim((string)($s['category'] ?? '')),
                        'name'       => trim((string)($s['product_name'] ?? '')),
                        'lot'        => trim((string)($s['lot'] ?? '')),
                        'exp_raw'    => $expDateIso,
                        'stock'      => (float)($s['qty'] ?? 0),
                        'price'      => (float)($s['price'] ?? 0),
                        'commission' => (float)($s['commission'] ?? 0),
                        'barcode'    => trim((string)($s['barcode'] ?? ''))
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

    // 2. เพิ่มหรือแก้ไขข้อมูลสินค้า (สำหรับ Admin / Superadmin)
    if ($action === 'saveProductRecord') {
        try {
            $mode             = trim($_POST['mode'] ?? 'add');
            $recordId         = (int)($_POST['recordId'] ?? 0);
            $originalSku      = trim($_POST['originalSku'] ?? '');
            $originalBranchId = trim($_POST['originalBranchId'] ?? '');
            $pData            = json_decode($_POST['pData'] ?? '{}', true);

            $sku        = trim((string)($pData['sku'] ?? ''));
            $branch     = trim((string)($pData['branch'] ?? ''));
            $category   = trim((string)($pData['category'] ?? ''));
            $name       = trim((string)($pData['name'] ?? ''));
            $lot        = trim((string)($pData['lot'] ?? ''));
            $expRaw     = trim((string)($pData['exp'] ?? ''));
            $expDate    = ($expRaw !== '') ? $expRaw : null; // รูปแบบ YYYY-MM-DD สำหรับ MySQL DATE/DATETIME
            $stock      = (float)($pData['stock'] ?? 0);
            $price      = (float)($pData['price'] ?? 0);
            $commission = (float)($pData['commission'] ?? 0);
            $barcode    = trim((string)($pData['barcode'] ?? ''));

            if ($sku === '' || $branch === '' || $name === '') {
                echo json_encode(['success' => false, 'message' => 'กรุณากรอกข้อมูลที่จำเป็นให้ครบถ้วน']);
                exit;
            }

            if ($mode === 'edit') {
                if ($recordId > 0) {
                    $sql = "UPDATE stocks 
                            SET sku = ?, branch_id = ?, category = ?, product_name = ?, lot = ?, exp_date = ?, qty = ?, price = ?, commission = ?, barcode = ?
                            WHERE id = ?";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) throw new Exception($conn->error);
                    $stmt->bind_param("ssssssdddsi", $sku, $branch, $category, $name, $lot, $expDate, $stock, $price, $commission, $barcode, $recordId);
                } else {
                    $sql = "UPDATE stocks 
                            SET sku = ?, branch_id = ?, category = ?, product_name = ?, lot = ?, exp_date = ?, qty = ?, price = ?, commission = ?, barcode = ?
                            WHERE sku = ? AND branch_id = ? LIMIT 1";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) throw new Exception($conn->error);
                    $stmt->bind_param("ssssssdddsss", $sku, $branch, $category, $name, $lot, $expDate, $stock, $price, $commission, $barcode, $originalSku, $originalBranchId);
                }

                if ($stmt->execute()) {
                    $stmt->close();
                    echo json_encode(['success' => true, 'message' => 'อัปเดตข้อมูลสำเร็จ']);
                } else {
                    $err = $stmt->error;
                    $stmt->close();
                    throw new Exception($err);
                }
                exit;
            } else {
                // เพิ่มแถวใหม่ (Add)
                $sql = "INSERT INTO stocks (sku, branch_id, category, product_name, lot, exp_date, qty, price, commission, barcode)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                if (!$stmt) throw new Exception($conn->error);
                $stmt->bind_param("ssssssddds", $sku, $branch, $category, $name, $lot, $expDate, $stock, $price, $commission, $barcode);

                if ($stmt->execute()) {
                    $stmt->close();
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

    // 3. ลบข้อมูลสินค้า (สำหรับ Admin / Superadmin)
    if ($action === 'deleteProductRecord') {
        try {
            $recordId = (int)($_POST['recordId'] ?? 0);
            $sku      = trim($_POST['sku'] ?? '');
            $branchId = trim($_POST['branchId'] ?? '');

            if ($recordId > 0) {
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

    <!-- Boxicons (เปลี่ยนเป็น jsDelivr เพื่อความเร็วและเสถียร) -->
    <link href="https://cdn.jsdelivr.net/npm/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">

    <!-- SweetAlert2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <script>
    tailwind.config = {
        theme: {
            extend: {
                fontFamily: {
                    sans: ['Prompt', 'sans-serif'],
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
        font-family: 'Prompt', sans-serif;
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

<body class="flex h-[100dvh] overflow-hidden text-gray-800 relative" onclick="closeDropdownIfClickedOutside(event)">

    <!-- Loading Overlay (บังทั้งหน้าจอรวม Sidebar ระหว่างรอโหลดข้อมูลและไอคอน) -->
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
                    <h3 class="text-base sm:text-xl font-semibold text-gray-800">ระดับสต๊อกปัจจุบัน</h3>

                    <div
                        class="flex flex-col sm:flex-row flex-wrap items-stretch sm:items-center gap-2.5 sm:gap-3 w-full xl:w-auto">

                        <!-- ปุ่มเพิ่มสินค้า (แสดงเฉพาะ Admin / Superadmin) -->
                        <button id="addProductBtn" onclick="openAddModal()"
                            class="hidden items-center justify-center gap-2 bg-primary border border-transparent text-white h-11 sm:h-10 px-4 rounded-xl hover:bg-indigo-600 active:scale-[0.99] transition shadow-sm text-sm font-medium whitespace-nowrap">
                            <i class='bx bx-plus text-lg leading-none'></i> เพิ่มสินค้า
                        </button>

                        <!-- Dropdown สาขา -->
                        <div class="relative w-full sm:w-auto shrink-0">
                            <button type="button" id="branchDropdownBtn" onclick="toggleBranchDropdown(event)"
                                class="w-full sm:w-auto h-11 sm:h-10 bg-white border border-gray-300 text-gray-700 px-3.5 rounded-xl focus:ring-primary focus:border-primary shadow-sm flex justify-between items-center text-sm transition disabled:bg-gray-100 disabled:cursor-not-allowed">
                                <span id="selectedBranchText" class="truncate">กำลังโหลด...</span>
                                <i class='bx bx-chevron-down text-lg text-gray-400 shrink-0 ml-2 leading-none'></i>
                            </button>

                            <!-- เมนู Dropdown -->
                            <div id="branchDropdownMenu"
                                class="hidden absolute left-0 sm:left-auto sm:right-0 z-50 w-full sm:w-60 min-w-[220px] mt-1.5 bg-white border border-gray-200 rounded-xl shadow-xl">
                                <div class="p-2 border-b border-gray-100">
                                    <div class="relative">
                                        <i class='bx bx-search absolute left-3 top-2.5 text-gray-400'></i>
                                        <input type="text" id="branchSearchInput" onkeyup="filterBranches()"
                                            class="w-full pl-9 pr-3 py-1.5 border border-gray-300 rounded-lg text-base sm:text-sm focus:outline-none focus:ring-1 focus:ring-primary"
                                            placeholder="ค้นหาสาขา...">
                                    </div>
                                </div>
                                <ul id="branchList" class="max-h-52 overflow-y-auto py-1">
                                    <!-- รายชื่อสาขาจะถูกสร้างด้วย JS -->
                                </ul>
                            </div>
                        </div>

                        <!-- Search Box (ความสูง h-11 sm:h-10 เท่ากับปุ่มและ Dropdown สาขา) -->
                        <div class="relative w-full sm:flex-1 xl:min-w-[280px]">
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
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">รหัสอ้างอิง (SKU)</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">ชื่อสินค้า</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">หมวดหมู่</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">บาร์โค้ด</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">สาขา/คลัง</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-right">คงเหลือ</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-right">ราคา</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-right">คอมมิชชั่น</th>
                                <th id="actionTh"
                                    class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-center hidden">จัดการ
                                </th>
                            </tr>
                        </thead>
                        <tbody id="inventoryTableBody" class="text-xs sm:text-sm divide-y divide-gray-50">
                            <!-- Rows populated by JS -->
                        </tbody>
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

                <div class="space-y-3.5 sm:space-y-4">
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

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 sm:gap-4">
                        <div>
                            <label class="text-xs sm:text-sm text-gray-600 mb-1 block">สาขาที่ผูก *</label>
                            <select id="m_branch"
                                class="w-full border border-gray-300 rounded-xl p-2.5 outline-none focus:border-primary text-base sm:text-sm"
                                required></select>
                        </div>
                        <div>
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
                            <input type="number" step="any" id="m_stock"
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
    let branchListArray = [];
    let currentSelectedBranch = 'all';
    let filteredData = [];

    let currentPage = 1;
    const rowsPerPage = 10;

    // ฟังก์ชันส่ง Request ไปยัง inventory.php เอง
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
            allowOutsideClick: false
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
            allowOutsideClick: false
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

            const isManageable = (currentUserSession.role === 'admin' || currentUserSession.role === 'superadmin');
            if (isManageable) {
                document.getElementById('adminSidebarMenu').classList.remove('hidden');
                document.getElementById('adminSidebarMenu').classList.add('flex');

                document.getElementById('addProductBtn').classList.remove('hidden');
                document.getElementById('addProductBtn').classList.add('flex');

                document.getElementById('actionTh').classList.remove('hidden');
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

    // ---------------- Dropdown สาขา (แบบเดียวกับ Dashboard) ----------------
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
        document.getElementById('selectedBranchText').innerText = (branchId === 'all' || branchId === '') ?
            'ทั้งหมด (ทุกสาขา)' : branchName;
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

    function renderBranchDropdownList() {
        filterBranches();
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (!checkSession()) return;
        setInterval(checkSession, 60000);
        loadInventoryData();
    });

    // ==========================================
    // ระบบจัดการตาราง และ ข้อมูล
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

            // รอให้ฟอนต์และไอคอน Boxicons โหลดเสร็จก่อนปิดหน้า Loading
            await document.fonts.ready;

            overlay.classList.add('hidden');
            overlay.classList.remove('flex');

            if (res.success) {
                allInventory = res.inventory;
                allBranches = res.branches;

                const branchBtn = document.getElementById('branchDropdownBtn');
                const branchText = document.getElementById('selectedBranchText');
                const prevBranch = currentSelectedBranch;
                branchListArray = [];

                if (allBranches.length > 1) {
                    branchListArray.push({
                        id: 'all',
                        name: 'ทั้งหมด',
                        status: 'เปิด'
                    });
                    if (prevBranch && (prevBranch === 'all' || allBranches.some(b => b.id === prevBranch))) {
                        currentSelectedBranch = prevBranch;
                        const found = allBranches.find(b => b.id === prevBranch);
                        branchText.innerText = prevBranch === 'all' ? 'ทั้งหมด (ทุกสาขา)' : (found ? found.name :
                            prevBranch);
                    } else {
                        currentSelectedBranch = 'all';
                        branchText.innerText = 'ทั้งหมด (ทุกสาขา)';
                    }
                    allBranches.forEach(b => branchListArray.push(b));
                    branchBtn.disabled = false;
                } else if (allBranches.length === 1) {
                    currentSelectedBranch = allBranches[0].id;
                    branchText.innerText = allBranches[0].name;
                    branchListArray.push(allBranches[0]);
                    branchBtn.disabled = false;
                } else {
                    currentSelectedBranch = '';
                    branchText.innerText = 'ไม่มีสาขาที่ใช้งานได้';
                    branchBtn.disabled = true;
                }

                renderBranchDropdownList();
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
        const branchFilterId = currentSelectedBranch;

        filteredData = allInventory.filter(item => {
            const matchBranch = (branchFilterId === 'all' || branchFilterId === '') || item.branchId ===
                branchFilterId;
            const matchSearch = item.sku.toLowerCase().includes(searchTerm) ||
                item.name.toLowerCase().includes(searchTerm) ||
                item.barcode.toLowerCase().includes(searchTerm) ||
                item.category.toLowerCase().includes(searchTerm);
            return matchBranch && matchSearch;
        });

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

            const isManageable = (currentUserSession.role === 'admin' || currentUserSession.role === 'superadmin');

            data.forEach(item => {
                const tr = document.createElement('tr');
                tr.className = "hover:bg-gray-50 transition-colors duration-150";
                const stockColor = item.stock <= 20 ? 'text-red-500' : 'text-green-500';

                let actionTd = '';
                if (isManageable) {
                    actionTd = `
                        <td class="py-3.5 px-4 sm:px-6 text-center whitespace-nowrap">
                            <button onclick="openEditModal(${item.id})" class="text-blue-500 hover:text-blue-700 bg-blue-50 px-2.5 py-1.5 rounded-lg transition shadow-sm mr-1.5" title="แก้ไข">
                                <i class='bx bx-edit text-lg'></i>
                            </button>
                            <button onclick="deleteProduct(${item.id}, '${item.sku.replace(/'/g, "\\'")}', '${item.branchId.replace(/'/g, "\\'")}')" class="text-red-500 hover:text-red-700 bg-red-50 px-2.5 py-1.5 rounded-lg transition shadow-sm" title="ลบ">
                                <i class='bx bx-trash text-lg'></i>
                            </button>
                        </td>`;
                }

                tr.innerHTML = `
                        <td class="py-3.5 px-4 sm:px-6 text-gray-600 font-mono text-xs">${item.sku}</td>
                        <td class="py-3.5 px-4 sm:px-6 font-medium text-gray-800">${item.name}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-gray-500">${item.category}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-gray-500">${item.barcode}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-gray-600">${item.branchName}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-right font-bold ${stockColor}">${item.stock.toLocaleString()}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-right text-gray-600">฿${item.price.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}</td>
                        <td class="py-3.5 px-4 sm:px-6 text-right text-green-600 font-medium">฿${item.commission.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}</td>
                        ${actionTd}
                    `;
                tbody.appendChild(tr);
            });
        }
    }

    // ==========================================
    // ระบบเพิ่ม / แก้ไข / ลบ สินค้า
    // ==========================================
    function populateModalBranches() {
        const mBranch = document.getElementById('m_branch');
        mBranch.innerHTML = '';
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
        populateModalBranches();

        // ตั้งค่าสาขาเริ่มต้นตามตัวกรองปัจจุบัน (ถ้าไม่ได้เลือก "ทั้งหมด")
        const currentFilter = currentSelectedBranch;
        if (currentFilter && currentFilter !== 'all') {
            document.getElementById('m_branch').value = currentFilter;
        }

        document.getElementById('productModal').classList.remove('hidden');
    }

    function openEditModal(recordId) {
        const item = allInventory.find(i => i.id === recordId);
        if (!item) return;

        document.getElementById('modalTitleText').innerText = 'แก้ไขข้อมูลสินค้า';
        document.getElementById('modalMode').value = 'edit';
        document.getElementById('recordId').value = item.id;
        document.getElementById('originalSku').value = item.sku;
        document.getElementById('originalBranchId').value = item.branchId;

        populateModalBranches();

        document.getElementById('m_sku').value = item.sku;
        document.getElementById('m_name').value = item.name;
        document.getElementById('m_branch').value = item.branchId;
        document.getElementById('m_category').value = item.category;
        document.getElementById('m_lot').value = item.lot;
        document.getElementById('m_exp').value = item.exp_raw || "";
        document.getElementById('m_barcode').value = item.barcode;
        document.getElementById('m_stock').value = item.stock;
        document.getElementById('m_price').value = item.price;
        document.getElementById('m_commission').value = item.commission;

        document.getElementById('productModal').classList.remove('hidden');
    }

    function closeModal() {
        document.getElementById('productModal').classList.add('hidden');
    }

    document.getElementById('productForm').addEventListener('submit', async function(e) {
        e.preventDefault();

        const pData = {
            sku: document.getElementById('m_sku').value,
            branch: document.getElementById('m_branch').value,
            category: document.getElementById('m_category').value,
            name: document.getElementById('m_name').value,
            lot: document.getElementById('m_lot').value,
            exp: document.getElementById('m_exp').value,
            stock: document.getElementById('m_stock').value,
            price: document.getElementById('m_price').value,
            commission: document.getElementById('m_commission').value,
            barcode: document.getElementById('m_barcode').value
        };

        const mode = document.getElementById('modalMode').value;
        const recordId = document.getElementById('recordId').value;
        const originalSku = document.getElementById('originalSku').value;
        const originalBranchId = document.getElementById('originalBranchId').value;

        const overlay = document.getElementById('loadingOverlay');
        document.getElementById('loadingText').innerText = 'กำลังบันทึกข้อมูล...';
        overlay.classList.remove('hidden');
        overlay.classList.add('flex');

        try {
            const res = await postToSelf('saveProductRecord', {
                mode,
                recordId,
                originalSku,
                originalBranchId,
                pData
            });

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
        const isConfirmed = await showConfirm(`ยืนยันการลบสินค้ารหัส:\n${sku} ?\n\nการกระทำนี้ไม่สามารถกู้คืนได้`);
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