<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    function getAllowedBranches($conn, $username, $fullName) {
        $allowed = [];
        $sql = "SELECT branches FROM users 
                WHERE LOWER(user_code) = LOWER(?) 
                   OR LOWER(username) = LOWER(?) 
                   OR LOWER(full_name) = LOWER(?) 
                LIMIT 1";
        if ($stmt = $conn->prepare($sql)) {
            $stmt->bind_param("sss", $username, $username, $fullName);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $branchStr = trim((string)($row['branches'] ?? ''));
                if ($branchStr !== '') {
                    $allowed = array_map('trim', explode(',', $branchStr));
                }
            }
            $stmt->close();
        }
        return $allowed;
    }

    // 1. โหลดข้อมูล PO เดิมและรายชื่อสาขา
    if ($action === 'get_edit_init') {
        try {
            $username = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
            $fullName = trim($_POST['name'] ?? ($_SESSION['name'] ?? ''));
            $editId   = (int)($_POST['edit_id'] ?? 0);

            if ($editId <= 0) {
                throw new Exception('ไม่พบรหัสใบสั่งซื้อที่ต้องการแก้ไข');
            }

            $allowedBranches = getAllowedBranches($conn, $username, $fullName);

            $branches = [];
            $resB = $conn->query("SELECT branch_id, branch_name, status FROM branches ORDER BY branch_id ASC");
            if ($resB) {
                while ($b = $resB->fetch_assoc()) {
                    $bId = trim((string)$b['branch_id']);
                    if (empty($allowedBranches) || in_array($bId, $allowedBranches, true)) {
                        $branches[] = [
                            'id' => $bId,
                            'name' => trim((string)$b['branch_name']),
                            'status' => $b['status']
                        ];
                    }
                }
            }

            $stmt = $conn->prepare("SELECT * FROM purchase_orders WHERE id = ?");
            $stmt->bind_param("i", $editId);
            $stmt->execute();
            $editPo = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$editPo) {
                throw new Exception('ไม่พบข้อมูลใบสั่งซื้อนี้ในระบบ');
            }
            if ($editPo['status'] !== 'pending') {
                throw new Exception('ใบสั่งซื้อนี้สถานะ Completed แล้ว ไม่สามารถแก้ไขได้');
            }

            $editItems = [];
            $stmtIt = $conn->prepare("SELECT * FROM purchase_order_items WHERE po_id = ? ORDER BY id ASC");
            $stmtIt->bind_param("i", $editId);
            $stmtIt->execute();
            $resIt = $stmtIt->get_result();
            while ($r = $resIt->fetch_assoc()) $editItems[] = $r;
            $stmtIt->close();

            echo json_encode([
                'success' => true,
                'branches' => $branches,
                'edit_po' => $editPo,
                'edit_items' => $editItems
            ]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 2. ค้นหาสินค้าแบบ Auto Suggestion
    if ($action === 'search_products') {
        try {
            $keyword = trim($_POST['keyword'] ?? '');
            if ($keyword === '') {
                echo json_encode(['success' => true, 'data' => []]);
                exit;
            }
            $like = '%' . $keyword . '%';
            $stmt = $conn->prepare("
                SELECT sku, MAX(product_name) AS product_name, MAX(price) AS price
                FROM stocks
                WHERE sku LIKE ? OR product_name LIKE ?
                GROUP BY sku
                ORDER BY product_name ASC
                LIMIT 20
            ");
            $stmt->bind_param("ss", $like, $like);
            $stmt->execute();
            $res = $stmt->get_result();
            $items = [];
            while ($row = $res->fetch_assoc()) {
                $items[] = [
                    'sku' => $row['sku'],
                    'product_name' => $row['product_name'],
                    'price' => (float)$row['price']
                ];
            }
            $stmt->close();

            echo json_encode(['success' => true, 'data' => $items]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 3. อัปเดตใบสั่งซื้อเดิม
    if ($action === 'update_po') {
        $payload  = json_decode($_POST['payload'] ?? '{}', true);
        $editId   = (int)($payload['po_id'] ?? 0);
        $branchId = trim((string)($payload['branch_id'] ?? ''));
        $items    = $payload['items'] ?? [];

        if ($editId <= 0) {
            echo json_encode(['success' => false, 'message' => 'ไม่พบรหัสใบสั่งซื้อ']);
            exit;
        }
        if ($branchId === '' || empty($items)) {
            echo json_encode(['success' => false, 'message' => 'กรุณาเลือกร้านค้าเป้าหมายและเพิ่มรายการสินค้าอย่างน้อย 1 รายการ']);
            exit;
        }

        $conn->begin_transaction();
        try {
            $totalQty = 0;
            $totalAmount = 0.0;
            foreach ($items as $it) {
                $q = (int)($it['qty'] ?? 0);
                $p = (float)($it['unit_price'] ?? 0);
                if ($q <= 0) continue;
                $lineTotal = isset($it['total_price']) ? (float)$it['total_price'] : ($q * $p);
                $totalQty += $q;
                $totalAmount += $lineTotal;
            }
            if ($totalQty <= 0) throw new Exception('จำนวนสินค้าที่สั่งซื้อต้องมากกว่า 0');

            $stmtChk = $conn->prepare("SELECT po_number, status FROM purchase_orders WHERE id = ? FOR UPDATE");
            $stmtChk->bind_param("i", $editId);
            $stmtChk->execute();
            $rowChk = $stmtChk->get_result()->fetch_assoc();
            $stmtChk->close();

            if (!$rowChk) throw new Exception('ไม่พบใบสั่งซื้อ');
            if ($rowChk['status'] !== 'pending') throw new Exception('ใบสั่งซื้อนี้สถานะ Completed แล้ว ไม่สามารถแก้ไขได้');

            $poNumber = $rowChk['po_number'];

            $stmtUpd = $conn->prepare("UPDATE purchase_orders SET branch_id = ?, total_qty = ?, total_amount = ? WHERE id = ?");
            $stmtUpd->bind_param("sidi", $branchId, $totalQty, $totalAmount, $editId);
            $stmtUpd->execute();
            $stmtUpd->close();

            $stmtDel = $conn->prepare("DELETE FROM purchase_order_items WHERE po_id = ?");
            $stmtDel->bind_param("i", $editId);
            $stmtDel->execute();
            $stmtDel->close();

            $stmtItem = $conn->prepare("
                INSERT INTO purchase_order_items (po_id, sku, product_name, qty, unit_price, total_price)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            foreach ($items as $it) {
                $sku   = trim((string)($it['sku'] ?? ''));
                $pName = trim((string)($it['product_name'] ?? ''));
                $q     = (int)($it['qty'] ?? 0);
                $p     = (float)($it['unit_price'] ?? 0);
                if ($sku === '' || $q <= 0) continue;
                $lineTotal = isset($it['total_price']) ? (float)$it['total_price'] : ($q * $p);
                $stmtItem->bind_param("issidd", $editId, $sku, $pName, $q, $p, $lineTotal);
                $stmtItem->execute();
            }
            $stmtItem->close();

            $conn->commit();
            echo json_encode(['success' => true, 'po_id' => $editId, 'po_number' => $poNumber]);
            exit;
        } catch (Exception $e) {
            $conn->rollback();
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
    <title>StockFlow - แก้ไขใบสั่งซื้อ (Edit PO)</title>

    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>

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
    body {
        font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        background-color: #F4F6F9;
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

<body class="flex h-[100dvh] overflow-hidden text-gray-800 relative">

    <!-- Loading Overlay -->
    <div id="loadingOverlay"
        class="fixed inset-0 bg-white/90 z-[70] flex flex-col items-center justify-center p-4 backdrop-blur-sm">
        <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none"
            viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor"
                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
            </path>
        </svg>
        <p class="text-gray-600 text-sm font-medium">กำลังโหลดข้อมูล...</p>
    </div>

    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden" onclick="toggleSidebar()"></div>

    <!-- ================= Sidebar ================= -->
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
                        <a href="purchase_order.php"
                            class="flex items-center gap-3 px-3 py-2.5 rounded-xl bg-primary text-white shadow-lg transition">
                            <i class='bx bx-barcode text-xl shrink-0'></i>
                            <span class="text-sm font-medium">การจัดการสต๊อก</span>
                        </a>
                        <div class="relative ml-5 pl-5 mt-1 space-y-1">
                            <div class="absolute left-0 top-0 bottom-4 w-px bg-white/20"></div>
                            <a href="purchase_order.php"
                                class="relative flex items-center gap-2 py-1.5 text-sm text-white font-medium transition">
                                <span
                                    class="absolute -left-5 top-0 w-4 h-1/2 border-l border-b border-white/20 rounded-bl-lg"></span>
                                <span class="w-1.5 h-1.5 rounded-full bg-white shrink-0"></span>
                                <span>สั่งซื้อสินค้า / วัตถุดิบ</span>
                            </a>
                            <a href="create_purchase_order.php"
                                class="relative flex items-center gap-2 py-1.5 text-sm text-gray-400 hover:text-white transition">
                                <span
                                    class="absolute -left-5 top-0 w-4 h-1/2 border-l border-b border-white/20 rounded-bl-lg"></span>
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

    <!-- ================= Main Content ================= -->
    <main class="flex-1 flex flex-col h-[100dvh] w-full min-w-0 relative">
        <header
            class="bg-white px-4 sm:px-6 lg:px-8 py-3.5 sm:py-4 flex items-center justify-between border-b border-gray-100 shadow-sm z-20 shrink-0 gap-2">
            <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
                <button aria-label="เปิดเมนู"
                    class="lg:hidden text-gray-600 hover:text-primary p-1 -ml-1 transition flex items-center shrink-0"
                    onclick="toggleSidebar()">
                    <i class='bx bx-menu text-2xl sm:text-3xl'></i>
                </button>
                <div class="flex items-center">
                    <a href="purchase_order.php" class="text-m px-1.5 rounded-xl transition">
                        <i class='bx bx-arrow-back text-lg'></i>
                    </a>
                    <h2 id="pageTitle" class="text-base sm:text-xl lg:text-2xl font-semibold truncate">แก้ไขใบสั่งซื้อ
                    </h2>
                </div>
            </div>

            <div class="flex items-center gap-2 sm:gap-4 shrink-0">
                <div class="text-gray-600 font-medium tracking-wide text-xs sm:text-sm md:text-base font-mono bg-gray-100 px-2.5 sm:px-3.5 py-1.5 rounded-lg"
                    id="currentTime">
                    --:--:--
                </div>
            </div>
        </header>


        <div class="flex-1 p-4 sm:p-6 lg:p-8 content-area overflow-y-auto">
            <input type="hidden" id="editPoId" value="">
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 sm:p-7 max-w-5xl mx-auto space-y-6">


                <!-- ส่วนหัวเอกสาร -->
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1.5">หมายเลขใบสั่งซื้อ</label>
                        <input type="text" id="poNumberInput" readonly
                            class="w-full bg-gray-100 border border-gray-300 rounded-xl px-3.5 py-2.5 text-sm font-mono font-semibold text-gray-700">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1.5">ร้านค้าเป้าหมาย</label>
                        <select id="poBranchSelect"
                            class="w-full bg-white border border-gray-300 rounded-xl px-3.5 py-2.5 text-sm outline-none focus:border-primary"></select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1.5">วันที่</label>
                        <input type="date" id="poDateInput" readonly
                            class="w-full bg-gray-100 border border-gray-300 rounded-xl px-3.5 py-2.5 text-sm text-gray-700">
                    </div>
                </div>

                <!-- รายการสินค้าและตาราง -->
                <div class="space-y-3">
                    <label class="block text-sm font-semibold text-gray-800">รายการสินค้า</label>

                    <!-- ตารางรายการสินค้าที่เลือก -->
                    <div class="border border-gray-200 rounded-xl overflow-x-auto">
                        <table class="w-full text-left text-sm whitespace-nowrap">
                            <thead class="bg-gray-50 text-xs text-gray-600 border-b border-gray-200">
                                <tr>
                                    <th class="py-3 px-3 text-center w-14">ลำดับ</th>
                                    <th class="py-3 px-3">รหัสสินค้า / SKU</th>
                                    <th class="py-3 px-3">ชื่อสินค้า</th>
                                    <th class="py-3 px-3 text-center w-28">จำนวนสั่งซื้อ</th>
                                    <th class="py-3 px-3 text-right w-32">ราคาต่อหน่วย (บาท)</th>
                                    <th class="py-3 px-3 text-right w-32">ราคารวม (บาท)</th>
                                    <th class="py-3 px-3 text-center w-14">ลบ</th>
                                </tr>
                            </thead>
                            <tbody id="poItemsTbody" class="divide-y divide-gray-100">
                                <tr>
                                    <td colspan="7" class="py-8 text-center text-gray-400">กำลังโหลดรายการสินค้า...</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- ค้นหาสินค้า Auto Suggestion (ด้านล่างต่อจากรายการที่คีย์ล่าสุด) -->
                    <div class="relative">
                        <div class="relative">
                            <i
                                class='bx bx-search absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 text-lg pointer-events-none'></i>
                            <input type="text" id="productSearchInput" autocomplete="off"
                                oninput="searchProducts(this.value)" onkeydown="handleSearchEnter(event)"
                                placeholder="พิมพ์รหัสสินค้า 5 หลัก เช่น 01285 หรือชื่อสินค้า..."
                                class="w-full pl-10 pr-4 py-2.5 border border-gray-300 rounded-xl text-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                        </div>
                        <ul id="productSuggestionList"
                            class="hidden absolute left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-xl max-h-60 overflow-y-auto z-30 divide-y divide-gray-100">
                        </ul>
                    </div>
                </div>

                <!-- สรุปยอดและปุ่มบันทึกการแก้ไข -->
                <div
                    class="flex flex-col sm:flex-row justify-between items-end sm:items-start gap-4 pt-3 border-t border-gray-100">
                    <div class="text-sm text-gray-600">
                        จำนวนสินค้ารวม: <span id="poSummaryQty" class="font-bold text-gray-900 text-base ml-1">0</span>
                        ชิ้น
                    </div>

                    <div class="flex flex-col items-end gap-3">
                        <div class="text-base font-bold text-gray-800 py-2">
                            รวมทั้งหมด: <span id="poSummaryAmount" class="text-primary text-xl ml-1">0.00</span> บาท
                        </div>

                        <div class="flex items-center gap-2">
                            <a href="purchase_order.php"
                                class="px-6 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl text-sm font-medium transition">ยกเลิก</a>
                            <button onclick="updatePo()"
                                class="px-8 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-xl text-sm font-medium shadow-sm transition">บันทึกการแก้ไข</button>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </main>

    <!-- ================= Modal Preview & Download PDF หลังบันทึก ================= -->
    <div id="pdfPreviewModal"
        class="fixed inset-0 bg-black/60 hidden items-center justify-center p-3 sm:p-4 z-50 backdrop-blur-sm">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-3xl max-h-[92dvh] flex flex-col overflow-hidden">
            <div class="px-5 py-3.5 bg-sidebar text-white flex justify-between items-center">
                <h3 class="font-semibold text-sm sm:text-base flex items-center gap-2">
                    <i class='bx bxs-file-pdf text-xl text-red-400'></i> อัปเดตสำเร็จ — Preview เอกสาร Purchase Order
                </h3>
                <button onclick="goToHistory()" class="text-white/80 hover:text-white text-2xl"><i
                        class='bx bx-x'></i></button>
            </div>

            <div class="p-4 sm:p-6 overflow-y-auto flex-1 bg-gray-100">
                <div id="pdfDocumentArea" class="bg-white p-8 shadow-sm mx-auto text-gray-900"
                    style="max-width: 794px;">
                    <div class="flex justify-between items-start mb-8">
                        <div>
                            <h1 class="text-2xl font-bold text-gray-900">ออเดอร์สั่งซื้อ</h1>
                            <p class="text-base font-semibold text-gray-800 mt-1" id="pdfBranchName">-</p>
                        </div>
                        <div class="text-xs space-y-1.5 min-w-[260px]">
                            <div class="flex justify-between gap-4">
                                <div>
                                    <div class="font-semibold">หมายเลขใบสั่งซื้อ:</div>
                                    <div class="text-[10px] italic text-gray-500">กรุณาใส่หมายเลขนี้ลงในเอกสารทั้งหมด
                                    </div>
                                </div>
                                <div class="font-mono font-bold text-sm" id="pdfPoNumber">PO0001</div>
                            </div>
                            <div class="flex justify-between gap-4">
                                <span class="font-semibold">วันที่เปิดใบสั่งซื้อ:</span>
                                <span id="pdfPoDate">-</span>
                            </div>
                            <div class="flex justify-between gap-4">
                                <span class="font-semibold">จำนวนที่สั่งซื้อทั้งหมด:</span>
                                <span class="font-bold" id="pdfTotalQty">0</span>
                            </div>
                        </div>
                    </div>

                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="border-b-2 border-gray-900">
                                <th class="py-2 pr-2 w-12">ลำดับ</th>
                                <th class="py-2 px-2">คำอธิบาย</th>
                                <th class="py-2 pl-2 text-right w-28">จำนวน หน่วย</th>
                            </tr>
                        </thead>
                        <tbody id="pdfItemsTbody" class="divide-y divide-gray-200 border-b-2 border-gray-900"></tbody>
                    </table>
                </div>
            </div>

            <div class="px-5 py-4 border-t bg-gray-50 flex justify-end gap-3">
                <button onclick="goToHistory()"
                    class="px-5 py-2.5 border border-gray-300 bg-white rounded-xl text-sm text-gray-700 hover:bg-gray-100">ไปหน้าประวัติ
                    PO</button>
                <button onclick="downloadPdf()"
                    class="px-6 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-xl text-sm font-medium flex items-center gap-2 shadow-sm">
                    <i class='bx bx-download text-lg'></i> ดาวน์โหลด PDF (<span id="pdfFileNameBtn">PO.pdf</span>)
                </button>
            </div>
        </div>
    </div>

    <script>
    let currentUserSession = null;
    let currentPoItems = [];
    let currentPdfPoNumber = 'PO0001';
    let searchTimeout = null;

    async function postApi(action, params = {}) {
        const fd = new URLSearchParams();
        fd.append('action', action);
        for (const k in params) fd.append(k, typeof params[k] === 'object' ? JSON.stringify(params[k]) : params[k]);
        const res = await fetch('edit_purchase_order.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body: fd
        });
        return await res.json();
    }

    function showLoading(show) {
        const el = document.getElementById('loadingOverlay');
        el.classList.toggle('hidden', !show);
        el.classList.toggle('flex', show);
    }

    function toggleSidebar() {
        document.getElementById('sidebar').classList.toggle('-translate-x-full');
        document.getElementById('sidebarOverlay').classList.toggle('hidden');
    }

    function logout() {
        localStorage.removeItem('clinicSession');
        window.location.href = 'index.php';
    }

    function checkSession() {
        const str = localStorage.getItem('clinicSession');
        if (!str) {
            window.location.href = 'index.php';
            return false;
        }
        const session = JSON.parse(str);
        if (Date.now() > session.expiry) {
            localStorage.removeItem('clinicSession');
            window.location.href = 'index.php';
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
                heightAuto: false,
                allowOutsideClick: false,
                allowEscapeKey: false,
                backdrop: 'rgba(15, 23, 42, 0.75)',
                customClass: {
                    container: 'backdrop-blur-md'
                }
            }).then(() => {
                window.location.href = 'POS.php';
            });
            return false;
        }

        document.getElementById('staffNameDisplay').innerText = currentUserSession.name || '-';
        document.getElementById('staffRoleDisplay').innerText = role.toUpperCase();
        if (role === 'admin' || role === 'superadmin') {
            document.getElementById('adminSidebarMenu').classList.remove('hidden');
            document.getElementById('adminSidebarMenu').classList.add('flex');
            const stockMenu = document.getElementById('adminStockMenu');
            if (stockMenu) stockMenu.classList.remove('hidden');
        }
        return true;
    }

    function formatThaiDate(dateStr) {
        if (!dateStr) return '-';
        const months = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.',
            'ธ.ค.'
        ];
        const [y, m, d] = dateStr.split('-');
        return `${parseInt(d)} ${months[parseInt(m)]} ${y}`;
    }

    function formatMoney(num) {
        return parseFloat(num || 0).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function updateClock() {
        const timeEl = document.getElementById('currentTime');
        if (timeEl) timeEl.innerText = new Date().toLocaleTimeString('th-TH');
    }
    setInterval(updateClock, 1000);
    updateClock();

    document.addEventListener('DOMContentLoaded', () => {
        if (!checkSession()) return;
        initEditForm();
        document.addEventListener('click', (e) => {
            if (!e.target.closest('#productSearchInput') && !e.target.closest(
                    '#productSuggestionList')) {
                document.getElementById('productSuggestionList').classList.add('hidden');
            }
        });
    });

    async function initEditForm() {
        showLoading(true);
        const urlParams = new URLSearchParams(window.location.search);
        // รองรับทั้ง ?id=2 และ ?edit_id=2
        const editId = urlParams.get('id') || urlParams.get('edit_id') || '';

        if (!editId) {
            showLoading(false);
            Swal.fire('ไม่พบข้อมูล', 'กรุณาเลือกใบสั่งซื้อที่ต้องการแก้ไขจากหน้าประวัติ', 'warning')
                .then(() => window.location.href = 'purchase_order.php');
            return;
        }

        try {
            const res = await postApi('get_edit_init', {
                username: currentUserSession.username || '',
                name: currentUserSession.name || '',
                edit_id: editId
            });

            if (!res.success) {
                Swal.fire('ไม่สามารถเปิดได้', res.message, 'warning')
                    .then(() => window.location.href = 'purchase_order.php');
                return;
            }

            const sel = document.getElementById('poBranchSelect');
            sel.innerHTML = '';
            (res.branches || []).forEach(b => sel.innerHTML += `<option value="${b.id}">${b.name}</option>`);

            document.getElementById('editPoId').value = res.edit_po.id;
            document.getElementById('pageTitle').innerText = `แก้ไขใบสั่งซื้อ (${res.edit_po.po_number})`;
            document.getElementById('poNumberInput').value = res.edit_po.po_number;
            document.getElementById('poBranchSelect').value = res.edit_po.branch_id;
            document.getElementById('poDateInput').value = res.edit_po.po_date;

            currentPoItems = (res.edit_items || []).map(it => ({
                sku: it.sku,
                product_name: it.product_name,
                qty: parseInt(it.qty),
                unit_price: parseFloat(it.unit_price),
                total_price: parseFloat(it.total_price)
            }));
            renderPoItems();
        } catch (err) {
            Swal.fire('เชื่อมต่อไม่ได้', err.message, 'error');
        } finally {
            showLoading(false);
        }
    }

    let lastSearchResults = [];

    function searchProducts(keyword) {
        clearTimeout(searchTimeout);
        const listEl = document.getElementById('productSuggestionList');
        if (!keyword.trim()) {
            lastSearchResults = [];
            listEl.classList.add('hidden');
            return;
        }
        searchTimeout = setTimeout(async () => {
            const res = await postApi('search_products', {
                keyword: keyword.trim()
            });
            if (res.success && res.data.length > 0) {
                lastSearchResults = res.data;
                listEl.innerHTML = '';
                res.data.forEach(p => {
                    const li = document.createElement('li');
                    li.className =
                        'px-4 py-2.5 hover:bg-indigo-50 cursor-pointer flex justify-between items-center text-sm';
                    li.innerHTML = `
                            <div>
                                <div class="font-medium text-gray-800">${p.product_name}</div>
                                <div class="text-xs text-gray-400 font-mono">SKU: ${p.sku}</div>
                            </div>
                            <span class="text-primary font-semibold">฿${formatMoney(p.price)}</span>
                        `;
                    li.onclick = () => addProductToPo(p);
                    listEl.appendChild(li);
                });
                listEl.classList.remove('hidden');
            } else {
                lastSearchResults = [];
                listEl.innerHTML =
                    `<li class="px-4 py-3 text-sm text-gray-400 text-center">ไม่พบสินค้าที่ตรงกับ "${keyword}"</li>`;
                listEl.classList.remove('hidden');
            }
        }, 200);
    }

    async function handleSearchEnter(event) {
        if (event.key !== 'Enter') return;
        event.preventDefault(); // กันไม่ให้เคอร์เซอร์กระโดดหลุดไปที่อื่น

        const inputEl = document.getElementById('productSearchInput');
        const keyword = inputEl.value.trim();
        if (!keyword) return;

        let matched = lastSearchResults.find(p => p.sku === keyword);
        if (!matched && lastSearchResults.length > 0) {
            matched = lastSearchResults[0];
        }

        // กรณีพิมพ์หรือยิงบาร์โค้ดเร็วกว่า 200ms ให้ยิง API ค้นหาทันที
        if (!matched) {
            clearTimeout(searchTimeout);
            const res = await postApi('search_products', {
                keyword: keyword
            });
            if (res.success && res.data.length > 0) {
                matched = res.data.find(p => p.sku === keyword) || res.data[0];
            }
        }

        if (matched) {
            addProductToPo(matched);
        } else {
            inputEl.focus(); // ไม่พบสินค้า ให้เคอร์เซอร์อยู่ที่ช่องค้นหาเดิม
        }
    }

    function addProductToPo(product) {
        const inputEl = document.getElementById('productSearchInput');
        const existing = currentPoItems.find(it => it.sku === product.sku);
        if (existing) {
            inputEl.value = '';
            lastSearchResults = [];
            document.getElementById('productSuggestionList').classList.add('hidden');
            Swal.fire({
                icon: 'warning',
                title: 'รายการสินค้าซ้ำกัน',
                text: `สินค้า "${product.product_name}" (${product.sku}) มีอยู่ในรายการแล้ว ไม่สามารถคีย์ซ้ำได้`,
                confirmButtonColor: '#5B4EFA',
                confirmButtonText: 'ตกลง'
            }).then(() => {
                setTimeout(() => inputEl.focus(), 50); // ดึงเคอร์เซอร์กลับหลังปิดแจ้งเตือน
            });
            return;
        }
        const unitPrice = parseFloat(product.price || 0);
        currentPoItems.push({
            sku: product.sku,
            product_name: product.product_name,
            qty: 1,
            unit_price: unitPrice,
            total_price: unitPrice
        });
        inputEl.value = '';
        lastSearchResults = [];
        document.getElementById('productSuggestionList').classList.add('hidden');
        renderPoItems();
        inputEl.focus(); // ดึงเคอร์เซอร์กลับมาอยู่ที่ช่องค้นหาทันที
    }

    function updateItemQty(idx, val) {
        const q = parseInt(val);
        currentPoItems[idx].qty = (isNaN(q) || q < 1) ? 1 : q;
        currentPoItems[idx].total_price = currentPoItems[idx].qty * currentPoItems[idx].unit_price;
        renderPoItems();
    }

    function updateItemUnitPrice(idx, val) {
        const p = parseFloat(val);
        currentPoItems[idx].unit_price = (isNaN(p) || p < 0) ? 0 : p;
        currentPoItems[idx].total_price = currentPoItems[idx].qty * currentPoItems[idx].unit_price;
        renderPoItems();
    }

    function updateItemTotalPrice(idx, val) {
        const t = parseFloat(val);
        currentPoItems[idx].total_price = (isNaN(t) || t < 0) ? 0 : t;
        renderPoItems();
    }

    function removePoItem(idx) {
        currentPoItems.splice(idx, 1);
        renderPoItems();
    }

    function renderPoItems() {
        const tbody = document.getElementById('poItemsTbody');
        tbody.innerHTML = '';
        let sumQty = 0;
        let sumAmt = 0;

        if (currentPoItems.length === 0) {
            tbody.innerHTML =
                `<tr><td colspan="7" class="py-8 text-center text-gray-400">ยังไม่มีรายการสินค้า กรุณาค้นหาและเลือกสินค้าด้านล่าง</td></tr>`;
        } else {
            currentPoItems.forEach((it, idx) => {
                const lineTotal = typeof it.total_price === 'number' ? it.total_price : (it.qty * it
                    .unit_price);
                sumQty += it.qty;
                sumAmt += lineTotal;
                tbody.innerHTML += `
                        <tr>
                            <td class="py-2.5 px-3 text-center text-gray-500">${idx + 1}</td>
                            <td class="py-2.5 px-3 font-mono text-xs text-gray-600">${it.sku}</td>
                            <td class="py-2.5 px-3 font-medium text-gray-800">${it.product_name}</td>
                            <td class="py-2.5 px-3 text-center">
                                <input type="number" min="1" value="${it.qty}" onchange="updateItemQty(${idx}, this.value)" class="w-20 text-center border border-gray-300 rounded-lg py-1 px-2 text-sm outline-none focus:border-primary">
                            </td>
                            <td class="py-2.5 px-3 text-right">
                                <input type="number" min="0" step="0.01" value="${it.unit_price}" onchange="updateItemUnitPrice(${idx}, this.value)" class="w-28 text-right font-mono border border-gray-300 rounded-lg py-1 px-2 text-sm outline-none focus:border-primary">
                            </td>
                            <td class="py-2.5 px-3 text-right">
                                <input type="number" min="0" step="0.01" value="${lineTotal}" onchange="updateItemTotalPrice(${idx}, this.value)" class="w-28 text-right font-mono font-semibold text-gray-900 border border-gray-300 rounded-lg py-1 px-2 text-sm outline-none focus:border-primary">
                            </td>
                            <td class="py-2.5 px-3 text-center">
                                <button onclick="removePoItem(${idx})" class="text-red-500 hover:text-red-700 p-1"><i class='bx bx-trash text-lg'></i></button>
                            </td>
                        </tr>
                    `;
            });
        }

        document.getElementById('poSummaryQty').innerText = sumQty.toLocaleString();
        document.getElementById('poSummaryAmount').innerText = formatMoney(sumAmt);
    }

    async function updatePo() {
        const editId = document.getElementById('editPoId').value;
        const branchSel = document.getElementById('poBranchSelect');
        const branchId = branchSel.value;
        const branchName = branchSel.options[branchSel.selectedIndex]?.text || branchId;
        const poDate = document.getElementById('poDateInput').value;

        if (!branchId) {
            Swal.fire('แจ้งเตือน', 'กรุณาเลือกร้านค้าเป้าหมาย', 'warning');
            return;
        }
        if (currentPoItems.length === 0) {
            Swal.fire('แจ้งเตือน', 'กรุณาเพิ่มรายการสินค้าอย่างน้อย 1 รายการ', 'warning');
            return;
        }

        showLoading(true);
        try {
            const res = await postApi('update_po', {
                payload: {
                    po_id: editId,
                    branch_id: branchId,
                    items: currentPoItems
                }
            });

            if (res.success) {
                currentPdfPoNumber = res.po_number;
                const totalQty = currentPoItems.reduce((s, it) => s + it.qty, 0);

                document.getElementById('pdfBranchName').innerText = branchName;
                document.getElementById('pdfPoNumber').innerText = res.po_number;
                document.getElementById('pdfPoDate').innerText = formatThaiDate(poDate);
                document.getElementById('pdfTotalQty').innerText = totalQty.toLocaleString();
                document.getElementById('pdfFileNameBtn').innerText = `${res.po_number}.pdf`;

                const tbody = document.getElementById('pdfItemsTbody');
                tbody.innerHTML = '';
                currentPoItems.forEach((it, idx) => {
                    tbody.innerHTML += `
                            <tr>
                                <td class="py-2 pr-2 align-top">${idx + 1}</td>
                                <td class="py-2 px-2 align-top">${it.product_name} (SKU: ${it.sku})</td>
                                <td class="py-2 pl-2 text-right font-mono align-top">${parseFloat(it.qty).toFixed(3)}</td>
                            </tr>
                        `;
                });

                const modal = document.getElementById('pdfPreviewModal');
                modal.classList.remove('hidden');
                modal.classList.add('flex');
            } else {
                Swal.fire('ข้อผิดพลาด', res.message, 'error');
            }
        } catch (err) {
            Swal.fire('ข้อผิดพลาด', err.message, 'error');
        } finally {
            showLoading(false);
        }
    }

    function downloadPdf() {
        const element = document.getElementById('pdfDocumentArea');
        html2pdf().set({
            margin: 10,
            filename: `${currentPdfPoNumber}.pdf`,
            image: {
                type: 'jpeg',
                quality: 0.98
            },
            html2canvas: {
                scale: 2,
                useCORS: true
            },
            jsPDF: {
                unit: 'mm',
                format: 'a4',
                orientation: 'portrait'
            }
        }).from(element).save();
    }

    function goToHistory() {
        window.location.href = 'purchase_order.php';
    }
    </script>
</body>

</html>