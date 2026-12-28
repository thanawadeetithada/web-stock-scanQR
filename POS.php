<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API (รับค่า POST จากหน้า POS.php เอง) =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    // 1. ออกจากระบบ
    if ($action === 'logout') {
        session_destroy();
        echo json_encode(['success' => true]);
        exit;
    }

    // 2. ดึงข้อมูลสาขาตามสิทธิ์ผู้ใช้งาน (ดึงสิทธิ์ล่าสุดจากตาราง users ใน DB โดยตรง)
    if ($action === 'getBranchesForPOS') {
        $role            = strtolower(trim($_POST['role'] ?? ($_SESSION['role'] ?? '')));
        $userId          = trim($_POST['userId'] ?? ($_SESSION['userId'] ?? ''));
        $username        = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
        $userBranchesStr = trim($_POST['userBranchesStr'] ?? ($_SESSION['branch'] ?? ''));

        if ($userId !== '' || $username !== '') {
            $stmtUser = $conn->prepare("SELECT userrole, branches FROM users WHERE user_code = ? OR LOWER(username) = LOWER(?) LIMIT 1");
            if ($stmtUser) {
                $stmtUser->bind_param("ss", $userId, $username);
                $stmtUser->execute();
                $resUser = $stmtUser->get_result();
                if ($uRow = $resUser->fetch_assoc()) {
                    if (!empty($uRow['userrole'])) {
                        $role = strtolower(trim($uRow['userrole']));
                    }
                    $userBranchesStr = trim((string)($uRow['branches'] ?? ''));
                }
                $stmtUser->close();
            }
        }

        $userBranchArray = $userBranchesStr !== '' ? array_map('trim', explode(',', $userBranchesStr)) : [];

        $result = $conn->query("SELECT branch_id AS id, branch_name AS name FROM branches WHERE (status IS NULL OR TRIM(status) != 'ปิด') ORDER BY branch_id ASC");
        if (!$result) {
            echo json_encode(['success' => false, 'message' => $conn->error]);
            exit;
        }

        $branches = [];
        while ($b = $result->fetch_assoc()) {
            $bId = trim((string)$b['id']);
            if ($role === 'superadmin' || in_array($bId, $userBranchArray, true)) {
                $branches[] = [
                    'id'   => $bId,
                    'name' => trim((string)$b['name'])
                ];
            }
        }
        echo json_encode(['success' => true, 'data' => $branches]);
        exit;
    }

    // 3. ดึงข้อมูลสินค้าตามสาขา (รวมสินค้าหมดสต๊อก โดยเรียงไว้ท้ายสุด)
    if ($action === 'getProductsForPOS') {
        $branchName = trim($_POST['branchName'] ?? '');
        $sql = "SELECT 
                    sku, 
                    MAX(category) AS category, 
                    MAX(product_name) AS name, 
                    MAX(description) AS description,
                    MAX(image_url) AS image_url,
                    SUM(qty) AS stock, 
                    MAX(price) AS price, 
                    MAX(barcode) AS barcode
                FROM stocks 
                WHERE branch_id = ?
                GROUP BY sku
                ORDER BY CASE WHEN SUM(qty) > 0 THEN 0 ELSE 1 END ASC, MAX(id) DESC";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            echo json_encode(['success' => false, 'message' => $conn->error]);
            exit;
        }
        $stmt->bind_param("s", $branchName);
        $stmt->execute();
        $result = $stmt->get_result();

        $products = [];
        while ($row = $result->fetch_assoc()) {
            $products[] = [
                'sku'         => (string)$row['sku'],
                'category'    => (string)($row['category'] ?? ''),
                'name'        => (string)$row['name'],
                'description' => (string)($row['description'] ?? ''),
                'image_url'   => (string)($row['image_url'] ?? ''),
                'stock'       => (float)$row['stock'],
                'price'       => (float)$row['price'],
                'barcode'     => (string)($row['barcode'] ?? '')
            ];
        }
        $stmt->close();
        echo json_encode(['success' => true, 'data' => $products]);
        exit;
    }

    // 4. ดึงข้อมูลตะกร้าสินค้าที่ค้างไว้
    if ($action === 'getCartFromSheet') {
        $userCode   = trim($_POST['userId'] ?? '');
        $branchName = trim($_POST['branchName'] ?? '');

        $stmt = $conn->prepare("SELECT sku, category, product_name AS name, qty, price, barcode FROM carts WHERE user_code = ? AND branch_id = ?");
        if (!$stmt) {
            echo json_encode([]);
            exit;
        }
        $stmt->bind_param("ss", $userCode, $branchName);
        $stmt->execute();
        $res = $stmt->get_result();

        $cart = [];
        while ($r = $res->fetch_assoc()) {
            $cart[] = [
                'sku'      => $r['sku'],
                'category' => $r['category'],
                'name'     => $r['name'],
                'qty'      => (float)$r['qty'],
                'price'    => (float)$r['price'],
                'barcode'  => $r['barcode']
            ];
        }
        $stmt->close();
        echo json_encode($cart);
        exit;
    }

    // 5. บันทึกข้อมูลตะกร้าลงฐานข้อมูล
    if ($action === 'saveCartToSheet') {
        $userCode   = trim($_POST['userId'] ?? '');
        $branchName = trim($_POST['branchName'] ?? '');
        $cartData   = json_decode($_POST['cartData'] ?? '[]', true);

        $conn->begin_transaction();
        try {
            $del = $conn->prepare("DELETE FROM carts WHERE user_code = ? AND branch_id = ?");
            $del->bind_param("ss", $userCode, $branchName);
            $del->execute();
            $del->close();

            if (!empty($cartData)) {
                $ins = $conn->prepare("
                    INSERT INTO carts (user_code, branch_id, sku, category, product_name, lot, exp_date, qty, price, commission, barcode)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                foreach ($cartData as $item) {
                    $sku   = $item['sku'];
                    $cat   = $item['category'] ?? '';
                    $name  = $item['name'];
                    $lot   = $item['lot'] ?? '';
                    $exp   = !empty($item['exp']) ? $item['exp'] : null;
                    $qty   = (int)$item['qty'];
                    $price = (float)$item['price'];
                    $comm  = !empty($item['commission']) ? (float)$item['commission'] : 0.0;
                    $bc    = $item['barcode'] ?? '';

                    $ins->bind_param("sssssssidss", $userCode, $branchName, $sku, $cat, $name, $lot, $exp, $qty, $price, $comm, $bc);
                    $ins->execute();
                }
                $ins->close();
            }
            $conn->commit();
            echo json_encode(true);
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(false);
        }
        exit;
    }

    // 6. ประมวลผลการขาย & ตัดสต๊อกแบบ FEFO
    if ($action === 'processCheckout') {
        $data   = json_decode($_POST['txData'] ?? '{}', true);
        $branch = $data['branch'] ?? '';
        $cart   = $data['cart'] ?? [];

        $conn->begin_transaction();
        try {
            foreach ($cart as $item) {
                $qtyToDeduct = (float)$item['qty'];
                $sku = $item['sku'];

                $sqlBatch = "SELECT id, qty, exp_date 
                             FROM stocks 
                             WHERE sku = ? AND branch_id = ? AND qty > 0 
                             ORDER BY CASE WHEN exp_date IS NULL THEN 1 ELSE 0 END, exp_date ASC, id ASC
                             FOR UPDATE";
                $stmtBatch = $conn->prepare($sqlBatch);
                $stmtBatch->bind_param("ss", $sku, $branch);
                $stmtBatch->execute();
                $resBatch = $stmtBatch->get_result();

                $batches = [];
                $totalAvailable = 0;
                while ($b = $resBatch->fetch_assoc()) {
                    $batches[] = $b;
                    $totalAvailable += (float)$b['qty'];
                }
                $stmtBatch->close();

                if ($totalAvailable < $qtyToDeduct) {
                    throw new Exception("สินค้า {$item['name']} สต๊อกไม่เพียงพอ (คงเหลือรวม {$totalAvailable})");
                }

                $stmtUpdate = $conn->prepare("UPDATE stocks SET qty = ? WHERE id = ?");
                foreach ($batches as $batch) {
                    if ($qtyToDeduct <= 0) break;
                    $batchQty = (float)$batch['qty'];
                    $batchId  = (int)$batch['id'];

                    if ($batchQty >= $qtyToDeduct) {
                        $newQty = $batchQty - $qtyToDeduct;
                        $stmtUpdate->bind_param("di", $newQty, $batchId);
                        $stmtUpdate->execute();
                        $qtyToDeduct = 0;
                    } else {
                        $newQty = 0;
                        $stmtUpdate->bind_param("di", $newQty, $batchId);
                        $stmtUpdate->execute();
                        $qtyToDeduct -= $batchQty;
                    }
                }
                $stmtUpdate->close();
            }

            $txId        = 'PO-' . date('ymdHis');
            $createdAt   = date('Y-m-d H:i:s');
            $thaiMonths  = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
            $displayDate = date('j') . ' ' . $thaiMonths[(int)date('n')] . ' ' . date('Y');
            $userCode    = (string)$data['staffId'];
            $subtotal    = (float)$data['subtotal'];
            $discount    = (float)$data['discount'];
            $netTotal    = (float)$data['netTotal'];
            $commission  = $netTotal * 0.05;
            $itemsJson   = json_encode($cart, JSON_UNESCAPED_UNICODE);

            $sqlHist = "INSERT INTO sales_history (tx_id, created_at, branch_id, user_code, subtotal, discount, net_total, commission, items_json)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmtHist = $conn->prepare($sqlHist);
            $stmtHist->bind_param("ssssdddds", $txId, $createdAt, $branch, $userCode, $subtotal, $discount, $netTotal, $commission, $itemsJson);
            $stmtHist->execute();
            $stmtHist->close();

            $stmtDel = $conn->prepare("DELETE FROM carts WHERE user_code = ? AND branch_id = ?");
            $stmtDel->bind_param("ss", $userCode, $branch);
            $stmtDel->execute();
            $stmtDel->close();

            $conn->commit();

            echo json_encode([
                'success' => true,
                'receipt' => [
                    'txId'     => $txId,
                    'date'     => $displayDate,
                    'staff'    => $data['staffName'],
                    'branch'   => $data['branchName'] ?: $branch,
                    'subtotal' => $subtotal,
                    'discount' => $discount,
                    'netTotal' => $netTotal,
                    'cart'     => $cart
                ]
            ]);
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'resolveQrUrl') {
        $url = trim($_POST['url'] ?? '');
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            echo json_encode(['success' => false, 'text' => '']);
            exit;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT      => 'Mozilla/5.0'
        ]);
        $html = curl_exec($ch);
        curl_close($ch);

        if (!$html) {
            echo json_encode(['success' => false, 'text' => '']);
            exit;
        }

        // ลบแท็ก script, style และ HTML ออกให้เหลือแต่ข้อความ
        $html = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $html);
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($html)));

        echo json_encode(['success' => true, 'text' => $text]);
        exit;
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
    <title>จุดบริการขาย (POS)</title>

    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>

    <!-- Google Fonts: Prompt -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">

    <!-- Boxicons -->
    <link href="https://cdn.jsdelivr.net/npm/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">

    <!-- HTML5 QRCode Library -->
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>

    <!-- SweetAlert2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <script>
    tailwind.config = {
        theme: {
            extend: {
                fontFamily: {
                    sans: ['"Segoe UI"', 'system-ui', '-apple-system', 'sans-serif']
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
        font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        background-color: #F4F6F9;
        padding-top: env(safe-area-inset-top);
        padding-bottom: env(safe-area-inset-bottom);
    }

    .no-scrollbar::-webkit-scrollbar {
        display: none;
    }

    .no-scrollbar {
        -ms-overflow-style: none;
        scrollbar-width: none;
    }

    #reader {
        width: 100%;
        border: none !important;
        border-radius: 12px;
        overflow: hidden;
        background: #151a25;
    }

    #reader video {
        object-fit: cover;
        border-radius: 12px;
    }

    @media print {
        @page {
            size: A4;
            margin: 0;
        }

        html,
        body {
            height: auto !important;
            overflow: visible !important;
            margin: 0;
            background-color: #ffffff;
        }

        #sidebar,
        #sidebarOverlay,
        main,
        #scannerModal,
        #loadingOverlay {
            display: none !important;
        }

        #successModal {
            position: static !important;
            display: block !important;
            background: transparent !important;
            backdrop-filter: none !important;
            padding: 12mm !important;
            width: 100% !important;
        }

        #successModal>div {
            box-shadow: none !important;
            border-radius: 0 !important;
            margin: 0 !important;
            width: 100% !important;
            max-width: 100% !important;
            max-height: none !important;
            overflow: visible !important;
        }
    }
    </style>
</head>

<body class="flex h-[100dvh] overflow-hidden text-gray-800 relative" onclick="closeDropdownIfClickedOutside(event)">

    <!-- Loading Overlay -->
    <div id="loadingOverlay"
        class="fixed inset-0 bg-white/90 z-[60] flex flex-col items-center justify-center backdrop-blur-sm">
        <svg class="animate-spin h-12 w-12 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none"
            viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor"
                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
            </path>
        </svg>
        <p class="text-gray-600 font-medium" id="loadingText">กำลังโหลดข้อมูล...</p>
    </div>

    <!-- Overlay สำหรับมือถือ -->
    <div id="sidebarOverlay"
        class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden backdrop-blur-[1px] transition-opacity"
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
                        class="flex items-center gap-3 px-3 py-2.5 rounded-xl bg-primary text-white shadow-lg transition">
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

        <header
            class="bg-white px-4 md:px-8 py-3.5 md:py-4 flex items-center justify-between border-b border-gray-100 shadow-sm z-30 gap-2 shrink-0 relative">
            <div class="flex items-center gap-2.5 md:gap-3 shrink-0">
                <button aria-label="เปิดเมนู"
                    class="lg:hidden text-gray-600 hover:text-primary transition flex items-center"
                    onclick="toggleSidebar()">
                    <i class='bx bx-menu text-2xl sm:text-3xl'></i>
                </button>
                <h2 class="text-base sm:text-lg md:text-2xl font-semibold whitespace-nowrap">จุดบริการขาย (POS)</h2>
            </div>

            <div class="flex items-center justify-end gap-2 md:gap-4 flex-1 min-w-0">
                <!-- Searchable Dropdown สาขา -->
                <div class="relative w-auto max-w-[48vw] sm:max-w-[260px] shrink-0">
                    <button type="button" id="branchDropdownBtn" onclick="toggleBranchDropdown(event)"
                        class="w-auto max-w-full h-9 bg-white border border-gray-300 text-gray-700 px-3.5 rounded-xl focus:ring-primary focus:border-primary shadow-sm flex justify-between items-center text-xs sm:text-sm transition disabled:bg-gray-100 disabled:cursor-not-allowed">
                        <span id="selectedBranchText" class="truncate">กำลังโหลด...</span>
                        <i class='bx bx-chevron-down text-lg text-gray-400 shrink-0 ml-2'></i>
                    </button>

                    <div id="branchDropdownMenu"
                        class="hidden absolute right-0 z-50 w-60 mt-1.5 bg-white border border-gray-200 rounded-xl shadow-xl">
                        <div class="p-2 border-b border-gray-100">
                            <div class="relative">
                                <i class='bx bx-search absolute left-3 top-2.5 text-gray-400'></i>
                                <input type="text" id="branchSearchInput" onkeyup="filterBranches()"
                                    class="w-full pl-9 pr-3 py-1.5 border border-gray-300 rounded-lg text-base sm:text-sm focus:outline-none focus:ring-1 focus:ring-primary"
                                    placeholder="ค้นหาสาขา...">
                            </div>
                        </div>
                        <ul id="branchList" class="max-h-52 overflow-y-auto py-1"></ul>
                    </div>
                </div>

                <div class="shrink-0 hidden sm:block">
                    <div class="h-9 flex items-center text-gray-500 font-medium tracking-wide text-xs md:text-base font-mono bg-gray-100 px-3 rounded-lg"
                        id="currentTime"></div>
                </div>
            </div>
        </header>

        <!-- POS Layout -->
        <div class="flex flex-col lg:flex-row flex-1 overflow-hidden">

            <!-- Left Panel -->
            <div class="flex-1 p-2.5 md:p-4 lg:p-6 overflow-y-auto no-scrollbar flex flex-col bg-bglight">
                <div class="flex space-x-1.5 md:space-x-2 mb-1.5 md:mb-2">
                    <div class="relative flex-1">
                        <div class="absolute inset-y-0 left-0 pl-2.5 md:pl-3 flex items-center pointer-events-none">
                            <i class='bx bx-barcode text-gray-400 text-base md:text-xl'></i>
                        </div>
                        <input type="text" id="searchInput"
                            class="block w-full pl-8 md:pl-10 pr-2 md:pr-3 py-2 md:py-3 text-base sm:text-sm md:text-base border border-gray-300 rounded-lg focus:ring-primary focus:border-primary shadow-sm outline-none"
                            placeholder="สแกนรหัส, SKU, ชื่อสินค้า">
                    </div>
                    <button onclick="openScannerModal()"
                        class="bg-gray-100 hover:bg-gray-200 text-gray-700 px-3 md:px-4 rounded-lg shadow-sm transition border border-gray-300 flex items-center justify-center shrink-0"
                        title="สแกนด้วยกล้อง">
                        <i class='bx bx-camera text-lg md:text-2xl'></i>
                    </button>
                    <button onclick="searchAndAddBtn()"
                        class="bg-primary hover:bg-indigo-700 text-white px-3.5 md:px-6 text-xs sm:text-sm md:text-base rounded-lg font-medium shadow-sm transition shrink-0">เพิ่ม</button>
                </div>
                <p class="text-[10px] md:text-xs text-gray-500 mb-2.5 md:mb-6 flex items-center"><i
                        class='bx bx-info-circle mr-1 text-xs md:text-base'></i> ระบบจะตัดสต๊อกอัตโนมัติเมื่อทำรายการขาย
                </p>

                <div class="flex flex-row justify-between items-center mb-2.5 md:mb-4 gap-2">
                    <h3 class="text-xs md:text-sm font-medium text-gray-600 shrink-0 hidden sm:block">เลือกด่วน
                        (สินค้าใหม่)</h3>
                    <div class="flex items-center gap-1.5 md:gap-2 w-full sm:w-auto justify-between sm:justify-end">
                        <!-- Searchable Dropdown หมวดหมู่ -->
                        <div class="relative flex-1 sm:flex-none w-auto sm:max-w-[220px]">
                            <button type="button" id="categoryDropdownBtn" onclick="toggleCategoryDropdown(event)"
                                class="w-full sm:w-auto sm:min-w-[140px] max-w-full h-9 bg-white border border-gray-300 text-gray-700 px-3.5 rounded-xl focus:ring-primary focus:border-primary shadow-sm flex justify-between items-center text-xs sm:text-sm transition">
                                <span id="selectedCategoryText" class="truncate">ทุกหมวดหมู่</span>
                                <i class='bx bx-chevron-down text-lg text-gray-400 shrink-0 ml-2'></i>
                            </button>

                            <div id="categoryDropdownMenu"
                                class="hidden absolute left-0 sm:left-auto sm:right-0 z-40 w-60 mt-1.5 bg-white border border-gray-200 rounded-xl shadow-xl">
                                <div class="p-2 border-b border-gray-100">
                                    <div class="relative">
                                        <i class='bx bx-search absolute left-3 top-2.5 text-gray-400'></i>
                                        <input type="text" id="categorySearchInput" onkeyup="filterCategoriesList()"
                                            class="w-full pl-9 pr-3 py-1.5 border border-gray-300 rounded-lg text-base sm:text-sm focus:outline-none focus:ring-1 focus:ring-primary"
                                            placeholder="ค้นหาหมวดหมู่...">
                                    </div>
                                </div>
                                <ul id="categoryList" class="max-h-52 overflow-y-auto py-1"></ul>
                            </div>
                        </div>

                        <button onclick="loadProducts()"
                            class="text-primary hover:text-indigo-700 text-xs md:text-sm flex items-center shrink-0 border border-transparent hover:bg-indigo-50 px-2 py-1.5 rounded transition">
                            <i class='bx bx-refresh mr-1'></i>รีเฟรช
                        </button>
                    </div>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-3 gap-2 md:gap-4" id="productList"></div>
                <div id="paginationContainer" class="mt-2 md:mt-4 flex justify-center w-full pb-2 md:pb-4"></div>
            </div>

            <!-- Right Panel (Cart) -->
            <!-- Right Panel (Cart) -->
            <div id="rightPanel"
                class="w-full lg:w-[350px] xl:w-[400px] bg-white border-t lg:border-t-0 lg:border-l border-gray-200 flex flex-col shadow-[0_-5px_15px_rgba(0,0,0,0.05)] lg:shadow-lg z-20 shrink-0 h-[55vh] sm:h-[60vh] lg:h-auto transition-all duration-300 ease-in-out">
                <div class="p-2.5 md:p-4 px-3 border-b flex justify-between items-center bg-gray-50 shrink-0 cursor-pointer lg:cursor-default"
                    onclick="toggleCartMobile()">
                    <h3 class="font-semibold text-sm md:text-lg flex items-center text-gray-700">
                        <i class='bx bx-cart text-primary text-lg md:text-xl mr-1.5 md:mr-2'></i> รายการขาย
                        <i id="cartToggleIcon" class='bx bx-chevron-down ml-1 text-gray-500 text-xl lg:hidden'></i>
                    </h3>
                    <button onclick="clearCart(); event.stopPropagation();"
                        class="text-red-500 text-xs md:text-sm hover:text-red-700 flex items-center transition">
                        <i class='bx bx-trash mr-0.5 md:mr-1'></i> ล้างทั้งหมด
                    </button>
                </div>

                <div class="flex-1 overflow-y-auto p-2 md:p-4 no-scrollbar transition-all duration-300"
                    id="cartItemsContainer">
                    <div id="emptyCart" class="h-full flex flex-col items-center justify-center text-gray-400">
                        <i class='bx bx-shopping-bag text-3xl md:text-5xl mb-1 md:mb-4 opacity-50'></i>
                        <p class="text-xs md:text-base">ตะกร้าว่างเปล่า</p>
                        <p class="text-[10px] md:text-sm mt-0.5 md:mt-1 text-center">
                            คลิกสินค้าหรือสแกนบาร์โค้ด<br>เพื่อเพิ่มลงตะกร้า</p>
                    </div>
                    <div id="cartList" class="space-y-1.5 md:space-y-3 hidden"></div>
                </div>

                <div class="p-2.5 md:p-4 px-3 border-t bg-gray-50 shrink-0">
                    <div id="cartSummaryTop"
                        class="space-y-1 md:space-y-2 mb-2 md:mb-4 text-xs md:text-sm transition-all duration-300">
                        <div class="flex justify-between text-gray-600">
                            <span>ยอดรวมสุทธิ</span>
                            <span id="subtotal">฿0.00</span>
                        </div>
                        <div class="flex justify-between items-center text-gray-600">
                            <span>ส่วนลด</span>
                            <div class="flex items-center w-20 md:w-24">
                                <input type="number" id="discountInput"
                                    class="w-full text-right border border-gray-300 rounded px-1.5 py-0.5 md:p-1 focus:ring-primary focus:border-primary outline-none text-base sm:text-xs md:text-sm"
                                    value="0" min="0" onchange="updateTotals()" onkeyup="updateTotals()">
                            </div>
                        </div>
                    </div>

                    <div
                        class="border-t border-dashed border-gray-300 pt-2 md:pt-4 mb-2 md:mb-4 flex justify-between items-end">
                        <span class="font-bold text-gray-800 text-xs md:text-base">ยอดชำระสุทธิ</span>
                        <span id="grandTotal" class="text-lg md:text-3xl font-bold text-primary">฿0.00</span>
                    </div>

                    <button onclick="checkout()"
                        class="w-full bg-primary hover:bg-indigo-700 text-white py-2.5 md:py-3 rounded-lg font-medium shadow-md flex items-center justify-center space-x-1.5 md:space-x-2 disabled:opacity-50 disabled:cursor-not-allowed transition text-xs sm:text-sm md:text-base"
                        id="checkoutBtn" disabled>
                        <i class='bx bx-check-circle text-base md:text-xl'></i>
                        <span>ยืนยันการขาย & ตัดสต๊อก</span>
                    </button>
                </div>
            </div>
        </div>
    </main>

    <!-- ================= Barcode Scanner Modal ================= -->
    <div id="scannerModal"
        class="fixed inset-0 bg-black/70 hidden items-center justify-center z-50 backdrop-blur-sm p-4"
        onclick="closeScannerModal()">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden" onclick="event.stopPropagation()">
            <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <i class='bx bx-barcode-reader text-2xl text-primary'></i>
                    <div>
                        <h3 class="font-bold text-gray-800 text-base">สแกนบาร์โค้ดสินค้า</h3>
                        <p class="text-[11px] text-gray-400">ส่องกล้องไปที่บาร์โค้ดหรือ QR Code เพื่อเพิ่มลงตะกร้า</p>
                    </div>
                </div>
                <button type="button" aria-label="ปิดกล้อง" onclick="closeScannerModal()"
                    class="text-gray-400 hover:text-gray-600 p-1">
                    <i class='bx bx-x text-2xl'></i>
                </button>
            </div>
            <div class="p-4 bg-gray-50">
                <div id="reader" class="min-h-[260px] flex items-center justify-center"></div>
            </div>
            <div class="p-4 border-t border-gray-100 flex justify-end gap-2 bg-white">
                <button type="button" onclick="closeScannerModal()"
                    class="w-full py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl text-sm font-medium transition">
                    ปิดกล้อง
                </button>
            </div>
        </div>
    </div>

    <!-- ================= PO / Receipt Modal (รูปแบบใบออเดอร์สั่งซื้อตามตัวอย่าง) ================= -->
    <div id="successModal"
        class="fixed inset-0 bg-black/60 hidden items-center justify-center z-50 backdrop-blur-sm transition-opacity p-3 sm:p-4">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-3xl max-h-[92dvh] flex flex-col overflow-hidden">
            <!-- แถบสถานะด้านบน (ซ่อนตอนพิมพ์) -->
            <div class="bg-green-500 px-5 py-3.5 flex justify-between items-center text-white shrink-0 print:hidden">
                <h3 class="font-bold flex items-center text-sm sm:text-base">
                    <i class='bx bx-check-circle text-xl mr-2'></i> ทำรายการสำเร็จ — ออเดอร์สั่งซื้อ (PO)
                </h3>
                <button onclick="closeModal()" class="text-white/80 hover:text-white text-2xl leading-none">
                    <i class='bx bx-x'></i>
                </button>
            </div>

            <!-- เนื้อหาใบ PO -->
            <div class="p-5 sm:p-8 overflow-y-auto flex-1 bg-white text-gray-900 print:p-0 print:overflow-visible">
                <!-- ส่วนหัวเอกสาร ซ้าย-ขวา -->
                <div class="flex flex-col sm:flex-row justify-between items-start gap-6 mb-8">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-bold text-gray-900 tracking-tight">ออเดอร์สั่งซื้อ</h1>
                        <p class="text-sm font-semibold text-gray-700 mt-1" id="receiptBranch">สาขา</p>
                    </div>

                    <div class="w-full sm:w-auto sm:min-w-[300px] text-xs sm:text-sm space-y-2">
                        <div class="grid grid-cols-[1fr_auto] gap-x-6 items-start">
                            <div>
                                <div class="font-semibold text-gray-800">หมายเลขใบสั่งซื้อ:</div>
                                <div class="text-[11px] italic text-gray-500">กรุณาใส่หมายเลขนี้ลงในเอกสารทั้งหมด</div>
                            </div>
                            <div class="font-mono font-semibold text-gray-900 text-right" id="receiptRef">PO-000000
                            </div>
                        </div>
                        <div class="grid grid-cols-[1fr_auto] gap-x-6">
                            <div class="font-semibold text-gray-800">วันที่เปิดใบสั่งซื้อ:</div>
                            <div class="text-gray-800 text-right" id="receiptDate">-</div>
                        </div>
                        <div class="grid grid-cols-[1fr_auto] gap-x-6">
                            <div class="font-semibold text-gray-800">พนักงานผู้ทำรายการ:</div>
                            <div class="text-gray-800 text-right" id="receiptStaff">-</div>
                        </div>
                        <div class="grid grid-cols-[1fr_auto] gap-x-6">
                            <div class="font-semibold text-gray-800">จำนวนที่สั่งซื้อทั้งหมด:</div>
                            <div class="font-semibold text-gray-900 text-right" id="receiptTotalQty">0</div>
                        </div>
                    </div>
                </div>

                <!-- ตารางรายการสินค้า -->
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs sm:text-sm">
                        <thead>
                            <tr class="border-b-2 border-gray-900 text-gray-800">
                                <th class="py-2.5 pr-3 font-semibold w-12">ลำดับ</th>
                                <th class="py-2.5 px-2 font-semibold">คำอธิบาย</th>
                                <th class="py-2.5 px-2 font-semibold text-right w-24">จำนวน</th>
                                <th class="py-2.5 px-2 font-semibold text-right w-28">ราคา/หน่วย (THB)</th>
                                <th class="py-2.5 pl-2 font-semibold text-right w-28">รวมทั้งสิ้น (THB)</th>
                            </tr>
                        </thead>
                        <tbody id="receiptItems" class="divide-y divide-gray-100 border-b-2 border-gray-900">
                            <!-- แทรกด้วย JS -->
                        </tbody>
                    </table>
                </div>

                <!-- สรุปยอดด้านล่างขวา -->
                <div class="mt-5 flex justify-end">
                    <div class="w-full sm:w-72 text-xs sm:text-sm space-y-1.5">
                        <div class="flex justify-between text-gray-700">
                            <span>ยอดรวมย่อย:</span>
                            <span id="receiptSubtotal" class="font-mono">0.00</span>
                        </div>
                        <div id="receiptDiscountArea" class="flex justify-between text-red-600 hidden">
                            <span>ส่วนลด:</span>
                            <span id="receiptDiscount" class="font-mono">-0.00</span>
                        </div>
                        <div
                            class="flex justify-between font-bold text-sm sm:text-base text-gray-900 pt-2 border-t border-gray-300">
                            <span>ยอดชำระสุทธิ (THB):</span>
                            <span id="receiptTotal" class="font-mono">0.00</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ปุ่มด้านล่าง (ซ่อนตอนพิมพ์) -->
            <div
                class="px-5 py-4 border-t border-gray-100 bg-gray-50 flex flex-col-reverse sm:flex-row justify-end gap-2.5 shrink-0 print:hidden">
                <button onclick="closeModal()"
                    class="w-full sm:w-auto px-5 py-2.5 border border-gray-300 bg-white rounded-xl text-gray-700 hover:bg-gray-100 text-sm font-medium transition">ขายสินค้าใหม่</button>
                <button onclick="window.print()"
                    class="w-full sm:w-auto px-6 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-xl text-sm font-medium flex items-center justify-center transition shadow-sm">
                    <i class='bx bx-printer mr-2 text-lg'></i> พิมพ์ใบออเดอร์ (PO)
                </button>
            </div>
        </div>
    </div>

    <!-- JavaScript Logic -->
    <script>
    async function postToSelf(action, params = {}) {
        const formData = new URLSearchParams();
        formData.append('action', action);
        for (const key in params) {
            formData.append(key, typeof params[key] === 'object' ? JSON.stringify(params[key]) : params[key]);
        }

        const response = await fetch('POS.php', {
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

    function toggleSidebar() {
        document.getElementById('sidebar').classList.toggle('-translate-x-full');
        document.getElementById('sidebarOverlay').classList.toggle('hidden');
    }

    function toggleCartMobile() {
        if (window.innerWidth >= 1024) return;
        const rightPanel = document.getElementById('rightPanel');
        const cartItems = document.getElementById('cartItemsContainer');
        const cartSummaryTop = document.getElementById('cartSummaryTop');
        const toggleIcon = document.getElementById('cartToggleIcon');

        if (cartItems.classList.contains('hidden')) {
            cartItems.classList.remove('hidden');
            cartSummaryTop.classList.remove('hidden');
            rightPanel.classList.add('h-[55vh]', 'sm:h-[60vh]');
            toggleIcon.classList.replace('bx-chevron-up', 'bx-chevron-down');
        } else {
            cartItems.classList.add('hidden');
            cartSummaryTop.classList.add('hidden');
            rightPanel.classList.remove('h-[55vh]', 'sm:h-[60vh]');
            toggleIcon.classList.replace('bx-chevron-down', 'bx-chevron-up');
        }
    }

    window.addEventListener('resize', () => {
        if (window.innerWidth >= 1024) {
            document.getElementById('cartItemsContainer').classList.remove('hidden');
            document.getElementById('cartSummaryTop').classList.remove('hidden');
            document.getElementById('rightPanel').classList.add('h-[55vh]', 'sm:h-[60vh]');
        }
    });

    async function logout() {
        localStorage.removeItem('clinicSession');
        try {
            await postToSelf('logout');
        } catch (e) {}
        window.location.href = "index.php";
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
        document.getElementById('loadingOverlay').classList.add('hidden');
        document.getElementById('loadingOverlay').classList.remove('flex');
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
            if (result.isConfirmed) {
                window.location.href = "index.php";
            }
        });
    }

    let allProducts = [];
    let filteredProducts = [];
    let cart = [];
    let branchListArray = [];
    let categoryListArray = [];
    let currentBranch = '';
    let currentBranchName = '';
    let currentCategory = '';
    let currentUser = null;
    let urlScanSku = '';
    let urlBranchId = '';

    let currentPage = 1;
    const itemsPerPage = 9;

    // ---------------- Dropdown สาขา ----------------
    function toggleBranchDropdown(e) {
        e.stopPropagation();
        const btn = document.getElementById('branchDropdownBtn');
        if (btn && btn.disabled) return;

        const catMenu = document.getElementById('categoryDropdownMenu');
        if (catMenu) catMenu.classList.add('hidden');

        const menu = document.getElementById('branchDropdownMenu');
        menu.classList.toggle('hidden');
        if (!menu.classList.contains('hidden')) {
            document.getElementById('branchSearchInput').focus();
        }
    }

    // ---------------- Dropdown หมวดหมู่ ----------------
    function toggleCategoryDropdown(e) {
        e.stopPropagation();
        const branchMenu = document.getElementById('branchDropdownMenu');
        if (branchMenu) branchMenu.classList.add('hidden');

        const menu = document.getElementById('categoryDropdownMenu');
        menu.classList.toggle('hidden');
        if (!menu.classList.contains('hidden')) {
            document.getElementById('categorySearchInput').focus();
        }
    }

    function closeDropdownIfClickedOutside(e) {
        const branchMenu = document.getElementById('branchDropdownMenu');
        const branchBtn = document.getElementById('branchDropdownBtn');
        if (branchMenu && branchBtn && !branchMenu.contains(e.target) && !branchBtn.contains(e.target)) {
            branchMenu.classList.add('hidden');
        }

        const catMenu = document.getElementById('categoryDropdownMenu');
        const catBtn = document.getElementById('categoryDropdownBtn');
        if (catMenu && catBtn && !catMenu.contains(e.target) && !catBtn.contains(e.target)) {
            catMenu.classList.add('hidden');
        }
    }

    function selectBranch(branchId, branchName) {
        currentBranch = branchId;
        currentBranchName = branchName;
        document.getElementById('selectedBranchText').innerText = branchName || branchId;
        document.getElementById('branchDropdownMenu').classList.add('hidden');
        document.getElementById('branchSearchInput').value = '';

        renderBranchDropdownList();
        onBranchChange();
    }

    function filterBranches() {
        const keyword = document.getElementById('branchSearchInput').value.toLowerCase();
        const listEl = document.getElementById('branchList');
        listEl.innerHTML = '';

        const filtered = branchListArray.filter(b => (b.name || b.id).toLowerCase().includes(keyword));

        if (filtered.length === 0) {
            listEl.innerHTML = `<li class="px-4 py-3 text-sm text-gray-500 text-center">ไม่พบสาขา</li>`;
            return;
        }

        filtered.forEach(branch => {
            const isSelected = branch.id === currentBranch;
            const display = (branch.name || branch.id) + (branch.status === 'ปิด' ? ' (ปิด)' : '');
            const safeName = (branch.name || branch.id).replace(/'/g, "\\'");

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

    function selectCategory(category) {
        currentCategory = category;
        document.getElementById('selectedCategoryText').innerText = category || 'ทุกหมวดหมู่';
        document.getElementById('categoryDropdownMenu').classList.add('hidden');
        document.getElementById('categorySearchInput').value = '';

        renderCategoryDropdownList();
        filterByCategory();
    }

    function filterCategoriesList() {
        const keyword = document.getElementById('categorySearchInput').value.toLowerCase();
        const listEl = document.getElementById('categoryList');
        listEl.innerHTML = '';

        const allOptions = [{
            value: '',
            label: 'ทุกหมวดหมู่'
        }, ...categoryListArray.map(c => ({
            value: c,
            label: c
        }))];
        const filtered = allOptions.filter(opt => opt.label.toLowerCase().includes(keyword));

        if (filtered.length === 0) {
            listEl.innerHTML = `<li class="px-4 py-3 text-sm text-gray-500 text-center">ไม่พบหมวดหมู่</li>`;
            return;
        }

        filtered.forEach(opt => {
            const isSelected = opt.value === currentCategory;
            const safeValue = opt.value.replace(/\\/g, '\\\\').replace(/'/g, "\\'");

            listEl.innerHTML += `
                    <li onclick="selectCategory('${safeValue}')" class="px-4 py-2.5 text-sm text-gray-700 hover:bg-indigo-50 hover:text-indigo-700 cursor-pointer flex justify-between items-center transition ${isSelected ? 'bg-indigo-50 text-indigo-700 font-medium' : ''}">
                        <span class="truncate">${opt.label}</span>
                        ${isSelected ? "<i class='bx bx-check text-lg shrink-0'></i>" : ""}
                    </li>
                `;
        });
    }

    function renderCategoryDropdownList() {
        filterCategoriesList();
    }

    document.addEventListener('DOMContentLoaded', () => {
        const sessionStr = localStorage.getItem('clinicSession');

        if (!sessionStr) {
            showLoginRequiredAlert();
            return;
        }

        const session = JSON.parse(sessionStr);
        const now = new Date().getTime();

        if (now > session.expiry) {
            localStorage.removeItem('clinicSession');
            showSessionExpiredAlert();
            return;
        }

        currentUser = session.user;
        if (!currentUser.userId) {
            currentUser.userId = currentUser.id || '';
        }
        document.getElementById('staffNameDisplay').innerText = currentUser.name;
        document.getElementById('staffRoleDisplay').innerText = currentUser.role.toUpperCase();

        if (currentUser.role === 'admin' || currentUser.role === 'superadmin') {
            const adminMenu = document.getElementById('adminSidebarMenu');
            if (adminMenu) {
                adminMenu.classList.remove('hidden');
                adminMenu.classList.add('flex');
            }
            const stockMenu = document.getElementById('adminStockMenu');
            if (stockMenu) stockMenu.classList.remove('hidden');
        }

        updateClock();
        setInterval(updateClock, 1000);

        document.getElementById('searchInput').addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                searchAndAddProduct(this.value.trim());
                this.value = '';
            }
        });

        const urlParams = new URLSearchParams(window.location.search);
        urlScanSku = urlParams.get('scan') || '';
        urlBranchId = urlParams.get('branch') || '';

        loadBranches();
    });

    async function loadBranches() {
        const loadingOverlay = document.getElementById('loadingOverlay');
        document.getElementById('loadingText').innerText = 'กำลังดึงข้อมูลสาขา...';
        loadingOverlay.classList.remove('hidden');
        loadingOverlay.classList.add('flex');

        const role = currentUser.role || '';
        const userId = currentUser.userId || '';
        const username = currentUser.username || '';
        const userBranch = currentUser.branch || currentUser.branchId || currentUser.branches || "";

        try {
            const res = await postToSelf('getBranchesForPOS', {
                role,
                userId,
                username,
                userBranchesStr: userBranch
            });
            const branchBtn = document.getElementById('branchDropdownBtn');
            const branchText = document.getElementById('selectedBranchText');

            if (res.success && res.data.length > 0) {
                branchListArray = res.data;
                branchBtn.disabled = false;

                const savedBranch = localStorage.getItem('posSelectedBranch');
                const targetBranchId = urlBranchId || savedBranch;
                const foundBranch = res.data.find(b => b.id === targetBranchId) || res.data[0];

                selectBranch(foundBranch.id, foundBranch.name || foundBranch.id);
            } else {
                await document.fonts.ready;
                loadingOverlay.classList.add('hidden');
                loadingOverlay.classList.remove('flex');
                branchListArray = [];
                branchText.innerText = 'ไม่มีสาขาที่ใช้งานได้';
                branchBtn.disabled = true;
                Swal.fire({
                    icon: 'error',
                    title: 'ข้อผิดพลาด',
                    text: 'ไม่พบข้อมูลสาขาที่คุณมีสิทธิ์เข้าถึง หรือสาขาถูกปิดการใช้งาน',
                    confirmButtonColor: '#5B4EFA'
                });
            }
        } catch (error) {
            await document.fonts.ready;
            loadingOverlay.classList.add('hidden');
            loadingOverlay.classList.remove('flex');
            Swal.fire({
                icon: 'error',
                title: 'ข้อผิดพลาด',
                text: 'ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์: ' + error.message,
                confirmButtonColor: '#5B4EFA'
            });
        }
    }

    async function onBranchChange() {
        if (!currentBranch) return;
        localStorage.setItem('posSelectedBranch', currentBranch);

        const loadingOverlay = document.getElementById('loadingOverlay');
        document.getElementById('loadingText').innerText = 'กำลังโหลดตะกร้าสินค้า...';
        loadingOverlay.classList.remove('hidden');
        loadingOverlay.classList.add('flex');

        if (currentUser && currentUser.userId) {
            try {
                const savedCart = await postToSelf('getCartFromSheet', {
                    userId: currentUser.userId,
                    branchName: currentBranch
                });
                cart = savedCart || [];
                renderCart();
            } catch (error) {
                console.error("Cart Load Error:", error);
            } finally {
                loadProducts();
            }
        } else {
            clearCart();
            loadProducts();
        }
    }

    function updateClock() {
        const now = new Date();
        const timeEl = document.getElementById('currentTime');
        if (timeEl) timeEl.innerText = now.toLocaleTimeString('th-TH');
    }

    async function loadProducts() {
        if (!currentBranch) return;

        const loadingOverlay = document.getElementById('loadingOverlay');
        document.getElementById('loadingText').innerText = 'กำลังโหลดข้อมูลสินค้า...';
        loadingOverlay.classList.remove('hidden');
        loadingOverlay.classList.add('flex');

        document.getElementById('productList').innerHTML =
            '<p class="text-gray-500 col-span-full py-4 text-center">กำลังโหลดข้อมูลสินค้าจากคลัง...</p>';
        document.getElementById('paginationContainer').innerHTML = '';

        try {
            const res = await postToSelf('getProductsForPOS', {
                branchName: currentBranch
            });

            await document.fonts.ready;

            loadingOverlay.classList.add('hidden');
            loadingOverlay.classList.remove('flex');

            if (res.success) {
                allProducts = res.data;
                filteredProducts = [...allProducts];

                populateCategoryDropdown();

                if (urlScanSku && !window.isScanProcessed) {
                    setTimeout(() => {
                        searchAndAddProduct(urlScanSku);
                        const url = new URL(window.location);
                        url.searchParams.delete('scan');
                        window.history.replaceState({}, '', url);
                    }, 500);
                    window.isScanProcessed = true;
                }
            } else {
                document.getElementById('productList').innerHTML =
                    `<p class="text-red-500 col-span-full py-4 text-center">ผิดพลาด: ${res.message}</p>`;
            }
        } catch (error) {
            await document.fonts.ready;
            loadingOverlay.classList.add('hidden');
            loadingOverlay.classList.remove('flex');
            Swal.fire('ข้อผิดพลาด', 'ดึงข้อมูลไม่สำเร็จ: ' + error.message, 'error');
        }
    }

    function populateCategoryDropdown() {
        categoryListArray = [...new Set(allProducts.map(p => p.category))].filter(c => c && c.trim() !== '');

        if (currentCategory && !categoryListArray.includes(currentCategory)) {
            currentCategory = '';
            document.getElementById('selectedCategoryText').innerText = 'ทุกหมวดหมู่';
        }

        renderCategoryDropdownList();
        filterByCategory();
    }

    function filterByCategory() {
        if (currentCategory === '') {
            filteredProducts = [...allProducts];
        } else {
            filteredProducts = allProducts.filter(p => p.category === currentCategory);
        }

        // เรียงสินค้าที่หมดสต๊อกไว้ท้ายสุดเสมอ
        filteredProducts.sort((a, b) => {
            const aOut = a.stock <= 0 ? 1 : 0;
            const bOut = b.stock <= 0 ? 1 : 0;
            return aOut - bOut;
        });

        currentPage = 1;
        renderProducts();
    }

    function renderProducts() {
        const container = document.getElementById('productList');
        const paginationContainer = document.getElementById('paginationContainer');
        container.innerHTML = '';
        paginationContainer.innerHTML = '';

        if (filteredProducts.length === 0) {
            container.innerHTML =
            '<p class="text-gray-400 col-span-full py-4 text-center">ไม่พบสินค้าในหมวดหมู่นี้</p>';
            return;
        }

        const totalPages = Math.ceil(filteredProducts.length / itemsPerPage);
        const startIndex = (currentPage - 1) * itemsPerPage;
        const endIndex = startIndex + itemsPerPage;
        const paginatedProducts = filteredProducts.slice(startIndex, endIndex);

        paginatedProducts.forEach(product => {
            const isOutOfStock = product.stock <= 0;
            const card = document.createElement('div');

            if (isOutOfStock) {
                card.className =
                    'bg-gray-50 p-2.5 md:p-3.5 rounded-xl border border-gray-200 opacity-60 grayscale cursor-not-allowed select-none flex flex-col justify-between h-full';
            } else {
                card.className =
                    'bg-white p-2.5 md:p-3.5 rounded-xl shadow-sm border border-gray-100 hover:border-primary hover:shadow-md transition cursor-pointer flex flex-col justify-between h-full';
                card.onclick = () => addToCart(product.sku);
            }

            const categoryBadge = product.category ?
                `<span class="text-[9px] bg-indigo-50 text-indigo-500 px-1.5 py-0.5 rounded inline-block truncate max-w-full">${product.category}</span>` :
                '';

            const thumbHtml = product.image_url ?
                `<img src="${product.image_url}" alt="${product.name}" class="w-11 h-11 md:w-14 md:h-14 rounded-lg object-cover border border-gray-100 shrink-0 bg-gray-50">` :
                `<div class="w-11 h-11 md:w-14 md:h-14 rounded-lg bg-gray-100 text-gray-300 flex items-center justify-center shrink-0"><i class='bx bx-image text-xl md:text-2xl'></i></div>`;

            const descHtml = product.description ?
                `<div class="text-[10px] md:text-xs text-gray-400 line-clamp-1 mb-1.5" title="${product.description.replace(/"/g, '&quot;')}">${product.description}</div>` :
                '';

            const stockBadge = isOutOfStock ?
                `<div class="text-[9px] md:text-xs bg-red-100 text-red-600 font-semibold px-1.5 md:px-2 py-0.5 rounded-full whitespace-nowrap">สินค้าหมด</div>` :
                `<div class="text-[9px] md:text-xs bg-gray-100 text-gray-600 px-1.5 md:px-2 py-0.5 rounded-full whitespace-nowrap">${product.stock} ชิ้น</div>`;

            card.innerHTML = `
                    <div>
                        <div class="flex items-start gap-2 md:gap-2.5 mb-1.5">
                            ${thumbHtml}
                            <div class="min-w-0 flex-1">
                                <div class="flex justify-between items-center gap-1 mb-0.5">
                                    <div class="text-[9px] md:text-[11px] text-gray-400 font-mono truncate">${product.sku}</div>
                                    ${product.barcode ? `<i class='bx bx-barcode text-gray-300 text-[10px] md:text-xs shrink-0' title="${product.barcode}"></i>` : ''}
                                </div>
                                ${categoryBadge}
                            </div>
                        </div>
                        <div class="font-medium text-xs md:text-sm text-gray-800 mb-0.5 line-clamp-2 leading-snug">${product.name}</div>
                        ${descHtml}
                    </div>
                    <div class="flex justify-between items-end border-t border-gray-50 pt-1.5 md:pt-2 mt-auto">
                        <div class="text-sm md:text-base font-bold ${isOutOfStock ? 'text-gray-400' : 'text-primary'}">฿${product.price.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}</div>
                        ${stockBadge}
                    </div>
                `;
            container.appendChild(card);
        });

        if (totalPages > 1) {
            const prevDisabled = currentPage === 1 ? 'disabled opacity-50 cursor-not-allowed' :
                'hover:bg-primary hover:text-white';
            const nextDisabled = currentPage === totalPages ? 'disabled opacity-50 cursor-not-allowed' :
                'hover:bg-primary hover:text-white';

            paginationContainer.innerHTML = `
                    <div class="flex items-center space-x-1.5 md:space-x-2 mt-1 md:mt-2">
                        <button onclick="changePage(-1)" class="px-2 md:px-3 py-1 border border-gray-300 rounded text-xs md:text-sm text-gray-600 transition ${prevDisabled}" ${currentPage === 1 ? 'disabled' : ''}>ก่อนหน้า</button>
                        <span class="text-xs md:text-sm text-gray-600 px-1 md:px-2 font-medium">หน้า ${currentPage} / ${totalPages}</span>
                        <button onclick="changePage(1)" class="px-2 md:px-3 py-1 border border-gray-300 rounded text-xs md:text-sm text-gray-600 transition ${nextDisabled}" ${currentPage === totalPages ? 'disabled' : ''}>ถัดไป</button>
                    </div>
                `;
        }
    }

    function changePage(direction) {
        const totalPages = Math.ceil(filteredProducts.length / itemsPerPage);
        currentPage += direction;
        if (currentPage < 1) currentPage = 1;
        if (currentPage > totalPages) currentPage = totalPages;
        renderProducts();
    }

    function searchAndAddBtn() {
        const input = document.getElementById('searchInput');
        searchAndAddProduct(input.value.trim());
        input.value = '';
    }

    function searchAndAddProduct(keyword) {
        if (!keyword) return false;
        const lowerKey = keyword.toLowerCase();
        const product = allProducts.find(p =>
            p.sku.toLowerCase() === lowerKey ||
            (p.barcode && p.barcode.toLowerCase() === lowerKey) ||
            (p.name && p.name.toLowerCase() === lowerKey)
        );

        if (product) {
            if (product.stock <= 0) {
                Swal.fire({
                    icon: 'error',
                    title: 'สินค้าหมดสต๊อก',
                    text: `${product.name} หมดจากสต๊อกแล้ว`,
                    timer: 2000,
                    showConfirmButton: false
                });
                return false;
            }
            addToCart(product.sku);
            return true;
        } else {
            Swal.fire({
                icon: 'warning',
                title: 'ไม่พบสินค้า',
                text: `ไม่พบสินค้ารหัส/บาร์โค้ด หรือชื่อ: ${keyword} ในระบบสาขานี้`,
                timer: 2500,
                showConfirmButton: false
            });
            return false;
        }
    }

    function addToCart(sku) {
        const product = allProducts.find(p => p.sku === sku);
        if (!product || product.stock <= 0) return;

        const existingItem = cart.find(item => item.sku === sku);
        if (existingItem) {
            if (existingItem.qty + 1 > product.stock) {
                Swal.fire({
                    icon: 'error',
                    title: 'สต๊อกไม่เพียงพอ',
                    text: `สินค้า ${product.name} มีจำกัดแค่ ${product.stock} ชิ้น`,
                    timer: 2000,
                    showConfirmButton: false
                });
                return;
            }
            existingItem.qty += 1;
        } else {
            cart.push({
                ...product,
                qty: 1
            });
        }
        renderCart();
        saveCartState();

        const cartItems = document.getElementById('cartItemsContainer');
        if (window.innerWidth < 1024 && cartItems.classList.contains('hidden')) {
            toggleCartMobile();
        }
    }

    function updateQty(sku, change) {
        const itemIndex = cart.findIndex(item => item.sku === sku);
        if (itemIndex > -1) {
            const product = allProducts.find(p => p.sku === sku);
            const newQty = cart[itemIndex].qty + change;

            if (product && newQty > product.stock) {
                Swal.fire({
                    icon: 'error',
                    title: 'สต๊อกไม่เพียงพอ',
                    text: `สินค้า ${product.name} มีจำกัดแค่ ${product.stock} ชิ้น`,
                    timer: 2000,
                    showConfirmButton: false
                });
                return;
            }

            cart[itemIndex].qty = newQty;
            if (cart[itemIndex].qty <= 0) cart.splice(itemIndex, 1);
            renderCart();
            saveCartState();
        }
    }

    function saveCartState() {
        if (currentUser && currentUser.userId) {
            postToSelf('saveCartToSheet', {
                userId: currentUser.userId,
                branchName: currentBranch,
                cartData: cart
            }).catch(err => console.error('Save cart error:', err));
        }
    }

    function clearCart() {
        cart = [];
        document.getElementById('discountInput').value = 0;
        renderCart();
        saveCartState();
    }

    function renderCart() {
        const emptyState = document.getElementById('emptyCart');
        const cartList = document.getElementById('cartList');
        const checkoutBtn = document.getElementById('checkoutBtn');

        if (cart.length === 0) {
            emptyState.classList.remove('hidden');
            cartList.classList.add('hidden');
            checkoutBtn.disabled = true;
        } else {
            emptyState.classList.add('hidden');
            cartList.classList.remove('hidden');
            checkoutBtn.disabled = false;

            cartList.innerHTML = '';
            cart.forEach(item => {
                const el = document.createElement('div');
                el.className =
                    'flex justify-between items-center p-2 bg-white border border-gray-100 rounded-lg shadow-sm';

                el.innerHTML = `
                        <div class="flex-1 pr-1 md:pr-2 min-w-0">
                            <div class="font-medium text-xs md:text-sm text-gray-800 truncate">${item.name}</div>
                            <div class="text-[10px] md:text-xs text-gray-400 font-mono truncate">${item.sku}</div>
                            <div class="text-[10px] md:text-xs text-gray-500 mt-0.5 md:mt-1">฿${item.price.toFixed(2)} / ชิ้น</div>
                        </div>
                        <div class="flex flex-col items-end shrink-0">
                            <div class="font-bold text-xs md:text-sm text-primary mb-1">฿${(item.price * item.qty).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}</div>
                            <div class="flex items-center border border-gray-200 rounded bg-gray-50 overflow-hidden h-6 md:h-8">
                                <button onclick="updateQty('${item.sku}', -1)" class="px-2 py-0.5 md:py-1 text-gray-600 hover:bg-gray-200 transition text-xs md:text-sm">-</button>
                                <span class="px-2 text-xs md:text-sm font-medium w-6 md:w-8 text-center bg-white border-x border-gray-200 leading-6 md:leading-8">${item.qty}</span>
                                <button onclick="updateQty('${item.sku}', 1)" class="px-2 py-0.5 md:py-1 text-gray-600 hover:bg-gray-200 transition text-xs md:text-sm">+</button>
                            </div>
                        </div>
                    `;
                cartList.appendChild(el);
            });
        }
        updateTotals();
    }

    function updateTotals() {
        const subtotal = cart.reduce((sum, item) => sum + (item.price * item.qty), 0);
        let discount = parseFloat(document.getElementById('discountInput').value);
        if (isNaN(discount) || discount < 0) discount = 0;
        if (discount > subtotal) discount = subtotal;
        const grandTotal = Math.max(0, subtotal - discount);

        document.getElementById('subtotal').innerText = `฿${subtotal.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}`;
        document.getElementById('grandTotal').innerText =
            `฿${grandTotal.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",")}`;
    }

    async function checkout() {
        if (cart.length === 0) return;

        const branchName = currentBranchName || document.getElementById('selectedBranchText').innerText ||
            currentBranch;

        const subtotal = cart.reduce((sum, item) => sum + (item.price * item.qty), 0);
        let discount = parseFloat(document.getElementById('discountInput').value) || 0;
        if (discount > subtotal) discount = subtotal;
        const netTotal = subtotal - discount;

        const txData = {
            branch: currentBranch,
            branchName: branchName,
            staffId: currentUser.userId,
            staffName: currentUser.name,
            cart: cart,
            subtotal: subtotal,
            discount: discount,
            netTotal: netTotal
        };

        const loadingOverlay = document.getElementById('loadingOverlay');
        document.getElementById('loadingText').innerText = 'กำลังประมวลผลและตัดสต๊อก...';
        loadingOverlay.classList.remove('hidden');
        loadingOverlay.classList.add('flex');

        try {
            const res = await postToSelf('processCheckout', {
                txData
            });
            loadingOverlay.classList.add('hidden');
            loadingOverlay.classList.remove('flex');

            if (res.success) {
                showReceipt(res.receipt);
            } else {
                Swal.fire('ข้อผิดพลาด', 'เกิดข้อผิดพลาดในการทำรายการ:\n' + res.message, 'error');
            }
        } catch (error) {
            loadingOverlay.classList.add('hidden');
            loadingOverlay.classList.remove('flex');
            Swal.fire('ข้อผิดพลาด', 'เกิดข้อผิดพลาดในการเชื่อมต่อ:\n' + error.message, 'error');
        }
    }

    function formatNum(num) {
        return parseFloat(num || 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ",");
    }

    function showReceipt(receipt) {
        document.getElementById('receiptBranch').innerText = receipt.branch;
        document.getElementById('receiptDate').innerText = receipt.date;
        document.getElementById('receiptRef').innerText = receipt.txId;
        document.getElementById('receiptStaff').innerText = receipt.staff;

        const totalQty = receipt.cart.reduce((sum, item) => sum + parseFloat(item.qty || 0), 0);
        document.getElementById('receiptTotalQty').innerText = totalQty.toLocaleString();

        const receiptItemsContainer = document.getElementById('receiptItems');
        receiptItemsContainer.innerHTML = '';

        receipt.cart.forEach((item, index) => {
            const totalItemPrice = item.price * item.qty;
            receiptItemsContainer.innerHTML += `
                    <tr>
                        <td class="py-2.5 pr-3 text-gray-600 align-top">${index + 1}</td>
                        <td class="py-2.5 px-2 text-gray-800 align-top">
                            <span class="font-medium">${item.name}</span>
                            <span class="text-gray-500 text-xs ml-1">(SKU: ${item.sku})</span>
                        </td>
                        <td class="py-2.5 px-2 text-right font-mono text-gray-800 align-top">${parseFloat(item.qty).toLocaleString()}</td>
                        <td class="py-2.5 px-2 text-right font-mono text-gray-700 align-top">${formatNum(item.price)}</td>
                        <td class="py-2.5 pl-2 text-right font-mono font-medium text-gray-900 align-top">${formatNum(totalItemPrice)}</td>
                    </tr>
                `;
        });

        document.getElementById('receiptSubtotal').innerText = formatNum(receipt.subtotal);

        if (receipt.discount > 0) {
            document.getElementById('receiptDiscountArea').classList.remove('hidden');
            document.getElementById('receiptDiscount').innerText = `-${formatNum(receipt.discount)}`;
        } else {
            document.getElementById('receiptDiscountArea').classList.add('hidden');
        }

        document.getElementById('receiptTotal').innerText = formatNum(receipt.netTotal);

        const modal = document.getElementById('successModal');
        modal.classList.remove('hidden');
        modal.classList.add('flex');
    }

    function closeModal() {
        const modal = document.getElementById('successModal');
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        clearCart();
        loadProducts();
    }

    // ================= ระบบสแกนบาร์โค้ดด้วยกล้องในหน้า POS =================
    let html5QrCode = null;
    let isScannerRunning = false;
    let isScanProcessing = false;
    const beepSound = new Audio('https://www.soundjay.com/buttons/sounds/beep-07a.mp3');

    function openScannerModal() {
        if (!currentBranch) {
            Swal.fire('แจ้งเตือน', 'กรุณารอให้โหลดสาขาเสร็จ หรือเลือกสาขาก่อนสแกน', 'warning');
            return;
        }

        const modal = document.getElementById('scannerModal');
        modal.classList.remove('hidden');
        modal.classList.add('flex');

        isScanProcessing = false;

        if (!html5QrCode) {
            html5QrCode = new Html5Qrcode("reader");
        }

        const config = {
            fps: 10,
            qrbox: {
                width: 250,
                height: 180
            },
            aspectRatio: 1.0
        };

        html5QrCode.start({
                facingMode: "environment"
            },
            config,
            onBarcodeScanSuccess,
            () => {}
        ).then(() => {
            isScannerRunning = true;
        }).catch(err => {
            closeScannerModal();
            Swal.fire({
                icon: 'error',
                title: 'ไม่สามารถเปิดกล้องได้',
                text: 'กรุณาอนุญาตการใช้งานกล้อง (และตรวจสอบว่าเปิดผ่าน HTTPS หรือ localhost): ' + err,
                confirmButtonColor: '#5B4EFA'
            });
        });
    }

    async function closeScannerModal() {
        const modal = document.getElementById('scannerModal');
        modal.classList.add('hidden');
        modal.classList.remove('flex');

        if (html5QrCode && isScannerRunning) {
            try {
                await html5QrCode.stop();
            } catch (e) {
                console.error('Stop scanner error:', e);
            }
            isScannerRunning = false;
        }
    }

    async function onBarcodeScanSuccess(decodedText) {
        if (isScanProcessing) return;
        isScanProcessing = true;

        beepSound.play().catch(() => {});
        await closeScannerModal();

        let cleanCode = decodedText.trim();

        // กรณี QR Code เป็น URL
        if (cleanCode.startsWith('http://') || cleanCode.startsWith('https://')) {
            let extracted = '';
            try {
                const urlObj = new URL(cleanCode);
                extracted = (urlObj.searchParams.get('scan') || '').trim();
            } catch (e) {}

            if (extracted) {
                // แบบมี ?scan=
                cleanCode = extracted;
            } else {
                // แบบลิงก์ Dynamic QR (ไม่มี ?scan=) ให้ PHP ไปดึงข้อความข้างในมา
                try {
                    const res = await postToSelf('resolveQrUrl', {
                        url: cleanCode
                    });
                    if (res.success && res.text) {
                        // ลองหา SKU หรือ Barcode ที่อยู่ในข้อความที่ดึงมา
                        const matched = allProducts.find(p =>
                            res.text.toLowerCase().includes(p.sku.toLowerCase()) ||
                            (p.barcode && res.text.toLowerCase().includes(p.barcode.toLowerCase()))
                        );
                        cleanCode = matched ? matched.sku : res.text.trim();
                    }
                } catch (e) {
                    console.error('Resolve URL error:', e);
                }
            }
        }

        const found = searchAndAddProduct(cleanCode);
        if (found) {
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: `เพิ่มสินค้า (${cleanCode}) ลงตะกร้าแล้ว`,
                showConfirmButton: false,
                timer: 1500
            });
        }
        isScanProcessing = false;
    }
    </script>
</body>

</html>
