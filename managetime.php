<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API (รับค่า POST จากหน้า managetime.php เอง) =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    // ฟังก์ชันตรวจสอบสิทธิ์แอดมินและดึงสิทธิ์สาขาจากตาราง users
    function getAdminInfo($conn, $userId, $username, $fullName) {
        $stmt = $conn->prepare("SELECT userrole, branches FROM users WHERE user_code = ? OR LOWER(username) = LOWER(?) OR LOWER(full_name) = LOWER(?) LIMIT 1");
        if (!$stmt) return ['isAdmin' => false, 'branches' => [], 'role' => ''];
        $stmt->bind_param("sss", $userId, $username, $fullName);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res->fetch_assoc();
        $stmt->close();

        $role = strtolower(trim((string)($row['userrole'] ?? '')));
        $branchStr = trim((string)($row['branches'] ?? ''));
        $allowedBranches = $branchStr !== '' ? array_map('trim', explode(',', $branchStr)) : [];

        return [
            'isAdmin'  => ($role === 'admin' || $role === 'superadmin'),
            'role'     => $role,
            'branches' => $allowedBranches
        ];
    }

    // ตรวจสอบว่ามีตาราง time_in หรือไม่
    function ensureTimeInTable($conn) {
        $sql = "
            CREATE TABLE IF NOT EXISTS `time_in` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `recorded_at` datetime NOT NULL,
                `work_date` date NOT NULL,
                `work_time` time NOT NULL,
                `user_code` varchar(100) NOT NULL,
                `full_name` varchar(200) NOT NULL,
                `image_url` varchar(255) NOT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ";
        $conn->query($sql);
    }

    $reqUserId   = trim($_POST['userId'] ?? ($_SESSION['userId'] ?? ''));
    $reqUsername = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
    $reqFullName = trim($_POST['name'] ?? ($_SESSION['name'] ?? ''));

    $adminInfo = getAdminInfo($conn, $reqUserId, $reqUsername, $reqFullName);
    if (!$adminInfo['isAdmin']) {
        echo json_encode(['success' => false, 'unauthorized' => true, 'message' => 'ไม่มีสิทธิ์เข้าถึง (เฉพาะผู้ดูแลระบบเท่านั้น)']);
        exit;
    }

    ensureTimeInTable($conn);

    // 1. ดึงข้อมูลสาขาสำหรับ Dropdown + ข้อมูลการเข้างานตามช่วงวันที่และสาขา
    if ($action === 'getTimeInRecords') {
        try {
            $startDate    = trim($_POST['startDate'] ?? '');
            $endDate      = trim($_POST['endDate'] ?? '');
            $branchFilter = trim($_POST['branch'] ?? '');

            // 1.1 ดึงรายชื่อสาขาจากตาราง branches
            $branches  = [];
            $branchMap = [];
            $resBranch = $conn->query("SELECT branch_id, branch_name, status FROM branches ORDER BY branch_id ASC");
            if ($resBranch) {
                while ($b = $resBranch->fetch_assoc()) {
                    $bId     = trim((string)($b['branch_id'] ?? ''));
                    $bName   = trim((string)($b['branch_name'] ?? $bId));
                    $bStatus = trim((string)($b['status'] ?? 'เปิด'));
                    if ($bId === '') continue;

                    $branchMap[$bId] = $bName;

                    // superadmin เห็นทุกสาขา หรือ admin เห็นตามสาขาที่ผูกไว้ (ถ้าไม่ผูกให้เห็นทั้งหมด)
                    if ($adminInfo['role'] === 'superadmin' || empty($adminInfo['branches']) || in_array($bId, $adminInfo['branches'], true)) {
                        $branches[] = [
                            'id'     => $bId,
                            'name'   => $bName,
                            'status' => $bStatus
                        ];
                    }
                }
            }

            // 1.2 ดึงข้อมูลสาขาของพนักงานแต่ละคนจากตาราง users เพื่อใช้จับคู่กับ time_in
            $userBranchesMap = [];
            $resUsers = $conn->query("SELECT user_code, username, full_name, branches FROM users");
            if ($resUsers) {
                while ($u = $resUsers->fetch_assoc()) {
                    $uBranchesStr = trim((string)($u['branches'] ?? ''));
                    $uBranchArr   = $uBranchesStr !== '' ? array_map('trim', explode(',', $uBranchesStr)) : [];

                    $uCode = strtolower(trim((string)($u['user_code'] ?? '')));
                    $uUser = strtolower(trim((string)($u['username'] ?? '')));
                    $uName = strtolower(trim((string)($u['full_name'] ?? '')));

                    if ($uCode !== '') $userBranchesMap[$uCode] = $uBranchArr;
                    if ($uUser !== '') $userBranchesMap[$uUser] = $uBranchArr;
                    if ($uName !== '') $userBranchesMap[$uName] = $uBranchArr;
                }
            }

            // 1.3 Query ข้อมูลจากตาราง time_in ตามช่วงวันที่
            if ($startDate !== '' && $endDate !== '') {
                $stmt = $conn->prepare("SELECT * FROM time_in WHERE work_date BETWEEN ? AND ? ORDER BY work_date DESC, work_time DESC, id DESC");
                $stmt->bind_param("ss", $startDate, $endDate);
            } else {
                $stmt = $conn->prepare("SELECT * FROM time_in ORDER BY work_date DESC, work_time DESC, id DESC LIMIT 500");
            }

            if (!$stmt) throw new Exception($conn->error);
            $stmt->execute();
            $res = $stmt->get_result();

            $records = [];
            while ($row = $res->fetch_assoc()) {
                $userCode = trim((string)($row['user_code'] ?? ''));
                $fullName = trim((string)($row['full_name'] ?? ''));

                // ตรวจสอบสาขาของรายการนี้ (รองรับทั้งกรณี time_in มีคอลัมน์ branch_id หรืออ้างอิงจาก users)
                $rowBranchId = trim((string)($row['branch_id'] ?? ''));
                $empBranches = [];

                if ($rowBranchId !== '') {
                    $empBranches = [$rowBranchId];
                } else {
                    $empBranches = $userBranchesMap[strtolower($userCode)]
                        ?? ($userBranchesMap[strtolower($fullName)] ?? []);
                }

                // กรองสิทธิ์สาขาของแอดมิน
                if ($adminInfo['role'] !== 'superadmin' && !empty($adminInfo['branches']) && !empty($empBranches)) {
                    $intersect = array_intersect($empBranches, $adminInfo['branches']);
                    if (empty($intersect)) continue;
                }

                // กรองตามสาขาที่เลือกจาก Dropdown
                if ($branchFilter !== '') {
                    if (!in_array($branchFilter, $empBranches, true)) {
                        continue;
                    }
                }

                // แปลงรหัสสาขาเป็นชื่อสาขาเพื่อแสดงในตาราง
                $branchNames = [];
                foreach ($empBranches as $bId) {
                    $branchNames[] = $branchMap[$bId] ?? $bId;
                }
                $branchDisplay = !empty($branchNames) ? implode(', ', $branchNames) : '-';

                $workDate = trim((string)($row['work_date'] ?? ''));
                $dateDisplay = $workDate;
                if ($workDate !== '') {
                    $ts = strtotime($workDate);
                    if ($ts !== false) {
                        $dateDisplay = date('d/m/Y', $ts);
                    }
                }

                $records[] = [
                    'id'           => (int)$row['id'],
                    'recorded_at'  => (string)$row['recorded_at'],
                    'work_date'    => $workDate,
                    'date_display' => $dateDisplay,
                    'work_time'    => trim((string)$row['work_time']),
                    'user_code'    => $userCode,
                    'full_name'    => $fullName,
                    'branch_names' => $branchDisplay,
                    'image_url'    => trim((string)$row['image_url'])
                ];
            }
            $stmt->close();

            echo json_encode([
                'success'  => true,
                'data'     => $records,
                'branches' => $branches
            ]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 2. แก้ไขข้อมูลเวลา/วันที่เข้างาน
    if ($action === 'updateTimeInRecord') {
        try {
            $id       = (int)($_POST['id'] ?? 0);
            $workDate = trim($_POST['work_date'] ?? '');
            $workTime = trim($_POST['work_time'] ?? '');

            if ($id <= 0 || $workDate === '' || $workTime === '') {
                throw new Exception("กรุณากรอกวันที่และเวลาให้ครบถ้วน");
            }

            if (strlen($workTime) === 5) {
                $workTime .= ':00';
            }
            $recordedAt = $workDate . ' ' . $workTime;

            $stmt = $conn->prepare("UPDATE time_in SET recorded_at = ?, work_date = ?, work_time = ? WHERE id = ?");
            if (!$stmt) throw new Exception($conn->error);
            $stmt->bind_param("sssi", $recordedAt, $workDate, $workTime, $id);

            if ($stmt->execute()) {
                $stmt->close();
                echo json_encode(['success' => true, 'message' => 'อัปเดตเวลาเข้างานเรียบร้อยแล้ว']);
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

    // 3. ลบข้อมูลการเข้างาน (พร้อมลบไฟล์รูปภาพในโฟลเดอร์)
    if ($action === 'deleteTimeInRecord') {
        try {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception("ไม่พบรหัสข้อมูลที่ต้องการลบ");

            $stmtGet = $conn->prepare("SELECT image_url FROM time_in WHERE id = ? LIMIT 1");
            $stmtGet->bind_param("i", $id);
            $stmtGet->execute();
            $resGet = $stmtGet->get_result();
            $rowImg = $resGet->fetch_assoc();
            $stmtGet->close();

            $stmtDel = $conn->prepare("DELETE FROM time_in WHERE id = ?");
            if (!$stmtDel) throw new Exception($conn->error);
            $stmtDel->bind_param("i", $id);

            if ($stmtDel->execute()) {
                $stmtDel->close();
                if (!empty($rowImg['image_url'])) {
                    $filePath = __DIR__ . '/' . ltrim($rowImg['image_url'], '/');
                    if (is_file($filePath)) {
                        @unlink($filePath);
                    }
                }
                echo json_encode(['success' => true, 'message' => 'ลบข้อมูลเรียบร้อยแล้ว']);
            } else {
                $err = $stmtDel->error;
                $stmtDel->close();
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
    <title>StockFlow - จัดการข้อมูลการเข้าออกการทำงาน (Admin)</title>
    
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
                    fontFamily: { sans: ['Prompt', 'sans-serif'] },
                    colors: { sidebar: '#1E1B3A', primary: '#5B4EFA', bglight: '#F4F6F9' }
                }
            }
        }
    </script>
    <style>
        *, ::before, ::after { box-sizing: border-box; }
        html, body { max-width: 100%; overflow-x: hidden; }
        body { 
            font-family: 'Prompt', sans-serif; 
            background-color: #F4F6F9;
            padding-top: env(safe-area-inset-top);
            padding-bottom: env(safe-area-inset-bottom);
        }
        .content-area::-webkit-scrollbar { width: 6px; height: 6px; }
        .content-area::-webkit-scrollbar-thumb { background-color: #cbd5e1; border-radius: 4px; }
        input[type="date"]::-webkit-calendar-picker-indicator,
        input[type="time"]::-webkit-calendar-picker-indicator { cursor: pointer; opacity: 0.6; transition: 0.2s; }
        input[type="date"]::-webkit-calendar-picker-indicator:hover,
        input[type="time"]::-webkit-calendar-picker-indicator:hover { opacity: 1; }
    </style>
</head>
<body class="flex h-[100dvh] overflow-hidden text-gray-800 relative" onclick="closeDropdownIfClickedOutside(event)">

    <!-- Loading Overlay (บังทั้งหน้าจอรวม Sidebar ระหว่างรอโหลดข้อมูลและไอคอน) -->
    <div id="loadingOverlay" class="fixed inset-0 bg-white/90 z-[60] flex flex-col items-center justify-center p-4 text-center backdrop-blur-sm">
        <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
        </svg>
        <p class="text-gray-600 text-sm sm:text-base font-medium" id="loadingText">กำลังตรวจสอบสิทธิ์และโหลดข้อมูล...</p>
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
                    <a href="dashboard.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-pie-chart-alt-2 text-xl shrink-0'></i>
                        <span class="text-sm font-medium">Dashboard</span>
                    </a>
                    <a href="inventory.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                        <i class='bx bx-cube-alt text-xl shrink-0'></i>
                        <span class="text-sm font-medium">สต๊อกสินค้า (Inventory)</span>
                    </a>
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
                        
                        <a href="managetime.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl bg-primary text-white shadow-lg transition">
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

        <!-- Topbar -->
        <header class="bg-white px-4 sm:px-6 lg:px-8 py-3.5 sm:py-4 flex items-center justify-between border-b border-gray-100 shadow-sm z-20 shrink-0 gap-2">
            <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
                <button aria-label="เปิดเมนู" class="lg:hidden text-gray-600 hover:text-primary p-1 -ml-1 transition flex items-center shrink-0" onclick="toggleSidebar()">
                    <i class='bx bx-menu text-2xl sm:text-3xl'></i>
                </button>
                <h2 class="text-base sm:text-xl lg:text-2xl font-semibold truncate">จัดการข้อมูลการเข้าออกการทำงาน</h2>
            </div>
            
            <div class="flex items-center gap-2 sm:gap-4 shrink-0">
                <div class="text-gray-600 font-medium tracking-wide text-xs sm:text-sm md:text-base font-mono bg-gray-100 px-2.5 sm:px-3.5 py-1.5 rounded-lg" id="currentTime">
                    --:--:--
                </div>
            </div>
        </header>

        <!-- Page Content -->
        <div class="flex-1 p-3 sm:p-6 lg:p-8 content-area overflow-y-auto">

            <!-- Summary Mini Card & Filter Bar -->
            <div class="flex flex-col 2xl:flex-row 2xl:items-center justify-between gap-3 sm:gap-4 mb-4 sm:mb-6">
                <div class="flex items-center gap-3 shrink-0">
                    <div class="bg-white px-4 py-2.5 rounded-xl border border-gray-100 shadow-sm flex items-center gap-3">
                        <div class="w-9 h-9 rounded-lg bg-indigo-50 text-primary flex items-center justify-center text-xl">
                            <i class='bx bx-user-check'></i>
                        </div>
                        <div>
                            <p class="text-[11px] text-gray-400">จำนวนรายการลงเวลา</p>
                            <p class="text-base sm:text-lg font-bold text-gray-800" id="totalRecordsCount">0 รายการ</p>
                        </div>
                    </div>
                </div>

                <!-- Filters -->
                <div class="flex flex-col xl:flex-row items-stretch gap-2.5 sm:gap-3 w-full 2xl:w-auto">
                    <!-- Date Range -->
                    <div class="grid grid-cols-1 sm:grid-cols-[1fr_1fr_auto] items-center gap-2 w-full xl:w-auto bg-white border border-gray-200 p-2 rounded-xl shadow-sm">
                        <div class="flex items-center gap-2 w-full">
                            <span class="text-xs text-gray-500 pl-1.5 shrink-0">ตั้งแต่:</span>
                            <input type="date" id="startDate" class="bg-gray-50 border border-gray-200 text-gray-700 py-1.5 px-2.5 rounded-lg text-base sm:text-sm outline-none w-full focus:border-primary focus:ring-1 focus:ring-primary transition">
                        </div>
                        <div class="flex items-center gap-2 w-full">
                            <span class="text-xs text-gray-500 pl-1.5 shrink-0">ถึง:</span>
                            <input type="date" id="endDate" class="bg-gray-50 border border-gray-200 text-gray-700 py-1.5 px-2.5 rounded-lg text-base sm:text-sm outline-none w-full focus:border-primary focus:ring-1 focus:ring-primary transition">
                        </div>
                        <button onclick="loadTimeInData()" class="bg-primary text-white px-4 py-2 sm:py-1.5 rounded-lg text-sm hover:bg-indigo-700 active:scale-[0.99] transition w-full sm:w-auto font-medium">
                            ค้นหา
                        </button>
                    </div>

                    <div class="flex flex-col sm:flex-row items-stretch gap-2.5 w-full xl:w-auto">
                        <!-- Searchable Dropdown สาขา (ความสูงเท่ากับกล่องวันที่) -->
                        <div class="relative w-full lg:w-60 xl:w-64 shrink-0">
                            <button type="button" id="branchDropdownBtn" onclick="toggleBranchDropdown(event)" class="w-full h-[52px] xl:h-full bg-white border border-gray-200 text-gray-700 px-3.5 rounded-xl focus:ring-primary focus:border-primary shadow-sm flex justify-between items-center text-sm transition disabled:bg-gray-100 disabled:cursor-not-allowed">
                                <span id="selectedBranchText" class="truncate">กำลังโหลด...</span>
                                <i class='bx bx-chevron-down text-lg text-gray-400 shrink-0 ml-2 leading-none'></i>
                            </button>

                            <!-- เมนู Dropdown -->
                            <div id="branchDropdownMenu" class="hidden absolute left-0 sm:left-auto sm:right-0 z-50 w-full mt-1.5 bg-white border border-gray-200 rounded-xl shadow-xl">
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

                        <!-- Search Staff (ความสูงเท่ากับกล่องวันที่) -->
                        <div class="relative w-full sm:flex-1 xl:w-60 shrink-0">
                            <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none">
                                <i class='bx bx-search text-gray-400 text-lg leading-none'></i>
                            </div>
                            <input type="text" id="searchInput" onkeyup="filterTable()" class="block w-full h-[52px] xl:h-full pl-10 pr-3.5 bg-white border border-gray-200 rounded-xl focus:ring-primary focus:border-primary shadow-sm outline-none text-base sm:text-sm" placeholder="ค้นหาชื่อ / รหัสพนักงาน...">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Table Card -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden flex flex-col">
                <div class="p-4 sm:p-6 border-b border-gray-100 flex items-center justify-between gap-2">
                    <div>
                        <h3 class="text-base sm:text-xl font-semibold text-gray-800">ประวัติการลงเวลาเข้ากะ</h3>
                        <p class="text-xs sm:text-sm text-gray-500 mt-0.5">ตรวจสอบรูปถ่ายยืนยันตัวตน แก้ไขเวลา หรือลบรายการ</p>
                    </div>
                    <button onclick="loadTimeInData()" class="text-primary hover:bg-indigo-50 px-3 py-1.5 rounded-lg text-xs sm:text-sm font-medium flex items-center gap-1 transition shrink-0">
                        <i class='bx bx-refresh text-lg'></i> รีเฟรช
                    </button>
                </div>

                <div class="overflow-x-auto w-full min-h-[340px]">
                    <table class="w-full text-left whitespace-nowrap">
                        <thead class="bg-gray-50 text-xs text-gray-500 uppercase border-b border-gray-100">
                            <tr>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">วันที่</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">เวลาเข้างาน</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">รหัสพนักงาน</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">ชื่อ-นามสกุล</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">สาขา</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-center">หลักฐานรูปถ่าย</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-center">จัดการ</th>
                            </tr>
                        </thead>
                        <tbody id="timeInTableBody" class="text-xs sm:text-sm divide-y divide-gray-50">
                            <!-- Rows populated by JS -->
                        </tbody>
                    </table>

                    <!-- Empty State -->
                    <div id="emptyState" class="hidden py-14 px-4 flex flex-col items-center justify-center text-gray-400 text-center">
                        <i class='bx bx-calendar-x text-5xl mb-3 opacity-40'></i>
                        <p class="text-sm sm:text-base">ไม่พบข้อมูลการลงเวลาตามเงื่อนไขที่เลือก</p>
                    </div>
                </div>

                <!-- Pagination Controls -->
                <div class="px-4 sm:px-6 py-3.5 sm:py-4 border-t border-gray-100 flex flex-col sm:flex-row items-center justify-between gap-3 bg-gray-50">
                    <div class="text-xs sm:text-sm text-gray-500 text-center sm:text-left" id="pageInfo">
                        แสดง 0 ถึง 0 จากทั้งหมด 0 รายการ
                    </div>
                    <div class="flex gap-2 w-full sm:w-auto justify-center sm:justify-end">
                        <button onclick="prevPage()" id="prevBtn" class="flex-1 sm:flex-none px-4 py-2 sm:py-1.5 border border-gray-300 bg-white rounded-lg text-xs sm:text-sm text-gray-600 hover:bg-gray-100 disabled:opacity-50 disabled:cursor-not-allowed shadow-sm transition">ก่อนหน้า</button>
                        <button onclick="nextPage()" id="nextBtn" class="flex-1 sm:flex-none px-4 py-2 sm:py-1.5 border border-gray-300 bg-white rounded-lg text-xs sm:text-sm text-gray-600 hover:bg-gray-100 disabled:opacity-50 disabled:cursor-not-allowed shadow-sm transition">ถัดไป</button>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <!-- ================= Modal ดูรูปภาพยืนยันตัวตน ================= -->
    <div id="imageModal" class="hidden fixed inset-0 bg-black/75 z-[70] flex items-center justify-center p-3 sm:p-4 backdrop-blur-sm" onclick="closeImageModal()">
        <div class="bg-white rounded-2xl w-full max-w-md overflow-hidden shadow-2xl" onclick="event.stopPropagation()">
            <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between">
                <div class="min-w-0 pr-2">
                    <h3 class="text-base sm:text-lg font-bold text-gray-800 truncate" id="imgModalName">ชื่อพนักงาน</h3>
                    <p class="text-xs text-gray-500 font-mono" id="imgModalDateTime">วันที่ - เวลา</p>
                </div>
                <button aria-label="ปิดรูปภาพ" onclick="closeImageModal()" class="text-gray-400 hover:text-gray-600 p-1 shrink-0">
                    <i class='bx bx-x text-2xl sm:text-3xl'></i>
                </button>
            </div>
            <div class="bg-[#151a25] flex items-center justify-center max-h-[65dvh] overflow-hidden">
                <img id="imgModalPreview" src="" alt="รูปถ่ายเข้ากะ" class="w-full h-auto max-h-[65dvh] object-contain">
            </div>
            <div class="p-4 bg-gray-50 flex justify-end">
                <button onclick="closeImageModal()" class="w-full sm:w-auto px-5 py-2 bg-primary hover:bg-indigo-700 text-white rounded-xl text-sm font-medium transition">
                    ปิดหน้าต่าง
                </button>
            </div>
        </div>
    </div>

    <!-- ================= Modal แก้ไขวันที่/เวลาเข้างาน ================= -->
    <div id="editTimeModal" class="hidden fixed inset-0 bg-black/50 z-[70] flex items-center justify-center p-3 sm:p-4 backdrop-blur-sm">
        <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-md shadow-2xl relative">
            <button type="button" aria-label="ปิดหน้าต่าง" onclick="closeEditModal()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600 p-1">
                <i class='bx bx-x text-2xl sm:text-3xl'></i>
            </button>
            <h3 class="text-lg sm:text-xl font-bold text-gray-800 mb-1 flex items-center gap-2 pr-8">
                <i class='bx bx-edit text-primary'></i> แก้ไขเวลาเข้างาน
            </h3>
            <p class="text-xs sm:text-sm text-gray-500 mb-5" id="editModalStaffInfo">-</p>

            <form id="editTimeForm" class="space-y-4">
                <input type="hidden" id="editRecordId">
                <div>
                    <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">วันที่เข้างาน *</label>
                    <input type="date" id="editWorkDate" required class="w-full border border-gray-300 rounded-xl p-2.5 text-base sm:text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                </div>
                <div>
                    <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">เวลาเข้างาน *</label>
                    <input type="time" step="1" id="editWorkTime" required class="w-full border border-gray-300 rounded-xl p-2.5 text-base sm:text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                </div>

                <div class="pt-3 flex flex-col-reverse sm:flex-row justify-end gap-2.5">
                    <button type="button" onclick="closeEditModal()" class="w-full sm:w-auto px-5 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl text-sm font-medium transition">ยกเลิก</button>
                    <button type="submit" class="w-full sm:w-auto px-5 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-xl text-sm font-medium transition shadow-md">บันทึกการแก้ไข</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        let currentUserSession = null;
        let allRecords = [];
        let filteredRecords = [];
        let branchListArray = [];
        let currentSelectedBranch = '';
        let currentPage = 1;
        const rowsPerPage = 10;
        let isBranchInitialized = false;

        async function postToSelf(action, params = {}) {
            const formData = new URLSearchParams();
            formData.append('action', action);
            formData.append('userId', currentUserSession?.userId || '');
            formData.append('username', currentUserSession?.username || '');
            formData.append('name', currentUserSession?.name || '');

            for (const key in params) {
                formData.append(key, typeof params[key] === 'object' ? JSON.stringify(params[key]) : params[key]);
            }

            const response = await fetch('managetime.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData
            });

            if (!response.ok) {
                throw new Error(`HTTP error! status: ${response.status}`);
            }
            return await response.json();
        }

        function showLoading(show, text = 'กำลังโหลดข้อมูล...') {
            const overlay = document.getElementById('loadingOverlay');
            const textEl  = document.getElementById('loadingText');
            if (textEl) textEl.innerText = text;
            if (show) {
                overlay.classList.remove('hidden');
                overlay.classList.add('flex');
            } else {
                overlay.classList.add('hidden');
                overlay.classList.remove('flex');
            }
        }

        function logout() {
            localStorage.removeItem('clinicSession');
            window.location.href = "index.php";
        }

        function checkAdminSession() {
            const sessionStr = localStorage.getItem('clinicSession');
            if (!sessionStr) {
                showLoading(false);
                Swal.fire({
                    icon: 'warning',
                    title: 'กรุณาเข้าสู่ระบบ',
                    text: 'คุณต้องเข้าสู่ระบบก่อนใช้งานหน้านี้',
                    confirmButtonText: 'ไปหน้าเข้าสู่ระบบ',
                    confirmButtonColor: '#5B4EFA',
                    allowOutsideClick: false
                }).then(() => { window.location.href = "index.php"; });
                return false;
            }

            try {
                const session = JSON.parse(sessionStr);
                const now = new Date().getTime();

                if (now > session.expiry) {
                    localStorage.removeItem('clinicSession');
                    showLoading(false);
                    Swal.fire({
                        icon: 'info',
                        title: 'เซสชั่นหมดอายุ',
                        text: 'กรุณาเข้าสู่ระบบใหม่อีกครั้ง',
                        confirmButtonText: 'ไปหน้าเข้าสู่ระบบ',
                        confirmButtonColor: '#5B4EFA',
                        allowOutsideClick: false
                    }).then(() => { window.location.href = "index.php"; });
                    return false;
                }

                currentUserSession = session.user;
                const role = (currentUserSession.role || '').toLowerCase();

                if (role !== 'admin' && role !== 'superadmin') {
                    showLoading(false);
                    Swal.fire({
                        icon: 'error',
                        title: 'ไม่มีสิทธิ์เข้าถึง',
                        text: 'หน้านี้สำหรับผู้ดูแลระบบ (Admin) เท่านั้น',
                        confirmButtonText: 'กลับหน้าหลัก',
                        confirmButtonColor: '#5B4EFA',
                        allowOutsideClick: false
                    }).then(() => { window.location.href = "POS.php"; });
                    return false;
                }

                document.getElementById('staffNameDisplay').innerText = currentUserSession.name || '-';
                document.getElementById('staffRoleDisplay').innerText = role.toUpperCase();

                const adminMenu = document.getElementById('adminSidebarMenu');
                if (adminMenu) {
                    adminMenu.classList.remove('hidden');
                    adminMenu.classList.add('flex');
                }
                return true;
            } catch (e) {
                localStorage.removeItem('clinicSession');
                window.location.href = "index.php";
                return false;
            }
        }

        function toggleSidebar() {
            document.getElementById('sidebar').classList.toggle('-translate-x-full');
            document.getElementById('sidebarOverlay').classList.toggle('hidden');
        }

        function updateClock() {
            const el = document.getElementById('currentTime');
            if (el) el.innerText = new Date().toLocaleTimeString('th-TH');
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
            document.getElementById('selectedBranchText').innerText = (branchId === '') ? 'ทั้งหมด (ทุกสาขา)' : branchName;
            document.getElementById('branchDropdownMenu').classList.add('hidden');
            document.getElementById('branchSearchInput').value = '';

            renderBranchDropdownList();
            loadTimeInData();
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
            if (!checkAdminSession()) return;

            const today = new Date();
            const firstDay = new Date(today.getFullYear(), today.getMonth(), 1);
            document.getElementById('startDate').value = firstDay.toLocaleDateString('en-CA');
            document.getElementById('endDate').value = today.toLocaleDateString('en-CA');

            setInterval(checkAdminSession, 60000);
            loadTimeInData();
        });

        function populateBranchDropdown(branches) {
            const btn = document.getElementById('branchDropdownBtn');
            const textEl = document.getElementById('selectedBranchText');
            const prevVal = isBranchInitialized ? currentSelectedBranch : '';
            branchListArray = [];

            if (branches && branches.length > 1) {
                branchListArray.push({ id: '', name: 'ทั้งหมด', status: 'เปิด' });
                if (prevVal !== '' && branches.some(b => b.id === prevVal)) {
                    const found = branches.find(b => b.id === prevVal);
                    currentSelectedBranch = prevVal;
                    textEl.innerText = found ? found.name : prevVal;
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
                textEl.innerText = 'ไม่มีข้อมูลสาขา';
                btn.disabled = true;
            }

            renderBranchDropdownList();
            isBranchInitialized = true;
        }

        async function loadTimeInData() {
            const startDate = document.getElementById('startDate').value;
            const endDate   = document.getElementById('endDate').value;
            const branch    = isBranchInitialized ? currentSelectedBranch : '';

            showLoading(true, 'กำลังโหลดข้อมูลการลงเวลา...');
            try {
                const res = await postToSelf('getTimeInRecords', { startDate, endDate, branch });

                // รอให้ฟอนต์และไอคอน Boxicons โหลดเสร็จก่อนปิดหน้า Loading
                await document.fonts.ready;

                showLoading(false);

                if (res.unauthorized) {
                    Swal.fire({
                        icon: 'error',
                        title: 'ไม่มีสิทธิ์เข้าถึง',
                        text: res.message,
                        confirmButtonColor: '#5B4EFA'
                    }).then(() => { window.location.href = "POS.php"; });
                    return;
                }

                if (res.success) {
                    if (res.branches) {
                        populateBranchDropdown(res.branches);
                    }
                    allRecords = res.data || [];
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

        function filterTable() {
            const keyword = document.getElementById('searchInput').value.toLowerCase().trim();
            filteredRecords = allRecords.filter(r => {
                return r.full_name.toLowerCase().includes(keyword) ||
                       r.user_code.toLowerCase().includes(keyword) ||
                       r.date_display.includes(keyword) ||
                       (r.branch_names && r.branch_names.toLowerCase().includes(keyword));
            });

            document.getElementById('totalRecordsCount').innerText = `${filteredRecords.length.toLocaleString()} รายการ`;
            currentPage = 1;
            renderTableWithPagination();
        }

        function renderTableWithPagination() {
            const start = (currentPage - 1) * rowsPerPage;
            const end   = start + rowsPerPage;
            const pageData = filteredRecords.slice(start, end);

            renderTable(pageData);
            renderPaginationControls();
        }

        function renderPaginationControls() {
            const totalItems = filteredRecords.length;
            const totalPages = Math.ceil(totalItems / rowsPerPage);
            const startItem  = totalItems === 0 ? 0 : ((currentPage - 1) * rowsPerPage) + 1;
            const endItem    = Math.min(currentPage * rowsPerPage, totalItems);

            document.getElementById('pageInfo').innerText = `แสดง ${startItem} ถึง ${endItem} จากทั้งหมด ${totalItems} รายการ`;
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
            const totalPages = Math.ceil(filteredRecords.length / rowsPerPage);
            if (currentPage < totalPages) {
                currentPage++;
                renderTableWithPagination();
            }
        }

        function renderTable(data) {
            const tbody = document.getElementById('timeInTableBody');
            const emptyState = document.getElementById('emptyState');
            tbody.innerHTML = '';

            if (!data || data.length === 0) {
                emptyState.classList.remove('hidden');
                emptyState.classList.add('flex');
                return;
            }

            emptyState.classList.add('hidden');
            emptyState.classList.remove('flex');

            data.forEach(item => {
                const initial = item.full_name ? item.full_name.charAt(0) : '?';
                const tr = document.createElement('tr');
                tr.className = "hover:bg-gray-50 transition-colors duration-150";

                const photoBtn = item.image_url
                    ? `<button onclick="openImageModal(${item.id})" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-indigo-50 text-primary hover:bg-indigo-100 text-xs font-medium transition">
                           <i class='bx bx-image text-base'></i> ดูรูปถ่าย
                       </button>`
                    : `<span class="text-gray-400 text-xs">ไม่มีรูปภาพ</span>`;

                tr.innerHTML = `
                    <td class="py-3.5 px-4 sm:px-6 text-gray-700 font-medium">${item.date_display}</td>
                    <td class="py-3.5 px-4 sm:px-6 font-mono font-semibold text-primary">${item.work_time}</td>
                    <td class="py-3.5 px-4 sm:px-6 font-mono text-xs text-gray-500">${item.user_code}</td>
                    <td class="py-3.5 px-4 sm:px-6 font-medium text-gray-800">
                        <div class="flex items-center gap-2.5">
                            <div class="w-7 h-7 rounded-full bg-indigo-100 text-indigo-700 flex items-center justify-center text-xs font-bold shrink-0">${initial}</div>
                            <span>${item.full_name}</span>
                        </div>
                    </td>
                    <td class="py-3.5 px-4 sm:px-6 text-gray-600 text-xs sm:text-sm">${item.branch_names || '-'}</td>
                    <td class="py-3.5 px-4 sm:px-6 text-center">${photoBtn}</td>
                    <td class="py-3.5 px-4 sm:px-6 text-center">
                        <div class="flex items-center justify-center gap-1.5">
                            <button onclick="openEditModal(${item.id})" class="text-blue-500 hover:text-blue-700 bg-blue-50 px-2.5 py-1.5 rounded-lg transition" title="แก้ไขเวลา">
                                <i class='bx bx-edit text-lg'></i>
                            </button>
                            <button onclick="deleteRecord(${item.id})" class="text-red-500 hover:text-red-700 bg-red-50 px-2.5 py-1.5 rounded-lg transition" title="ลบรายการ">
                                <i class='bx bx-trash text-lg'></i>
                            </button>
                        </div>
                    </td>
                `;
                tbody.appendChild(tr);
            });
        }

        // ================= ดูรูปภาพ =================
        function openImageModal(id) {
            const item = allRecords.find(r => r.id === id);
            if (!item || !item.image_url) return;

            document.getElementById('imgModalName').innerText = `${item.full_name} (${item.user_code})`;
            document.getElementById('imgModalDateTime').innerText = `วันที่ ${item.date_display} เวลา ${item.work_time}`;
            document.getElementById('imgModalPreview').src = item.image_url;

            const modal = document.getElementById('imageModal');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        }

        function closeImageModal() {
            const modal = document.getElementById('imageModal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.getElementById('imgModalPreview').src = '';
        }

        // ================= แก้ไขข้อมูลเวลา =================
        function openEditModal(id) {
            const item = allRecords.find(r => r.id === id);
            if (!item) return;

            document.getElementById('editRecordId').value = item.id;
            document.getElementById('editModalStaffInfo').innerText = `พนักงาน: ${item.full_name} (${item.user_code})`;
            document.getElementById('editWorkDate').value = item.work_date;
            document.getElementById('editWorkTime').value = item.work_time;

            const modal = document.getElementById('editTimeModal');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        }

        function closeEditModal() {
            const modal = document.getElementById('editTimeModal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        document.getElementById('editTimeForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const id       = document.getElementById('editRecordId').value;
            const workDate = document.getElementById('editWorkDate').value;
            const workTime = document.getElementById('editWorkTime').value;

            closeEditModal();
            showLoading(true, 'กำลังบันทึกการแก้ไข...');

            try {
                const res = await postToSelf('updateTimeInRecord', {
                    id,
                    work_date: workDate,
                    work_time: workTime
                });

                if (res.success) {
                    Swal.fire({ icon: 'success', title: 'สำเร็จ', text: res.message, timer: 1400, showConfirmButton: false });
                    loadTimeInData();
                } else {
                    showLoading(false);
                    Swal.fire({ icon: 'error', title: 'ข้อผิดพลาด', text: res.message, confirmButtonColor: '#5B4EFA' });
                }
            } catch (err) {
                showLoading(false);
                Swal.fire({ icon: 'error', title: 'ข้อผิดพลาด', text: err.message, confirmButtonColor: '#5B4EFA' });
            }
        });

        // ================= ลบข้อมูล =================
        function deleteRecord(id) {
            const item = allRecords.find(r => r.id === id);
            if (!item) return;

            Swal.fire({
                title: 'ยืนยันการลบข้อมูล?',
                text: `ต้องการลบเวลาเข้างานของ ${item.full_name} (${item.date_display} ${item.work_time}) ใช่หรือไม่?`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#9ca3af',
                confirmButtonText: 'ใช่, ลบเลย',
                cancelButtonText: 'ยกเลิก'
            }).then(async (result) => {
                if (result.isConfirmed) {
                    showLoading(true, 'กำลังลบข้อมูล...');
                    try {
                        const res = await postToSelf('deleteTimeInRecord', { id });
                        if (res.success) {
                            Swal.fire({ icon: 'success', title: 'ลบสำเร็จ', text: res.message, timer: 1400, showConfirmButton: false });
                            loadTimeInData();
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
    </script>
</body>
</html>