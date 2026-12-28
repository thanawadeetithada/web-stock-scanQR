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
        $stmt = $conn->prepare("SELECT userrole, branches, full_name, username FROM users WHERE user_code = ? OR LOWER(username) = LOWER(?) OR LOWER(full_name) = LOWER(?) LIMIT 1");
        if (!$stmt) return ['isAdmin' => false, 'branches' => [], 'role' => '', 'name' => ''];
        $stmt->bind_param("sss", $userId, $username, $fullName);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res->fetch_assoc();
        $stmt->close();

        $role = strtolower(trim((string)($row['userrole'] ?? '')));
        $branchStr = trim((string)($row['branches'] ?? ''));
        $allowedBranches = $branchStr !== '' ? array_map('trim', explode(',', $branchStr)) : [];
        $adminName = trim((string)($row['full_name'] ?? '')) ?: trim((string)($row['username'] ?? $fullName));

        return [
            'isAdmin'  => ($role === 'admin' || $role === 'superadmin'),
            'role'     => $role,
            'branches' => $allowedBranches,
            'name'     => $adminName
        ];
    }

    // ตรวจสอบตาราง time_in และเพิ่มคอลัมน์ branch_id / log_type / user_record อัตโนมัติถ้ายังไม่มี
    function ensureTimeInTable($conn) {
        $sql = "
            CREATE TABLE IF NOT EXISTS `time_in` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `recorded_at` datetime NOT NULL,
                `work_date` date NOT NULL,
                `work_time` time NOT NULL,
                `user_code` varchar(100) NOT NULL,
                `full_name` varchar(200) NOT NULL,
                `branch_id` varchar(100) DEFAULT NULL,
                `log_type` varchar(20) NOT NULL DEFAULT 'เข้างาน',
                `image_url` varchar(255) NOT NULL DEFAULT '',
                `user_record` varchar(150) DEFAULT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ";
        $conn->query($sql);

        $colBranch = $conn->query("SHOW COLUMNS FROM `time_in` LIKE 'branch_id'");
        if ($colBranch && $colBranch->num_rows === 0) {
            $conn->query("ALTER TABLE `time_in` ADD COLUMN `branch_id` varchar(100) DEFAULT NULL AFTER `full_name`");
        }

        $colType = $conn->query("SHOW COLUMNS FROM `time_in` LIKE 'log_type'");
        if ($colType && $colType->num_rows === 0) {
            $conn->query("ALTER TABLE `time_in` ADD COLUMN `log_type` varchar(20) NOT NULL DEFAULT 'เข้างาน' AFTER `branch_id`");
        }

        $colRecorder = $conn->query("SHOW COLUMNS FROM `time_in` LIKE 'user_record'");
        if ($colRecorder && $colRecorder->num_rows === 0) {
            $conn->query("ALTER TABLE `time_in` ADD COLUMN `user_record` varchar(150) DEFAULT NULL AFTER `image_url`");
        }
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

    // 1. ดึงข้อมูลสาขา + รายชื่อพนักงาน + ข้อมูลการเข้า-ออกงาน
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

                    if ($adminInfo['role'] === 'superadmin' || empty($adminInfo['branches']) || in_array($bId, $adminInfo['branches'], true)) {
                        $branches[] = [
                            'id'     => $bId,
                            'name'   => $bName,
                            'status' => $bStatus
                        ];
                    }
                }
            }

            // 1.2 ดึงข้อมูลพนักงานจากตาราง users
            $userBranchesMap = [];
            $usersList       = [];
            $resUsers = $conn->query("SELECT user_code, username, full_name, branches, status_user FROM users ORDER BY full_name ASC");
            if ($resUsers) {
                while ($u = $resUsers->fetch_assoc()) {
                    $uBranchesStr = trim((string)($u['branches'] ?? ''));
                    $uBranchArr   = $uBranchesStr !== '' ? array_map('trim', explode(',', $uBranchesStr)) : [];

                    $uCodeRaw = trim((string)($u['user_code'] ?? ''));
                    $uUserRaw = trim((string)($u['username'] ?? ''));
                    $uNameRaw = trim((string)($u['full_name'] ?? '')) ?: $uUserRaw;

                    if ($uCodeRaw !== '') $userBranchesMap[strtolower($uCodeRaw)] = $uBranchArr;
                    if ($uUserRaw !== '') $userBranchesMap[strtolower($uUserRaw)] = $uBranchArr;
                    if ($uNameRaw !== '') $userBranchesMap[strtolower($uNameRaw)] = $uBranchArr;

                    if (strtolower(trim((string)($u['status_user'] ?? ''))) === 'approved' && $uCodeRaw !== '') {
                        $usersList[] = [
                            'user_code' => $uCodeRaw,
                            'full_name' => $uNameRaw,
                            'branches'  => $uBranchArr
                        ];
                    }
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

                $logType = trim((string)($row['log_type'] ?? 'เข้างาน')) ?: 'เข้างาน';

                $records[] = [
                    'id'           => (int)$row['id'],
                    'recorded_at'  => (string)$row['recorded_at'],
                    'work_date'    => $workDate,
                    'date_display' => $dateDisplay,
                    'work_time'    => trim((string)$row['work_time']),
                    'user_code'    => $userCode,
                    'full_name'    => $fullName,
                    'branch_id'    => $rowBranchId,
                    'branch_names' => $branchDisplay,
                    'log_type'     => $logType,
                    'image_url'    => trim((string)($row['image_url'] ?? '')),
                    'user_record'  => trim((string)($row['user_record'] ?? ''))
                ];
            }
            $stmt->close();

            echo json_encode([
                'success'  => true,
                'data'     => $records,
                'branches' => $branches,
                'users'    => $usersList
            ]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 2. เพิ่มข้อมูลเวลาเข้า-ออกงานโดย Admin (รองรับถ่ายรูปหรือไม่ถ่ายก็ได้ + บันทึก user_record)
    if ($action === 'addTimeInRecord') {
        try {
            $userCode    = trim($_POST['user_code'] ?? '');
            $branchId    = trim($_POST['branch_id'] ?? '');
            $logType     = trim($_POST['log_type'] ?? 'เข้างาน');
            $workDate    = trim($_POST['work_date'] ?? '');
            $workTime    = trim($_POST['work_time'] ?? '');
            $base64Image = trim($_POST['base64'] ?? '');

            if ($userCode === '' || $branchId === '' || $workDate === '' || $workTime === '') {
                throw new Exception("กรุณากรอกข้อมูลพนักงาน สาขา วันที่ และเวลาให้ครบถ้วน");
            }

            if (!in_array($logType, ['เข้างาน', 'ออกงาน'], true)) {
                $logType = 'เข้างาน';
            }

            if (strlen($workTime) === 5) {
                $workTime .= ':00';
            }
            $recordedAt = $workDate . ' ' . $workTime;

            // ดึงชื่อ-นามสกุลจริงจากตาราง users
            $stmtU = $conn->prepare("SELECT full_name, username FROM users WHERE user_code = ? LIMIT 1");
            $stmtU->bind_param("s", $userCode);
            $stmtU->execute();
            $uRow = $stmtU->get_result()->fetch_assoc();
            $stmtU->close();

            if (!$uRow) {
                throw new Exception("ไม่พบข้อมูลพนักงานในระบบ");
            }
            $fullName = trim((string)($uRow['full_name'] ?? '')) ?: trim((string)($uRow['username'] ?? $userCode));

            // จัดการรูปภาพ (ถ้าแอดมินถ่ายรูปแนบมา)
            $relativeUrl = '';
            if ($base64Image !== '') {
                $uploadDir = __DIR__ . '/uploads/timein/';
                if (!is_dir($uploadDir)) {
                    if (!mkdir($uploadDir, 0755, true)) {
                        throw new Exception("ไม่สามารถสร้างโฟลเดอร์เก็บรูปภาพได้");
                    }
                }
                $binaryData = base64_decode($base64Image);
                if ($binaryData === false) {
                    throw new Exception("ข้อมูลรูปภาพไม่ถูกต้อง");
                }
                $safeUserCode   = preg_replace('/[^a-zA-Z0-9_-]/', '', $userCode ?: 'USR');
                $finalFileName  = 'TimeIn_' . $safeUserCode . '_' . date('Ymd_His') . '_' . mt_rand(100, 999) . '.jpg';
                $targetFilePath = $uploadDir . $finalFileName;

                if (file_put_contents($targetFilePath, $binaryData) === false) {
                    throw new Exception("ไม่สามารถบันทึกรูปภาพลงเซิร์ฟเวอร์ได้");
                }
                $relativeUrl = 'uploads/timein/' . $finalFileName;
            }

            $userRecord = $adminInfo['name'] ?: ($reqFullName ?: $reqUsername);

            $stmt = $conn->prepare("
                INSERT INTO time_in (recorded_at, work_date, work_time, user_code, full_name, branch_id, log_type, image_url, user_record)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            if (!$stmt) throw new Exception($conn->error);
            $stmt->bind_param("sssssssss", $recordedAt, $workDate, $workTime, $userCode, $fullName, $branchId, $logType, $relativeUrl, $userRecord);

            if ($stmt->execute()) {
                $stmt->close();
                echo json_encode(['success' => true, 'message' => "บันทึกเวลา{$logType}ของ {$fullName} เรียบร้อยแล้ว"]);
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

    // 3. แก้ไขข้อมูลเวลา/วันที่/สาขา/ประเภท
    if ($action === 'updateTimeInRecord') {
        try {
            $id       = (int)($_POST['id'] ?? 0);
            $branchId = trim($_POST['branch_id'] ?? '');
            $logType  = trim($_POST['log_type'] ?? 'เข้างาน');
            $workDate = trim($_POST['work_date'] ?? '');
            $workTime = trim($_POST['work_time'] ?? '');

            if ($id <= 0 || $workDate === '' || $workTime === '') {
                throw new Exception("กรุณากรอกวันที่และเวลาให้ครบถ้วน");
            }

            if (!in_array($logType, ['เข้างาน', 'ออกงาน'], true)) {
                $logType = 'เข้างาน';
            }

            if (strlen($workTime) === 5) {
                $workTime .= ':00';
            }
            $recordedAt = $workDate . ' ' . $workTime;
            $saveBranch = $branchId !== '' ? $branchId : null;

            $stmt = $conn->prepare("UPDATE time_in SET recorded_at = ?, work_date = ?, work_time = ?, branch_id = ?, log_type = ? WHERE id = ?");
            if (!$stmt) throw new Exception($conn->error);
            $stmt->bind_param("sssssi", $recordedAt, $workDate, $workTime, $saveBranch, $logType, $id);

            if ($stmt->execute()) {
                $stmt->close();
                echo json_encode(['success' => true, 'message' => 'อัปเดตข้อมูลเวลาเรียบร้อยแล้ว']);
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

    // 4. ลบข้อมูลการเข้างาน (พร้อมลบไฟล์รูปภาพในโฟลเดอร์)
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
        input[type="date"]::-webkit-calendar-picker-indicator,
        input[type="time"]::-webkit-calendar-picker-indicator { cursor: pointer; opacity: 0.6; transition: 0.2s; }
        input[type="date"]::-webkit-calendar-picker-indicator:hover,
        input[type="time"]::-webkit-calendar-picker-indicator:hover { opacity: 1; }
    </style>
</head>
<body class="flex h-[100dvh] overflow-hidden text-gray-800 relative" onclick="closeDropdownIfClickedOutside(event)">

    <!-- Loading Overlay -->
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
                        <!-- Searchable Dropdown สาขา -->
                        <div class="relative w-full lg:w-60 xl:w-64 shrink-0">
                            <button type="button" id="branchDropdownBtn" onclick="toggleBranchDropdown(event)" class="w-full h-[52px] xl:h-full bg-white border border-gray-200 text-gray-700 px-3.5 rounded-xl focus:ring-primary focus:border-primary shadow-sm flex justify-between items-center text-sm transition disabled:bg-gray-100 disabled:cursor-not-allowed">
                                <span id="selectedBranchText" class="truncate">กำลังโหลด...</span>
                                <i class='bx bx-chevron-down text-lg text-gray-400 shrink-0 ml-2 leading-none'></i>
                            </button>

                            <div id="branchDropdownMenu" class="hidden absolute left-0 sm:left-auto sm:right-0 z-50 w-full mt-1.5 bg-white border border-gray-200 rounded-xl shadow-xl">
                                <div class="p-2 border-b border-gray-100">
                                    <div class="relative">
                                        <i class='bx bx-search absolute left-3 top-2.5 text-gray-400'></i>
                                        <input type="text" id="branchSearchInput" onkeyup="filterBranches()" class="w-full pl-9 pr-3 py-1.5 border border-gray-300 rounded-lg text-base sm:text-sm focus:outline-none focus:ring-1 focus:ring-primary" placeholder="ค้นหาสาขา...">
                                    </div>
                                </div>
                                <ul id="branchList" class="max-h-52 overflow-y-auto py-1"></ul>
                            </div>
                        </div>

                        <!-- Search Staff -->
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
                <div class="p-4 sm:p-6 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div>
                        <h3 class="text-base sm:text-xl font-semibold text-gray-800">ประวัติการลงเวลาเข้า-ออกกะ</h3>
                        <p class="text-xs sm:text-sm text-gray-500 mt-0.5">ตรวจสอบรูปถ่าย เพิ่มเวลาเข้า-ออก แก้ไข หรือลบรายการ</p>
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                        <button onclick="openAddModal()" class="flex-1 sm:flex-none bg-primary hover:bg-indigo-700 text-white px-4 py-2 rounded-xl text-xs sm:text-sm font-medium flex items-center justify-center gap-1.5 shadow-sm transition">
                            <i class='bx bx-plus-circle text-lg'></i> เพิ่มเวลาเข้า-ออก
                        </button>
                        <button onclick="loadTimeInData()" class="text-primary hover:bg-indigo-50 px-3 py-2 rounded-xl text-xs sm:text-sm font-medium flex items-center gap-1 transition shrink-0">
                            <i class='bx bx-refresh text-lg'></i> รีเฟรช
                        </button>
                    </div>
                </div>

                <div class="overflow-x-auto w-full min-h-[340px]">
                    <table class="w-full text-left whitespace-nowrap">
                        <thead class="bg-gray-50 text-xs text-gray-500 uppercase border-b border-gray-100">
                            <tr>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">วันที่</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">เวลา</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-center">ประเภท</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">รหัสพนักงาน</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">ชื่อ-นามสกุล</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">สาขา</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider">ผู้บันทึก</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-center">หลักฐานรูปถ่าย</th>
                                <th class="py-3.5 px-4 sm:px-6 font-medium tracking-wider text-center">จัดการ</th>
                            </tr>
                        </thead>
                        <tbody id="timeInTableBody" class="text-xs sm:text-sm divide-y divide-gray-50"></tbody>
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

    <!-- ================= Modal เพิ่มเวลาเข้า-ออกงาน (Admin) ================= -->
    <div id="addTimeModal" class="hidden fixed inset-0 bg-black/50 z-[70] flex items-center justify-center p-3 sm:p-4 backdrop-blur-sm">
        <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-md shadow-2xl relative max-h-[90dvh] overflow-y-auto">
            <button type="button" aria-label="ปิดหน้าต่าง" onclick="closeAddModal()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600 p-1">
                <i class='bx bx-x text-2xl sm:text-3xl'></i>
            </button>
            <h3 class="text-lg sm:text-xl font-bold text-gray-800 mb-1 flex items-center gap-2 pr-8">
                <i class='bx bx-plus-circle text-primary'></i> เพิ่มเวลาเข้า-ออกงาน
            </h3>
            <p class="text-xs sm:text-sm text-gray-500 mb-5">สามารถเลือกสาขา วัน เวลา และถ่ายรูปแนบได้ (ไม่บังคับถ่ายรูป)</p>

            <form id="addTimeForm" class="space-y-4">
                <!-- Searchable Dropdown พนักงาน -->
                <div>
                    <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">พนักงาน (User) *</label>
                    <input type="hidden" id="addUserCode" required>
                    <div class="relative w-full">
                        <button type="button" id="addUserDropdownBtn" onclick="toggleAddUserDropdown(event)" class="w-full bg-white border border-gray-300 text-gray-700 px-3.5 py-2.5 rounded-xl focus:ring-2 focus:ring-primary/20 focus:border-primary shadow-sm flex justify-between items-center text-base sm:text-sm transition">
                            <span id="selectedAddUserText" class="truncate">เลือกพนักงาน...</span>
                            <i class='bx bx-chevron-down text-lg text-gray-400 shrink-0 ml-2 leading-none'></i>
                        </button>

                        <div id="addUserDropdownMenu" class="hidden absolute left-0 right-0 z-50 w-full mt-1.5 bg-white border border-gray-200 rounded-xl shadow-xl">
                            <div class="p-2 border-b border-gray-100">
                                <div class="relative">
                                    <i class='bx bx-search absolute left-3 top-2.5 text-gray-400'></i>
                                    <input type="text" id="addUserSearchInput" onkeyup="filterAddUsers()" class="w-full pl-9 pr-3 py-1.5 border border-gray-300 rounded-lg text-base sm:text-sm focus:outline-none focus:ring-1 focus:ring-primary" placeholder="ค้นหาชื่อ หรือ รหัสพนักงาน...">
                                </div>
                            </div>
                            <ul id="addUserList" class="max-h-52 overflow-y-auto py-1"></ul>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">สาขาที่ปฏิบัติงาน *</label>
                    <select id="addBranchId" required class="w-full border border-gray-300 rounded-xl p-2.5 text-base sm:text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20 bg-white"></select>
                </div>
                <div>
                    <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">ประเภทการลงเวลา *</label>
                    <select id="addLogType" required class="w-full border border-gray-300 rounded-xl p-2.5 text-base sm:text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20 bg-white">
                        <option value="เข้างาน">เข้างาน</option>
                        <option value="ออกงาน">ออกงาน</option>
                    </select>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">วันที่ *</label>
                        <input type="date" id="addWorkDate" required class="w-full border border-gray-300 rounded-xl p-2.5 text-base sm:text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                    </div>
                    <div>
                        <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">เวลา *</label>
                        <input type="time" step="1" id="addWorkTime" required class="w-full border border-gray-300 rounded-xl p-2.5 text-base sm:text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                    </div>
                </div>

                <!-- ส่วนถ่ายรูป (ไม่บังคับ) -->
                <div>
                    <div class="flex items-center justify-between mb-1.5">
                        <label class="block text-xs sm:text-sm font-medium text-gray-700">ถ่ายรูปหลักฐาน <span class="text-xs font-normal text-gray-400">(ไม่บังคับ)</span></label>
                        <button type="button" id="addClearPhotoBtn" onclick="clearAddPhoto()" class="hidden text-xs text-red-500 hover:underline">ลบรูปภาพ</button>
                    </div>
                    <canvas id="addSnapshotCanvas" class="hidden"></canvas>
                    <div class="bg-[#151a25] rounded-xl h-44 flex flex-col items-center justify-center text-gray-400 mb-2 relative overflow-hidden">
                        <div id="addCameraPlaceholder" class="flex flex-col items-center justify-center p-3 text-center">
                            <i class='bx bx-camera text-3xl mb-1 opacity-70'></i>
                            <span class="text-xs">ยังไม่ได้ถ่ายรูป (สามารถบันทึกได้ทันที)</span>
                        </div>
                        <video id="addLiveVideo" autoplay playsinline muted class="w-full h-full object-cover hidden absolute inset-0 bg-[#151a25]"></video>
                        <button type="button" id="addSwitchCameraBtn" onclick="switchAddCamera()" title="สลับกล้อง" class="hidden absolute top-2.5 right-2.5 z-10 bg-black/60 hover:bg-black/80 text-white w-8 h-8 rounded-full flex items-center justify-center backdrop-blur-sm transition">
                            <i class='bx bx-refresh text-lg'></i>
                        </button>
                        <img id="addPhotoPreview" alt="ภาพถ่าย" class="w-full h-full object-cover hidden absolute inset-0 bg-[#151a25]">
                    </div>
                    <button type="button" id="addTakePhotoBtn" onclick="handleAddCameraBtn()" class="w-full py-2 px-3 bg-gray-800 hover:bg-gray-900 text-white rounded-xl text-xs sm:text-sm font-medium flex items-center justify-center gap-1.5 transition">
                        <i class='bx bx-camera text-base'></i> <span>เปิดกล้องถ่ายรูป</span>
                    </button>
                </div>

                <div class="pt-2 flex flex-col-reverse sm:flex-row justify-end gap-2.5">
                    <button type="button" onclick="closeAddModal()" class="w-full sm:w-auto px-5 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl text-sm font-medium transition">ยกเลิก</button>
                    <button type="submit" class="w-full sm:w-auto px-5 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-xl text-sm font-medium transition shadow-md">บันทึกเวลา</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ================= Modal แก้ไขวันที่/เวลา/สาขา/ประเภท ================= -->
    <div id="editTimeModal" class="hidden fixed inset-0 bg-black/50 z-[70] flex items-center justify-center p-3 sm:p-4 backdrop-blur-sm">
        <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-md shadow-2xl relative max-h-[90dvh] overflow-y-auto">
            <button type="button" aria-label="ปิดหน้าต่าง" onclick="closeEditModal()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600 p-1">
                <i class='bx bx-x text-2xl sm:text-3xl'></i>
            </button>
            <h3 class="text-lg sm:text-xl font-bold text-gray-800 mb-1 flex items-center gap-2 pr-8">
                <i class='bx bx-edit text-primary'></i> แก้ไขเวลาเข้า-ออกงาน
            </h3>
            <p class="text-xs sm:text-sm text-gray-500 mb-5" id="editModalStaffInfo">-</p>

            <form id="editTimeForm" class="space-y-4">
                <input type="hidden" id="editRecordId">
                <div>
                    <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">สาขาที่ปฏิบัติงาน *</label>
                    <select id="editBranchId" required class="w-full border border-gray-300 rounded-xl p-2.5 text-base sm:text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20 bg-white"></select>
                </div>
                <div>
                    <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">ประเภทการลงเวลา *</label>
                    <select id="editLogType" required class="w-full border border-gray-300 rounded-xl p-2.5 text-base sm:text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20 bg-white">
                        <option value="เข้างาน">เข้างาน</option>
                        <option value="ออกงาน">ออกงาน</option>
                    </select>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">วันที่ *</label>
                        <input type="date" id="editWorkDate" required class="w-full border border-gray-300 rounded-xl p-2.5 text-base sm:text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                    </div>
                    <div>
                        <label class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">เวลา *</label>
                        <input type="time" step="1" id="editWorkTime" required class="w-full border border-gray-300 rounded-xl p-2.5 text-base sm:text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                    </div>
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
        let rawBranches = [];
        let allUsersList = [];
        let currentSelectedBranch = '';
        let currentPage = 1;
        const rowsPerPage = 10;
        let isBranchInitialized = false;

        // ตัวแปรสำหรับกล้องใน Modal เพิ่มเวลา
        let addMediaStream = null;
        let isAddCameraLive = false;
        let addCapturedBase64 = '';
        let addFacingMode = 'user';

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
            stopAddCameraStream();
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
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    backdrop: 'rgba(15, 23, 42, 0.75)',
                    customClass: {
                        container: 'backdrop-blur-md'
                    }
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
                        allowOutsideClick: false,
                        allowEscapeKey: false,
                        backdrop: 'rgba(15, 23, 42, 0.75)',
                        customClass: {
                            container: 'backdrop-blur-md'
                        }
                    }).then(() => { window.location.href = "index.php"; });
                    return false;
                }

                currentUserSession = session.user;
                const role = (currentUserSession.role || '').toLowerCase();

                if (role !== 'admin' && role !== 'superadmin') {
                    showLoading(false);
                    Swal.fire({
                        icon: 'error',
                        title: 'ปฏิเสธการเข้าถึง',
                        text: 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้ (เฉพาะผู้ดูแลระบบ)',
                        confirmButtonText: 'กลับหน้าหลัก',
                        confirmButtonColor: '#5B4EFA',
                        allowOutsideClick: false,
                        allowEscapeKey: false,
                        backdrop: 'rgba(15, 23, 42, 0.75)',
                        customClass: {
                            container: 'backdrop-blur-md'
                        }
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
                const stockMenu = document.getElementById('adminStockMenu');
                if (stockMenu) stockMenu.classList.remove('hidden');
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

        // ---------------- Searchable Dropdown พนักงาน (Modal เพิ่มเวลา) ----------------
        function toggleAddUserDropdown(e) {
            e.stopPropagation();
            const menu = document.getElementById('addUserDropdownMenu');
            menu.classList.toggle('hidden');
            if (!menu.classList.contains('hidden')) {
                document.getElementById('addUserSearchInput').focus();
            }
        }

        function selectAddUser(userCode, fullName) {
            document.getElementById('addUserCode').value = userCode;
            document.getElementById('selectedAddUserText').innerText = `${fullName} (${userCode})`;
            document.getElementById('addUserDropdownMenu').classList.add('hidden');
            document.getElementById('addUserSearchInput').value = '';

            filterAddUsers();
            onAddUserChange();
        }

        function filterAddUsers() {
            const keyword = document.getElementById('addUserSearchInput').value.toLowerCase().trim();
            const listEl = document.getElementById('addUserList');
            const selectedCode = document.getElementById('addUserCode').value;
            listEl.innerHTML = '';

            const filtered = allUsersList.filter(u =>
                (u.full_name || '').toLowerCase().includes(keyword) ||
                (u.user_code || '').toLowerCase().includes(keyword)
            );

            if (filtered.length === 0) {
                listEl.innerHTML = `<li class="px-4 py-3 text-sm text-gray-500 text-center">ไม่พบพนักงาน</li>`;
                return;
            }

            filtered.forEach(user => {
                const isSelected = user.user_code === selectedCode;
                const safeCode = user.user_code.replace(/\\/g, '\\\\').replace(/'/g, "\\'");
                const safeName = user.full_name.replace(/\\/g, '\\\\').replace(/'/g, "\\'");

                listEl.innerHTML += `
                    <li onclick="selectAddUser('${safeCode}', '${safeName}')" class="px-4 py-2.5 text-sm text-gray-700 hover:bg-indigo-50 hover:text-indigo-700 cursor-pointer flex justify-between items-center transition ${isSelected ? 'bg-indigo-50 text-indigo-700 font-medium' : ''}">
                        <span class="truncate">${user.full_name} <span class="text-xs text-gray-400">(${user.user_code})</span></span>
                        ${isSelected ? "<i class='bx bx-check text-lg shrink-0'></i>" : ""}
                    </li>
                `;
            });
        }

        function closeDropdownIfClickedOutside(e) {
            const branchMenu = document.getElementById('branchDropdownMenu');
            const branchBtn  = document.getElementById('branchDropdownBtn');
            if (branchMenu && branchBtn && !branchMenu.contains(e.target) && !branchBtn.contains(e.target)) {
                branchMenu.classList.add('hidden');
            }

            const userMenu = document.getElementById('addUserDropdownMenu');
            const userBtn  = document.getElementById('addUserDropdownBtn');
            if (userMenu && userBtn && !userMenu.contains(e.target) && !userBtn.contains(e.target)) {
                userMenu.classList.add('hidden');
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
            rawBranches = branches || [];
            const btn = document.getElementById('branchDropdownBtn');
            const textEl = document.getElementById('selectedBranchText');
            const prevVal = isBranchInitialized ? currentSelectedBranch : '';
            branchListArray = [];

            if (rawBranches.length > 0) {
                branchListArray.push({ id: '', name: 'ทั้งหมด', status: 'เปิด' });
                if (prevVal !== '' && rawBranches.some(b => b.id === prevVal)) {
                    const found = rawBranches.find(b => b.id === prevVal);
                    currentSelectedBranch = prevVal;
                    textEl.innerText = found ? found.name : prevVal;
                } else {
                    currentSelectedBranch = '';
                    textEl.innerText = 'ทั้งหมด (ทุกสาขา)';
                }
                rawBranches.forEach(b => branchListArray.push(b));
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

                await document.fonts.ready;
                showLoading(false);

                if (res.unauthorized) {
                    Swal.fire({
                        icon: 'error',
                        title: 'ปฏิเสธการเข้าถึง',
                        text: res.message,
                        confirmButtonColor: '#5B4EFA',
                        allowOutsideClick: false,
                        allowEscapeKey: false,
                        backdrop: 'rgba(15, 23, 42, 0.75)',
                        customClass: {
                            container: 'backdrop-blur-md'
                        }
                    }).then(() => { window.location.href = "POS.php"; });
                    return;
                }

                if (res.success) {
                    if (res.branches) populateBranchDropdown(res.branches);
                    if (res.users) allUsersList = res.users;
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
                       (r.log_type && r.log_type.toLowerCase().includes(keyword)) ||
                       (r.user_record && r.user_record.toLowerCase().includes(keyword)) ||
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
                const tr = document.createElement('tr');
                tr.className = "hover:bg-gray-50 transition-colors duration-150";

                const isOut = item.log_type === 'ออกงาน';
                const typeBadge = isOut
                    ? `<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-orange-100 text-orange-700">ออกงาน</span>`
                    : `<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-700">เข้างาน</span>`;

                const photoBtn = item.image_url
                    ? `<button onclick="openImageModal(${item.id})" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-indigo-50 text-primary hover:bg-indigo-100 text-xs font-medium transition">
                           <i class='bx bx-image text-base'></i> ดูรูปถ่าย
                       </button>`
                    : `<span class="text-gray-400 text-xs">ไม่มีรูปถ่าย</span>`;

                const recorderText = item.user_record ? item.user_record : '-';

                tr.innerHTML = `
                    <td class="py-3.5 px-4 sm:px-6 text-gray-700 font-medium">${item.date_display}</td>
                    <td class="py-3.5 px-4 sm:px-6 font-mono font-semibold text-primary">${item.work_time}</td>
                    <td class="py-3.5 px-4 sm:px-6 text-center">${typeBadge}</td>
                    <td class="py-3.5 px-4 sm:px-6 font-mono text-xs text-gray-500">${item.user_code}</td>
                    <td class="py-3.5 px-4 sm:px-6 font-medium text-gray-800">
                        <div class="flex items-center gap-2.5">
                            <span>${item.full_name}</span>
                        </div>
                    </td>
                    <td class="py-3.5 px-4 sm:px-6 text-gray-600 text-xs sm:text-sm">${item.branch_names || '-'}</td>
                    <td class="py-3.5 px-4 sm:px-6 text-gray-500 text-xs sm:text-sm">${recorderText}</td>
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

        // ================= กล้องถ่ายรูปใน Modal เพิ่มเวลา (ไม่บังคับ) =================
        async function handleAddCameraBtn() {
            if (isAddCameraLive) {
                captureAddFrame();
            } else {
                await startAddLiveCamera();
            }
        }

        async function startAddLiveCamera() {
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                Swal.fire({
                    icon: 'error',
                    title: 'ไม่สามารถเปิดกล้องได้',
                    text: 'เบราว์เซอร์ไม่รองรับการเปิดกล้องสด หรือไม่ได้เข้าใช้งานผ่าน HTTPS / localhost',
                    confirmButtonColor: '#5B4EFA'
                });
                return;
            }

            try {
                stopAddCameraStream();
                addMediaStream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: addFacingMode, width: { ideal: 1280 }, height: { ideal: 720 } },
                    audio: false
                });

                const videoEl = document.getElementById('addLiveVideo');
                const imgEl   = document.getElementById('addPhotoPreview');
                const phEl    = document.getElementById('addCameraPlaceholder');
                const swBtn   = document.getElementById('addSwitchCameraBtn');

                videoEl.srcObject = addMediaStream;
                videoEl.classList.remove('hidden');
                imgEl.classList.add('hidden');
                phEl.classList.add('hidden');
                swBtn.classList.remove('hidden');

                isAddCameraLive = true;

                const btn = document.getElementById('addTakePhotoBtn');
                btn.className = "w-full py-2 px-3 bg-primary hover:bg-indigo-700 text-white rounded-xl text-xs sm:text-sm font-medium flex items-center justify-center gap-1.5 transition shadow-sm";
                btn.innerHTML = `<i class='bx bx-camera text-base'></i> <span>กดถ่ายภาพ</span>`;
            } catch (err) {
                Swal.fire({
                    icon: 'warning',
                    title: 'ไม่สามารถเปิดกล้องได้',
                    text: 'กรุณาอนุญาตการใช้งานกล้อง (หรือสามารถกดบันทึกได้โดยไม่ต้องถ่ายรูป)',
                    confirmButtonColor: '#5B4EFA'
                });
            }
        }

        async function switchAddCamera() {
            addFacingMode = (addFacingMode === 'user') ? 'environment' : 'user';
            if (isAddCameraLive) {
                await startAddLiveCamera();
            }
        }

        function captureAddFrame() {
            const videoEl  = document.getElementById('addLiveVideo');
            const canvasEl = document.getElementById('addSnapshotCanvas');
            if (!videoEl.videoWidth || !videoEl.videoHeight) return;

            canvasEl.width  = videoEl.videoWidth;
            canvasEl.height = videoEl.videoHeight;
            canvasEl.getContext('2d').drawImage(videoEl, 0, 0, canvasEl.width, canvasEl.height);

            const dataUrl = canvasEl.toDataURL('image/jpeg', 0.85);
            addCapturedBase64 = dataUrl.split(',')[1];

            stopAddCameraStream();

            const imgEl = document.getElementById('addPhotoPreview');
            imgEl.src = dataUrl;
            imgEl.classList.remove('hidden');
            document.getElementById('addLiveVideo').classList.add('hidden');
            document.getElementById('addSwitchCameraBtn').classList.add('hidden');
            document.getElementById('addCameraPlaceholder').classList.add('hidden');
            document.getElementById('addClearPhotoBtn').classList.remove('hidden');

            const btn = document.getElementById('addTakePhotoBtn');
            btn.className = "w-full py-2 px-3 bg-gray-800 hover:bg-gray-900 text-white rounded-xl text-xs sm:text-sm font-medium flex items-center justify-center gap-1.5 transition";
            btn.innerHTML = `<i class='bx bx-refresh text-base'></i> <span>ถ่ายรูปใหม่</span>`;
        }

        function clearAddPhoto() {
            stopAddCameraStream();
            addCapturedBase64 = '';
            document.getElementById('addPhotoPreview').src = '';
            document.getElementById('addPhotoPreview').classList.add('hidden');
            document.getElementById('addLiveVideo').classList.add('hidden');
            document.getElementById('addSwitchCameraBtn').classList.add('hidden');
            document.getElementById('addCameraPlaceholder').classList.remove('hidden');
            document.getElementById('addClearPhotoBtn').classList.add('hidden');

            const btn = document.getElementById('addTakePhotoBtn');
            btn.className = "w-full py-2 px-3 bg-gray-800 hover:bg-gray-900 text-white rounded-xl text-xs sm:text-sm font-medium flex items-center justify-center gap-1.5 transition";
            btn.innerHTML = `<i class='bx bx-camera text-base'></i> <span>เปิดกล้องถ่ายรูป</span>`;
        }

        function stopAddCameraStream() {
            if (addMediaStream) {
                addMediaStream.getTracks().forEach(track => track.stop());
                addMediaStream = null;
            }
            isAddCameraLive = false;
        }

        // ================= เพิ่มข้อมูลเวลาเข้า-ออกงาน =================
        function populateBranchSelect(selectId, selectedId = '') {
            const sel = document.getElementById(selectId);
            sel.innerHTML = '';
            rawBranches.forEach(b => {
                const statusTag = b.status === 'ปิด' ? ' (ปิด)' : '';
                sel.innerHTML += `<option value="${b.id}" ${b.id === selectedId ? 'selected' : ''}>${b.name}${statusTag}</option>`;
            });
        }

        function openAddModal() {
            if (allUsersList.length === 0 || rawBranches.length === 0) {
                Swal.fire({ icon: 'warning', title: 'ไม่พบข้อมูล', text: 'ไม่พบรายชื่อพนักงานหรือสาขาในระบบ', confirmButtonColor: '#5B4EFA' });
                return;
            }

            clearAddPhoto();
            populateBranchSelect('addBranchId', currentSelectedBranch || rawBranches[0].id);
            selectAddUser(allUsersList[0].user_code, allUsersList[0].full_name);

            const now = new Date();
            document.getElementById('addLogType').value = 'เข้างาน';
            document.getElementById('addWorkDate').value = now.toLocaleDateString('en-CA');
            document.getElementById('addWorkTime').value = now.toTimeString().slice(0, 8);

            const modal = document.getElementById('addTimeModal');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        }

        function onAddUserChange() {
            const selectedCode = document.getElementById('addUserCode').value;
            const user = allUsersList.find(u => u.user_code === selectedCode);
            if (user && user.branches && user.branches.length > 0) {
                const branchSel = document.getElementById('addBranchId');
                const matched = user.branches.find(bId => rawBranches.some(rb => rb.id === bId));
                if (matched) branchSel.value = matched;
            }
        }

        function closeAddModal() {
            stopAddCameraStream();
            const modal = document.getElementById('addTimeModal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.getElementById('addUserDropdownMenu').classList.add('hidden');
        }

        document.getElementById('addTimeForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const userCode = document.getElementById('addUserCode').value;
            const branchId = document.getElementById('addBranchId').value;
            const logType  = document.getElementById('addLogType').value;
            const workDate = document.getElementById('addWorkDate').value;
            const workTime = document.getElementById('addWorkTime').value;

            if (!userCode) {
                Swal.fire({ icon: 'warning', title: 'กรุณาเลือกพนักงาน', confirmButtonColor: '#5B4EFA' });
                return;
            }

            const base64ToSend = addCapturedBase64 || '';
            closeAddModal();
            showLoading(true, 'กำลังบันทึกเวลา...');

            try {
                const res = await postToSelf('addTimeInRecord', {
                    user_code: userCode,
                    branch_id: branchId,
                    log_type: logType,
                    work_date: workDate,
                    work_time: workTime,
                    base64: base64ToSend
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

        // ================= ดูรูปภาพ =================
        function openImageModal(id) {
            const item = allRecords.find(r => r.id === id);
            if (!item || !item.image_url) return;

            document.getElementById('imgModalName').innerText = `${item.full_name} (${item.user_code})`;
            document.getElementById('imgModalDateTime').innerText = `[${item.log_type}] วันที่ ${item.date_display} เวลา ${item.work_time}`;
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
            populateBranchSelect('editBranchId', item.branch_id || (rawBranches[0]?.id || ''));
            document.getElementById('editLogType').value = item.log_type || 'เข้างาน';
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
            const branchId = document.getElementById('editBranchId').value;
            const logType  = document.getElementById('editLogType').value;
            const workDate = document.getElementById('editWorkDate').value;
            const workTime = document.getElementById('editWorkTime').value;

            closeEditModal();
            showLoading(true, 'กำลังบันทึกการแก้ไข...');

            try {
                const res = await postToSelf('updateTimeInRecord', {
                    id,
                    branch_id: branchId,
                    log_type: logType,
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
                text: `ต้องการลบเวลา${item.log_type}ของ ${item.full_name} (${item.date_display} ${item.work_time}) ใช่หรือไม่?`,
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

        window.addEventListener('beforeunload', stopAddCameraStream);
    </script>
</body>
</html>
