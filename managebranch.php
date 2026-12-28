<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API (รับค่า POST จากหน้า managebranch.php เอง) =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    try {
        // 1. ดึงข้อมูลสาขาทั้งหมด
        if ($action === 'getManageBranches') {
            $sql = "SELECT branch_id, branch_name, channel, region, status FROM branches ORDER BY branch_id ASC";
            $result = $conn->query($sql);
            if (!$result) {
                throw new Exception("เกิดข้อผิดพลาดในการดึงข้อมูล: " . $conn->error);
            }

            $branches = [];
            while ($row = $result->fetch_assoc()) {
                $branches[] = [
                    'code'    => trim($row['branch_id']),
                    'name'    => trim($row['branch_name']),
                    'channel' => trim($row['channel'] ?? ''),
                    'region'  => trim($row['region'] ?? ''),
                    'status'  => trim($row['status']) ?: 'เปิด'
                ];
            }
            echo json_encode(['success' => true, 'data' => $branches]);
            exit;
        }

        // 2. เพิ่มสาขาใหม่
        if ($action === 'addBranchAdmin') {
            $newCode = strtoupper(trim($_POST['code'] ?? ''));
            $name    = trim($_POST['name'] ?? '');
            $channel = trim($_POST['channel'] ?? '');
            $region  = trim($_POST['region'] ?? '');
            $status  = trim($_POST['status'] ?? 'เปิด');

            if ($newCode === '' || $name === '') {
                throw new Exception("กรุณากรอกรหัสสาขาและชื่อสาขา");
            }

            // เช็ครหัสสาขาซ้ำ
            $stmtCheck = $conn->prepare("SELECT branch_id FROM branches WHERE UPPER(branch_id) = ? LIMIT 1");
            $stmtCheck->bind_param("s", $newCode);
            $stmtCheck->execute();
            if ($stmtCheck->get_result()->num_rows > 0) {
                $stmtCheck->close();
                throw new Exception("รหัสสาขานี้มีอยู่ในระบบแล้ว กรุณาใช้รหัสอื่น");
            }
            $stmtCheck->close();

            $createdAt = date('Y-m-d H:i:s');
            $stmtIns = $conn->prepare("INSERT INTO branches (branch_id, branch_name, channel, region, status, created_at) VALUES (?, ?, ?, ?, ?, ?)");
            $stmtIns->bind_param("ssssss", $newCode, $name, $channel, $region, $status, $createdAt);
            
            if (!$stmtIns->execute()) {
                $err = $stmtIns->error;
                $stmtIns->close();
                throw new Exception($err);
            }
            $stmtIns->close();

            echo json_encode(['success' => true, 'message' => 'เพิ่มสาขาสำเร็จ']);
            exit;
        }

        // 3. แก้ไขข้อมูลสาขา
        if ($action === 'updateBranchAdmin') {
            $oldCodeUpper = strtoupper(trim($_POST['oldCode'] ?? ''));
            $newCodeUpper = strtoupper(trim($_POST['code'] ?? ''));
            $name         = trim($_POST['name'] ?? '');
            $channel      = trim($_POST['channel'] ?? '');
            $region       = trim($_POST['region'] ?? '');
            $status       = trim($_POST['status'] ?? 'เปิด');

            if ($newCodeUpper === '' || $name === '') {
                throw new Exception("กรุณากรอกรหัสสาขาและชื่อสาขา");
            }

            // ตรวจสอบว่ามีสาขาเดิมอยู่จริงหรือไม่
            $stmtExist = $conn->prepare("SELECT branch_id FROM branches WHERE UPPER(branch_id) = ? LIMIT 1");
            $stmtExist->bind_param("s", $oldCodeUpper);
            $stmtExist->execute();
            if ($stmtExist->get_result()->num_rows === 0) {
                $stmtExist->close();
                throw new Exception("ไม่พบสาขาที่ต้องการแก้ไข");
            }
            $stmtExist->close();

            // เช็ครหัสซ้ำ กรณีที่มีการเปลี่ยนรหัสสาขาใหม่
            if ($oldCodeUpper !== $newCodeUpper) {
                $stmtDup = $conn->prepare("SELECT branch_id FROM branches WHERE UPPER(branch_id) = ? LIMIT 1");
                $stmtDup->bind_param("s", $newCodeUpper);
                $stmtDup->execute();
                if ($stmtDup->get_result()->num_rows > 0) {
                    $stmtDup->close();
                    throw new Exception("รหัสสาขาใหม่นี้ซ้ำกับสาขาอื่นที่มีอยู่แล้ว");
                }
                $stmtDup->close();
            }

            $stmtUpd = $conn->prepare("UPDATE branches SET branch_id = ?, branch_name = ?, channel = ?, region = ?, status = ? WHERE UPPER(branch_id) = ?");
            $stmtUpd->bind_param("ssssss", $newCodeUpper, $name, $channel, $region, $status, $oldCodeUpper);
            
            if (!$stmtUpd->execute()) {
                $err = $stmtUpd->error;
                $stmtUpd->close();
                throw new Exception($err);
            }
            $stmtUpd->close();

            echo json_encode(['success' => true, 'message' => 'แก้ไขข้อมูลสาขาสำเร็จ']);
            exit;
        }

        // 4. ลบสาขา
        if ($action === 'deleteBranchAdmin') {
            $codeUpper = strtoupper(trim($_POST['code'] ?? ''));

            $stmtDel = $conn->prepare("DELETE FROM branches WHERE UPPER(branch_id) = ?");
            $stmtDel->bind_param("s", $codeUpper);
            $stmtDel->execute();

            if ($stmtDel->affected_rows === 0) {
                $stmtDel->close();
                throw new Exception("ไม่พบสาขาที่ต้องการลบ");
            }
            $stmtDel->close();

            echo json_encode(['success' => true, 'message' => 'ลบสาขาสำเร็จ']);
            exit;
        }

        // 5. เปิด/ปิด สถานะสาขา
        if ($action === 'toggleBranchStatusBE') {
            $codeUpper = strtoupper(trim($_POST['code'] ?? ''));
            $newStatus = trim($_POST['newStatus'] ?? 'เปิด');

            $stmtTog = $conn->prepare("UPDATE branches SET status = ? WHERE UPPER(branch_id) = ?");
            $stmtTog->bind_param("ss", $newStatus, $codeUpper);
            $stmtTog->execute();

            if ($stmtTog->affected_rows === 0) {
                $stmtTog->close();
                throw new Exception("ไม่พบสาขาในระบบหรือสถานะไม่มีการเปลี่ยนแปลง");
            }
            $stmtTog->close();

            echo json_encode(['success' => true, 'message' => 'อัปเดตสถานะสาขาสำเร็จ']);
            exit;
        }

        throw new Exception("ไม่พบคำสั่งที่ร้องขอ");

    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="th">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>StockFlow - จัดการสาขา (Admin)</title>

    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Google Fonts: Prompt -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- Boxicons (jsDelivr) -->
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
    }

    .content-area::-webkit-scrollbar {
        width: 6px;
    }

    .content-area::-webkit-scrollbar-thumb {
        background-color: #cbd5e1;
        border-radius: 4px;
    }
    </style>
</head>

<body class="flex h-screen overflow-hidden text-gray-800 relative">

    <!-- Loading Overlay -->
    <div id="loadingOverlay"
        class="fixed inset-0 bg-white/90 z-[60] flex flex-col items-center justify-center backdrop-blur-sm">
        <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none"
            viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor"
                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
            </path>
        </svg>
        <p class="text-gray-600 font-medium" id="loadingText">กำลังโหลดข้อมูลสาขา...</p>
    </div>

    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden transition-opacity"
        onclick="toggleSidebar()"></div>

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
                        class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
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
                        <p class="text-xs text-gray-500 mb-2 px-3 mt-4 pt-3 border-t border-white/10">สำหรับผู้ดูแลระบบ
                        </p>

                        <a href="managetime.php"
                            class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                            <i class='bx bx-calendar-check text-xl shrink-0'></i>
                            <span class="text-sm font-medium">จัดการเข้าออกงาน (Admin)</span>
                        </a>

                        <a href="managebranch.php"
                            class="flex items-center gap-3 px-3 py-2.5 rounded-xl bg-primary text-white shadow-lg transition">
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
    <main class="flex-1 flex flex-col h-screen w-full relative">

        <header
            class="bg-white px-4 md:px-8 py-4 flex items-center justify-between border-b border-gray-100 shadow-sm z-10 shrink-0">
            <div class="flex items-center gap-3">
                <button class="lg:hidden text-gray-600 hover:text-primary transition flex items-center"
                    onclick="toggleSidebar()">
                    <i class='bx bx-menu text-3xl'></i>
                </button>
                <h2 class="text-lg md:text-2xl font-semibold">จัดการข้อมูลสาขา</h2>
            </div>

            <div class="flex items-center gap-2 md:gap-4">
                <div class="text-gray-500 font-medium tracking-wide text-sm md:text-base font-mono bg-gray-100 px-3 py-1.5 rounded-lg"
                    id="currentTime">
                    --:--:--
                </div>
            </div>
        </header>

        <div class="p-4 md:p-8 content-area overflow-y-auto">

            <!-- Tools Bar -->
            <div
                class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 md:p-6 mb-6 flex flex-col sm:flex-row items-center justify-between gap-4">
                <div class="relative w-full sm:w-80 flex items-center">
                    <i class='bx bx-search absolute left-3 text-gray-400 text-lg pointer-events-none'></i>
                    <input type="text" id="searchInput" onkeyup="searchBranch()"
                        class="w-full pl-10 pr-3 py-2.5 border border-gray-300 rounded-lg focus:ring-primary focus:border-primary outline-none text-sm shadow-sm"
                        placeholder="ค้นหารหัส, ชื่อสาขา, ช่องทาง หรือภูมิภาค...">
                </div>
                <button onclick="openAddModal()"
                    class="w-full sm:w-auto bg-primary hover:bg-indigo-700 text-white px-5 py-1.5 rounded-lg font-medium shadow-sm transition flex items-center justify-center gap-2 whitespace-nowrap">
                    <i class='bx bx-plus-circle text-lg'></i> เพิ่มสาขาใหม่
                </button>
            </div>

            <!-- Table -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                <div class="overflow-x-auto w-full">
                    <table class="w-full text-left whitespace-nowrap">
                        <thead class="bg-gray-50 text-xs text-gray-500 uppercase border-b border-gray-100">
                            <tr>
                                <th class="py-4 px-6 font-medium">รหัสสาขา</th>
                                <th class="py-4 px-6 font-medium">ชื่อสาขา</th>
                                <th class="py-4 px-6 font-medium">ช่องทาง</th>
                                <th class="py-4 px-6 font-medium">ภูมิภาค</th>
                                <th class="py-4 px-6 font-medium text-center">สถานะ</th>
                                <th class="py-4 px-6 font-medium text-center w-40">จัดการ</th>
                            </tr>
                        </thead>
                        <tbody id="branchTableBody" class="text-sm divide-y divide-gray-50">
                            <!-- Data -->
                        </tbody>
                    </table>
                </div>
                <div id="emptyState" class="hidden py-12 flex-col items-center justify-center text-gray-400">
                    <i class='bx bx-store-alt text-5xl mb-3 opacity-50'></i>
                    <p>ไม่พบข้อมูลสาขา</p>
                </div>

                <!-- Pagination Controls -->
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

    <!-- Modal (Add / Edit) -->
    <div id="branchModal"
        class="fixed inset-0 bg-black/60 hidden items-center justify-center z-50 backdrop-blur-sm transition-opacity opacity-0">
        <div class="bg-white rounded-2xl shadow-2xl w-[90%] max-w-md overflow-hidden transform scale-95 transition-transform flex flex-col max-h-[90vh]"
            id="branchModalContent">
            <div class="bg-gray-50 p-5 border-b flex justify-between items-center shrink-0">
                <h3 class="font-bold text-gray-800 text-lg flex items-center gap-2" id="modalTitle">
                    <i class='bx bx-plus-circle text-primary text-xl'></i> เพิ่มสาขาใหม่
                </h3>
                <button onclick="closeModal('branchModal')" class="text-gray-400 hover:text-gray-600 text-2xl"><i
                        class='bx bx-x'></i></button>
            </div>
            <div class="p-6 space-y-4 overflow-y-auto">
                <input type="hidden" id="oldCode">
                <input type="hidden" id="actionType" value="add">

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">รหัสสาขา <span
                            class="text-red-500">*</span></label>
                    <div class="flex gap-2">
                        <input type="text" id="branchCode"
                            class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition uppercase"
                            placeholder="เช่น B-001">
                        <button type="button" onclick="autoGenCode()"
                            class="bg-gray-100 hover:bg-gray-200 text-gray-600 px-3 rounded-lg border border-gray-300 transition text-sm flex items-center whitespace-nowrap"
                            title="สุ่มรหัสถัดไป">
                            <i class='bx bx-refresh text-xl mr-1'></i> Auto
                        </button>
                    </div>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">ชื่อสาขา <span
                            class="text-red-500">*</span></label>
                    <input type="text" id="branchName"
                        class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition"
                        placeholder="ระบุชื่อสาขา">
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">ช่องทาง</label>
                    <input type="text" id="branchChannel"
                        class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition"
                        placeholder="เช่น Central, Robinson">
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">ภูมิภาค</label>
                    <input type="text" id="branchRegion"
                        class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition"
                        placeholder="เช่น กรุงเทพและปริมณฑล, ภาคเหนือ">
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">สถานะ <span
                            class="text-red-500">*</span></label>
                    <select id="branchStatus"
                        class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition">
                        <option value="เปิด">เปิดใช้งาน</option>
                        <option value="ปิด">ปิดสาขา</option>
                    </select>
                </div>
            </div>
            <div class="p-5 border-t bg-gray-50 flex gap-3 shrink-0">
                <button onclick="closeModal('branchModal')"
                    class="flex-1 px-4 py-2.5 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 rounded-lg font-medium transition shadow-sm">ยกเลิก</button>
                <button onclick="saveBranch()"
                    class="flex-1 px-4 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-lg font-medium transition shadow-sm">บันทึกข้อมูล</button>
            </div>
        </div>
    </div>

    <!-- Scripts -->
    <script>
    let currentUserSession = null;
    let branchesData = [];
    let filteredBranches = [];
    let currentPage = 1;
    const rowsPerPage = 10;

    // ฟังก์ชันช่วยป้องกันอักขระพิเศษใน HTML / Attribute
    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    // ฟังก์ชันส่ง Request ไปยัง managebranch.php เอง
    async function postToSelf(action, params = {}) {
        const formData = new URLSearchParams();
        formData.append('action', action);
        for (const key in params) {
            formData.append(key, params[key]);
        }

        const response = await fetch('managebranch.php', {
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

    function showLoginRequiredAlert() {
        setLoading(false);
        Swal.fire({
            icon: 'warning',
            title: 'กรุณาเข้าสู่ระบบ',
            text: 'คุณต้องเข้าสู่ระบบก่อนใช้งานหน้านี้',
            confirmButtonText: 'ไปหน้าเข้าสู่ระบบ',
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
        setLoading(false);
        Swal.fire({
            icon: 'info',
            title: 'เซสชั่นหมดอายุ',
            text: 'กรุณาเข้าสู่ระบบใหม่อีกครั้ง',
            confirmButtonText: 'ไปหน้าเข้าสู่ระบบ',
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

    function checkSession() {
        const sessionStr = localStorage.getItem('clinicSession');
        if (!sessionStr) {
            showLoginRequiredAlert();
            return false;
        }

        const session = JSON.parse(sessionStr);
        if (new Date().getTime() > session.expiry) {
            localStorage.removeItem('clinicSession');
            showSessionExpiredAlert();
            return false;
        }

        currentUserSession = session.user;

        if (currentUserSession.role !== 'admin' && currentUserSession.role !== 'superadmin') {
            setLoading(false);
            Swal.fire({
                icon: 'error',
                title: 'ปฏิเสธการเข้าถึง',
                text: 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้ (เฉพาะผู้ดูแลระบบ)',
                confirmButtonText: 'กลับไปหน้าหลัก',
                confirmButtonColor: '#5B4EFA',
                allowOutsideClick: false,
                allowEscapeKey: false,
                backdrop: 'rgba(15, 23, 42, 0.75)',
                customClass: {
                    container: 'backdrop-blur-md'
                }
            }).then(() => {
                window.location.href = "POS.php";
            });
            return false;
        }

        const adminMenu = document.getElementById('adminSidebarMenu');
        if (adminMenu) {
            adminMenu.classList.remove('hidden');
            adminMenu.classList.add('flex');
        }
        const stockMenu = document.getElementById('adminStockMenu');
        if (stockMenu) stockMenu.classList.remove('hidden');

        const staffNameEl = document.getElementById('staffNameDisplay');
        const staffRoleEl = document.getElementById('staffRoleDisplay');
        if (staffNameEl) staffNameEl.innerText = currentUserSession.name;
        if (staffRoleEl) staffRoleEl.innerText = currentUserSession.role.toUpperCase();

        return true;
    }

    function logout() {
        localStorage.removeItem('clinicSession');
        window.location.href = "index.php";
    }

    function toggleSidebar() {
        document.getElementById('sidebar').classList.toggle('-translate-x-full');
        document.getElementById('sidebarOverlay').classList.toggle('hidden');
    }

    setInterval(() => {
        const timeEl = document.getElementById('currentTime');
        if (timeEl) timeEl.innerText = new Date().toLocaleTimeString('th-TH');
    }, 1000);

    function setLoading(isLoading, text = 'กำลังโหลด...') {
        const overlay = document.getElementById('loadingOverlay');
        if (document.getElementById('loadingText')) document.getElementById('loadingText').innerText = text;
        if (isLoading) {
            overlay.classList.remove('hidden');
            overlay.classList.add('flex');
        } else {
            overlay.classList.add('hidden');
            overlay.classList.remove('flex');
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (!checkSession()) return;
        document.getElementById('currentTime').innerText = new Date().toLocaleTimeString('th-TH');
        setInterval(checkSession, 60000);
        loadBranches();
    });

    async function loadBranches() {
        setLoading(true, 'กำลังโหลดข้อมูลสาขา...');
        try {
            const res = await postToSelf('getManageBranches');
            if (res.success) {
                branchesData = res.data || [];
                searchBranch();
            } else {
                Swal.fire('ข้อผิดพลาด', res.message, 'error');
            }
        } catch (err) {
            Swal.fire('ข้อผิดพลาด', err.message, 'error');
        } finally {
            await document.fonts.ready;
            setLoading(false);
        }
    }

    function renderTable(data) {
        const tbody = document.getElementById('branchTableBody');
        const emptyState = document.getElementById('emptyState');
        tbody.innerHTML = '';

        if (!data || data.length === 0) {
            emptyState.classList.remove('hidden');
            emptyState.classList.add('flex');
        } else {
            emptyState.classList.add('hidden');
            emptyState.classList.remove('flex');

            data.forEach(branch => {
                const isClosed = (branch.status === 'ปิด');
                const statusBadge = isClosed ?
                    `<span class="bg-red-100 text-red-700 px-3 py-1 rounded-full text-xs font-semibold flex items-center justify-center gap-1 border border-red-200 w-24 mx-auto"><i class='bx bx-store-alt opacity-50'></i> ปิด</span>` :
                    `<span class="bg-green-100 text-green-700 px-3 py-1 rounded-full text-xs font-semibold flex items-center justify-center gap-1 border border-green-200 w-24 mx-auto"><i class='bx bx-check'></i> เปิด</span>`;

                const toggleIcon = isClosed ? 'bx-toggle-left text-gray-400' : 'bx-toggle-right text-green-500';
                const toggleTitle = isClosed ? 'คลิกเพื่อเปิดสาขา' : 'คลิกเพื่อปิดสาขา';

                const tr = document.createElement('tr');
                tr.className = "hover:bg-gray-50 transition-colors duration-150";
                tr.innerHTML = `
                        <td class="py-4 px-6 font-mono text-primary font-semibold">${escapeHtml(branch.code)}</td>
                        <td class="py-4 px-6 text-gray-800 font-medium">${escapeHtml(branch.name)}</td>
                        <td class="py-4 px-6 text-gray-600">${branch.channel ? escapeHtml(branch.channel) : '-'}</td>
                        <td class="py-4 px-6 text-gray-600">${branch.region ? escapeHtml(branch.region) : '-'}</td>
                        <td class="py-4 px-6 text-center">${statusBadge}</td>
                        <td class="py-4 px-6 text-center">
                            <div class="flex items-center justify-center gap-2">
                                <button onclick="toggleStatus('${escapeHtml(branch.code)}', '${escapeHtml(branch.name)}', '${isClosed ? 'เปิด' : 'ปิด'}')" class="w-8 h-8 rounded-lg hover:bg-gray-100 transition flex items-center justify-center" title="${toggleTitle}">
                                    <i class='bx ${toggleIcon} text-2xl'></i>
                                </button>
                                <button onclick="openEditModalByCode('${escapeHtml(branch.code)}')" class="w-8 h-8 rounded-lg text-gray-500 hover:bg-gray-100 transition flex items-center justify-center" title="แก้ไข">
                                    <i class='bx bx-edit text-lg'></i>
                                </button>
                                <button onclick="confirmDelete('${escapeHtml(branch.code)}', '${escapeHtml(branch.name)}')" class="w-8 h-8 rounded-lg text-gray-500 hover:bg-red-50 hover:text-red-500 transition flex items-center justify-center" title="ลบ">
                                    <i class='bx bx-trash text-lg'></i>
                                </button>
                            </div>
                        </td>
                    `;
                tbody.appendChild(tr);
            });
        }
    }

    function searchBranch() {
        const searchTerm = document.getElementById('searchInput').value.toLowerCase();
        filteredBranches = branchesData.filter(b =>
            (b.code || '').toLowerCase().includes(searchTerm) ||
            (b.name || '').toLowerCase().includes(searchTerm) ||
            (b.channel || '').toLowerCase().includes(searchTerm) ||
            (b.region || '').toLowerCase().includes(searchTerm)
        );
        currentPage = 1;
        renderTableWithPagination();
    }

    function renderTableWithPagination() {
        const start = (currentPage - 1) * rowsPerPage;
        const end = start + rowsPerPage;
        const pageData = filteredBranches.slice(start, end);

        renderTable(pageData);
        renderPaginationControls();
    }

    function renderPaginationControls() {
        const totalItems = filteredBranches.length;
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
        const totalPages = Math.ceil(filteredBranches.length / rowsPerPage);
        if (currentPage < totalPages) {
            currentPage++;
            renderTableWithPagination();
        }
    }

    function openModal(id) {
        const modal = document.getElementById(id);
        const content = document.getElementById(id + 'Content');
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        setTimeout(() => {
            modal.classList.remove('opacity-0');
            content.classList.remove('scale-95');
            content.classList.add('scale-100');
        }, 10);
    }

    function closeModal(id) {
        const modal = document.getElementById(id);
        const content = document.getElementById(id + 'Content');
        modal.classList.add('opacity-0');
        content.classList.remove('scale-100');
        content.classList.add('scale-95');
        setTimeout(() => {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }, 300);
    }

    function openAddModal() {
        document.getElementById('actionType').value = 'add';
        document.getElementById('modalTitle').innerHTML =
            "<i class='bx bx-plus-circle text-primary text-xl'></i> เพิ่มสาขาใหม่";
        document.getElementById('branchCode').value = '';
        document.getElementById('branchName').value = '';
        document.getElementById('branchChannel').value = '';
        document.getElementById('branchRegion').value = '';
        document.getElementById('branchStatus').value = 'เปิด';
        document.getElementById('oldCode').value = '';

        autoGenCode();
        openModal('branchModal');
    }

    function openEditModalByCode(code) {
        const branch = branchesData.find(b => b.code === code);
        if (!branch) return;

        document.getElementById('actionType').value = 'edit';
        document.getElementById('modalTitle').innerHTML = "<i class='bx bx-edit text-primary text-xl'></i> แก้ไขสาขา";
        document.getElementById('branchCode').value = branch.code;
        document.getElementById('oldCode').value = branch.code;
        document.getElementById('branchName').value = branch.name;
        document.getElementById('branchChannel').value = branch.channel || '';
        document.getElementById('branchRegion').value = branch.region || '';
        document.getElementById('branchStatus').value = branch.status;
        openModal('branchModal');
    }

    function autoGenCode() {
        let maxNum = 0;
        branchesData.forEach(b => {
            const c = b.code.toUpperCase();
            if (c.startsWith('B-')) {
                const numPart = parseInt(c.substring(2), 10);
                if (!isNaN(numPart) && numPart > maxNum) maxNum = numPart;
            } else if (c.startsWith('B')) {
                const numPart = parseInt(c.substring(1), 10);
                if (!isNaN(numPart) && numPart > maxNum) maxNum = numPart;
            }
        });
        const nextNum = maxNum + 1;
        document.getElementById('branchCode').value = 'B-' + String(nextNum).padStart(3, '0');
    }

    async function saveBranch() {
        const actionType = document.getElementById('actionType').value;
        const code = document.getElementById('branchCode').value.trim();
        const oldCode = document.getElementById('oldCode').value.trim();
        const name = document.getElementById('branchName').value.trim();
        const channel = document.getElementById('branchChannel').value.trim();
        const region = document.getElementById('branchRegion').value.trim();
        const status = document.getElementById('branchStatus').value;

        if (!code || !name) {
            return Swal.fire('ข้อมูลไม่ครบ', 'กรุณากรอกรหัสสาขาและชื่อสาขา', 'warning');
        }

        closeModal('branchModal');
        setLoading(true, 'กำลังบันทึกข้อมูล...');

        const backendAction = actionType === 'add' ? 'addBranchAdmin' : 'updateBranchAdmin';

        try {
            const res = await postToSelf(backendAction, {
                code,
                oldCode,
                name,
                channel,
                region,
                status
            });
            if (res.success) {
                Swal.fire({
                    icon: 'success',
                    title: 'สำเร็จ',
                    text: res.message,
                    timer: 1500,
                    showConfirmButton: false
                });
                loadBranches();
            } else {
                setLoading(false);
                Swal.fire('ข้อผิดพลาด', res.message, 'error');
            }
        } catch (err) {
            setLoading(false);
            Swal.fire('ข้อผิดพลาด', err.message, 'error');
        }
    }

    function toggleStatus(code, name, newStatus) {
        Swal.fire({
            title: `ยืนยันการ${newStatus}สาขา?`,
            text: `คุณต้องการ${newStatus}บริการสาขา: ${name} ใช่หรือไม่`,
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: newStatus === 'เปิด' ? '#10b981' : '#ef4444',
            confirmButtonText: `ใช่, ${newStatus}เลย`,
            cancelButtonText: 'ยกเลิก'
        }).then(async (result) => {
            if (result.isConfirmed) {
                setLoading(true, 'กำลังอัปเดตสถานะ...');
                try {
                    const res = await postToSelf('toggleBranchStatusBE', {
                        code,
                        newStatus
                    });
                    if (res.success) {
                        Swal.fire({
                            icon: 'success',
                            title: 'สำเร็จ',
                            text: res.message,
                            timer: 1500,
                            showConfirmButton: false
                        });
                        loadBranches();
                    } else {
                        setLoading(false);
                        Swal.fire('ข้อผิดพลาด', res.message, 'error');
                    }
                } catch (err) {
                    setLoading(false);
                    Swal.fire('ข้อผิดพลาด', err.message, 'error');
                }
            }
        });
    }

    function confirmDelete(code, name) {
        Swal.fire({
            title: 'ยืนยันการลบสาขา?',
            html: `คุณแน่ใจหรือไม่ที่จะลบสาขา <b>${name}</b>?<br><span class="text-sm text-red-500">การกระทำนี้ไม่สามารถย้อนกลับได้</span>`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'ยืนยันลบ',
            cancelButtonText: 'ยกเลิก'
        }).then(async (result) => {
            if (result.isConfirmed) {
                setLoading(true, 'กำลังลบสาขา...');
                try {
                    const res = await postToSelf('deleteBranchAdmin', {
                        code
                    });
                    if (res.success) {
                        Swal.fire({
                            icon: 'success',
                            title: 'ลบสำเร็จ',
                            text: res.message,
                            timer: 1500,
                            showConfirmButton: false
                        });
                        loadBranches();
                    } else {
                        setLoading(false);
                        Swal.fire('ข้อผิดพลาด', res.message, 'error');
                    }
                } catch (err) {
                    setLoading(false);
                    Swal.fire('ข้อผิดพลาด', err.message, 'error');
                }
            }
        });
    }
    </script>
</body>

</html>
