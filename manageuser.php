<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API (รับค่า POST จากหน้า manageuser.php เอง) =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    try {
        // 1. ดึงข้อมูลสาขาทั้งหมด
        if ($action === 'getBranches') {
            $sql = "SELECT branch_id, branch_name, status FROM branches ORDER BY branch_id ASC";
            $result = $conn->query($sql);
            if (!$result) {
                throw new Exception("เกิดข้อผิดพลาดในการดึงข้อมูลสาขา: " . $conn->error);
            }

            $branches = [];
            while ($row = $result->fetch_assoc()) {
                $branches[] = [
                    'code'   => trim($row['branch_id']),
                    'name'   => trim($row['branch_name']) ?: trim($row['branch_id']),
                    'status' => trim($row['status']) ?: 'เปิด'
                ];
            }
            echo json_encode(['success' => true, 'data' => $branches]);
            exit;
        }

        // 2. ดึงข้อมูลผู้ใช้งานทั้งหมด
        if ($action === 'getAllUsers') {
            $sql = "SELECT user_id, user_code, username, email, full_name, userrole, status_user, branches, created_at 
                    FROM users 
                    ORDER BY user_id DESC";
            $result = $conn->query($sql);
            if (!$result) {
                throw new Exception("เกิดข้อผิดพลาดในการดึงข้อมูลผู้ใช้: " . $conn->error);
            }

            $usersList = [];
            while ($row = $result->fetch_assoc()) {
                $dateStr = '-';
                if (!empty($row['created_at'])) {
                    $ts = strtotime($row['created_at']);
                    $dateStr = $ts ? date('d/m/Y H:i', $ts) : $row['created_at'];
                }

                $usersList[] = [
                    'id'       => !empty($row['user_code']) ? $row['user_code'] : (string)$row['user_id'],
                    'username' => trim($row['username']),
                    'email'    => trim($row['email']),
                    'name'     => trim($row['full_name']) ?: trim($row['username']),
                    'role'     => trim($row['userrole']) ?: 'staff',
                    'status'   => trim($row['status_user']) ?: 'pending',
                    'branches' => trim($row['branches'] ?? ''),
                    'date'     => $dateStr
                ];
            }
            echo json_encode(['success' => true, 'data' => $usersList]);
            exit;
        }

        // 3. อัปเดตสถานะแบบรวดเร็ว (อนุมัติ / ปฏิเสธ)
        if ($action === 'updateUserStatus') {
            $username  = trim($_POST['username'] ?? '');
            $newStatus = trim($_POST['newStatus'] ?? '');

            if ($username === '' || $newStatus === '') {
                throw new Exception("ข้อมูลไม่ครบถ้วน");
            }

            $stmt = $conn->prepare("UPDATE users SET status_user = ? WHERE username = ?");
            $stmt->bind_param("ss", $newStatus, $username);
            $stmt->execute();

            if ($stmt->affected_rows === 0) {
                // เช็คว่ามี user นี้อยู่จริงหรือไม่ (เผื่อสถานะเหมือนเดิม)
                $stmtChk = $conn->prepare("SELECT user_id FROM users WHERE username = ? LIMIT 1");
                $stmtChk->bind_param("s", $username);
                $stmtChk->execute();
                if ($stmtChk->get_result()->num_rows === 0) {
                    $stmtChk->close();
                    $stmt->close();
                    throw new Exception("ไม่พบผู้ใช้งานนี้ในระบบ");
                }
                $stmtChk->close();
            }
            $stmt->close();

            echo json_encode(['success' => true, 'message' => "อัปเดตสถานะของ {$username} สำเร็จ"]);
            exit;
        }

        // 4. บันทึกการแก้ไขข้อมูลผู้ใช้
        if ($action === 'saveUserEdit') {
            $originalUsername = trim($_POST['originalUsername'] ?? '');
            $username         = trim($_POST['username'] ?? '');
            $email            = trim($_POST['email'] ?? '');
            $name             = trim($_POST['name'] ?? '');
            $password         = trim($_POST['password'] ?? '');
            $role             = trim($_POST['role'] ?? 'staff');
            $status           = trim($_POST['status'] ?? 'approved');
            $branches         = trim($_POST['branches'] ?? '');

            if ($originalUsername === '' || $username === '' || $email === '' || $name === '') {
                throw new Exception("กรุณากรอกข้อมูลสำคัญให้ครบถ้วน");
            }

            // ตรวจสอบว่ามีผู้ใช้งานเดิมอยู่จริงหรือไม่
            $stmtExist = $conn->prepare("SELECT user_id FROM users WHERE username = ? LIMIT 1");
            $stmtExist->bind_param("s", $originalUsername);
            $stmtExist->execute();
            $resExist = $stmtExist->get_result();
            if ($resExist->num_rows === 0) {
                $stmtExist->close();
                throw new Exception("ไม่พบข้อมูลผู้ใช้ที่ต้องการแก้ไข");
            }
            $userRow = $resExist->fetch_assoc();
            $targetUserId = $userRow['user_id'];
            $stmtExist->close();

            // เช็คว่าถ้าแก้ Username ห้ามซ้ำกับคนอื่น
            if (strtolower($username) !== strtolower($originalUsername)) {
                $stmtDup = $conn->prepare("SELECT user_id FROM users WHERE LOWER(username) = LOWER(?) AND user_id != ? LIMIT 1");
                $stmtDup->bind_param("si", $username, $targetUserId);
                $stmtDup->execute();
                if ($stmtDup->get_result()->num_rows > 0) {
                    $stmtDup->close();
                    throw new Exception("Username นี้มีคนใช้แล้ว");
                }
                $stmtDup->close();
            }

            // เช็ค Email ซ้ำกับคนอื่น
            $stmtDupEmail = $conn->prepare("SELECT user_id FROM users WHERE LOWER(email) = LOWER(?) AND user_id != ? LIMIT 1");
            $stmtDupEmail->bind_param("si", $email, $targetUserId);
            $stmtDupEmail->execute();
            if ($stmtDupEmail->get_result()->num_rows > 0) {
                $stmtDupEmail->close();
                throw new Exception("อีเมลนี้มีคนใช้แล้ว");
            }
            $stmtDupEmail->close();

            // ถ้าระบุรหัสผ่านใหม่มา ให้แปลงเป็น SHA-256 ก่อนบันทึก
            if ($password !== '') {
                $hashedPass = hash('sha256', $password);
                $stmtUpd = $conn->prepare("UPDATE users SET username = ?, email = ?, full_name = ?, password = ?, userrole = ?, status_user = ?, branches = ? WHERE user_id = ?");
                $stmtUpd->bind_param("sssssssi", $username, $email, $name, $hashedPass, $role, $status, $branches, $targetUserId);
            } else {
                $stmtUpd = $conn->prepare("UPDATE users SET username = ?, email = ?, full_name = ?, userrole = ?, status_user = ?, branches = ? WHERE user_id = ?");
                $stmtUpd->bind_param("ssssssi", $username, $email, $name, $role, $status, $branches, $targetUserId);
            }

            if (!$stmtUpd->execute()) {
                $err = $stmtUpd->error;
                $stmtUpd->close();
                throw new Exception($err);
            }
            $stmtUpd->close();

            echo json_encode(['success' => true, 'message' => 'แก้ไขข้อมูลผู้ใช้สำเร็จ']);
            exit;
        }

        // 5. เพิ่มผู้ใช้ใหม่โดย Admin
        if ($action === 'addNewUserByAdmin') {
            $name     = trim($_POST['name'] ?? '');
            $username = trim($_POST['username'] ?? '');
            $email    = trim($_POST['email'] ?? '');
            $password = trim($_POST['password'] ?? '');
            $role     = trim($_POST['role'] ?? 'staff');
            $status   = trim($_POST['status'] ?? 'approved');
            $branches = trim($_POST['branches'] ?? '');

            if ($name === '' || $username === '' || $email === '' || $password === '') {
                throw new Exception("กรุณากรอกข้อมูลสำคัญให้ครบถ้วน");
            }

            // เช็ค Username หรือ Email ซ้ำ
            $stmtDup = $conn->prepare("SELECT username, email FROM users WHERE LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?) LIMIT 1");
            $stmtDup->bind_param("ss", $username, $email);
            $stmtDup->execute();
            $resDup = $stmtDup->get_result();
            if ($dup = $resDup->fetch_assoc()) {
                $stmtDup->close();
                if (strtolower(trim($dup['username'])) === strtolower($username)) {
                    throw new Exception("Username นี้มีคนใช้แล้ว กรุณาตั้งใหม่");
                }
                if (strtolower(trim($dup['email'])) === strtolower($email)) {
                    throw new Exception("อีเมลนี้มีคนใช้แล้ว กรุณาใช้อีเมลอื่น");
                }
            }
            $stmtDup->close();

            $newUserCode = 'USR_' . sprintf('%.0f', round(microtime(true) * 1000));
            $hashedPass  = hash('sha256', $password);

            $stmtIns = $conn->prepare("INSERT INTO users (user_code, username, email, full_name, password, userrole, status_user, branches) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtIns->bind_param("ssssssss", $newUserCode, $username, $email, $name, $hashedPass, $role, $status, $branches);

            if (!$stmtIns->execute()) {
                $err = $stmtIns->error;
                $stmtIns->close();
                throw new Exception($err);
            }
            $stmtIns->close();

            echo json_encode(['success' => true, 'message' => 'เพิ่มผู้ใช้งานเข้าระบบสำเร็จ']);
            exit;
        }

        // 6. ลบผู้ใช้
        if ($action === 'deleteUser') {
            $username = trim($_POST['username'] ?? '');

            $stmtDel = $conn->prepare("DELETE FROM users WHERE username = ?");
            $stmtDel->bind_param("s", $username);
            $stmtDel->execute();

            if ($stmtDel->affected_rows === 0) {
                $stmtDel->close();
                throw new Exception("ไม่พบผู้ใช้ที่ต้องการลบ");
            }
            $stmtDel->close();

            echo json_encode(['success' => true, 'message' => 'ลบผู้ใช้สำเร็จ']);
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
    <title>StockFlow - จัดการผู้ใช้งาน (Admin)</title>
    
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
        body { font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; background-color: #F4F6F9; }
        .content-area::-webkit-scrollbar { width: 6px; }
        .content-area::-webkit-scrollbar-thumb { background-color: #cbd5e1; border-radius: 4px; }
        
        /* Custom Styles for Multiple Select Dropdown */
        .dropdown-check-list {
            position: relative;
            width: 100%;
        }
        .dropdown-check-list .anchor {
            position: relative;
            cursor: pointer;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .dropdown-check-list .items {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: white;
            border: 1px solid #e5e7eb;
            border-top: none;
            border-radius: 0 0 0.5rem 0.5rem;
            max-height: 200px;
            overflow-y: auto;
            z-index: 50;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
        }
        .dropdown-check-list.visible .items {
            display: block;
        }
        .dropdown-check-list.visible .anchor {
            border-bottom-left-radius: 0;
            border-bottom-right-radius: 0;
            border-bottom: 1px transparent;
        }
        .dropdown-check-list .items li {
            list-style: none;
            padding: 8px 12px;
            cursor: pointer;
            transition: background-color 0.2s;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .dropdown-check-list .items li:hover:not(.closed-branch) {
            background-color: #f3f4f6;
        }
        .dropdown-check-list .items li.closed-branch {
            opacity: 0.5;
            background-color: #f9fafb;
            cursor: not-allowed;
        }
        .dropdown-check-list .items li.closed-branch label,
        .dropdown-check-list .items li.closed-branch input {
            cursor: not-allowed;
        }
    </style>
</head>
<body class="flex h-screen overflow-hidden text-gray-800 relative" onclick="closeBranchFilterIfClickedOutside(event)">

    <!-- Loading Overlay -->
    <div id="loadingOverlay" class="fixed inset-0 bg-white/90 z-[60] flex flex-col items-center justify-center backdrop-blur-sm">
        <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
        <p class="text-gray-600 font-medium" id="loadingText">กำลังโหลดข้อมูลผู้ใช้งาน...</p>
    </div>

    <!-- ================= Overlay สำหรับมือถือ / แท็บเล็ต ================= -->
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden transition-opacity" onclick="toggleSidebar()"></div>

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

                        <a href="managetime.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                            <i class='bx bx-calendar-check text-xl shrink-0'></i>
                            <span class="text-sm font-medium">จัดการเข้าออกงาน (Admin)</span>
                        </a>
                        
                        <a href="managebranch.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-gray-300 hover:bg-white/10 transition">
                            <i class='bx bx-store-alt text-xl shrink-0'></i>
                            <span class="text-sm font-medium">จัดการสาขา (Admin)</span>
                        </a>

                        <a href="manageuser.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl bg-primary text-white shadow-lg transition">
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
    <main class="flex-1 flex flex-col h-screen w-full relative">
        
        <!-- Topbar -->
        <header class="bg-white px-4 md:px-8 py-4 flex items-center justify-between border-b border-gray-100 shadow-sm z-10 shrink-0">
            <div class="flex items-center gap-3">
                <button class="lg:hidden text-gray-600 hover:text-primary transition flex items-center" onclick="toggleSidebar()">
                    <i class='bx bx-menu text-3xl'></i>
                </button>
                <h2 class="text-lg md:text-2xl font-semibold">จัดการผู้ใช้งานระบบ</h2>
            </div>
            
            <div class="flex items-center gap-2 md:gap-4">
                <div class="text-gray-500 font-medium tracking-wide text-sm md:text-base font-mono bg-gray-100 px-3 py-1.5 rounded-lg" id="currentTime">
                    --:--:--
                </div>
            </div>
        </header>

        <!-- Page Content -->
        <div class="p-4 md:p-8 content-area overflow-y-auto">
            
            <!-- Filter & Search & Add -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 md:p-6 mb-6 flex flex-col xl:flex-row xl:items-center justify-between gap-4">
                <div class="flex flex-wrap gap-2">
                    <button onclick="filterStatus('all')" id="btn-filter-all" class="px-4 py-2 rounded-lg text-sm font-medium bg-primary text-white shadow-sm transition">ทั้งหมด</button>
                    <button onclick="filterStatus('pending')" id="btn-filter-pending" class="px-4 py-2 rounded-lg text-sm font-medium bg-gray-100 text-gray-600 hover:bg-gray-200 transition">รออนุมัติ</button>
                    <button onclick="filterStatus('approved')" id="btn-filter-approved" class="px-4 py-2 rounded-lg text-sm font-medium bg-gray-100 text-gray-600 hover:bg-gray-200 transition">อนุมัติแล้ว</button>
                </div>
                <div class="flex flex-col sm:flex-row gap-3 w-full xl:w-auto">
                    <!-- Searchable Dropdown สาขา -->
                    <div class="relative w-full sm:w-auto shrink-0">
                        <button type="button" id="branchDropdownBtn" onclick="toggleBranchFilterDropdown(event)" class="w-full sm:w-auto h-11 sm:h-10 bg-white border border-gray-300 text-gray-700 px-3.5 rounded-lg focus:ring-primary focus:border-primary shadow-sm flex justify-between items-center text-sm transition disabled:bg-gray-100 disabled:cursor-not-allowed">
                            <span id="selectedBranchText" class="truncate">กำลังโหลด...</span>
                            <i class='bx bx-chevron-down text-lg text-gray-400 shrink-0 ml-2 leading-none'></i>
                        </button>

                        <!-- เมนู Dropdown -->
                        <div id="branchDropdownMenu" class="hidden absolute left-0 sm:left-auto sm:right-0 z-50 w-full sm:w-60 min-w-[220px] mt-1.5 bg-white border border-gray-200 rounded-xl shadow-xl">
                            <div class="p-2 border-b border-gray-100">
                                <div class="relative">
                                    <i class='bx bx-search absolute left-3 top-2.5 text-gray-400'></i>
                                    <input type="text" id="branchSearchInput" onkeyup="filterBranchDropdownList()" class="w-full pl-9 pr-3 py-1.5 border border-gray-300 rounded-lg text-base sm:text-sm focus:outline-none focus:ring-1 focus:ring-primary" placeholder="ค้นหาสาขา...">
                                </div>
                            </div>
                            <ul id="branchFilterList" class="max-h-52 overflow-y-auto py-1">
                                <!-- รายชื่อสาขาจะถูกสร้างด้วย JS -->
                            </ul>
                        </div>
                    </div>

                    <div class="relative w-full sm:w-64 flex items-center">
                      <i class='bx bx-search absolute left-3 text-gray-400 text-lg pointer-events-none'></i>
                      <input type="text" id="searchInput" onkeyup="searchUser()" class="w-full h-11 sm:h-10 pl-10 pr-3 border border-gray-300 rounded-lg focus:ring-primary focus:border-primary outline-none text-sm shadow-sm" placeholder="ค้นหาชื่อ, อีเมล หรือ สาขา...">
                    </div>
                    <button onclick="openModal('addModal')" class="h-11 sm:h-10 bg-primary hover:bg-indigo-700 text-white px-4 rounded-lg font-medium shadow-sm transition flex items-center justify-center gap-2 whitespace-nowrap text-sm">
                        <i class='bx bx-user-plus text-lg'></i> เพิ่มผู้ใช้งาน
                    </button>
                </div>
            </div>

            <!-- Table -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                <div class="overflow-x-auto w-full">
                    <table class="w-full text-left whitespace-nowrap">
                        <thead class="bg-gray-50 text-xs text-gray-500 uppercase border-b border-gray-100">
                            <tr>
                                <th class="py-4 px-6 font-medium">ชื่อ-นามสกุล</th>
                                <th class="py-4 px-6 font-medium">ข้อมูลล็อกอิน</th>
                                <th class="py-4 px-6 font-medium">สาขา</th>
                                <th class="py-4 px-6 font-medium">สิทธิ์ (Role)</th>
                                <th class="py-4 px-6 font-medium text-center">สถานะ</th>
                                <th class="py-4 px-6 font-medium text-center">จัดการ</th>
                            </tr>
                        </thead>
                        <tbody id="userTableBody" class="text-sm divide-y divide-gray-50">
                            <!-- JS Will Inject Data Here -->
                        </tbody>
                    </table>
                </div>
                <div id="emptyState" class="hidden py-12 flex-col items-center justify-center text-gray-400">
                    <i class='bx bx-user-x text-5xl mb-3 opacity-50'></i>
                    <p>ไม่พบข้อมูลผู้ใช้งาน</p>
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

    <!-- ================= Add User Modal ================= -->
    <div id="addModal" class="fixed inset-0 bg-black/60 hidden items-center justify-center z-50 backdrop-blur-sm transition-opacity opacity-0">
        <div class="bg-white rounded-2xl shadow-2xl w-[90%] max-w-lg overflow-hidden transform scale-95 transition-transform max-h-[90vh] flex flex-col" id="addModalContent">
            <div class="bg-gray-50 p-5 border-b flex justify-between items-center shrink-0">
                <h3 class="font-bold text-gray-800 text-lg flex items-center gap-2"><i class='bx bx-user-plus text-primary text-xl'></i> เพิ่มผู้ใช้งานใหม่</h3>
                <button onclick="closeModal('addModal')" class="text-gray-400 hover:text-gray-600 text-2xl"><i class='bx bx-x'></i></button>
            </div>
            <div class="p-6 space-y-4 overflow-y-auto">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">ชื่อ-นามสกุล <span class="text-red-500">*</span></label>
                        <input type="text" id="addName" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition" placeholder="ระบุชื่อ-นามสกุล">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">ชื่อผู้ใช้งาน (Username) <span class="text-red-500">*</span></label>
                        <input type="text" id="addUsername" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition" placeholder="เช่น username123">
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">อีเมล <span class="text-red-500">*</span></label>
                        <input type="email" id="addEmail" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition" placeholder="email@example.com">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">รหัสผ่าน <span class="text-red-500">*</span></label>
                        <input type="text" id="addPassword" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition" placeholder="กำหนดรหัสผ่าน">
                    </div>
                </div>
                
                <!-- เลือกสาขาแบบ Custom Dropdown Checkbox -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">สาขา <span class="text-red-500">*</span></label>
                    <div id="addBranchesDropdown" class="dropdown-check-list bg-gray-50 border border-gray-300 rounded-lg focus-within:bg-white focus-within:border-primary transition">
                        <div class="anchor px-4 py-2.5 outline-none" onclick="toggleDropdown('addBranchesDropdown')">
                            <span id="addBranchesText" class="text-gray-500">เลือกสาขา</span>
                            <i class='bx bx-chevron-down text-xl text-gray-400'></i>
                        </div>
                        <ul id="addBranchesList" class="items">
                            <!-- สาขาจะโหลดมาแสดงตรงนี้ -->
                        </ul>
                    </div>
                </div>
                
                <hr class="border-gray-100 border-dashed my-2">

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">สิทธิ์การใช้งาน (Role)</label>
                        <select id="addRole" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition">
                            <option value="staff">Staff (พนักงานทั่วไป)</option>
                            <option value="admin">Admin (ผู้ดูแลระบบ)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">สถานะเริ่มต้น (Status)</label>
                        <select id="addStatus" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition">
                            <option value="approved">อนุมัติแล้ว (Approved)</option>
                            <option value="pending">รอตรวจสอบ (Pending)</option>
                            <option value="rejected">ระงับการใช้งาน (Rejected)</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="p-5 border-t bg-gray-50 flex gap-3 shrink-0">
                <button onclick="closeModal('addModal')" class="flex-1 px-4 py-2.5 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 rounded-lg font-medium transition shadow-sm">ยกเลิก</button>
                <button onclick="saveNewUser()" class="flex-1 px-4 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-lg font-medium transition shadow-sm">เพิ่มผู้ใช้งาน</button>
            </div>
        </div>
    </div>

    <!-- ================= Edit User Modal ================= -->
    <div id="editModal" class="fixed inset-0 bg-black/60 hidden items-center justify-center z-50 backdrop-blur-sm transition-opacity opacity-0">
        <div class="bg-white rounded-2xl shadow-2xl w-[90%] max-w-lg overflow-hidden transform scale-95 transition-transform flex flex-col max-h-[90vh]" id="editModalContent">
            <div class="bg-gray-50 p-5 border-b flex justify-between items-center shrink-0">
                <h3 class="font-bold text-gray-800 text-lg flex items-center gap-2"><i class='bx bx-edit text-primary text-xl'></i> แก้ไขข้อมูลผู้ใช้งาน</h3>
                <button onclick="closeModal('editModal')" class="text-gray-400 hover:text-gray-600 text-2xl"><i class='bx bx-x'></i></button>
            </div>
            <div class="p-6 space-y-4 overflow-y-auto">
                <input type="hidden" id="editOriginalUsername">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">ชื่อ-นามสกุล <span class="text-red-500">*</span></label>
                        <input type="text" id="editName" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">ชื่อผู้ใช้งาน (Username) <span class="text-red-500">*</span></label>
                        <input type="text" id="editUsername" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition">
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">อีเมล <span class="text-red-500">*</span></label>
                        <input type="email" id="editEmail" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">รหัสผ่านใหม่ <span class="text-xs text-gray-400 font-normal">(เว้นว่างถ้าไม่เปลี่ยน)</span></label>
                        <input type="text" id="editPassword" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition" placeholder="ตั้งรหัสผ่านใหม่...">
                    </div>
                </div>

                <!-- แก้ไขสาขาแบบ Custom Dropdown Checkbox -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">สาขา <span class="text-red-500">*</span></label>
                    <div id="editBranchesDropdown" class="dropdown-check-list bg-gray-50 border border-gray-300 rounded-lg focus-within:bg-white focus-within:border-primary transition">
                        <div class="anchor px-4 py-2.5 outline-none" onclick="toggleDropdown('editBranchesDropdown')">
                            <span id="editBranchesText" class="text-gray-500">เลือกสาขา</span>
                            <i class='bx bx-chevron-down text-xl text-gray-400'></i>
                        </div>
                        <ul id="editBranchesList" class="items">
                            <!-- สาขาจะโหลดมาแสดงตรงนี้ -->
                        </ul>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">สิทธิ์การใช้งาน (Role)</label>
                        <select id="editRole" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition">
                            <option value="admin">Admin (ผู้ดูแลระบบ)</option>
                            <option value="staff">Staff (พนักงานทั่วไป)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">สถานะ (Status)</label>
                        <select id="editStatus" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-primary outline-none transition">
                            <option value="approved">อนุมัติแล้ว (Approved)</option>
                            <option value="pending">รอตรวจสอบ (Pending)</option>
                            <option value="rejected">ระงับการใช้งาน (Rejected)</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="p-5 border-t bg-gray-50 flex gap-3 shrink-0">
                <button onclick="closeModal('editModal')" class="flex-1 px-4 py-2.5 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 rounded-lg font-medium transition shadow-sm">ยกเลิก</button>
                <button onclick="saveEdit()" class="flex-1 px-4 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-lg font-medium transition shadow-sm">บันทึกข้อมูล</button>
            </div>
        </div>
    </div>

    <!-- ================= Delete Confirm Modal ================= -->
    <div id="deleteModal" class="fixed inset-0 bg-black/60 hidden items-center justify-center z-50 backdrop-blur-sm transition-opacity opacity-0">
        <div class="bg-white rounded-2xl shadow-2xl w-[90%] max-w-sm p-6 text-center transform scale-95 transition-transform" id="deleteModalContent">
            <div class="w-16 h-16 bg-red-100 text-red-500 rounded-full flex items-center justify-center text-3xl mx-auto mb-4">
                <i class='bx bx-trash'></i>
            </div>
            <h3 class="text-xl font-bold text-gray-800 mb-2">ยืนยันการลบผู้ใช้</h3>
            <p class="text-gray-500 text-sm mb-6">คุณแน่ใจหรือไม่ที่จะลบ <span id="deleteUserName" class="font-bold text-gray-700"></span>? <br>การกระทำนี้ไม่สามารถย้อนกลับได้</p>
            <input type="hidden" id="deleteUsername">
            <div class="flex gap-3">
                <button onclick="closeModal('deleteModal')" class="flex-1 px-4 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg font-medium transition">ยกเลิก</button>
                <button onclick="confirmDelete()" class="flex-1 px-4 py-2.5 bg-red-500 hover:bg-red-600 text-white rounded-lg font-medium transition">ยืนยันลบ</button>
            </div>
        </div>
    </div>

    <!-- ================= Toast Alert ================= -->
    <div id="toast" class="fixed top-4 right-4 z-[70] transform transition-all duration-300 translate-y-[-100%] opacity-0 bg-green-500 text-white px-6 py-3 rounded-xl shadow-lg flex items-center gap-3">
        <i class='bx bx-check-circle text-xl'></i>
        <span id="toastMsg" class="font-medium text-sm">ทำรายการสำเร็จ</span>
    </div>

    <!-- Scripts -->
    <script>
        let currentUserSession = null;
        let usersData = [];
        let branchesData = [];
        let branchFilterArray = [];
        let currentSelectedBranchFilter = '';
        let currentFilter = 'all';
        let filteredUsers = [];
        let currentPage = 1;
        const rowsPerPage = 10;

        // ฟังก์ชันช่วยแปลงรหัสสาขาเป็นข้อมูลสาขา (ชื่อ, สถานะ)
        function getBranchInfo(code) {
            const trimmedCode = code.trim();
            const found = branchesData.find(br => br.code === trimmedCode);
            return {
                code: trimmedCode,
                name: found ? found.name : trimmedCode,
                isClosed: found ? (String(found.status).trim() === 'ปิด') : false
            };
        }

        // ฟังก์ชันป้องกัน XSS เบื้องต้นเวลาแทรกข้อความใน HTML
        function escapeHtml(str) {
            return String(str ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        // ฟังก์ชันแสดง Popup ดูรายชื่อสาขาทั้งหมดของพนักงาน (กรณีมีหลายสาขา)
        function showAllBranchesModal(username) {
            const user = usersData.find(u => u.username === username);
            if (!user || !user.branches) return;

            const codes = user.branches.split(',').map(b => b.trim()).filter(Boolean);
            const badgesHtml = codes.map(code => {
                const info = getBranchInfo(code);
                const badgeClass = info.isClosed
                    ? 'bg-red-50 text-red-600 border-red-200'
                    : 'bg-indigo-50 text-indigo-700 border-indigo-100';
                const closedText = info.isClosed ? ' (ปิด)' : '';
                return `<span class="inline-flex items-center border px-2.5 py-1 rounded-lg text-xs font-medium ${badgeClass}">${escapeHtml(info.name)}${closedText}</span>`;
            }).join('');

            Swal.fire({
                title: `<span class="text-lg font-semibold text-gray-800">สาขาของ ${escapeHtml(user.name)}</span>`,
                html: `
                    <div class="text-xs text-gray-500 mb-3">สังกัดทั้งหมด ${codes.length} สาขา</div>
                    <div class="flex flex-wrap gap-1.5 justify-center max-h-72 overflow-y-auto p-2 bg-gray-50 rounded-xl border border-gray-100">
                        ${badgesHtml}
                    </div>
                `,
                confirmButtonText: 'ปิด',
                confirmButtonColor: '#5B4EFA',
                width: '520px'
            });
        }

        // ฟังก์ชันส่ง Request ไปยัง manageuser.php เอง
        async function postToSelf(action, params = {}) {
            const formData = new URLSearchParams();
            formData.append('action', action);
            for (const key in params) {
                formData.append(key, params[key]);
            }

            const response = await fetch('manageuser.php', {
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
            document.getElementById('loadingOverlay').classList.add('hidden');
            document.getElementById('loadingOverlay').classList.remove('flex');
            Swal.fire({
                icon: 'warning',
                title: 'กรุณาเข้าสู่ระบบ',
                text: 'คุณต้องเข้าสู่ระบบก่อนใช้งานหน้านี้',
                confirmButtonText: 'ไปหน้าเข้าสู่ระบบ',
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
            document.getElementById('loadingOverlay').classList.add('hidden');
            document.getElementById('loadingOverlay').classList.remove('flex');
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
                if (result.isConfirmed) { window.location.href = "index.php"; }
            });
        }
        
        function checkSession() {
            const sessionStr = localStorage.getItem('clinicSession');
            
            if (!sessionStr) {
                showLoginRequiredAlert();
                return false;
            }

            const session = JSON.parse(sessionStr);
            const now = new Date().getTime();

            if (now > session.expiry) {
                localStorage.removeItem('clinicSession');
                showSessionExpiredAlert();
                return false;
            }

            currentUserSession = session.user;

            if (currentUserSession.role !== 'admin' && currentUserSession.role !== 'superadmin') {
                document.getElementById('loadingOverlay').classList.add('hidden');
                document.getElementById('loadingOverlay').classList.remove('flex');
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
                }).then((result) => {
                    if (result.isConfirmed) { window.location.href = "POS.php"; }
                });
                return false;
            }

            const sidebarName = document.getElementById('staffNameDisplay');
            const sidebarRole = document.getElementById('staffRoleDisplay');
            if (sidebarName) sidebarName.innerText = currentUserSession.name;
            if (sidebarRole) sidebarRole.innerText = currentUserSession.role.toUpperCase();

            const adminMenu = document.getElementById('adminSidebarMenu');
            if (adminMenu) {
                adminMenu.classList.remove('hidden');
                adminMenu.classList.add('flex');
            }
            const stockMenu = document.getElementById('adminStockMenu');
            if (stockMenu) stockMenu.classList.remove('hidden');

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
        document.getElementById('currentTime').innerText = new Date().toLocaleTimeString('th-TH');

        function setLoading(isLoading, text = 'กำลังโหลดข้อมูล...') {
            const overlay = document.getElementById('loadingOverlay');
            const loadingText = document.getElementById('loadingText');
            if (loadingText) loadingText.innerText = text;
            if (isLoading) {
                overlay.classList.remove('hidden');
                overlay.classList.add('flex');
            } else {
                overlay.classList.add('hidden');
                overlay.classList.remove('flex');
            }
        }

        // ---------------- Searchable Dropdown สาขา ----------------
        function toggleBranchFilterDropdown(e) {
            e.stopPropagation();
            const btn = document.getElementById('branchDropdownBtn');
            if (btn && btn.disabled) return;
            const menu = document.getElementById('branchDropdownMenu');
            menu.classList.toggle('hidden');
            if (!menu.classList.contains('hidden')) {
                document.getElementById('branchSearchInput').focus();
            }
        }

        function closeBranchFilterIfClickedOutside(e) {
            const menu = document.getElementById('branchDropdownMenu');
            const btn = document.getElementById('branchDropdownBtn');
            if (menu && btn && !menu.contains(e.target) && !btn.contains(e.target)) {
                menu.classList.add('hidden');
            }
        }

        function selectBranchFilter(branchCode, branchName) {
            currentSelectedBranchFilter = branchCode;
            document.getElementById('selectedBranchText').innerText = (branchCode === '') ? 'ทั้งหมด (ทุกสาขา)' : branchName;
            document.getElementById('branchDropdownMenu').classList.add('hidden');
            document.getElementById('branchSearchInput').value = '';

            filterBranchDropdownList();
            renderTable();
        }

        function filterBranchDropdownList() {
            const keyword = document.getElementById('branchSearchInput').value.toLowerCase();
            const listEl = document.getElementById('branchFilterList');
            listEl.innerHTML = '';

            const filtered = branchFilterArray.filter(b =>
                b.name.toLowerCase().includes(keyword) || b.code.toLowerCase().includes(keyword)
            );

            if (filtered.length === 0) {
                listEl.innerHTML = `<li class="px-4 py-3 text-sm text-gray-500 text-center">ไม่พบสาขา</li>`;
                return;
            }

            filtered.forEach(branch => {
                const isSelected = branch.code === currentSelectedBranchFilter;
                const display = branch.name + (branch.status === 'ปิด' ? ' (ปิด)' : '');
                const safeName = branch.name.replace(/'/g, "\\'");

                listEl.innerHTML += `
                    <li onclick="selectBranchFilter('${branch.code}', '${safeName}')" class="px-4 py-2.5 text-sm text-gray-700 hover:bg-indigo-50 hover:text-indigo-700 cursor-pointer flex justify-between items-center transition ${isSelected ? 'bg-indigo-50 text-indigo-700 font-medium' : ''}">
                        <span class="truncate">${escapeHtml(display)}</span>
                        ${isSelected ? "<i class='bx bx-check text-lg shrink-0'></i>" : ""}
                    </li>
                `;
            });
        }

        function initBranchFilterDropdown() {
            const btn = document.getElementById('branchDropdownBtn');
            const textEl = document.getElementById('selectedBranchText');
            branchFilterArray = [];

            if (branchesData && branchesData.length > 0) {
                branchFilterArray.push({ code: '', name: 'ทั้งหมด', status: 'เปิด' });
                branchesData.forEach(b => {
                    branchFilterArray.push({
                        code: b.code,
                        name: b.name,
                        status: b.status ? String(b.status).trim() : 'เปิด'
                    });
                });
                currentSelectedBranchFilter = '';
                textEl.innerText = 'ทั้งหมด (ทุกสาขา)';
                btn.disabled = false;
            } else {
                currentSelectedBranchFilter = '';
                textEl.innerText = 'ไม่มีข้อมูลสาขา';
                btn.disabled = true;
            }

            filterBranchDropdownList();
        }

        // Custom Dropdown Logic (สำหรับ Modal เพิ่ม/แก้ไข)
        function toggleDropdown(id) {
            const el = document.getElementById(id);
            if (el.classList.contains('visible')) {
                el.classList.remove('visible');
            } else {
                document.querySelectorAll('.dropdown-check-list').forEach(d => d.classList.remove('visible'));
                el.classList.add('visible');
            }
        }

        document.addEventListener('click', function(event) {
            const dropdowns = document.querySelectorAll('.dropdown-check-list');
            let clickedInside = false;
            dropdowns.forEach(dropdown => {
                if (dropdown.contains(event.target)) {
                    clickedInside = true;
                }
            });
            if (!clickedInside) {
                dropdowns.forEach(dropdown => dropdown.classList.remove('visible'));
            }
        });

        function updateDropdownText(listId, textId) {
            const checkboxes = document.querySelectorAll(`#${listId} input[type="checkbox"]:checked`);
            const textSpan = document.getElementById(textId);
            
            if (checkboxes.length === 0) {
                textSpan.innerText = 'เลือกสาขา';
                textSpan.classList.add('text-gray-500');
                textSpan.classList.remove('text-gray-800', 'font-medium');
            } else {
                textSpan.innerText = `${checkboxes.length} Selected`;
                textSpan.classList.remove('text-gray-500');
                textSpan.classList.add('text-gray-800', 'font-medium');
            }
        }

        function getSelectedCheckboxes(listId) {
            const checkboxes = document.querySelectorAll(`#${listId} input[type="checkbox"]:checked`);
            let values = [];
            checkboxes.forEach(cb => values.push(cb.value));
            return values.join(',');
        }

        function buildBranchCheckboxes(containerId, textId) {
            const container = document.getElementById(containerId);
            let html = '';
            branchesData.forEach((b, index) => {
                const statusStr = b.status ? String(b.status).trim() : '';
                const isClosed = statusStr === 'ปิด';
                
                const liClass = isClosed ? 'closed-branch' : '';
                const statusBadge = isClosed ? '<span class="ml-auto text-xs bg-red-100 text-red-600 px-2 py-0.5 rounded">ปิด</span>' : '';
                const inputId = `${containerId}_cb_${index}`;
                const disabledAttr = isClosed ? 'disabled' : '';
                
                html += `
                    <li class="${liClass}">
                        <input type="checkbox" id="${inputId}" value="${escapeHtml(b.code)}" onchange="updateDropdownText('${containerId}', '${textId}')" class="w-4 h-4 text-primary bg-gray-100 border-gray-300 rounded focus:ring-primary focus:ring-2" ${disabledAttr}>
                        <label for="${inputId}" class="flex-1 flex items-center w-full">
                            ${escapeHtml(b.name)} <span class="text-gray-400 text-xs ml-1">(${escapeHtml(b.code)})</span>
                            ${statusBadge}
                        </label>
                    </li>
                `;
            });
            container.innerHTML = html;
        }

        async function loadBranchesData() {
            try {
                const res = await postToSelf('getBranches');
                if (res.success) {
                    branchesData = res.data || [];
                    branchesData.sort((a, b) => {
                        const statusA = a.status ? String(a.status).trim() : '';
                        const statusB = b.status ? String(b.status).trim() : '';
                        
                        if (statusA === 'ปิด' && statusB !== 'ปิด') return 1;
                        if (statusA !== 'ปิด' && statusB === 'ปิด') return -1;
                        
                        const codeA = a.code ? String(a.code) : '';
                        const codeB = b.code ? String(b.code) : '';
                        return codeA.localeCompare(codeB);
                    });

                    initBranchFilterDropdown();
                    buildBranchCheckboxes('addBranchesList', 'addBranchesText');
                    buildBranchCheckboxes('editBranchesList', 'editBranchesText');
                }
            } catch (err) {
                console.error('Load branches error:', err);
            }
        }

        async function loadUsersFromSheet() {
            setLoading(true, 'กำลังโหลดข้อมูลผู้ใช้งาน...');
            try {
                const res = await postToSelf('getAllUsers');
                if (res.success) {
                    usersData = res.data || [];
                    renderTable();
                } else {
                    showToast('เกิดข้อผิดพลาดในการโหลดข้อมูล: ' + res.message, true);
                }
            } catch (err) {
                showToast('เกิดข้อผิดพลาดในการโหลดข้อมูล: ' + err.message, true);
            } finally {
                await document.fonts.ready;
                setLoading(false);
            }
        }

        function renderTable() {
            const searchTerm = document.getElementById('searchInput').value.toLowerCase();

            filteredUsers = usersData.filter(user => {
                const matchStatus = currentFilter === 'all' || user.status === currentFilter;
                const userBranchArr = user.branches ? user.branches.split(',').map(b => b.trim()).filter(Boolean) : [];
                const matchBranch = currentSelectedBranchFilter === '' || userBranchArr.includes(currentSelectedBranchFilter);
                
                // รองรับการค้นหาจากชื่อสาขาด้วย
                const userBranchNames = userBranchArr.map(code => getBranchInfo(code).name.toLowerCase());
                const matchBranchSearch = userBranchNames.some(name => name.includes(searchTerm)) ||
                                          (user.branches && user.branches.toLowerCase().includes(searchTerm));

                const matchSearch = (user.name && user.name.toLowerCase().includes(searchTerm)) || 
                                    (user.username && user.username.toLowerCase().includes(searchTerm)) || 
                                    (user.email && user.email.toLowerCase().includes(searchTerm)) ||
                                    matchBranchSearch;
                return matchStatus && matchBranch && matchSearch;
            });

            currentPage = 1;
            renderTableWithPagination();
        }

        function renderTableWithPagination() {
            const start = (currentPage - 1) * rowsPerPage;
            const end = start + rowsPerPage;
            const pageData = filteredUsers.slice(start, end);

            drawUserTable(pageData);
            renderPaginationControls();
        }

        function renderPaginationControls() {
            const totalItems = filteredUsers.length;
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
            const totalPages = Math.ceil(filteredUsers.length / rowsPerPage);
            if (currentPage < totalPages) {
                currentPage++;
                renderTableWithPagination();
            }
        }

        function drawUserTable(data) {
            const tbody = document.getElementById('userTableBody');
            const emptyState = document.getElementById('emptyState');
            tbody.innerHTML = '';

            if (!data || data.length === 0) {
                emptyState.classList.remove('hidden');
                emptyState.classList.add('flex');
            } else {
                emptyState.classList.add('hidden');
                emptyState.classList.remove('flex');

                data.forEach(user => {
                    const roleBadge = user.role === 'admin' 
                        ? `<span class="bg-purple-100 text-purple-700 px-3 py-1 rounded-full text-xs font-semibold border border-purple-200">Admin</span>`
                        : `<span class="bg-gray-100 text-gray-700 px-3 py-1 rounded-full text-xs font-semibold border border-gray-200">Staff</span>`;
                    
                    let statusBadge = '';
                    let actionButtons = '';

                    if (user.status === 'approved') {
                        statusBadge = `<span class="bg-green-100 text-green-700 px-3 py-1 rounded-full text-xs font-semibold flex items-center gap-1 w-fit mx-auto border border-green-200"><i class='bx bx-check'></i> อนุมัติแล้ว</span>`;
                        actionButtons = `
                            <button onclick="openEdit('${user.username}')" class="w-8 h-8 rounded-lg text-gray-500 hover:bg-gray-100 transition flex items-center justify-center" title="แก้ไข">
                                <i class='bx bx-edit text-lg'></i>
                            </button>
                            <button onclick="openDelete('${user.username}', '${escapeHtml(user.name)}')" class="w-8 h-8 rounded-lg text-gray-500 hover:bg-red-50 hover:text-red-500 transition flex items-center justify-center" title="ลบ">
                                <i class='bx bx-trash text-lg'></i>
                            </button>
                        `;
                    } else if (user.status === 'pending') {
                        statusBadge = `<span class="bg-yellow-100 text-yellow-700 px-3 py-1 rounded-full text-xs font-semibold flex items-center gap-1 w-fit mx-auto border border-yellow-200"><i class='bx bx-time'></i> รอตรวจสอบ</span>`;
                        actionButtons = `
                            <button onclick="updateStatus('${user.username}', 'approved')" class="w-8 h-8 rounded-lg bg-green-50 text-green-600 hover:bg-green-100 transition flex items-center justify-center border border-green-200" title="อนุมัติ">
                                <i class='bx bx-check text-lg'></i>
                            </button>
                            <button onclick="updateStatus('${user.username}', 'rejected')" class="w-8 h-8 rounded-lg bg-red-50 text-red-600 hover:bg-red-100 transition flex items-center justify-center border border-red-200" title="ปฏิเสธ">
                                <i class='bx bx-x text-lg'></i>
                            </button>
                        `;
                    } else {
                        statusBadge = `<span class="bg-red-100 text-red-700 px-3 py-1 rounded-full text-xs font-semibold flex items-center gap-1 w-fit mx-auto border border-red-200"><i class='bx bx-block'></i> ระงับการใช้งาน</span>`;
                        actionButtons = `
                            <button onclick="openEdit('${user.username}')" class="w-8 h-8 rounded-lg text-gray-500 hover:bg-gray-100 transition flex items-center justify-center" title="แก้ไข">
                                <i class='bx bx-edit text-lg'></i>
                            </button>
                            <button onclick="openDelete('${user.username}', '${escapeHtml(user.name)}')" class="w-8 h-8 rounded-lg text-gray-500 hover:bg-red-50 hover:text-red-500 transition flex items-center justify-center" title="ลบ">
                                <i class='bx bx-trash text-lg'></i>
                            </button>
                        `;
                    }

                    const firstChar = user.name ? user.name.charAt(0).toUpperCase() : '?';
                    
                    // แสดงชื่อสาขาแบบคลีนๆ: โชว์สูงสุด 2 สาขาแรก ที่เหลือยุบเป็นปุ่ม +N สาขา
                    let branchHTML = '<span class="text-gray-400">-</span>';
                    if (user.branches) {
                        const codes = user.branches.split(',').map(b => b.trim()).filter(Boolean);
                        if (codes.length > 0) {
                            const maxVisible = 2;
                            const visibleCodes = codes.slice(0, maxVisible);
                            const remainingCount = codes.length - maxVisible;

                            const badges = visibleCodes.map(code => {
                                const info = getBranchInfo(code);
                                const badgeClass = info.isClosed
                                    ? 'bg-red-50 text-red-600 border-red-200'
                                    : 'bg-indigo-50 text-indigo-600 border-indigo-100';
                                const closedText = info.isClosed ? ' (ปิด)' : '';
                                return `<span class="inline-block border px-2 py-0.5 rounded-md text-xs shadow-sm truncate max-w-[140px] ${badgeClass}" title="${escapeHtml(info.name + closedText)}">${escapeHtml(info.name)}${closedText}</span>`;
                            }).join('');

                            const moreBtn = remainingCount > 0
                                ? `<button type="button" onclick="showAllBranchesModal('${escapeHtml(user.username)}')" class="inline-flex items-center border border-gray-200 bg-gray-100 hover:bg-primary hover:text-white hover:border-primary text-gray-600 px-2 py-0.5 rounded-md text-xs font-medium transition cursor-pointer shadow-sm" title="คลิกเพื่อดูทั้ง ${codes.length} สาขา">+${remainingCount} สาขา</button>`
                                : '';

                            branchHTML = `<div class="flex flex-wrap items-center gap-1 max-w-[260px]">${badges}${moreBtn}</div>`;
                        }
                    }

                    const tr = document.createElement('tr');
                    tr.className = "hover:bg-gray-50 transition-colors duration-150";
                    tr.innerHTML = `
                        <td class="py-4 px-6">
                            <div class="flex items-center gap-3">
                                <div class="w-9 h-9 rounded-full bg-indigo-100 text-indigo-700 flex items-center justify-center font-bold text-sm shrink-0">${escapeHtml(firstChar)}</div>
                                <div>
                                    <div class="font-medium text-gray-800">${escapeHtml(user.name)}</div>
                                    <div class="text-xs text-gray-400 font-mono">${escapeHtml(user.id)}</div>
                                </div>
                            </div>
                        </td>
                        <td class="py-4 px-6">
                            <div class="text-gray-800 text-sm flex items-center gap-1.5"><i class='bx bx-user text-gray-400'></i>${escapeHtml(user.username)}</div>
                            <div class="text-gray-500 text-xs mt-1 flex items-center gap-1.5"><i class='bx bx-envelope text-gray-400'></i>${escapeHtml(user.email)}</div>
                        </td>
                        <td class="py-4 px-6">
                            ${branchHTML}
                        </td>
                        <td class="py-4 px-6">${roleBadge}</td>
                        <td class="py-4 px-6 text-center">${statusBadge}</td>
                        <td class="py-4 px-6 text-center">
                            <div class="flex items-center justify-center gap-2">
                                ${actionButtons}
                            </div>
                        </td>
                    `;
                    tbody.appendChild(tr);
                });
            }
        }

        function filterStatus(status) {
            currentFilter = status;
            ['all', 'pending', 'approved'].forEach(s => {
                const btn = document.getElementById(`btn-filter-${s}`);
                btn.className = "px-4 py-2 rounded-lg text-sm font-medium bg-gray-100 text-gray-600 hover:bg-gray-200 transition";
            });
            const activeBtn = document.getElementById(`btn-filter-${status}`);
            activeBtn.className = "px-4 py-2 rounded-lg text-sm font-medium bg-primary text-white shadow-sm transition";
            renderTable();
        }

        function searchUser() {
            renderTable();
        }

        function openModal(id) {
            const modal = document.getElementById(id);
            const content = document.getElementById(id + 'Content');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            
            document.querySelectorAll('.dropdown-check-list').forEach(d => d.classList.remove('visible'));
            
            if (id === 'addModal') {
                document.getElementById('addName').value = '';
                document.getElementById('addUsername').value = '';
                document.getElementById('addEmail').value = '';
                document.getElementById('addPassword').value = '';
                document.getElementById('addRole').value = 'staff';
                document.getElementById('addStatus').value = 'approved';
                
                document.querySelectorAll('#addBranchesList input[type="checkbox"]').forEach(cb => {
                    if (!cb.disabled) cb.checked = false;
                });
                updateDropdownText('addBranchesList', 'addBranchesText');
            }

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

        function showToast(msg, isError = false) {
            const toast = document.getElementById('toast');
            toast.className = `fixed top-4 right-4 z-[70] transform transition-all duration-300 translate-y-[0] opacity-100 ${isError ? 'bg-red-500' : 'bg-green-500'} text-white px-6 py-3 rounded-xl shadow-lg flex items-center gap-3`;
            toast.innerHTML = `<i class='bx ${isError ? 'bx-error-circle' : 'bx-check-circle'} text-xl'></i> <span class="font-medium text-sm">${escapeHtml(msg)}</span>`;
            
            setTimeout(() => {
                toast.classList.remove('translate-y-[0]', 'opacity-100');
                toast.classList.add('translate-y-[-100%]', 'opacity-0');
            }, 3000);
        }

        async function saveNewUser() {
            const name = document.getElementById('addName').value.trim();
            const username = document.getElementById('addUsername').value.trim();
            const email = document.getElementById('addEmail').value.trim();
            const password = document.getElementById('addPassword').value.trim();
            const role = document.getElementById('addRole').value;
            const status = document.getElementById('addStatus').value;
            const branches = getSelectedCheckboxes('addBranchesList');

            if (!name || !username || !email || !password) {
                return showToast('กรุณากรอกข้อมูลสำคัญให้ครบถ้วน', true);
            }
            if (!branches) {
                return showToast('กรุณาเลือกอย่างน้อย 1 สาขา (ที่ไม่ปิดบริการ)', true);
            }

            closeModal('addModal');
            setLoading(true, 'กำลังบันทึกข้อมูลผู้ใช้งานใหม่...');

            try {
                const res = await postToSelf('addNewUserByAdmin', {
                    name, username, email, password, role, status, branches
                });
                if (res.success) {
                    showToast(res.message || 'เพิ่มผู้ใช้งานใหม่สำเร็จ');
                    loadUsersFromSheet();
                } else {
                    setLoading(false);
                    showToast(res.message || 'เกิดข้อผิดพลาดในการเพิ่มผู้ใช้', true);
                }
            } catch (err) {
                setLoading(false);
                showToast(err.message || 'เกิดข้อผิดพลาดในการเพิ่มผู้ใช้', true);
            }
        }

        async function updateStatus(username, newStatus) {
            setLoading(true, 'กำลังอัปเดตสถานะ...');
            try {
                const res = await postToSelf('updateUserStatus', { username, newStatus });
                if (res.success) {
                    const statusText = newStatus === 'approved' ? 'อนุมัติ' : 'ระงับ';
                    showToast(`${statusText}ผู้ใช้งานสำเร็จ`);
                    loadUsersFromSheet();
                } else {
                    setLoading(false);
                    showToast(res.message || 'เกิดข้อผิดพลาดในการอัปเดตสถานะ', true);
                }
            } catch (err) {
                setLoading(false);
                showToast(err.message || 'เกิดข้อผิดพลาดในการอัปเดตสถานะ', true);
            }
        }

        function openEdit(username) {
            const user = usersData.find(u => u.username === username);
            if (!user) return;
            
            document.getElementById('editOriginalUsername').value = user.username;
            document.getElementById('editUsername').value = user.username;
            document.getElementById('editEmail').value = user.email;
            document.getElementById('editName').value = user.name;
            document.getElementById('editPassword').value = '';
            document.getElementById('editRole').value = user.role;
            document.getElementById('editStatus').value = user.status;
            
            const branchArr = user.branches ? user.branches.split(',').map(s => s.trim()) : [];
            const checkboxes = document.querySelectorAll('#editBranchesList input[type="checkbox"]');
            
            checkboxes.forEach(cb => {
                cb.checked = branchArr.includes(cb.value);
            });
            updateDropdownText('editBranchesList', 'editBranchesText');
            
            openModal('editModal');
        }

        async function saveEdit() {
            const originalUsername = document.getElementById('editOriginalUsername').value;
            const username = document.getElementById('editUsername').value.trim();
            const email = document.getElementById('editEmail').value.trim();
            const name = document.getElementById('editName').value.trim();
            const password = document.getElementById('editPassword').value.trim();
            const role = document.getElementById('editRole').value;
            const status = document.getElementById('editStatus').value;
            const branches = getSelectedCheckboxes('editBranchesList');

            if (!name || !username || !email) {
                return showToast('กรุณากรอกชื่อ, Username และอีเมลให้ครบถ้วน', true);
            }
            if (!branches) {
                return showToast('กรุณาเลือกอย่างน้อย 1 สาขา', true);
            }

            closeModal('editModal');
            setLoading(true, 'กำลังบันทึกการแก้ไข...');

            try {
                const res = await postToSelf('saveUserEdit', {
                    originalUsername, username, email, name, password, role, status, branches
                });
                if (res.success) {
                    showToast(res.message || 'บันทึกข้อมูลผู้ใช้งานสำเร็จ');
                    loadUsersFromSheet();
                } else {
                    setLoading(false);
                    showToast(res.message || 'เกิดข้อผิดพลาดในการแก้ไขข้อมูล', true);
                }
            } catch (err) {
                setLoading(false);
                showToast(err.message || 'เกิดข้อผิดพลาดในการแก้ไขข้อมูล', true);
            }
        }

        function openDelete(username, name) {
            document.getElementById('deleteUsername').value = username;
            document.getElementById('deleteUserName').innerText = name;
            openModal('deleteModal');
        }

        async function confirmDelete() {
            const username = document.getElementById('deleteUsername').value;
            closeModal('deleteModal');
            setLoading(true, 'กำลังลบผู้ใช้งาน...');

            try {
                const res = await postToSelf('deleteUser', { username });
                if (res.success) {
                    showToast(res.message || 'ลบผู้ใช้งานออกจากระบบแล้ว');
                    loadUsersFromSheet();
                } else {
                    setLoading(false);
                    showToast(res.message || 'เกิดข้อผิดพลาดในการลบผู้ใช้', true);
                }
            } catch (err) {
                setLoading(false);
                showToast(err.message || 'เกิดข้อผิดพลาดในการลบผู้ใช้', true);
            }
        }

        // Init
        document.addEventListener('DOMContentLoaded', async () => {
            if (!checkSession()) return; 
            setInterval(checkSession, 60000);
            await loadBranchesData();
            await loadUsersFromSheet();
        });

    </script>
</body>
</html>
