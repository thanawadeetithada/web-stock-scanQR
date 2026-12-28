<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API (รับค่า POST จากหน้า timein.php เอง) =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    // 1. ดึงรายชื่อสาขาตามสิทธิ์ผู้ใช้งานสำหรับ Dropdown
    if ($action === 'get_branches') {
        try {
            $userId   = trim($_POST['userId'] ?? ($_SESSION['userId'] ?? ''));
            $username = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
            $fullName = trim($_POST['name'] ?? ($_SESSION['name'] ?? ''));

            $allowedBranches = [];
            $role = strtolower(trim($_POST['role'] ?? ($_SESSION['role'] ?? '')));

            $stmtUser = $conn->prepare("SELECT userrole, branches FROM users WHERE user_code = ? OR LOWER(username) = LOWER(?) OR LOWER(full_name) = LOWER(?) LIMIT 1");
            if ($stmtUser) {
                $stmtUser->bind_param("sss", $userId, $username, $fullName);
                $stmtUser->execute();
                $resUser = $stmtUser->get_result();
                if ($uRow = $resUser->fetch_assoc()) {
                    if (!empty($uRow['userrole'])) {
                        $role = strtolower(trim($uRow['userrole']));
                    }
                    $branchStr = trim((string)($uRow['branches'] ?? ''));
                    if ($branchStr !== '') {
                        $allowedBranches = array_map('trim', explode(',', $branchStr));
                    }
                }
                $stmtUser->close();
            }

            $branches = [];
            $resBranch = $conn->query("SELECT branch_id, branch_name, status FROM branches ORDER BY branch_id ASC");
            if ($resBranch) {
                while ($b = $resBranch->fetch_assoc()) {
                    $bId     = trim((string)($b['branch_id'] ?? ''));
                    $bName   = trim((string)($b['branch_name'] ?? $bId));
                    $bStatus = trim((string)($b['status'] ?? 'เปิด'));
                    if ($bId === '') continue;

                    if (($role === 'superadmin' || in_array($bId, $allowedBranches, true)) && $bStatus !== 'ปิด') {
                        $branches[] = [
                            'id'     => $bId,
                            'name'   => $bName,
                            'status' => $bStatus
                        ];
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

    // 2. บันทึกเวลาเข้า-ออกกะและรูปภาพ
    if ($action === 'upload_timein') {
        $base64Image = $_POST['base64'] ?? '';
        $userId      = trim($_POST['userId'] ?? ($_SESSION['userId'] ?? '-'));
        $userName    = trim($_POST['name'] ?? ($_SESSION['name'] ?? '-'));
        $branchId    = trim($_POST['branch'] ?? '');
        $logType     = trim($_POST['log_type'] ?? 'เข้างาน');

        if (!in_array($logType, ['เข้างาน', 'ออกงาน'], true)) {
            $logType = 'เข้างาน';
        }

        if ($base64Image === '') {
            echo json_encode(['success' => false, 'message' => 'ไม่พบข้อมูลรูปภาพ']);
            exit;
        }

        try {
            // ตรวจสอบตาราง time_in และคอลัมน์ที่จำเป็น
            $createTableSql = "
                CREATE TABLE IF NOT EXISTS `time_in` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `recorded_at` datetime NOT NULL,
                    `work_date` date NOT NULL,
                    `work_time` time NOT NULL,
                    `user_code` varchar(100) NOT NULL,
                    `full_name` varchar(200) NOT NULL,
                    `branch_id` varchar(100) DEFAULT NULL,
                    `log_type` varchar(20) NOT NULL DEFAULT 'เข้างาน',
                    `image_url` varchar(255) NOT NULL,
                    `user_record` varchar(150) DEFAULT NULL,
                    PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ";
            if (!$conn->query($createTableSql)) {
                throw new Exception("ไม่สามารถเตรียมตารางข้อมูลได้: " . $conn->error);
            }

            // เตรียมโฟลเดอร์เก็บรูปภาพ uploads/timein/
            $uploadDir = __DIR__ . '/uploads/timein/';
            if (!is_dir($uploadDir)) {
                if (!mkdir($uploadDir, 0755, true)) {
                    throw new Exception("ไม่สามารถสร้างโฟลเดอร์เก็บรูปภาพได้");
                }
            }

            // ถอดรหัส Base64 เป็นไฟล์รูปภาพ
            $binaryData = base64_decode($base64Image);
            if ($binaryData === false) {
                throw new Exception("ข้อมูลรูปภาพไม่ถูกต้อง");
            }

            $safeUserCode   = preg_replace('/[^a-zA-Z0-9_-]/', '', $userId ?: 'USR');
            $finalFileName  = 'TimeIn_' . $safeUserCode . '_' . date('Ymd_His') . '_' . mt_rand(100, 999) . '.jpg';
            $targetFilePath = $uploadDir . $finalFileName;
            $relativeUrl    = 'uploads/timein/' . $finalFileName;

            if (file_put_contents($targetFilePath, $binaryData) === false) {
                throw new Exception("ไม่สามารถบันทึกรูปภาพลงเซิร์ฟเวอร์ได้");
            }

            // บันทึกข้อมูลลงตาราง time_in (รวม log_type และ user_record)
            $nowDatetime = date('Y-m-d H:i:s');
            $workDate    = date('Y-m-d');
            $workTime    = date('H:i:s');
            $saveUserId  = $userId !== '' ? $userId : '-';
            $saveName    = $userName !== '' ? $userName : '-';
            $saveBranch  = $branchId !== '' ? $branchId : null;
            $userRecord  = $saveName;

            $stmt = $conn->prepare("
                INSERT INTO time_in (recorded_at, work_date, work_time, user_code, full_name, branch_id, log_type, image_url, user_record)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            if (!$stmt) {
                throw new Exception("เกิดข้อผิดพลาดในการเตรียม SQL: " . $conn->error);
            }

            $stmt->bind_param("sssssssss", $nowDatetime, $workDate, $workTime, $saveUserId, $saveName, $saveBranch, $logType, $relativeUrl, $userRecord);
            if ($stmt->execute()) {
                $stmt->close();
                echo json_encode([
                    'success' => true,
                    'message' => "บันทึกเวลา{$logType}สำเร็จ",
                    'fileUrl' => $relativeUrl
                ]);
                exit;
            } else {
                $err = $stmt->error;
                $stmt->close();
                throw new Exception($err);
            }
        } catch (Exception $e) {
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage()
            ]);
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
    <title>StockFlow - บันทึกเข้ากะทำงาน</title>
    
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
        html, body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: #F4F6F9; 
            margin: 0;
            padding: 0;
            width: 100%;
            max-width: 100%;
            min-height: 100vh;
            overflow-x: hidden;
        }
        /* ป้องกัน SweetAlert2 บีบความสูงของหน้าจอ */
        body.swal2-height-auto {
            height: 100vh !important;
        }
        .content-area::-webkit-scrollbar { width: 6px; height: 6px; }
        .content-area::-webkit-scrollbar-thumb { background-color: #cbd5e1; border-radius: 4px; }

        .sidebar-footer {
            padding-bottom: calc(1.25rem + env(safe-area-inset-bottom, 0px));
        }
        @media (min-width: 1024px) {
            .sidebar-footer {
                padding-bottom: 1rem;
            }
        }

        .btn-submit {
            background-color: #cbd5e1;
            color: white;
            cursor: not-allowed;
        }
        .btn-submit.active {
            background-color: #22c55e;
            cursor: pointer;
            box-shadow: 0 4px 10px rgba(34, 197, 94, 0.25);
        }
        .btn-submit.active:hover {
            background-color: #16a34a;
        }
    </style>
</head>
<body class="flex min-h-screen w-full text-gray-800 relative bg-bglight" onclick="closeDropdownIfClickedOutside(event)">

    <!-- Loading Overlay -->
    <div id="loadingOverlay" class="fixed inset-0 bg-white/90 z-[60] flex flex-col items-center justify-center p-4 text-center backdrop-blur-sm">
        <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
        </svg>
        <p class="text-gray-600 text-sm sm:text-base font-medium">กำลังโหลดข้อมูล...</p>
    </div>

    <!-- Overlay สำหรับมือถือ -->
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden backdrop-blur-[1px] transition-opacity" onclick="toggleSidebar()"></div>
    
    <!-- ================= Sidebar ================= -->
    <aside id="sidebar" class="fixed lg:sticky top-0 left-0 w-64 h-screen bg-sidebar text-white flex flex-col justify-between z-50 transform -translate-x-full lg:translate-x-0 transition-transform duration-300 ease-in-out shrink-0 overflow-y-auto">
        <div>
            <!-- Logo & Close Button (Mobile) -->
            <div class="px-6 py-6 flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 bg-primary rounded-xl flex items-center justify-center shadow-lg shrink-0">
                        <i class='bx bx-package text-2xl'></i>
                    </div>
                    <div>
                        <h1 class="text-xl font-semibold tracking-wide">StockFlow</h1>
                        <p class="text-[11px] text-gray-400">ระบบขายและจัดการสต๊อก</p>
                    </div>
                </div>
                <button aria-label="ปิดเมนู" class="lg:hidden text-gray-400 hover:text-white p-1" onclick="toggleSidebar()">
                    <i class='bx bx-x text-3xl'></i>
                </button>
            </div>

            <!-- Menu -->
            <div class="px-4 mt-2">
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
                    <a href="timein.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl bg-primary text-white shadow-lg transition">
                        <i class='bx bx-time-five text-xl shrink-0'></i>
                        <span class="text-sm font-medium">บันทึกเข้ากะทำงาน</span>
                    </a>

                    <!-- เมนูแอดมิน -->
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
        <div class="sidebar-footer px-4 pt-4 mt-auto border-t border-white/10 bg-sidebar flex items-center justify-between gap-2 shrink-0">
            <div class="flex items-center gap-3 min-w-0">
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i class='bx bx-user text-xl'></i>
                </div>
                <div class="min-w-0">
                    <p class="text-sm font-semibold truncate" id="display-name">กำลังโหลด...</p>
                    <p class="text-xs text-gray-400 truncate" id="display-role">...</p>
                </div>
            </div>
            <button onclick="logout()" title="ออกจากระบบ" class="text-gray-400 hover:text-white p-2 rounded-lg hover:bg-white/10 transition cursor-pointer shrink-0">
                <i class='bx bx-log-out text-xl'></i>
            </button>
        </div>
    </aside>

    <!-- ================= Main Content ================= -->
    <main class="flex-1 flex flex-col min-h-screen w-full min-w-0 relative">
        
        <!-- Topbar -->
        <header class="sticky top-0 bg-white px-4 sm:px-6 lg:px-8 py-3.5 sm:py-4 flex items-center justify-between border-b border-gray-100 shadow-sm z-30 shrink-0 gap-2">
            <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
                <button aria-label="เปิดเมนู" class="lg:hidden text-gray-600 hover:text-primary p-1 -ml-1 transition flex items-center shrink-0" onclick="toggleSidebar()">
                    <i class='bx bx-menu text-2xl sm:text-3xl'></i>
                </button>
                <h2 class="text-base sm:text-xl lg:text-2xl font-semibold truncate">บันทึกเข้ากะทำงาน</h2>
            </div>
            
            <div class="flex items-center gap-2 sm:gap-3 shrink-0">
                <!-- Searchable Dropdown สาขา -->
                <div class="relative shrink-0">
                    <button type="button" id="branchDropdownBtn" onclick="toggleBranchDropdown(event)" class="h-8 sm:h-9 bg-white border border-gray-300 text-gray-700 px-2.5 sm:px-3.5 rounded-lg focus:ring-primary focus:border-primary shadow-sm flex justify-between items-center text-xs sm:text-sm transition disabled:bg-gray-100 disabled:cursor-not-allowed max-w-[140px] sm:max-w-[210px]">
                        <span id="selectedBranchText" class="truncate">กำลังโหลด...</span>
                        <i class='bx bx-chevron-down text-base sm:text-lg text-gray-400 shrink-0 ml-1.5 leading-none'></i>
                    </button>

                    <!-- เมนู Dropdown -->
                    <div id="branchDropdownMenu" class="hidden absolute right-0 z-50 w-56 sm:w-64 mt-1.5 bg-white border border-gray-200 rounded-xl shadow-xl">
                        <div class="p-2 border-b border-gray-100">
                            <div class="relative">
                                <i class='bx bx-search absolute left-3 top-2.5 text-gray-400'></i>
                                <input type="text" id="branchSearchInput" onkeyup="filterBranches()" class="w-full pl-9 pr-3 py-1.5 border border-gray-300 rounded-lg text-base sm:text-sm focus:outline-none focus:ring-1 focus:ring-primary" placeholder="ค้นหาสาขา...">
                            </div>
                        </div>
                        <ul id="branchList" class="max-h-52 overflow-y-auto py-1"></ul>
                    </div>
                </div>

                <div class="h-8 sm:h-9 flex items-center text-gray-600 font-medium tracking-wide text-xs sm:text-sm md:text-base font-mono bg-gray-100 px-2.5 sm:px-3.5 rounded-lg shrink-0" id="currentTimeHeader">
                    --:--:--
                </div>
            </div>
        </header>

        <!-- Content Area -->
        <div class="flex-1 px-3 py-6 sm:p-6 lg:p-10 flex items-center justify-center">
            
            <!-- Card บันทึกเข้ากะ -->
            <div class="w-full max-w-[560px] mx-auto">
                <div class="bg-white rounded-2xl px-4 py-6 sm:p-8 shadow-sm border border-gray-100 text-center">
                    
                    <div class="w-12 h-12 sm:w-14 sm:h-14 bg-indigo-50 text-primary rounded-full flex items-center justify-center mx-auto mb-3 sm:mb-4">
                        <i class='bx bx-camera text-2xl sm:text-3xl'></i>
                    </div>
                    
                    <h3 class="text-lg sm:text-xl font-bold text-gray-800 mb-1">ลงเวลาปฏิบัติงาน</h3>
                    <p class="text-xs sm:text-sm text-gray-500 mb-4 sm:mb-5">กรุณาถ่ายภาพสดจากกล้องเพื่อยืนยันการเข้า-ออก</p>

                    <!-- เลือกประเภท เข้างาน / ออกงาน -->
                    <div class="grid grid-cols-2 gap-2.5 mb-4">
                        <button type="button" id="btnTypeIn" onclick="setLogType('เข้างาน')" class="py-2.5 px-3 rounded-xl text-sm font-medium border-2 border-primary bg-indigo-50 text-primary flex items-center justify-center gap-1.5 transition">
                            <i class='bx bx-log-in-circle text-lg'></i> เข้างาน
                        </button>
                        <button type="button" id="btnTypeOut" onclick="setLogType('ออกงาน')" class="py-2.5 px-3 rounded-xl text-sm font-medium border border-gray-200 bg-white text-gray-600 hover:bg-gray-50 flex items-center justify-center gap-1.5 transition">
                            <i class='bx bx-log-out-circle text-lg'></i> ออกงาน
                        </button>
                    </div>

                    <!-- ส่วนแสดงวันที่และเวลาแบบ Real-time -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 sm:gap-3 mb-4 sm:mb-5">
                        <div class="border border-gray-200 rounded-xl p-3 text-left flex items-center gap-3 bg-gray-50/70">
                            <i class='bx bx-calendar text-xl sm:text-2xl text-gray-400 shrink-0'></i>
                            <div class="min-w-0">
                                <span class="block text-[11px] sm:text-xs text-gray-500">วันที่ (Date)</span>
                                <div id="currentDate" class="text-sm sm:text-base font-semibold text-gray-800 truncate">-</div>
                            </div>
                        </div>
                        <div class="border border-gray-200 rounded-xl p-3 text-left flex items-center gap-3 bg-gray-50/70">
                            <i class='bx bx-time-five text-xl sm:text-2xl text-gray-400 shrink-0'></i>
                            <div class="min-w-0">
                                <span class="block text-[11px] sm:text-xs text-gray-500">เวลา (Time)</span>
                                <div id="currentTime" class="text-base sm:text-lg font-bold text-primary font-mono truncate">-</div>
                            </div>
                        </div>
                    </div>

                    <canvas id="snapshotCanvas" class="hidden"></canvas>

                    <!-- พื้นที่แสดงกล้องสดและภาพถ่ายจริง (แสดงเต็มเฟรมจริงตามสัดส่วนกล้อง 100% ไม่ตัดขอบ) -->
                    <div class="bg-[#151a25] rounded-xl w-full flex flex-col items-center justify-center text-gray-400 mb-4 sm:mb-5 relative overflow-hidden" id="cameraArea">
                        <div id="cameraPlaceholder" class="flex flex-col items-center justify-center py-20 sm:py-24 px-4 w-full">
                            <i class='bx bx-video-off text-3xl sm:text-4xl mb-2 opacity-80'></i>
                            <div class="text-xs sm:text-sm">กล้องปิดอยู่</div>
                        </div>

                        <!-- กล้องถ่ายทอดสด (WebRTC) แสดงขนาดจริงตามสัดส่วนกล้อง -->
                        <video id="liveVideo" autoplay playsinline muted class="w-full h-auto max-h-[65dvh] object-contain hidden bg-[#151a25] block mx-auto"></video>

                        <!-- ปุ่มสลับกล้องหน้า/หลัง -->
                        <button type="button" id="switchCameraBtn" onclick="switchCamera()" title="สลับกล้อง" class="hidden absolute top-3 right-3 z-10 bg-black/60 hover:bg-black/80 text-white w-9 h-9 rounded-full flex items-center justify-center backdrop-blur-sm transition">
                            <i class='bx bx-refresh text-xl'></i>
                        </button>

                        <!-- ภาพตัวอย่างหลังถ่าย แสดงเต็มเฟรมจริงเท่ากับภาพที่บันทึก -->
                        <img id="preview" alt="ภาพถ่ายเข้ากะ" class="w-full h-auto max-h-[65dvh] object-contain hidden bg-[#151a25] block mx-auto">
                    </div>

                    <!-- ปุ่มเปิดกล้อง / กดถ่ายรูป / ถ่ายรูปใหม่ -->
                    <button type="button" id="takePhotoBtn" onclick="handleCameraButton()" class="bg-[#1e2532] hover:bg-slate-900 active:scale-[0.99] text-white rounded-xl py-3 px-4 w-full text-sm sm:text-base font-medium flex items-center justify-center gap-2 mb-3 transition shadow-sm">
                        <i class='bx bx-camera text-lg sm:text-xl'></i>
                        <span>เปิดกล้อง</span>
                    </button>

                    <!-- ปุ่มยืนยัน -->
                    <button type="button" id="uploadBtn" onclick="showModal()" disabled class="btn-submit active:scale-[0.99] rounded-xl py-3 px-4 w-full text-sm sm:text-base font-medium flex items-center justify-center gap-2 transition">
                        <i class='bx bx-check-circle text-lg sm:text-xl'></i>
                        <span id="uploadBtnText">ยืนยันบันทึกเข้างาน</span>
                    </button>
                    
                    <div id="status" class="mt-3 sm:mt-4 font-medium text-xs sm:text-sm"></div>
                </div>
            </div>

        </div>
    </main>

    <!-- ================= Modal ยืนยันการอัปโหลด ================= -->
    <div id="confirmModal" class="hidden fixed inset-0 z-[70] bg-black/50 backdrop-blur-sm items-center justify-center p-4">
        <div class="bg-white rounded-2xl p-6 w-full max-w-[340px] sm:max-w-sm text-center shadow-2xl">
            <div class="w-12 h-12 rounded-full bg-green-100 text-green-600 flex items-center justify-center mx-auto mb-3">
                <i class='bx bx-check-shield text-3xl'></i>
            </div>
            <h3 class="text-lg sm:text-xl font-bold text-gray-800 mb-1">ยืนยันการบันทึก?</h3>
            <p class="text-gray-500 text-xs sm:text-sm mb-6" id="confirmModalDesc">คุณต้องการบันทึกเวลาเข้างานด้วยรูปภาพนี้ใช่หรือไม่?</p>
            <div class="flex gap-3">
                <button type="button" id="cancelBtnModal" onclick="closeModal()" class="flex-1 py-2.5 px-4 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 font-medium text-sm sm:text-base transition">ยกเลิก</button>
                <button type="button" id="uploadConfirmBtn" onclick="upload()" class="flex-1 py-2.5 px-4 rounded-xl bg-green-500 hover:bg-green-600 text-white font-medium text-sm sm:text-base transition shadow-md shadow-green-200">ยืนยัน</button>
            </div>
        </div>
    </div>

    <!-- ================= Modal แจ้งเตือน Loading ================= -->
    <div id="loadingModal" class="fixed inset-0 bg-black/60 hidden items-center justify-center p-4 z-[80] backdrop-blur-sm transition-opacity">
        <div class="bg-white p-6 rounded-2xl flex flex-col items-center text-center max-w-[300px] w-full shadow-2xl">
            <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
            </svg>
            <p class="text-gray-700 text-sm sm:text-base font-medium" id="loading-text">กำลังบันทึกข้อมูล กรุณารอสักครู่...</p>
        </div>
    </div>

    <script>
        let currentUserSession = null;
        let currentUser = null; 
        let branchListArray = [];
        let currentSelectedBranch = '';
        let currentLogType = 'เข้างาน';

        function setLogType(type) {
            currentLogType = type;
            const btnIn  = document.getElementById('btnTypeIn');
            const btnOut = document.getElementById('btnTypeOut');

            if (type === 'เข้างาน') {
                btnIn.className  = "py-2.5 px-3 rounded-xl text-sm font-medium border-2 border-primary bg-indigo-50 text-primary flex items-center justify-center gap-1.5 transition";
                btnOut.className = "py-2.5 px-3 rounded-xl text-sm font-medium border border-gray-200 bg-white text-gray-600 hover:bg-gray-50 flex items-center justify-center gap-1.5 transition";
            } else {
                btnOut.className = "py-2.5 px-3 rounded-xl text-sm font-medium border-2 border-orange-500 bg-orange-50 text-orange-600 flex items-center justify-center gap-1.5 transition";
                btnIn.className  = "py-2.5 px-3 rounded-xl text-sm font-medium border border-gray-200 bg-white text-gray-600 hover:bg-gray-50 flex items-center justify-center gap-1.5 transition";
            }

            document.getElementById('uploadBtnText').innerText = `ยืนยันบันทึก${type}`;
            document.getElementById('confirmModalDesc').innerText = `คุณต้องการบันทึกเวลา${type}ด้วยรูปภาพนี้ใช่หรือไม่?`;
        }

        function hideInitialLoader() {
            const overlay = document.getElementById('loadingOverlay');
            if (overlay) {
                overlay.classList.add('hidden');
                overlay.classList.remove('flex');
            }
        }

        function logout() {
            stopCameraStream();
            localStorage.removeItem('clinicSession');
            window.location.href = "index.php";
        }

        function showLoginRequiredAlert() {
            hideInitialLoader();
            const loadingModal = document.getElementById('loadingModal');
            if (loadingModal) {
                loadingModal.classList.add('hidden');
                loadingModal.classList.remove('flex');
            }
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
            const loadingModal = document.getElementById('loadingModal');
            if (loadingModal) {
                loadingModal.classList.add('hidden');
                loadingModal.classList.remove('flex');
            }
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
                const now = new Date().getTime();

                if (now > session.expiry) {
                    localStorage.removeItem('clinicSession');
                    showSessionExpiredAlert();
                    return false;
                }

                currentUserSession = session.user;
                currentUser = currentUserSession;

                const nameEl = document.getElementById('display-name');
                const roleEl = document.getElementById('display-role');
                if (nameEl) nameEl.innerText = currentUserSession.name || '-';
                if (roleEl) roleEl.innerText = (currentUserSession.role || '').toUpperCase();

                const role = (currentUserSession.role || '').toLowerCase();
                if (role === 'admin' || role === 'superadmin') {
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

        // ==========================================
        // Dropdown สาขา
        // ==========================================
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
            document.getElementById('selectedBranchText').innerText = branchName || branchId;
            document.getElementById('branchDropdownMenu').classList.add('hidden');
            document.getElementById('branchSearchInput').value = '';
            try { localStorage.setItem('posSelectedBranch', branchId); } catch (e) {}

            renderBranchDropdownList();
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

        async function loadBranchesForTimeIn() {
            const formData = new URLSearchParams();
            formData.append('action', 'get_branches');
            formData.append('userId', currentUser?.userId || '');
            formData.append('username', currentUser?.username || '');
            formData.append('name', currentUser?.name || '');
            formData.append('role', currentUser?.role || '');

            try {
                const response = await fetch('timein.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: formData
                });
                const res = await response.json();

                const btn = document.getElementById('branchDropdownBtn');
                const textEl = document.getElementById('selectedBranchText');

                if (res.success && res.data && res.data.length > 0) {
                    branchListArray = res.data;
                    btn.disabled = false;

                    const savedBranch = localStorage.getItem('posSelectedBranch');
                    const found = res.data.find(b => b.id === savedBranch) || res.data[0];
                    selectBranch(found.id, found.name);
                } else {
                    branchListArray = [];
                    currentSelectedBranch = '';
                    textEl.innerText = 'ไม่มีสาขาที่ใช้งานได้';
                    btn.disabled = true;
                }
            } catch (err) {
                console.error('Error loading branches:', err);
                document.getElementById('selectedBranchText').innerText = 'โหลดสาขาไม่สำเร็จ';
            } finally {
                await document.fonts.ready;
                hideInitialLoader();
            }
        }

        // ==========================================
        // ฟังก์ชันของระบบกล้องถ่ายสด (WebRTC เท่านั้น)
        // ==========================================
        let mediaStream = null;
        let isCameraLive = false;
        let capturedBase64 = null;
        let facingMode = 'user';

        function updateDateTime() {
            const now = new Date();
            const dateOptions = { year: 'numeric', month: 'long', day: 'numeric' };
            document.getElementById('currentDate').innerText = now.toLocaleDateString('th-TH', dateOptions);
            
            const timeStr = now.toLocaleTimeString('th-TH', { hour12: false });
            document.getElementById('currentTime').innerText = timeStr;

            const headerTimeEl = document.getElementById('currentTimeHeader');
            if (headerTimeEl) headerTimeEl.innerText = timeStr;
        }
        
        setInterval(updateDateTime, 1000);
        updateDateTime(); 

        document.addEventListener("DOMContentLoaded", function() {
            if (!checkSession()) return;
            setInterval(checkSession, 60000); 
            loadBranchesForTimeIn();
        });

        async function handleCameraButton() {
            if (isCameraLive) {
                captureFrame();
            } else {
                await startLiveCamera();
            }
        }

        async function startLiveCamera() {
            capturedBase64 = null;
            document.getElementById("status").innerHTML = "";

            const uploadBtn = document.getElementById("uploadBtn");
            uploadBtn.disabled = true;
            uploadBtn.classList.remove("active");

            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                Swal.fire({
                    icon: 'error',
                    title: 'ไม่สามารถเปิดกล้องได้',
                    text: 'เบราว์เซอร์ไม่รองรับการเปิดกล้องสด หรือไม่ได้เข้าใช้งานผ่าน HTTPS / localhost',
                    confirmButtonColor: '#5B4EFA',
                    heightAuto: false
                });
                return;
            }

            try {
                stopCameraStream();
                mediaStream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: facingMode, width: { ideal: 1280 }, height: { ideal: 720 } },
                    audio: false
                });

                const videoEl = document.getElementById("liveVideo");
                const imgEl   = document.getElementById("preview");
                const phEl    = document.getElementById("cameraPlaceholder");
                const swBtn   = document.getElementById("switchCameraBtn");

                videoEl.srcObject = mediaStream;
                videoEl.classList.remove("hidden");
                imgEl.classList.add("hidden");
                phEl.classList.add("hidden");
                swBtn.classList.remove("hidden");

                isCameraLive = true;

                const btn = document.getElementById("takePhotoBtn");
                btn.className = "bg-primary hover:bg-indigo-700 active:scale-[0.99] text-white rounded-xl py-3 px-4 w-full text-sm sm:text-base font-medium flex items-center justify-center gap-2 mb-3 transition shadow-md";
                btn.innerHTML = `<i class='bx bx-camera text-lg sm:text-xl'></i><span>ถ่ายภาพ</span>`;
            } catch (err) {
                Swal.fire({
                    icon: 'warning',
                    title: 'กรุณาอนุญาตการใช้งานกล้อง',
                    text: 'ระบบอนุญาตให้ลงเวลาด้วยการถ่ายภาพสดจากกล้องเท่านั้น ไม่สามารถเลือกรูปจากเครื่องได้',
                    confirmButtonColor: '#5B4EFA',
                    heightAuto: false
                });
            }
        }

        async function switchCamera() {
            facingMode = (facingMode === 'user') ? 'environment' : 'user';
            if (isCameraLive) {
                await startLiveCamera();
            }
        }

        function captureFrame() {
            const videoEl  = document.getElementById("liveVideo");
            const canvasEl = document.getElementById("snapshotCanvas");

            if (!videoEl.videoWidth || !videoEl.videoHeight) return;

            canvasEl.width  = videoEl.videoWidth;
            canvasEl.height = videoEl.videoHeight;

            const ctx = canvasEl.getContext("2d");
            ctx.drawImage(videoEl, 0, 0, canvasEl.width, canvasEl.height);

            const dataUrl  = canvasEl.toDataURL("image/jpeg", 0.85);
            capturedBase64 = dataUrl.split(",")[1];

            stopCameraStream();
            showCapturedPreview(dataUrl);
        }

        function showCapturedPreview(dataUrl) {
            const videoEl = document.getElementById("liveVideo");
            const imgEl   = document.getElementById("preview");
            const phEl    = document.getElementById("cameraPlaceholder");
            const swBtn   = document.getElementById("switchCameraBtn");

            videoEl.classList.add("hidden");
            swBtn.classList.add("hidden");
            phEl.classList.add("hidden");

            imgEl.src = dataUrl;
            imgEl.classList.remove("hidden");

            const btn = document.getElementById("takePhotoBtn");
            btn.className = "bg-[#1e2532] hover:bg-slate-900 active:scale-[0.99] text-white rounded-xl py-3 px-4 w-full text-sm sm:text-base font-medium flex items-center justify-center gap-2 mb-3 transition shadow-sm";
            btn.innerHTML = `<i class='bx bx-refresh text-lg sm:text-xl'></i><span>ถ่ายรูปใหม่</span>`;

            const uploadBtn = document.getElementById("uploadBtn");
            uploadBtn.disabled = false;
            uploadBtn.classList.add("active");
        }

        function stopCameraStream() {
            if (mediaStream) {
                mediaStream.getTracks().forEach(track => track.stop());
                mediaStream = null;
            }
            isCameraLive = false;
        }
        
        function showModal() { 
            const modal = document.getElementById("confirmModal");
            modal.classList.remove("hidden");
            modal.classList.add("flex");
        }
        function closeModal() { 
            const modal = document.getElementById("confirmModal");
            modal.classList.add("hidden");
            modal.classList.remove("flex");
        }

        async function upload() {
            closeModal(); 
            if (!capturedBase64) return;

            const statusEl = document.getElementById("status");
            statusEl.innerHTML = "";
            
            const loadingModal = document.getElementById("loadingModal");
            loadingModal.classList.remove("hidden");
            loadingModal.classList.add("flex");
            
            const uploadBtn = document.getElementById("uploadBtn");
            uploadBtn.disabled = true;
            uploadBtn.classList.remove("active");
            document.getElementById("takePhotoBtn").disabled = true;

            const formData = new URLSearchParams();
            formData.append('action', 'upload_timein');
            formData.append('base64', capturedBase64);
            formData.append('userId', (currentUser && currentUser.userId) ? currentUser.userId : '-');
            formData.append('name', (currentUser && currentUser.name) ? currentUser.name : '-');
            formData.append('branch', currentSelectedBranch);
            formData.append('log_type', currentLogType);

            try {
                const response = await fetch('timein.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: formData
                });

                const res = await response.json();

                loadingModal.classList.add("hidden");
                loadingModal.classList.remove("flex");

                if (!res.success) {
                    statusEl.innerHTML = `<span class="text-red-500">❌ บันทึกไม่สำเร็จ: ${res.message || "ไม่ทราบสาเหตุ"}</span>`;
                    resetUIBtnOnly();
                    return;
                }

                statusEl.innerHTML = `<span class="text-green-600 font-semibold">✔ ${res.message || 'บันทึกเวลาสำเร็จ!'}</span>`;
                resetUI();
                
                setTimeout(() => {
                    statusEl.innerHTML = "";
                }, 4000);
            } catch (err) {
                loadingModal.classList.add("hidden");
                loadingModal.classList.remove("flex");
                
                statusEl.innerHTML = `<span class="text-red-500">❌ การเชื่อมต่อผิดพลาด: ${err.message}</span>`;
                resetUIBtnOnly();
            }
        }

        function resetUIBtnOnly() {
            document.getElementById("takePhotoBtn").disabled = false;
            const uploadBtn = document.getElementById("uploadBtn");
            uploadBtn.disabled = false;
            uploadBtn.classList.add("active");
        }

        function resetUI() {
            stopCameraStream();
            capturedBase64 = null;

            const img   = document.getElementById("preview");
            const video = document.getElementById("liveVideo");
            const swBtn = document.getElementById("switchCameraBtn");

            img.src = "";
            img.classList.add("hidden");
            video.classList.add("hidden");
            swBtn.classList.add("hidden");
            document.getElementById("cameraPlaceholder").classList.remove("hidden");

            const takePhotoBtn = document.getElementById("takePhotoBtn");
            takePhotoBtn.disabled = false;
            takePhotoBtn.className = "bg-[#1e2532] hover:bg-slate-900 active:scale-[0.99] text-white rounded-xl py-3 px-4 w-full text-sm sm:text-base font-medium flex items-center justify-center gap-2 mb-3 transition shadow-sm";
            takePhotoBtn.innerHTML = `<i class='bx bx-camera text-lg sm:text-xl'></i><span>เปิดกล้อง</span>`;
            
            const uploadBtn = document.getElementById("uploadBtn");
            uploadBtn.disabled = true;
            uploadBtn.classList.remove("active");
        }

        window.addEventListener('beforeunload', stopCameraStream);
    </script>
</body>
</html>
