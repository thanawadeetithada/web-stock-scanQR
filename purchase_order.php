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

    // 1. ดึงประวัติใบสั่งซื้อและรายชื่อสาขา
    if ($action === 'get_po_list') {
        try {
            $username = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
            $fullName = trim($_POST['name'] ?? ($_SESSION['name'] ?? ''));
            $allowedBranches = getAllowedBranches($conn, $username, $fullName);

            $branches = [];
            $branchMap = [];
            $resB = $conn->query("SELECT branch_id, branch_name, status FROM branches ORDER BY branch_id ASC");
            if ($resB) {
                while ($b = $resB->fetch_assoc()) {
                    $bId = trim((string)$b['branch_id']);
                    $bName = trim((string)$b['branch_name']);
                    $branchMap[$bId] = $bName;
                    if (empty($allowedBranches) || in_array($bId, $allowedBranches, true)) {
                        $branches[] = ['id' => $bId, 'name' => $bName, 'status' => $b['status']];
                    }
                }
            }

            $poList = [];
            $resPo = $conn->query("SELECT * FROM purchase_orders ORDER BY id DESC");
            if ($resPo) {
                while ($po = $resPo->fetch_assoc()) {
                    $bId = trim((string)$po['branch_id']);
                    if (!empty($allowedBranches) && !in_array($bId, $allowedBranches, true)) continue;
                    $po['branch_name'] = $branchMap[$bId] ?? $bId;
                    $poList[] = $po;
                }
            }

            echo json_encode(['success' => true, 'branches' => $branches, 'po_list' => $poList]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 2. ดึงรายละเอียด PO สำหรับ Preview / ดาวน์โหลด PDF
    if ($action === 'get_po_detail') {
        try {
            $poId = (int)($_POST['po_id'] ?? 0);
            $stmt = $conn->prepare("
                SELECT po.*, COALESCE(b.branch_name, po.branch_id) AS branch_name
                FROM purchase_orders po
                LEFT JOIN branches b ON po.branch_id = b.branch_id
                WHERE po.id = ?
            ");
            $stmt->bind_param("i", $poId);
            $stmt->execute();
            $po = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$po) throw new Exception('ไม่พบข้อมูลใบสั่งซื้อ');

            $stmtItems = $conn->prepare("SELECT * FROM purchase_order_items WHERE po_id = ? ORDER BY id ASC");
            $stmtItems->bind_param("i", $poId);
            $stmtItems->execute();
            $resItems = $stmtItems->get_result();
            $items = [];
            while ($row = $resItems->fetch_assoc()) $items[] = $row;
            $stmtItems->close();

            echo json_encode(['success' => true, 'po' => $po, 'items' => $items]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 3. เปลี่ยนสถานะจาก Pending -> Completed และเพิ่มสต๊อกอัตโนมัติ (ทำได้ครั้งเดียว)
    if ($action === 'complete_po') {
        $poId = (int)($_POST['po_id'] ?? 0);
        if ($poId <= 0) {
            echo json_encode(['success' => false, 'message' => 'ไม่พบรหัสใบสั่งซื้อ']);
            exit;
        }

        $conn->begin_transaction();
        try {
            $stmtChk = $conn->prepare("SELECT branch_id, status FROM purchase_orders WHERE id = ? FOR UPDATE");
            $stmtChk->bind_param("i", $poId);
            $stmtChk->execute();
            $poRow = $stmtChk->get_result()->fetch_assoc();
            $stmtChk->close();

            if (!$poRow) throw new Exception('ไม่พบใบสั่งซื้อนี้ในระบบ');
            if ($poRow['status'] !== 'pending') {
                throw new Exception('ใบสั่งซื้อนี้ถูกปรับสถานะเป็น Completed และเพิ่มสต๊อกไปแล้ว');
            }

            $targetBranch = $poRow['branch_id'];

            $stmtItems = $conn->prepare("SELECT sku, product_name, qty, unit_price FROM purchase_order_items WHERE po_id = ?");
            $stmtItems->bind_param("i", $poId);
            $stmtItems->execute();
            $resItems = $stmtItems->get_result();
            $items = [];
            while ($r = $resItems->fetch_assoc()) $items[] = $r;
            $stmtItems->close();

            $stmtFindStock = $conn->prepare("SELECT id FROM stocks WHERE sku = ? AND branch_id = ? ORDER BY id ASC LIMIT 1 FOR UPDATE");
            $stmtAddStock  = $conn->prepare("UPDATE stocks SET qty = qty + ? WHERE id = ?");
            $stmtRefStock  = $conn->prepare("SELECT category, description, commission, barcode, image_url FROM stocks WHERE sku = ? LIMIT 1");
            $stmtInsStock  = $conn->prepare("
                INSERT INTO stocks (sku, branch_id, category, product_name, description, qty, price, commission, barcode, image_url)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            foreach ($items as $it) {
                $sku   = $it['sku'];
                $pName = $it['product_name'];
                $qty   = (int)$it['qty'];
                $price = (float)$it['unit_price'];
                if ($qty <= 0) continue;

                $stmtFindStock->bind_param("ss", $sku, $targetBranch);
                $stmtFindStock->execute();
                $existing = $stmtFindStock->get_result()->fetch_assoc();

                if ($existing) {
                    $stockId = (int)$existing['id'];
                    $stmtAddStock->bind_param("ii", $qty, $stockId);
                    $stmtAddStock->execute();
                } else {
                    $stmtRefStock->bind_param("s", $sku);
                    $stmtRefStock->execute();
                    $ref = $stmtRefStock->get_result()->fetch_assoc();

                    $cat  = $ref['category'] ?? null;
                    $desc = $ref['description'] ?? null;
                    $comm = (float)($ref['commission'] ?? 0);
                    $barc = $ref['barcode'] ?? null;
                    $img  = $ref['image_url'] ?? null;

                    $stmtInsStock->bind_param("sssssiddss", $sku, $targetBranch, $cat, $pName, $desc, $qty, $price, $comm, $barc, $img);
                    $stmtInsStock->execute();
                }
            }

            $stmtFindStock->close();
            $stmtAddStock->close();
            $stmtRefStock->close();
            $stmtInsStock->close();

            $nowThai = date('Y-m-d H:i:s');
            $stmtDone = $conn->prepare("UPDATE purchase_orders SET status = 'completed', completed_at = ? WHERE id = ?");
            $stmtDone->bind_param("si", $nowThai, $poId);
            $stmtDone->execute();
            $stmtDone->close();

            $conn->commit();
            echo json_encode(['success' => true]);
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // 4. ลบใบสั่งซื้อ (ลบได้เฉพาะสถานะ pending)
    if ($action === 'delete_po') {
        $poId = (int)($_POST['po_id'] ?? 0);
        if ($poId <= 0) {
            echo json_encode(['success' => false, 'message' => 'ไม่พบรหัสใบสั่งซื้อ']);
            exit;
        }

        $conn->begin_transaction();
        try {
            $stmtChk = $conn->prepare("SELECT status FROM purchase_orders WHERE id = ? FOR UPDATE");
            $stmtChk->bind_param("i", $poId);
            $stmtChk->execute();
            $poRow = $stmtChk->get_result()->fetch_assoc();
            $stmtChk->close();

            if (!$poRow) throw new Exception('ไม่พบใบสั่งซื้อนี้ในระบบ');
            if ($poRow['status'] !== 'pending') {
                throw new Exception('ไม่สามารถลบใบสั่งซื้อที่สถานะ Completed แล้วได้');
            }

            $stmtDel = $conn->prepare("DELETE FROM purchase_orders WHERE id = ?");
            $stmtDel->bind_param("i", $poId);
            $stmtDel->execute();
            $stmtDel->close();

            $conn->commit();
            echo json_encode(['success' => true]);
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
    <title>StockFlow - สั่งซื้อสินค้า / วัตถุดิบ (Purchase Order)</title>

    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>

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
        body { font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; background-color: #F4F6F9; }
        .content-area::-webkit-scrollbar { width: 6px; height: 6px; }
        .content-area::-webkit-scrollbar-thumb { background-color: #cbd5e1; border-radius: 4px; }
    </style>
</head>
<body class="flex h-[100dvh] overflow-hidden text-gray-800 relative">

    <!-- Loading Overlay -->
    <div id="loadingOverlay" class="fixed inset-0 bg-white/90 z-[70] flex flex-col items-center justify-center p-4 backdrop-blur-sm">
        <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
        </svg>
        <p class="text-gray-600 text-sm font-medium">กำลังโหลดข้อมูล...</p>
    </div>

    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden" onclick="toggleSidebar()"></div>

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
                        <a href="purchase_order.php" class="flex items-center gap-3 px-3 py-2.5 rounded-xl bg-primary text-white shadow-lg transition">
                            <i class='bx bx-barcode text-xl shrink-0'></i>
                            <span class="text-sm font-medium">การจัดการสต๊อก</span>
                        </a>
                        <div class="relative ml-5 pl-5 mt-1 space-y-1">
                            <div class="absolute left-0 top-0 bottom-4 w-px bg-white/20"></div>
                            <a href="purchase_order.php" class="relative flex items-center gap-2 py-1.5 text-sm text-white font-medium transition">
                                <span class="absolute -left-5 top-0 w-4 h-1/2 border-l border-b border-white/20 rounded-bl-lg"></span>
                                <span class="w-1.5 h-1.5 rounded-full bg-white shrink-0"></span>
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
        <header class="bg-white px-4 sm:px-6 lg:px-8 py-4 flex items-center justify-between border-b border-gray-100 shadow-sm z-20 shrink-0">
            <div class="flex items-center gap-3">
                <button class="lg:hidden text-gray-600 hover:text-primary p-1" onclick="toggleSidebar()">
                    <i class='bx bx-menu text-2xl'></i>
                </button>
                <div>
                    <h2 class="text-lg sm:text-xl font-semibold text-gray-800">สั่งซื้อสินค้า / วัตถุดิบ (Purchase Order)</h2>
                    <p class="text-xs text-gray-400">การจัดการสต๊อก / สั่งซื้อสินค้า</p>
                </div>
            </div>
            <!-- <a href="create_purchase_order.php" class="bg-primary hover:bg-indigo-700 text-white px-4 py-2.5 rounded-xl text-sm font-medium flex items-center gap-1.5 shadow-sm transition">
                <i class='bx bx-plus text-lg'></i> สร้างใบสั่งซื้อ
            </a> -->
        </header>

        <div class="flex-1 p-4 sm:p-6 lg:p-8 content-area overflow-y-auto">
            <!-- แถบค้นหาประวัติ PO -->
            <div class="bg-white p-4 rounded-2xl shadow-sm border border-gray-100 mb-5 flex flex-col md:flex-row gap-3 items-stretch md:items-center justify-between">
                <div class="relative flex-1">
                    <i class='bx bx-search absolute left-3.5 top-3 text-gray-400 text-lg'></i>
                    <input type="text" id="filterPoNumber" onkeyup="renderPoTable()" placeholder="ค้นหาหมายเลขใบสั่งซื้อ (เช่น PO0001)..." class="w-full pl-10 pr-4 py-2 border border-gray-300 rounded-xl text-sm outline-none focus:border-primary">
                </div>
                <select id="filterBranch" onchange="renderPoTable()" class="border border-gray-300 rounded-xl px-3.5 py-2 text-sm outline-none focus:border-primary bg-white md:w-56">
                    <option value="">ทุกร้านค้าเป้าหมาย</option>
                </select>
                <input type="date" id="filterDate" onchange="renderPoTable()" class="border border-gray-300 rounded-xl px-3.5 py-2 text-sm outline-none focus:border-primary bg-white">
                <button onclick="clearFilters()" class="px-3.5 py-2 text-sm text-gray-600 bg-gray-100 hover:bg-gray-200 rounded-xl transition">ล้างตัวกรอง</button>
            </div>

            <!-- ตารางประวัติใบสั่งซื้อ -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                <div class="p-5 border-b border-gray-100 flex justify-between items-center">
                    <h3 class="font-semibold text-gray-800">ประวัติใบสั่งซื้อ (Purchase Order History)</h3>
                    <span id="poCountBadge" class="text-xs bg-indigo-50 text-primary px-3 py-1 rounded-full font-medium">0 รายการ</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm whitespace-nowrap">
                        <thead class="bg-gray-50 text-xs text-gray-500 uppercase border-b border-gray-100">
                            <tr>
                                <th class="py-3.5 px-5">หมายเลข PO</th>
                                <th class="py-3.5 px-5">วันที่สร้าง</th>
                                <th class="py-3.5 px-5">ร้านค้าเป้าหมาย</th>
                                <th class="py-3.5 px-5 text-center">จำนวนรวม</th>
                                <th class="py-3.5 px-5 text-center">ยอดเงินรวม (บาท)</th>
                                <th class="py-3.5 px-5 text-center">สถานะ</th>
                                <th class="py-3.5 px-5 text-center">จัดการ</th>
                            </tr>
                        </thead>
                        <tbody id="poHistoryTbody" class="divide-y divide-gray-100"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </main>

    <!-- ================= Modal Preview & Download PDF ================= -->
    <div id="pdfPreviewModal" class="fixed inset-0 bg-black/60 hidden items-center justify-center p-3 sm:p-4 z-50 backdrop-blur-sm">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-3xl max-h-[92dvh] flex flex-col overflow-hidden">
            <div class="px-5 py-3.5 bg-sidebar text-white flex justify-between items-center">
                <h3 class="font-semibold text-sm sm:text-base flex items-center gap-2">
                    <i class='bx bxs-file-pdf text-xl text-red-400'></i> Preview เอกสาร Purchase Order
                </h3>
                <button onclick="closePdfModal()" class="text-white/80 hover:text-white text-2xl"><i class='bx bx-x'></i></button>
            </div>

            <div class="p-4 sm:p-6 overflow-y-auto flex-1 bg-gray-100">
                <div id="pdfDocumentArea" class="bg-white p-8 shadow-sm mx-auto text-gray-900" style="max-width: 794px;">
                    <div class="flex justify-between items-start mb-8">
                        <div>
                            <h1 class="text-2xl font-bold text-gray-900">ออเดอร์สั่งซื้อ</h1>
                            <p class="text-base font-semibold text-gray-800 mt-1" id="pdfBranchName">-</p>
                           
                        </div>
                        <div class="text-xs space-y-1.5 min-w-[260px]">
                            <div class="flex justify-between gap-4">
                                <div>
                                    <div class="font-semibold">หมายเลขใบสั่งซื้อ:</div>
                                    <div class="text-[10px] italic text-gray-500">กรุณาใส่หมายเลขนี้ลงในเอกสารทั้งหมด</div>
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
                <button onclick="closePdfModal()" class="px-5 py-2.5 border border-gray-300 bg-white rounded-xl text-sm text-gray-700 hover:bg-gray-100">ปิด</button>
                <button onclick="downloadPdf()" class="px-6 py-2.5 bg-primary hover:bg-indigo-700 text-white rounded-xl text-sm font-medium flex items-center gap-2 shadow-sm">
                    <i class='bx bx-download text-lg'></i> ดาวน์โหลด PDF (<span id="pdfFileNameBtn">PO.pdf</span>)
                </button>
            </div>
        </div>
    </div>

    <script>
        let currentUserSession = null;
        let poHistoryList = [];
        let currentPdfPoNumber = 'PO0001';

        async function postApi(action, params = {}) {
            const fd = new URLSearchParams();
            fd.append('action', action);
            for (const k in params) fd.append(k, typeof params[k] === 'object' ? JSON.stringify(params[k]) : params[k]);
            const res = await fetch('purchase_order.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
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

        function showLoginRequiredAlert() {
            showLoading(false);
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
                if (result.isConfirmed) { window.location.href = 'index.php'; }
            });
        }

        function showSessionExpiredAlert() {
            showLoading(false);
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
                if (result.isConfirmed) { window.location.href = 'index.php'; }
            });
        }

        function checkSession() {
            const str = localStorage.getItem('clinicSession');
            if (!str) {
                showLoginRequiredAlert();
                return false;
            }
            try {
                const session = JSON.parse(str);
                if (Date.now() > session.expiry) {
                    localStorage.removeItem('clinicSession');
                    showSessionExpiredAlert();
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
                    }).then(() => { window.location.href = 'POS.php'; });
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
            } catch (e) {
                localStorage.removeItem('clinicSession');
                showLoginRequiredAlert();
                return false;
            }
        }

        function formatThaiDate(dateStr) {
            if (!dateStr) return '-';
            const months = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
            const [y, m, d] = dateStr.split('-');
            return `${parseInt(d)} ${months[parseInt(m)]} ${y}`;
        }

        function formatMoney(num) {
            return parseFloat(num || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        document.addEventListener('DOMContentLoaded', () => {
            if (!checkSession()) return;
            setInterval(checkSession, 60000);
            loadPoList();
        });

        async function loadPoList() {
            showLoading(true);
            try {
                const res = await postApi('get_po_list', {
                    username: currentUserSession.username || '',
                    name: currentUserSession.name || ''
                });
                if (res.success) {
                    poHistoryList = res.po_list || [];
                    const filterSel = document.getElementById('filterBranch');
                    filterSel.innerHTML = '<option value="">ทุกร้านค้าเป้าหมาย</option>';
                    (res.branches || []).forEach(b => filterSel.innerHTML += `<option value="${b.id}">${b.name}</option>`);
                    renderPoTable();
                } else {
                    Swal.fire('ข้อผิดพลาด', res.message, 'error');
                }
            } catch (err) {
                Swal.fire('เชื่อมต่อไม่ได้', err.message, 'error');
            } finally {
                showLoading(false);
            }
        }

        function clearFilters() {
            document.getElementById('filterPoNumber').value = '';
            document.getElementById('filterBranch').value = '';
            document.getElementById('filterDate').value = '';
            renderPoTable();
        }

        function renderPoTable() {
            const kw = document.getElementById('filterPoNumber').value.trim().toLowerCase();
            const bFilter = document.getElementById('filterBranch').value;
            const dFilter = document.getElementById('filterDate').value;

            const filtered = poHistoryList.filter(po => {
                return (!kw || po.po_number.toLowerCase().includes(kw))
                    && (!bFilter || po.branch_id === bFilter)
                    && (!dFilter || po.po_date === dFilter);
            });

            document.getElementById('poCountBadge').innerText = `${filtered.length} รายการ`;
            const tbody = document.getElementById('poHistoryTbody');
            tbody.innerHTML = '';

            if (filtered.length === 0) {
                tbody.innerHTML = `<tr><td colspan="7" class="py-10 text-center text-gray-400">ไม่พบประวัติใบสั่งซื้อ</td></tr>`;
                return;
            }

            filtered.forEach(po => {
                const isPending = po.status === 'pending';
                const completedTimeHtml = (!isPending && po.completed_at)
                    ? `<div class="text-[11px] text-gray-400 mt-1 font-mono">${formatDateTime(po.completed_at)}</div>`
                    : '';

                const statusBadge = isPending
                    ? `<select onchange="handleStatusChange(this, ${po.id}, '${po.po_number}')" class="px-2.5 py-1 rounded-full text-xs font-medium bg-orange-100 text-orange-700 border border-orange-200 outline-none cursor-pointer focus:ring-2 focus:ring-orange-300">
                           <option value="pending" selected>🟠 Pending</option>
                           <option value="completed">🟢 Completed</option>
                       </select>`
                    : `<div class="flex flex-col items-center">
                           <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-medium bg-green-100 text-green-700">🟢 Completed</span>
                           ${completedTimeHtml}
                       </div>`;

                const editBtn = isPending
                    ? `<a href="edit_purchase_order.php?id=${po.id}" class="p-1.5 text-blue-600 bg-blue-50 hover:bg-blue-100 rounded-lg transition" title="แก้ไข PO"><i class='bx bx-edit text-lg'></i></a>`
                    : ``;

                const deleteBtn = isPending
                    ? `<button onclick="confirmDeletePo(${po.id}, '${po.po_number}')" class="p-1.5 text-red-600 bg-red-50 hover:bg-red-100 rounded-lg transition" title="ลบ PO"><i class='bx bx-trash text-lg'></i></button>`
                    : `<button disabled class="p-1.5 text-gray-300 bg-gray-50 rounded-lg cursor-not-allowed" title="ไม่สามารถลบได้ (Completed)"><i class='bx bx-trash text-lg'></i></button>`;

                tbody.innerHTML += `
                    <tr class="hover:bg-gray-50 transition">
                        <td class="py-3.5 px-5 font-mono font-semibold text-primary">${po.po_number}</td>
                        <td class="py-3.5 px-5 text-gray-600">${formatThaiDate(po.po_date)}</td>
                        <td class="py-3.5 px-5 font-medium text-gray-800">${po.branch_name}</td>
                        <td class="py-3.5 px-5 text-center font-medium">${parseInt(po.total_qty).toLocaleString()}</td>
                        <td class="py-3.5 px-5 text-center font-semibold text-gray-900">฿${formatMoney(po.total_amount)}</td>
                        <td class="py-3.5 px-5 text-center">${statusBadge}</td>
                        <td class="py-3.5 px-5">
                            <div class="flex items-center justify-center gap-1.5">
                                <button onclick="previewPdf(${po.id})" class="p-1.5 text-red-600 bg-red-50 hover:bg-red-100 rounded-lg transition" title="Preview / ดาวน์โหลด PDF"><i class='bx bxs-file-pdf text-lg'></i></button>
                                ${editBtn}
                                ${deleteBtn}
                            </div>
                        </td>
                    </tr>
                `;
            });
        }

        function handleStatusChange(selectEl, poId, poNumber) {
            if (selectEl.value === 'completed') {
                confirmCompletePo(poId, poNumber, selectEl);
            }
        }

        function confirmCompletePo(poId, poNumber, selectEl = null) {
            Swal.fire({
                title: `ยืนยันรับสินค้าครบ (${poNumber})?`,
                text: 'ระบบจะเพิ่มจำนวนสินค้าตามใบสั่งซื้อเข้าสต๊อกร้านค้าเป้าหมายอัตโนมัติ และล็อกการแก้ไข PO ใบนี้',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#10b981',
                cancelButtonColor: '#9ca3af',
                confirmButtonText: 'ยืนยัน (Completed)',
                cancelButtonText: 'ยกเลิก'
            }).then(async (result) => {
                if (result.isConfirmed) {
                    showLoading(true);
                    try {
                        const res = await postApi('complete_po', { po_id: poId });
                        if (res.success) {
                            Swal.fire({ icon: 'success', title: 'อัปเดตสต๊อกเรียบร้อย!', text: `ใบสั่งซื้อ ${poNumber} เปลี่ยนสถานะเป็น Completed แล้ว`, timer: 2000, showConfirmButton: false });
                            loadPoList();
                        } else {
                            if (selectEl) selectEl.value = 'pending';
                            Swal.fire('ข้อผิดพลาด', res.message, 'error');
                        }
                    } catch (err) {
                        if (selectEl) selectEl.value = 'pending';
                        Swal.fire('ข้อผิดพลาด', err.message, 'error');
                    } finally {
                        showLoading(false);
                    }
                } else {
                    if (selectEl) selectEl.value = 'pending';
                }
            });
        }

        function confirmDeletePo(poId, poNumber) {
            Swal.fire({
                title: `ยืนยันการลบ (${poNumber})?`,
                text: 'ข้อมูลใบสั่งซื้อและรายการสินค้าทั้งหมดในใบนี้จะถูกลบอย่างถาวร',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#9ca3af',
                confirmButtonText: 'ยืนยันการลบ',
                cancelButtonText: 'ยกเลิก'
            }).then(async (result) => {
                if (result.isConfirmed) {
                    showLoading(true);
                    try {
                        const res = await postApi('delete_po', { po_id: poId });
                        if (res.success) {
                            Swal.fire({ icon: 'success', title: 'ลบสำเร็จ!', text: `ลบใบสั่งซื้อ ${poNumber} เรียบร้อยแล้ว`, timer: 1800, showConfirmButton: false });
                            loadPoList();
                        } else {
                            Swal.fire('ข้อผิดพลาด', res.message, 'error');
                        }
                    } catch (err) {
                        Swal.fire('ข้อผิดพลาด', err.message, 'error');
                    } finally {
                        showLoading(false);
                    }
                }
            });
        }

        async function previewPdf(poId) {
            showLoading(true);
            try {
                const res = await postApi('get_po_detail', { po_id: poId });
                if (!res.success) throw new Error(res.message);

                const po = res.po;
                currentPdfPoNumber = po.po_number;
                document.getElementById('pdfBranchName').innerText = po.branch_name;
                document.getElementById('pdfPoNumber').innerText = po.po_number;
                document.getElementById('pdfPoDate').innerText = formatThaiDate(po.po_date);
                document.getElementById('pdfTotalQty').innerText = parseInt(po.total_qty).toLocaleString();
                document.getElementById('pdfFileNameBtn').innerText = `${po.po_number}.pdf`;

                const tbody = document.getElementById('pdfItemsTbody');
                tbody.innerHTML = '';
                res.items.forEach((it, idx) => {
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
            } catch (err) {
                Swal.fire('ข้อผิดพลาด', err.message, 'error');
            } finally {
                showLoading(false);
            }
        }

        function closePdfModal() {
            const modal = document.getElementById('pdfPreviewModal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        function downloadPdf() {
            const element = document.getElementById('pdfDocumentArea');
            html2pdf().set({
                margin: 10,
                filename: `${currentPdfPoNumber}.pdf`,
                image: { type: 'jpeg', quality: 0.98 },
                html2canvas: { scale: 2, useCORS: true },
                jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
            }).from(element).save();
        }

        function formatDateTime(dtStr) {
            if (!dtStr) return '';
            const [datePart, timePart = ''] = dtStr.split(' ');
            const [y, m, d] = datePart.split('-');
            const hhmm = timePart.substring(0, 5); // ชั่วโมง:นาที (ถ้าต้องการวินาทีด้วยให้เปลี่ยน 5 เป็น 8)
            return `${d}/${m}/${y} ${hhmm}`;
        }
    </script>
</body>
</html>
