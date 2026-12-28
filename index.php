<?php
session_start();
require_once 'db.php';

// ================= BACKEND API (รับค่า POST จากหน้าเว็บตัวเอง) =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    header('Content-Type: application/json; charset=utf-8');

    $identifier = trim($_POST['username'] ?? '');
    $password   = $_POST['password'] ?? '';

    if ($identifier === '' || $password === '') {
        echo json_encode(['success' => false, 'message' => 'กรุณากรอกข้อมูลให้ครบถ้วน']);
        exit;
    }

    try {
        $sql = "SELECT user_id, user_code, username, email, full_name, password, userrole, status_user, branches 
                FROM users 
                WHERE LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?) 
                LIMIT 1";
        $stmt = $conn->prepare($sql);

        if (!$stmt) {
            throw new Exception("เกิดข้อผิดพลาดในการเตรียม SQL: " . $conn->error);
        }

        $stmt->bind_param("ss", $identifier, $identifier);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        $stmt->close();

        if (!$user) {
            echo json_encode(['success' => false, 'message' => 'ไม่พบชื่อผู้ใช้งานหรืออีเมลนี้ในระบบ']);
            exit;
        }

        // 1. ตรวจสอบสถานะบัญชี (status_user)
        $status = strtolower(trim($user['status_user'] ?? ''));
        if ($status === 'pending') {
            echo json_encode(['success' => false, 'message' => 'บัญชีของคุณอยู่ระหว่างรอผู้ดูแลระบบอนุมัติ']);
            exit;
        } elseif ($status === 'rejected') {
            echo json_encode(['success' => false, 'message' => 'บัญชีของคุณถูกระงับการใช้งาน']);
            exit;
        } elseif ($status !== 'approved') {
            echo json_encode(['success' => false, 'message' => 'บัญชีของคุณยังไม่ได้รับการอนุมัติให้ใช้งาน']);
            exit;
        }

        // 2. ตรวจสอบรหัสผ่าน (รองรับ SHA-256 เดิมจาก Sheets, password_hash และข้อความธรรมดา)
        $hashedSha256 = hash('sha256', $password);
        $isValid = hash_equals(strtolower($user['password']), strtolower($hashedSha256))
                || password_verify($password, $user['password'])
                || ($password === $user['password']);

        if ($isValid) {
            $userCode = !empty($user['user_code']) ? $user['user_code'] : (string)$user['user_id'];
            $displayName = !empty($user['full_name']) ? $user['full_name'] : $user['username'];

            // เก็บลง PHP Session
            $_SESSION['userId']   = $userCode;
            $_SESSION['username'] = $user['username'];
            $_SESSION['name']     = $displayName;
            $_SESSION['role']     = $user['userrole'];
            $_SESSION['branch']   = $user['branches'] ?? '';

            echo json_encode([
                'success' => true,
                'data' => [
                    'userId'   => $userCode,
                    'username' => $user['username'],
                    'email'    => $user['email'],
                    'name'     => $displayName,
                    'role'     => $user['userrole'],
                    'status'   => $status,
                    'branch'   => $user['branches'] ?? ''
                ]
            ]);
            exit;
        } else {
            echo json_encode(['success' => false, 'message' => 'รหัสผ่านไม่ถูกต้อง']);
            exit;
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'ระบบเกิดข้อผิดพลาด: ' . $e->getMessage()]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="th">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>เข้าสู่ระบบ - ระบบจัดการสต๊อก</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
    *,
    ::before,
    ::after {
        border-color: #e5e7eb;
        box-sizing: border-box;
    }

    html,
    body {
        max-width: 100%;
        overflow-x: hidden;
    }

    body {
        font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        background-color: #F4F6F9;
        opacity: 0;
        transition: opacity 0.15s ease-in;
        padding-top: env(safe-area-inset-top);
        padding-bottom: env(safe-area-inset-bottom);
    }

    body.ready {
        opacity: 1;
    }

    .toast {
        transition: opacity 0.3s ease-in-out;
    }

    .hide {
        display: none !important;
    }

    input:focus+.icon-container i {
        color: #5B4EFA;
    }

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

<body class="text-gray-800 antialiased min-h-[100dvh] flex flex-col relative overflow-y-auto">

    <!-- Background Decorative Blobs (จำกัดขอบเขตไม่ให้ล้นจอ) -->
    <div class="fixed inset-0 overflow-hidden pointer-events-none z-0">
        <div
            class="absolute -top-24 -left-20 w-72 h-72 sm:w-96 sm:h-96 bg-indigo-400 rounded-full mix-blend-multiply filter blur-3xl opacity-10">
        </div>
        <div
            class="absolute -bottom-24 -right-20 w-72 h-72 sm:w-96 sm:h-96 bg-blue-300 rounded-full mix-blend-multiply filter blur-3xl opacity-20">
        </div>
    </div>

    <!-- Toast Notification -->
    <div id="toast-container" class="fixed top-4 right-4 left-4 sm:left-auto z-[70] flex flex-col gap-2"></div>

    <!-- Full Page Loading Overlay -->
    <div id="full-page-loader"
        class="hide fixed inset-0 bg-white/85 z-[60] flex flex-col items-center justify-center p-4 text-center backdrop-blur-sm transition-all duration-300">
        <svg class="animate-spin h-12 w-12 sm:h-14 sm:w-14 text-primary mb-3 sm:mb-4" xmlns="http://www.w3.org/2000/svg"
            fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor"
                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
            </path>
        </svg>
        <p class="text-sidebar text-base sm:text-lg font-semibold tracking-wide">กำลังตรวจสอบข้อมูลเข้าระบบ...</p>
    </div>

    <!-- Modal แจ้งเตือนสถานะบัญชี -->
    <div id="modal-account-status"
        class="hide fixed inset-0 bg-black/50 z-[80] flex items-center justify-center p-4 backdrop-blur-sm">
        <div
            class="bg-white rounded-2xl sm:rounded-3xl w-full max-w-[340px] sm:max-w-sm p-6 sm:p-8 text-center shadow-2xl transform transition-all">
            <div id="modal-status-icon" class="mb-3 sm:mb-4">
                <i class="fas fa-user-lock text-5xl sm:text-6xl text-red-500 drop-shadow-md"></i>
            </div>
            <h3 class="text-xl sm:text-2xl font-bold mb-2 text-gray-800">แจ้งเตือนระบบ</h3>
            <p id="modal-status-msg" class="text-gray-500 text-sm sm:text-base mb-6 sm:mb-8 leading-relaxed"></p>
            <button onclick="closeStatusModal()"
                class="w-full bg-gray-100 hover:bg-gray-200 active:scale-[0.99] text-gray-700 font-semibold text-sm sm:text-base py-3 px-4 rounded-xl transition">
                ปิดหน้าต่าง
            </button>
        </div>
    </div>

    <!-- Modal แจ้งเตือนระบบเกิดข้อผิดพลาด -->
    <div id="modal-system-error"
        class="hide fixed inset-0 bg-black/50 z-[80] flex items-center justify-center p-4 backdrop-blur-sm">
        <div
            class="bg-white rounded-2xl sm:rounded-3xl w-full max-w-[340px] sm:max-w-sm p-6 sm:p-8 text-center shadow-2xl transform transition-all">
            <div class="mb-3 sm:mb-4">
                <i class="fas fa-exclamation-triangle text-5xl sm:text-6xl text-red-500 drop-shadow-md"></i>
            </div>
            <h3 class="text-xl sm:text-2xl font-bold mb-2 text-gray-800">เกิดข้อผิดพลาด</h3>
            <p id="modal-system-error-msg" class="text-gray-500 text-sm sm:text-base mb-6 sm:mb-8 leading-relaxed"></p>
            <button onclick="closeSystemErrorModal()"
                class="w-full bg-red-500 hover:bg-red-600 active:scale-[0.99] text-white font-semibold text-sm sm:text-base py-3 px-4 rounded-xl transition shadow-lg shadow-red-200">
                รับทราบ
            </button>
        </div>
    </div>

    <!-- Main Container -->
    <main id="login-screen"
        class="flex-1 flex items-center justify-center px-3 py-6 sm:px-6 sm:py-10 relative z-10 w-full">

        <div class="bg-white rounded-2xl shadow-xl w-full max-w-[440px] md:max-w-3xl lg:max-w-4xl flex flex-col md:flex-row overflow-hidden relative z-20 border border-gray-100"
            id="main-card">

            <!-- ด้านซ้าย: Branding (แสดงบน Tablet/Desktop) -->
            <div
                class="hidden md:flex md:w-1/2 bg-indigo-50/50 p-8 lg:p-12 flex-col justify-center items-center relative overflow-hidden border-r border-gray-100">
                <img src="img/logo.jpg" alt="Logo"
                    class="w-44 lg:w-56 mb-6 lg:mb-8 object-contain drop-shadow-sm relative z-10">
                <div class="text-center relative z-10">
                    <h2 class="text-xl lg:text-2xl font-bold text-sidebar mb-2 lg:mb-3">ยินดีต้อนรับ!</h2>
                    <p class="text-gray-500 text-sm lg:text-base leading-relaxed">
                        ระบบจัดการสต๊อกสำหรับสาขา<br>คลินิกเสริมความงามของคุณ</p>
                </div>
            </div>

            <!-- ด้านขวา: Login Form -->
            <div class="w-full md:w-1/2 px-5 py-7 sm:p-9 md:p-10 lg:p-12 flex flex-col justify-center bg-white">
                <!-- โลโก้สำหรับหน้าจอมือถือ -->
                <div class="md:hidden text-center mb-4 sm:mb-6">
                    <img src="https://raw.githubusercontent.com/thanawadeetit/web-stock/main/logo.jpg" alt="Logo"
                        class="w-32 sm:w-40 mx-auto object-contain drop-shadow-sm">
                </div>

                <div class="text-center md:text-left mb-6 sm:mb-8">
                    <h3 class="text-xl sm:text-2xl font-bold text-gray-800">เข้าสู่ระบบ</h3>
                    <p class="text-gray-400 text-xs sm:text-sm mt-1">กรุณากรอกข้อมูลเพื่อเข้าใช้งานระบบ</p>
                </div>

                <div id="error-box"
                    class="hide mb-5 p-3.5 sm:p-4 rounded-xl bg-red-50 border border-red-100 text-red-600 text-xs sm:text-sm flex items-center justify-center gap-2.5 sm:gap-3 transition-all">
                    <i
                        class="fas fa-exclamation-circle text-base sm:text-lg leading-none inline-flex items-center shrink-0"></i>
                    <span id="error-text" class="font-medium leading-normal"></span>
                </div>

                <form id="login-form-container" onsubmit="event.preventDefault(); login();"
                    class="space-y-4 sm:space-y-5" novalidate>
                    <div>
                        <label for="username"
                            class="block text-xs sm:text-sm font-medium text-gray-700 mb-1.5 sm:mb-2">ชื่อผู้ใช้งาน หรือ
                            อีเมล</label>
                        <div class="relative">
                            <input type="text" id="username" autocomplete="username" autocapitalize="none"
                                autocorrect="off"
                                class="peer w-full pl-10 sm:pl-11 pr-4 py-2.5 sm:py-3 text-base sm:text-sm bg-white border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none transition-all duration-200"
                                required placeholder="Username / Email">
                            <div
                                class="absolute inset-y-0 left-0 pl-3.5 sm:pl-4 flex items-center pointer-events-none icon-container text-gray-400 peer-focus:text-primary transition-colors">
                                <i class="fas fa-user text-sm sm:text-base"></i>
                            </div>
                        </div>
                    </div>

                    <div>
                        <label for="password"
                            class="block text-xs sm:text-sm font-medium text-gray-700 mb-1.5 sm:mb-2">รหัสผ่าน</label>
                        <div class="relative">
                            <input type="password" id="password" autocomplete="current-password"
                                class="peer w-full pl-10 sm:pl-11 pr-11 py-2.5 sm:py-3 text-base sm:text-sm bg-white border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none transition-all duration-200"
                                required placeholder="••••••••">
                            <div
                                class="absolute inset-y-0 left-0 pl-3.5 sm:pl-4 flex items-center pointer-events-none icon-container text-gray-400 peer-focus:text-primary transition-colors">
                                <i class="fas fa-lock text-sm sm:text-base"></i>
                            </div>
                            <button type="button" aria-label="แสดงหรือซ่อนรหัสผ่าน"
                                onclick="togglePassword('password', 'eye-icon-login')"
                                class="absolute inset-y-0 right-0 w-11 flex items-center justify-center text-gray-400 hover:text-primary active:text-primary focus:outline-none transition-colors">
                                <i class="fas fa-eye text-sm sm:text-base" id="eye-icon-login"></i>
                            </button>
                        </div>
                    </div>

                    <button type="submit" id="btn-login"
                        class="w-full bg-primary hover:bg-indigo-700 active:scale-[0.99] text-white font-medium text-sm sm:text-base py-3 sm:py-3.5 px-4 rounded-xl transition duration-200 mt-3 sm:mt-4 shadow-md hover:shadow-lg flex justify-center items-center gap-2 disabled:opacity-60 disabled:cursor-not-allowed">
                        เข้าสู่ระบบ <i class="fas fa-arrow-right text-xs sm:text-sm"></i>
                    </button>

                    <div class="pt-4 sm:pt-5 text-center flex flex-wrap justify-center items-center gap-1.5 sm:gap-2">
                        <span class="text-gray-400 text-xs sm:text-sm">ยังไม่มีบัญชีใช่หรือไม่?</span>
                        <a href="register.php"
                            class="text-xs sm:text-sm font-medium text-primary hover:text-indigo-800 transition underline decoration-2 underline-offset-4 decoration-indigo-200 hover:decoration-primary py-1">สมัครสมาชิกใหม่</a>
                    </div>
                </form>

                <!-- กล่องสำหรับกดดำเนินการต่อเมื่อมี Session ค้างอยู่ -->
                <div id="continue-session-container" class="hide text-center space-y-3 sm:space-y-4">
                    <div
                        class="bg-indigo-50 text-indigo-700 p-5 sm:p-6 rounded-2xl mb-4 sm:mb-6 border border-indigo-100 shadow-sm">
                        <div
                            class="w-14 h-14 sm:w-16 sm:h-16 bg-white rounded-full flex items-center justify-center mx-auto mb-2.5 sm:mb-3 shadow-sm text-primary">
                            <i class="fas fa-user text-2xl sm:text-3xl"></i>
                        </div>
                        <p class="font-medium text-xs sm:text-sm text-gray-500 mb-1">เข้าสู่ระบบค้างไว้ในชื่อ</p>
                        <p class="text-lg sm:text-xl font-bold text-gray-800 break-words" id="session-user-name"></p>
                    </div>
                    <button onclick="continueToDashboard()"
                        class="w-full bg-primary hover:bg-indigo-700 active:scale-[0.99] text-white font-medium text-sm sm:text-base py-3 sm:py-3.5 px-4 rounded-xl transition duration-200 shadow-md hover:shadow-lg">
                        ดำเนินการต่อ
                    </button>
                    <button onclick="clearSession()"
                        class="w-full bg-white hover:bg-gray-50 active:scale-[0.99] text-gray-600 font-medium text-sm sm:text-base py-2.5 sm:py-3 px-4 rounded-xl transition duration-200 mt-2 border border-gray-200">
                        เข้าสู่ระบบด้วยบัญชีอื่น
                    </button>
                </div>

            </div>
        </div>
    </main>

    <script>
    window.onload = function() {
        try {
            const sessionStr = localStorage.getItem('clinicSession');
            if (sessionStr) {
                const session = JSON.parse(sessionStr);
                const now = new Date().getTime();

                if (now < session.expiry) {
                    document.getElementById('login-form-container').classList.add('hide');
                    document.getElementById('continue-session-container').classList.remove('hide');
                    document.getElementById('session-user-name').innerText = session.user.name;
                } else {
                    localStorage.removeItem('clinicSession');
                }
            }
        } catch (e) {}

        requestAnimationFrame(() => {
            document.body.classList.add('ready');
        });
    };

    function continueToDashboard() {
        setLoading(true);
        window.location.href = 'POS.php';
    }

    function clearSession() {
        try {
            localStorage.removeItem('clinicSession');
        } catch (e) {}
        document.getElementById('continue-session-container').classList.add('hide');
        document.getElementById('login-form-container').classList.remove('hide');
    }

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

    function setLoading(isLoading) {
        const loader = document.getElementById('full-page-loader');
        const btn = document.getElementById('btn-login');
        if (isLoading) {
            loader.classList.remove('hide');
            btn.disabled = true;
        } else {
            loader.classList.add('hide');
            btn.disabled = false;
        }
    }

    function showErrorInCard(msg) {
        const errBox = document.getElementById('error-box');
        document.getElementById('error-text').innerText = msg;
        errBox.classList.remove('hide');
        errBox.scrollIntoView({
            behavior: 'smooth',
            block: 'nearest'
        });
    }

    function hideError() {
        document.getElementById('error-box').classList.add('hide');
    }

    function showStatusModal(msg) {
        document.getElementById('modal-status-msg').innerText = msg;
        const icon = document.querySelector('#modal-status-icon i');
        if (msg.includes('รอผู้ดูแลระบบ')) {
            icon.className = 'fas fa-user-clock text-5xl sm:text-6xl text-yellow-500 drop-shadow-md';
        } else {
            icon.className = 'fas fa-user-lock text-5xl sm:text-6xl text-red-500 drop-shadow-md';
        }
        document.getElementById('modal-account-status').classList.remove('hide');
    }

    function closeStatusModal() {
        document.getElementById('modal-account-status').classList.add('hide');
    }

    function showSystemErrorModal(msg) {
        document.getElementById('modal-system-error-msg').innerText = msg;
        document.getElementById('modal-system-error').classList.remove('hide');
    }

    function closeSystemErrorModal() {
        document.getElementById('modal-system-error').classList.add('hide');
    }

    async function login() {
        hideError();
        const user = document.getElementById('username').value.trim();
        const pass = document.getElementById('password').value;

        if (!user || !pass) {
            return showErrorInCard('กรุณากรอกข้อมูลให้ครบถ้วน');
        }

        setLoading(true);

        const formData = new URLSearchParams();
        formData.append('action', 'login');
        formData.append('username', user);
        formData.append('password', pass);

        try {
            const response = await fetch('index.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: formData
            });

            const res = await response.json();

            if (res.success) {
                const now = new Date().getTime();
                const sessionData = {
                    user: res.data,
                    expiry: now + (10 * 60 * 60 * 1000)
                };

                try {
                    localStorage.setItem('clinicSession', JSON.stringify(sessionData));
                } catch (e) {}

                showToast('เข้าสู่ระบบสำเร็จ', 'success');
                setTimeout(() => {
                    window.location.href = 'POS.php';
                }, 300);

            } else {
                setLoading(false);
                if (res.message.includes('ระบบเกิดข้อผิดพลาด')) {
                    showSystemErrorModal(res.message);
                } else if (res.message.includes('รอผู้ดูแลระบบ') || res.message.includes('ถูกระงับ')) {
                    showStatusModal(res.message);
                } else {
                    showErrorInCard(res.message);
                }
            }
        } catch (err) {
            setLoading(false);
            showSystemErrorModal('ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ได้: ' + (err.message || err));
        }
    }

    function showToast(message, type = 'success') {
        const container = document.getElementById('toast-container');
        const toast = document.createElement('div');
        const color = type === 'success' ? 'bg-green-500' : 'bg-red-500';
        const icon = type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle';
        toast.className =
            `${color} text-white px-4 py-3 sm:px-5 sm:py-4 text-sm sm:text-base rounded-xl shadow-xl flex items-center gap-3 transform transition-all duration-300 translate-y-[-20px] opacity-0 font-medium`;
        toast.innerHTML = `<i class="fas ${icon} text-base sm:text-lg shrink-0"></i> <span>${message}</span>`;
        container.appendChild(toast);
        setTimeout(() => toast.classList.remove('translate-y-[-20px]', 'opacity-0'), 10);
        setTimeout(() => {
            toast.classList.add('opacity-0');
            setTimeout(() => toast.remove(), 300);
        }, 3000);
    }
    </script>
</body>

</html>
