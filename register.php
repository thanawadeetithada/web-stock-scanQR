<?php
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API (รับค่า POST จากหน้า register.php เอง) =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'register') {
    header('Content-Type: application/json; charset=utf-8');

    $name     = trim($_POST['name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['confirm'] ?? '';

    try {
        // 1. ตรวจสอบความว่างเปล่า
        if ($name === '' || $email === '' || $username === '' || $password === '' || $confirm === '') {
            echo json_encode(['success' => false, 'message' => 'กรุณากรอกข้อมูลให้ครบทุกช่อง']);
            exit;
        }

        // 2. ตรวจสอบรูปแบบอีเมล
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['success' => false, 'message' => 'รูปแบบอีเมลไม่ถูกต้อง']);
            exit;
        }

        // 3. ตรวจสอบความยาวรหัสผ่านและยืนยันรหัสผ่าน
        if (mb_strlen($password) < 4) {
            echo json_encode(['success' => false, 'message' => 'รหัสผ่านต้องมีอย่างน้อย 4 ตัวอักษร']);
            exit;
        }
        if ($password !== $confirm) {
            echo json_encode(['success' => false, 'message' => 'รหัสผ่านและการยืนยันรหัสผ่านไม่ตรงกัน']);
            exit;
        }

        // 4. ตรวจสอบข้อมูลซ้ำ (Email และ Username) ในตาราง users
        $checkSql = "SELECT email, username FROM users WHERE LOWER(email) = LOWER(?) OR LOWER(username) = LOWER(?) LIMIT 1";
        $stmtCheck = $conn->prepare($checkSql);
        if (!$stmtCheck) {
            throw new Exception("เกิดข้อผิดพลาดในการเตรียม SQL: " . $conn->error);
        }

        $stmtCheck->bind_param("ss", $email, $username);
        $stmtCheck->execute();
        $resCheck = $stmtCheck->get_result();

        if ($existing = $resCheck->fetch_assoc()) {
            $stmtCheck->close();
            if (strtolower(trim($existing['email'])) === strtolower($email)) {
                echo json_encode(['success' => false, 'message' => 'อีเมลนี้ถูกใช้งานแล้ว กรุณาใช้อีเมลอื่น']);
                exit;
            }
            if (strtolower(trim($existing['username'])) === strtolower($username)) {
                echo json_encode(['success' => false, 'message' => 'ชื่อผู้ใช้งาน (Username) นี้มีในระบบแล้ว']);
                exit;
            }
        }
        $stmtCheck->close();

        // 5. เข้ารหัสผ่านเป็น SHA-256 (ให้ตรงกับมาตรฐานเดิมในระบบ)
        $hashedPassword = hash('sha256', $password);

        // สร้างรหัสอ้างอิงผู้ใช้ USR_ + timestamp หน่วยมิลลิวินาที
        $userCode = 'USR_' . sprintf('%.0f', round(microtime(true) * 1000));
        $role     = 'staff';
        $status   = 'pending';
        $branches = '';

        // 6. บันทึกข้อมูลลงตาราง users
        $insertSql = "INSERT INTO users (user_code, username, email, full_name, password, userrole, status_user, branches) 
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
        $stmtInsert = $conn->prepare($insertSql);
        if (!$stmtInsert) {
            throw new Exception("เกิดข้อผิดพลาดในการบันทึกข้อมูล: " . $conn->error);
        }

        $stmtInsert->bind_param("ssssssss", $userCode, $username, $email, $name, $hashedPassword, $role, $status, $branches);

        if ($stmtInsert->execute()) {
            $stmtInsert->close();
            echo json_encode([
                'success' => true,
                'message' => 'สมัครสมาชิกสำเร็จ กรุณารอ Admin อนุมัติสิทธิ์'
            ]);
            exit;
        } else {
            $err = $stmtInsert->error;
            $stmtInsert->close();
            throw new Exception($err);
        }

    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => 'เกิดข้อผิดพลาดของระบบ: ' . $e->getMessage()
        ]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>สมัครสมาชิก - ระบบจัดการสต๊อก</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        *, ::before, ::after {
            border-color: #e5e7eb;
            box-sizing: border-box;
        }

        html, body {
            max-width: 100%;
            overflow-x: hidden;
        }

        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: #F4F6F9;
            opacity: 0;
            transition: opacity 0.15s ease-in;
            /* รองรับ Safe Area บนมือถือที่มี Notch */
            padding-top: env(safe-area-inset-top);
            padding-bottom: env(safe-area-inset-bottom);
        }

        body.ready {
            opacity: 1;
        }

        .hide { display: none !important; }
        input:focus + .icon-container i { color: #5B4EFA; }
        body:not(.ready) * {
            transition: none !important;
        }
    </style>
    <script> 
        tailwind.config = { 
            theme: { 
                extend: { 
                    fontFamily: {
                        sans: ['"Segoe UI"', 'system-ui', '-apple-system', 'sans-serif']
                    },
                    colors: { 
                        primary: '#5B4EFA',
                        sidebar: '#1E1B3A',
                        bglight: '#F4F6F9'
                    } 
                } 
            } 
        } 
    </script>
</head>

<body class="text-gray-800 antialiased min-h-[100dvh] flex flex-col relative">

    <!-- Background Decorative Blobs (จำกัดขอบเขตไม่ให้ล้นจอ) -->
    <div class="fixed inset-0 overflow-hidden pointer-events-none z-0">
        <div class="absolute -top-24 -left-20 w-72 h-72 sm:w-96 sm:h-96 bg-indigo-400 rounded-full mix-blend-multiply filter blur-3xl opacity-10"></div>
        <div class="absolute -bottom-24 -right-20 w-72 h-72 sm:w-96 sm:h-96 bg-blue-300 rounded-full mix-blend-multiply filter blur-3xl opacity-20"></div>
    </div>

    <!-- Toast Notification -->
    <div id="toast-container" class="fixed top-4 right-4 left-4 sm:left-auto z-[70] flex flex-col gap-2"></div>

    <!-- Full Page Loading Overlay -->
    <div id="full-page-loader" class="hide fixed inset-0 bg-white/85 z-[60] flex flex-col items-center justify-center p-4 text-center backdrop-blur-sm transition-all duration-300">
        <svg class="animate-spin h-12 w-12 sm:h-14 sm:w-14 text-primary mb-3 sm:mb-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
        </svg>
        <p class="text-sidebar text-base sm:text-lg font-semibold tracking-wide">กำลังตรวจสอบและบันทึกข้อมูล...</p>
    </div>

    <!-- Main Container -->
    <main id="register-screen" class="flex-1 flex items-center justify-center px-3 py-6 sm:px-6 sm:py-10 relative z-10 w-full">

        <!-- Card หลัก -->
        <div class="bg-white px-5 py-7 sm:p-9 md:p-10 rounded-2xl shadow-xl w-full max-w-[440px] sm:max-w-lg relative z-20 border border-gray-100">
            
            <!-- โลโก้ -->
            <div class="text-center mb-4 sm:mb-6">
                <img src="img/logo.jpg" alt="Logo" class="w-32 sm:w-40 mx-auto object-contain drop-shadow-sm">
            </div>

            <!-- Header -->
            <div class="text-center mb-5 sm:mb-6">
                <h1 class="text-xl sm:text-2xl font-bold text-gray-800">สร้างบัญชีผู้ใช้งาน</h1>
                <p class="text-gray-400 text-xs sm:text-sm mt-1">กรอกข้อมูลด้านล่างเพื่อลงทะเบียนเข้าสู่ระบบ</p>
            </div>
            
            <!-- กล่องแจ้งเตือน Error ภายใน Card -->
            <div id="error-box" class="hide mb-5 p-3.5 sm:p-4 rounded-xl bg-red-50 border border-red-100 text-red-600 text-xs sm:text-sm flex items-center justify-center text-center gap-2.5 sm:gap-3 transition-all">
                <i class="fas fa-exclamation-circle text-base sm:text-lg leading-none inline-flex items-center shrink-0"></i>
                <span id="error-text" class="font-medium leading-normal"></span>
            </div>
            
            <form onsubmit="event.preventDefault(); register();" class="space-y-3.5 sm:space-y-4" novalidate>
                <!-- ชื่อ-นามสกุล -->
                <div>
                    <label for="reg-name" class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">ชื่อ-นามสกุล (Name)</label>
                    <div class="relative">
                        <input type="text" id="reg-name" autocomplete="name"
                            class="peer w-full pl-10 sm:pl-11 pr-4 py-2.5 sm:py-3 text-base sm:text-sm bg-white border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none transition-all duration-200" 
                            placeholder="ระบุชื่อและนามสกุล">
                        <div class="absolute inset-y-0 left-0 pl-3.5 sm:pl-4 flex items-center pointer-events-none icon-container text-gray-400 peer-focus:text-primary transition-colors">
                            <i class="fas fa-id-card text-sm sm:text-base"></i>
                        </div>
                    </div>
                </div>
                
                <!-- อีเมล -->
                <div>
                    <label for="reg-email" class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">อีเมล (Email)</label>
                    <div class="relative">
                        <input type="email" id="reg-email" inputmode="email" autocomplete="email" autocapitalize="none"
                            class="peer w-full pl-10 sm:pl-11 pr-4 py-2.5 sm:py-3 text-base sm:text-sm bg-white border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none transition-all duration-200" 
                            placeholder="example@mail.com">
                        <div class="absolute inset-y-0 left-0 pl-3.5 sm:pl-4 flex items-center pointer-events-none icon-container text-gray-400 peer-focus:text-primary transition-colors">
                            <i class="fas fa-envelope text-sm sm:text-base"></i>
                        </div>
                    </div>
                </div>

                <!-- Username -->
                <div>
                    <label for="reg-username" class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">ชื่อผู้ใช้งาน (Username)</label>
                    <div class="relative">
                        <input type="text" id="reg-username" autocomplete="username" autocapitalize="none" autocorrect="off"
                            class="peer w-full pl-10 sm:pl-11 pr-4 py-2.5 sm:py-3 text-base sm:text-sm bg-white border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none transition-all duration-200" 
                            placeholder="ตั้งชื่อผู้ใช้งาน">
                        <div class="absolute inset-y-0 left-0 pl-3.5 sm:pl-4 flex items-center pointer-events-none icon-container text-gray-400 peer-focus:text-primary transition-colors">
                            <i class="fas fa-user text-sm sm:text-base"></i>
                        </div>
                    </div>
                </div>
                
                <!-- ช่องรหัสผ่าน -->
                <div>
                    <label for="reg-password" class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">รหัสผ่าน (Password)</label>
                    <div class="relative">
                        <input type="password" id="reg-password" autocomplete="new-password"
                            class="peer w-full pl-10 sm:pl-11 pr-11 py-2.5 sm:py-3 text-base sm:text-sm bg-white border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none transition-all duration-200" 
                            placeholder="••••••••">
                        <div class="absolute inset-y-0 left-0 pl-3.5 sm:pl-4 flex items-center pointer-events-none icon-container text-gray-400 peer-focus:text-primary transition-colors">
                            <i class="fas fa-lock text-sm sm:text-base"></i>
                        </div>
                        <button type="button" aria-label="แสดงหรือซ่อนรหัสผ่าน" onclick="togglePassword('reg-password', 'eye-icon-1')" 
                            class="absolute inset-y-0 right-0 w-11 flex items-center justify-center text-gray-400 hover:text-primary active:text-primary focus:outline-none transition-colors">
                            <i class="fas fa-eye text-sm sm:text-base" id="eye-icon-1"></i>
                        </button>
                    </div>
                </div>
                
                <!-- ช่องยืนยันรหัสผ่าน -->
                <div>
                    <label for="reg-confirm-password" class="block text-xs sm:text-sm font-medium text-gray-700 mb-1">ยืนยันรหัสผ่าน</label>
                    <div class="relative">
                        <input type="password" id="reg-confirm-password" autocomplete="new-password"
                            class="peer w-full pl-10 sm:pl-11 pr-11 py-2.5 sm:py-3 text-base sm:text-sm bg-white border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none transition-all duration-200" 
                            placeholder="••••••••">
                        <div class="absolute inset-y-0 left-0 pl-3.5 sm:pl-4 flex items-center pointer-events-none icon-container text-gray-400 peer-focus:text-primary transition-colors">
                            <i class="fas fa-shield-alt text-sm sm:text-base"></i>
                        </div>
                        <button type="button" aria-label="แสดงหรือซ่อนยืนยันรหัสผ่าน" onclick="togglePassword('reg-confirm-password', 'eye-icon-2')" 
                            class="absolute inset-y-0 right-0 w-11 flex items-center justify-center text-gray-400 hover:text-primary active:text-primary focus:outline-none transition-colors">
                            <i class="fas fa-eye text-sm sm:text-base" id="eye-icon-2"></i>
                        </button>
                    </div>
                </div>
                
                <!-- ปุ่มยืนยันการสมัคร -->
                <button type="submit" id="btn-register" 
                    class="w-full flex justify-center items-center bg-primary hover:bg-indigo-700 active:scale-[0.99] text-white font-medium text-sm sm:text-base py-3 sm:py-3.5 px-4 rounded-xl transition duration-200 mt-5 sm:mt-6 shadow-md hover:shadow-lg gap-2 disabled:opacity-60 disabled:cursor-not-allowed">
                    <span id="btn-text">ยืนยันการสมัคร</span> <i class="fas fa-arrow-right text-xs sm:text-sm"></i>
                </button>

                <!-- ลิงก์กลับไปหน้าเข้าสู่ระบบ -->
                <div class="pt-4 sm:pt-5 text-center flex flex-wrap justify-center items-center gap-1.5 sm:gap-2">
                    <span class="text-gray-400 text-xs sm:text-sm">มีบัญชีผู้ใช้งานอยู่แล้ว?</span>
                    <a href="index.php" class="text-xs sm:text-sm font-medium text-primary hover:text-indigo-800 transition underline decoration-2 underline-offset-4 decoration-indigo-200 hover:decoration-primary py-1">กลับไปเข้าสู่ระบบ</a>
                </div>
            </form>
        </div>
    </main>

    <!-- Modal แจ้งเตือนเมื่อทำงานสำเร็จ -->
    <div id="modal-success" class="hide fixed inset-0 bg-black/50 z-[80] flex items-center justify-center p-4 backdrop-blur-sm">
        <div class="bg-white rounded-2xl sm:rounded-3xl w-full max-w-[340px] sm:max-w-sm p-6 sm:p-8 text-center shadow-2xl transform transition-all">
            <i class="fas fa-check-circle text-5xl sm:text-6xl text-green-500 mb-3 sm:mb-4 drop-shadow-md"></i>
            <h3 class="text-xl sm:text-2xl font-bold mb-2 text-gray-800">สำเร็จ!</h3>
            <p id="modal-success-msg" class="text-gray-500 text-sm sm:text-base mb-6 sm:mb-8 leading-relaxed"></p>
            <button onclick="goToLogin()" class="w-full bg-primary hover:bg-indigo-700 active:scale-[0.99] text-white font-semibold text-sm sm:text-base py-3 px-4 rounded-xl transition shadow-lg shadow-indigo-200">
                ตกลง
            </button>
        </div>
    </div>

    <script>
        window.onload = function() {
            requestAnimationFrame(() => {
                document.body.classList.add('ready');
            });
        };
        
        function togglePassword(inputId, iconId) {
            const input = document.getElementById(inputId);
            const icon = document.getElementById(iconId);
            
            if (input.type === "password") {
                input.type = "text";
                icon.classList.remove("fa-eye");
                icon.classList.add("fa-eye-slash");
            } else {
                input.type = "password";
                icon.classList.remove("fa-eye-slash");
                icon.classList.add("fa-eye");
            }
        }

        function showErrorInCard(msg) {
            const errBox = document.getElementById('error-box');
            document.getElementById('error-text').innerText = msg;
            errBox.classList.remove('hide');
            // เลื่อนหน้าจอขึ้นให้เห็นข้อความแจ้งเตือนบนมือถือ
            errBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        function hideError() {
            document.getElementById('error-box').classList.add('hide');
        }

        function showSuccessModal(msg) {
            document.getElementById('modal-success-msg').innerText = msg;
            document.getElementById('modal-success').classList.remove('hide');
        }

        function goToLogin() {
            window.location.href = "index.php";
        }

        function setLoading(isLoading) {
            const loader = document.getElementById('full-page-loader');
            const btn = document.getElementById('btn-register');

            if (isLoading) {
                loader.classList.remove('hide');
                btn.disabled = true;
            } else {
                loader.classList.add('hide');
                btn.disabled = false;
            }
        }

        async function register() {
            hideError();
            
            const name     = document.getElementById('reg-name').value.trim();
            const email    = document.getElementById('reg-email').value.trim();
            const username = document.getElementById('reg-username').value.trim();
            const password = document.getElementById('reg-password').value;
            const confirm  = document.getElementById('reg-confirm-password').value;

            // 1. ตรวจสอบความว่างเปล่า
            if (!name || !username || !email || !password || !confirm) {
                return showErrorInCard('กรุณากรอกข้อมูลให้ครบทุกช่อง');
            }

            // 2. ตรวจสอบรูปแบบอีเมล
            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            if (!emailRegex.test(email)) {
                return showErrorInCard('รูปแบบอีเมลไม่ถูกต้อง');
            }

            // 3. ตรวจสอบความยาวรหัสผ่าน
            if (password.length < 4) {
                return showErrorInCard('รหัสผ่านต้องมีอย่างน้อย 4 ตัวอักษร');
            }

            // 4. ตรวจสอบรหัสผ่านไม่ตรงกัน
            if (password !== confirm) {
                return showErrorInCard('รหัสผ่านและการยืนยันรหัสผ่านไม่ตรงกัน');
            }

            setLoading(true);

            const formData = new URLSearchParams();
            formData.append('action', 'register');
            formData.append('name', name);
            formData.append('email', email);
            formData.append('username', username);
            formData.append('password', password);
            formData.append('confirm', confirm);

            try {
                const response = await fetch('register.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: formData
                });

                const res = await response.json();
                setLoading(false);
                
                if (res.success) {
                    showSuccessModal(res.message);
                } else {
                    showErrorInCard(res.message);
                }
            } catch (err) {
                setLoading(false);
                showErrorInCard('เกิดข้อผิดพลาดในการเชื่อมต่อเซิร์ฟเวอร์: ' + (err.message || err));
            }
        }
    </script>
</body>
</html>
