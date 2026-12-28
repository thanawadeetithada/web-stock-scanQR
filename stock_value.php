<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

// ================= BACKEND API =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    // ฟังก์ชันดึงสิทธิ์สาขาของผู้ใช้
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

    if ($action === 'get_stock_value') {
        try {
            $username = trim($_POST['username'] ?? ($_SESSION['username'] ?? ''));
            $fullName = trim($_POST['name'] ?? ($_SESSION['name'] ?? ''));
            $allowedBranches = getAllowedBranches($conn, $username, $fullName);

            // 1. ดึงข้อมูลสาขา
            $branches = [];
            $branchMap = [];
            $resB = $conn->query("SELECT branch_id, branch_name, status FROM branches ORDER BY branch_id ASC");
            if ($resB) {
                while ($b = $resB->fetch_assoc()) {
                    $bId   = trim((string)$b['branch_id']);
                    $bName = trim((string)$b['branch_name']);
                    $branchMap[$bId] = $bName;
                    if (empty($allowedBranches) || in_array($bId, $allowedBranches, true)) {
                        $branches[] = [
                            'id'     => $bId,
                            'name'   => $bName,
                            'status' => $b['status']
                        ];
                    }
                }
            }

            // 2. ดึงข้อมูลสต๊อกสินค้าทั้งหมดตามสิทธิ์สาขา
            $stocks = [];
            $categoriesSet = [];
            $resS = $conn->query("SELECT id, sku, branch_id, category, product_name, qty, price, lot, exp_date FROM stocks ORDER BY id DESC");
            if ($resS) {
                while ($s = $resS->fetch_assoc()) {
                    $bId = trim((string)$s['branch_id']);
                    if (!empty($allowedBranches) && !in_array($bId, $allowedBranches, true)) continue;

                    $cat = trim((string)($s['category'] ?? ''));
                    if ($cat === '') $cat = 'อื่นๆ';
                    $categoriesSet[$cat] = true;

                    $qty   = (int)$s['qty'];
                    $price = (float)$s['price'];
                    $totalValue = $qty * $price;

                    $stocks[] = [
                        'id'           => (int)$s['id'],
                        'sku'          => $s['sku'],
                        'branch_id'    => $bId,
                        'branch_name'  => $branchMap[$bId] ?? $bId,
                        'category'     => $cat,
                        'product_name' => $s['product_name'],
                        'qty'          => $qty,
                        'price'        => $price,
                        'total_value'  => $totalValue,
                        'lot'          => $s['lot'] ?? ''
                    ];
                }
            }

            // เรียงตามมูลค่ารวมจากมากไปน้อย
            usort($stocks, fn($a, $b) => $b['total_value'] <=> $a['total_value']);
            $categories = array_keys($categoriesSet);
            sort($categories);

            echo json_encode([
                'success'    => true,
                'branches'   => $branches,
                'categories' => $categories,
                'stocks'     => $stocks
            ]);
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
    <title>StockFlow - มูลค่าสต๊อก</title>

    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
        body { font-family: 'Prompt', sans-serif; background-color: #F4F6F9; }
        .content-area::-webkit-scrollbar { width: 6px; height: 6px; }
        .content-area::-webkit-scrollbar-thumb { background-color: #cbd5e1; border-radius: 4px; }
    </style>
</head>
<body class="flex h-[100dvh] overflow-hidden text-gray-800 relative">

    <!-- Loading Overlay -->
    <div id="loadingOverlay" class="fixed inset-0 bg-white/90 z-[60] flex flex-col items-center justify-center p-4 backdrop-blur-sm">
        <svg class="animate-spin h-10 w-10 text-primary mb-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
        </svg>
        <p class="text-gray-600 text-sm font-medium">กำลังคำนวณมูลค่าสต๊อก...</p>
    </div>

    <!-- Mobile Sidebar Overlay -->
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden" onclick="toggleSidebar()"></div>

    <!-- ================= Sidebar ================= -->
    <aside id="sidebar" class="fixed lg:relative inset-y-0 left-0 w-64 sm:w-72 lg:w-64 bg-sidebar text-white flex flex-col justify-between z-50 transform -translate-x-full lg:translate-x-0 transition-transform duration-300 shrink-0 overflow-y-auto">
        <div>
            <div class="px-5 py-5 flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 bg-primary rounded-xl flex items-center justify-center shadow-lg shrink-0">
                        <i class='bx bx-package text-2xl'></i>
                    </div>
                    <div>
                        <h1 class="text-lg font-semibold tracking-wide">StockFlow</h1>
                        <p class="text-[11px] text-gray-400">ระบบขายและจัดการสต๊อก</p>
                    </div>
                </div>
                <button class="lg:hidden text-gray-400 hover:text-white p-1" onclick="toggleSidebar()">
                    <i class='bx bx-x text-3xl'></i>
                </button>
            </div>

            <div class="px-3 mt-2">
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
                    <div class="space-y-1">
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
            <button onclick="logout()" title="ออกจากระบบ" class="text-gray-400 hover:text-white p-2 rounded-lg hover:bg-white/10 transition">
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
                    <h2 class="text-lg sm:text-xl font-semibold text-gray-800">มูลค่าสต๊อก (Stock Value)</h2>
                    <p class="text-xs text-gray-400">การจัดการสต๊อก / มูลค่าสต๊อก</p>
                </div>
            </div>
            <button onclick="exportCSV()" class="bg-emerald-500 hover:bg-emerald-600 text-white px-4 py-2 rounded-xl text-sm font-medium flex items-center gap-1.5 shadow-sm transition">
                <i class='bx bx-export text-lg'></i> Export CSV
            </button>
        </header>

        <div class="flex-1 p-4 sm:p-6 lg:p-8 content-area overflow-y-auto space-y-6">

            <!-- แถบตัวกรอง -->
            <div class="bg-white p-4 rounded-2xl shadow-sm border border-gray-100 flex flex-col md:flex-row gap-3 items-stretch md:items-center">
                <div class="relative flex-1">
                    <i class='bx bx-search absolute left-3.5 top-3 text-gray-400 text-lg'></i>
                    <input type="text" id="searchInput" onkeyup="applyFilters()" placeholder="ค้นหา SKU หรือชื่อสินค้า..." class="w-full pl-10 pr-4 py-2 border border-gray-300 rounded-xl text-sm outline-none focus:border-primary">
                </div>
                <select id="branchFilter" onchange="applyFilters()" class="border border-gray-300 rounded-xl px-3.5 py-2 text-sm outline-none focus:border-primary bg-white md:w-52">
                    <option value="">ทุกสาขา</option>
                </select>
                <select id="categoryFilter" onchange="applyFilters()" class="border border-gray-300 rounded-xl px-3.5 py-2 text-sm outline-none focus:border-primary bg-white md:w-52">
                    <option value="">ทุกหมวดหมู่</option>
                </select>
            </div>

            <!-- Summary Cards -->
            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 flex items-center gap-4">
                    <div class="w-12 h-12 rounded-2xl bg-indigo-50 text-primary flex items-center justify-center text-2xl shrink-0">
                        <i class='bx bx-wallet'></i>
                    </div>
                    <div class="min-w-0">
                        <p class="text-xs text-gray-500 mb-0.5">มูลค่าสต๊อกรวม (บาท)</p>
                        <h4 class="text-xl font-bold text-gray-800 truncate" id="sumTotalValue">฿0.00</h4>
                    </div>
                </div>

                <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 flex items-center gap-4">
                    <div class="w-12 h-12 rounded-2xl bg-blue-50 text-blue-500 flex items-center justify-center text-2xl shrink-0">
                        <i class='bx bx-box'></i>
                    </div>
                    <div class="min-w-0">
                        <p class="text-xs text-gray-500 mb-0.5">จำนวนคงเหลือรวม (ชิ้น)</p>
                        <h4 class="text-xl font-bold text-gray-800 truncate" id="sumTotalQty">0</h4>
                    </div>
                </div>

                <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 flex items-center gap-4">
                    <div class="w-12 h-12 rounded-2xl bg-emerald-50 text-emerald-500 flex items-center justify-center text-2xl shrink-0">
                        <i class='bx bx-list-ul'></i>
                    </div>
                    <div class="min-w-0">
                        <p class="text-xs text-gray-500 mb-0.5">รายการสินค้า (SKU)</p>
                        <h4 class="text-xl font-bold text-gray-800 truncate" id="sumTotalSku">0</h4>
                    </div>
                </div>

                <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 flex items-center gap-4">
                    <div class="w-12 h-12 rounded-2xl bg-red-50 text-red-500 flex items-center justify-center text-2xl shrink-0">
                        <i class='bx bx-error-circle'></i>
                    </div>
                    <div class="min-w-0">
                        <p class="text-xs text-gray-500 mb-0.5">สินค้าใกล้หมด (&le; 15 ชิ้น)</p>
                        <h4 class="text-xl font-bold text-gray-800 truncate" id="sumLowStock">0</h4>
                    </div>
                </div>
            </div>

            <!-- Charts -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100">
                    <h3 class="text-base font-semibold text-gray-700 mb-4">สัดส่วนมูลค่าสต๊อกตามหมวดหมู่</h3>
                    <div class="h-60 relative flex justify-center">
                        <canvas id="categoryValueChart"></canvas>
                    </div>
                </div>
                <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100">
                    <h3 class="text-base font-semibold text-gray-700 mb-4">5 อันดับสินค้าที่มีมูลค่าสต๊อกสูงสุด</h3>
                    <div class="h-60 relative">
                        <canvas id="topSkuChart"></canvas>
                    </div>
                </div>
            </div>

            <!-- Table -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                <div class="p-5 border-b border-gray-100 flex justify-between items-center">
                    <h3 class="font-semibold text-gray-800">รายละเอียดมูลค่าสินค้าคงคลัง</h3>
                    <span id="tableCountBadge" class="text-xs bg-indigo-50 text-primary px-3 py-1 rounded-full font-medium">0 รายการ</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm whitespace-nowrap">
                        <thead class="bg-gray-50 text-xs text-gray-500 uppercase border-b border-gray-100">
                            <tr>
                                <th class="py-3.5 px-5">SKU</th>
                                <th class="py-3.5 px-5">ชื่อสินค้า</th>
                                <th class="py-3.5 px-5">หมวดหมู่</th>
                                <th class="py-3.5 px-5">สาขา</th>
                                <th class="py-3.5 px-5 text-right">คงเหลือ (ชิ้น)</th>
                                <th class="py-3.5 px-5 text-right">ราคา/หน่วย (บาท)</th>
                                <th class="py-3.5 px-5 text-right">มูลค่ารวม (บาท)</th>
                            </tr>
                        </thead>
                        <tbody id="stockValueTbody" class="divide-y divide-gray-100"></tbody>
                    </table>
                </div>
                <div class="px-5 py-3.5 border-t border-gray-100 bg-gray-50 flex flex-col sm:flex-row items-center justify-between gap-3">
                    <div class="text-xs text-gray-500" id="pageInfo">แสดง 0 ถึง 0 จากทั้งหมด 0 รายการ</div>
                    <div class="flex gap-2">
                        <button onclick="prevPage()" id="prevBtn" class="px-4 py-1.5 border border-gray-300 bg-white rounded-lg text-xs text-gray-600 hover:bg-gray-100 disabled:opacity-50">ก่อนหน้า</button>
                        <button onclick="nextPage()" id="nextBtn" class="px-4 py-1.5 border border-gray-300 bg-white rounded-lg text-xs text-gray-600 hover:bg-gray-100 disabled:opacity-50">ถัดไป</button>
                    </div>
                </div>
            </div>

        </div>
    </main>

    <script>
        let currentUserSession = null;
        let allStocks = [];
        let filteredStocks = [];
        let currentPage = 1;
        const rowsPerPage = 15;
        let catChartInstance = null;
        let topChartInstance = null;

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
            if (!str) { window.location.href = 'index.php'; return false; }
            const session = JSON.parse(str);
            if (Date.now() > session.expiry) { localStorage.removeItem('clinicSession'); window.location.href = 'index.php'; return false; }
            currentUserSession = session.user;
            document.getElementById('staffNameDisplay').innerText = currentUserSession.name || '-';
            document.getElementById('staffRoleDisplay').innerText = (currentUserSession.role || '').toUpperCase();
            if (currentUserSession.role === 'admin' || currentUserSession.role === 'superadmin') {
                document.getElementById('adminSidebarMenu').classList.remove('hidden');
                document.getElementById('adminSidebarMenu').classList.add('flex');
            }
            return true;
        }

        function formatMoney(num) {
            return parseFloat(num || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        document.addEventListener('DOMContentLoaded', () => {
            if (!checkSession()) return;
            loadStockValue();
        });

        async function loadStockValue() {
            showLoading(true);
            const fd = new URLSearchParams();
            fd.append('action', 'get_stock_value');
            fd.append('username', currentUserSession.username || '');
            fd.append('name', currentUserSession.name || '');

            try {
                const res = await fetch('stock_value.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: fd
                });
                const data = await res.json();
                if (data.success) {
                    allStocks = data.stocks || [];
                    populateFilters(data.branches || [], data.categories || []);
                    applyFilters();
                } else {
                    Swal.fire('ข้อผิดพลาด', data.message, 'error');
                }
            } catch (err) {
                Swal.fire('เชื่อมต่อไม่ได้', err.message, 'error');
            } finally {
                showLoading(false);
            }
        }

        function populateFilters(branches, categories) {
            const bSel = document.getElementById('branchFilter');
            bSel.innerHTML = '<option value="">ทุกสาขา</option>';
            branches.forEach(b => bSel.innerHTML += `<option value="${b.id}">${b.name}</option>`);

            const cSel = document.getElementById('categoryFilter');
            cSel.innerHTML = '<option value="">ทุกหมวดหมู่</option>';
            categories.forEach(c => cSel.innerHTML += `<option value="${c}">${c}</option>`);
        }

        function applyFilters() {
            const kw = document.getElementById('searchInput').value.trim().toLowerCase();
            const bFilter = document.getElementById('branchFilter').value;
            const cFilter = document.getElementById('categoryFilter').value;

            filteredStocks = allStocks.filter(s => {
                const matchKw = !kw || s.sku.toLowerCase().includes(kw) || s.product_name.toLowerCase().includes(kw);
                const matchB  = !bFilter || s.branch_id === bFilter;
                const matchC  = !cFilter || s.category === cFilter;
                return matchKw && matchB && matchC;
            });

            currentPage = 1;
            updateSummaryAndCharts();
            renderTable();
        }

        function updateSummaryAndCharts() {
            let totalValue = 0;
            let totalQty = 0;
            let lowStock = 0;
            const catMap = {};

            filteredStocks.forEach(s => {
                totalValue += s.total_value;
                totalQty += s.qty;
                if (s.qty <= 15) lowStock++;
                catMap[s.category] = (catMap[s.category] || 0) + s.total_value;
            });

            document.getElementById('sumTotalValue').innerText = `฿${formatMoney(totalValue)}`;
            document.getElementById('sumTotalQty').innerText = totalQty.toLocaleString();
            document.getElementById('sumTotalSku').innerText = filteredStocks.length.toLocaleString();
            document.getElementById('sumLowStock').innerText = lowStock.toLocaleString();
            document.getElementById('tableCountBadge').innerText = `${filteredStocks.length} รายการ`;

            renderCharts(catMap);
        }

        function renderCharts(catMap) {
            if (catChartInstance) catChartInstance.destroy();
            if (topChartInstance) topChartInstance.destroy();

            const catLabels = Object.keys(catMap);
            const catValues = Object.values(catMap);

            catChartInstance = new Chart(document.getElementById('categoryValueChart'), {
                type: 'doughnut',
                data: {
                    labels: catLabels.length ? catLabels : ['ไม่มีข้อมูล'],
                    datasets: [{
                        data: catValues.length ? catValues : [1],
                        backgroundColor: ['#5B4EFA', '#3B82F6', '#10B981', '#F59E0B', '#EC4899', '#8B5CF6', '#14B8A6'],
                        borderWidth: 0
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '68%',
                    plugins: {
                        legend: { position: 'right', labels: { font: { family: "'Prompt', sans-serif", size: 11 } } },
                        tooltip: { callbacks: { label: ctx => ` ฿${formatMoney(ctx.raw)}` } }
                    }
                }
            });

            const top5 = filteredStocks.slice(0, 5);
            topChartInstance = new Chart(document.getElementById('topSkuChart'), {
                type: 'bar',
                data: {
                    labels: top5.map(s => s.product_name.length > 18 ? s.product_name.substring(0, 18) + '...' : s.product_name),
                    datasets: [{
                        label: 'มูลค่า (บาท)',
                        data: top5.map(s => s.total_value),
                        backgroundColor: '#5B4EFA',
                        borderRadius: 6
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: { callbacks: { label: ctx => ` ฿${formatMoney(ctx.raw)}` } }
                    },
                    scales: {
                        y: { beginAtZero: true, ticks: { font: { family: "'Prompt', sans-serif", size: 11 } } },
                        x: { ticks: { font: { family: "'Prompt', sans-serif", size: 11 } } }
                    }
                }
            });
        }

        function renderTable() {
            const tbody = document.getElementById('stockValueTbody');
            tbody.innerHTML = '';

            const total = filteredStocks.length;
            const totalPages = Math.ceil(total / rowsPerPage);
            const start = (currentPage - 1) * rowsPerPage;
            const end = Math.min(start + rowsPerPage, total);
            const pageData = filteredStocks.slice(start, end);

            if (pageData.length === 0) {
                tbody.innerHTML = `<tr><td colspan="7" class="py-10 text-center text-gray-400">ไม่พบข้อมูลสินค้าในสต๊อก</td></tr>`;
            } else {
                pageData.forEach(s => {
                    const qtyClass = s.qty <= 15 ? 'text-red-600 font-bold' : 'text-gray-800 font-medium';
                    tbody.innerHTML += `
                        <tr class="hover:bg-gray-50 transition">
                            <td class="py-3.5 px-5 font-mono text-xs text-primary font-semibold">${s.sku}</td>
                            <td class="py-3.5 px-5 font-medium text-gray-800">${s.product_name}</td>
                            <td class="py-3.5 px-5 text-gray-500">${s.category}</td>
                            <td class="py-3.5 px-5 text-gray-600">${s.branch_name}</td>
                            <td class="py-3.5 px-5 text-right ${qtyClass}">${s.qty.toLocaleString()}</td>
                            <td class="py-3.5 px-5 text-right font-mono text-gray-600">฿${formatMoney(s.price)}</td>
                            <td class="py-3.5 px-5 text-right font-mono font-bold text-gray-900">฿${formatMoney(s.total_value)}</td>
                        </tr>
                    `;
                });
            }

            document.getElementById('pageInfo').innerText = `แสดง ${total === 0 ? 0 : start + 1} ถึง ${end} จากทั้งหมด ${total} รายการ`;
            document.getElementById('prevBtn').disabled = currentPage <= 1;
            document.getElementById('nextBtn').disabled = currentPage >= totalPages || totalPages === 0;
        }

        function prevPage() { if (currentPage > 1) { currentPage--; renderTable(); } }
        function nextPage() { if (currentPage < Math.ceil(filteredStocks.length / rowsPerPage)) { currentPage++; renderTable(); } }

        function exportCSV() {
            if (filteredStocks.length === 0) {
                Swal.fire('ไม่มีข้อมูล', 'ไม่มีรายการสินค้าสำหรับส่งออก', 'info');
                return;
            }
            let csv = '\uFEFFSKU,ชื่อสินค้า,หมวดหมู่,สาขา,คงเหลือ(ชิ้น),ราคาต่อหน่วย(บาท),มูลค่ารวม(บาท)\n';
            filteredStocks.forEach(s => {
                const row = [
                    `"${s.sku}"`,
                    `"${s.product_name.replace(/"/g, '""')}"`,
                    `"${s.category}"`,
                    `"${s.branch_name}"`,
                    s.qty,
                    s.price.toFixed(2),
                    s.total_value.toFixed(2)
                ];
                csv += row.join(',') + '\n';
            });
            const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `stock_value_${new Date().toISOString().slice(0, 10)}.csv`;
            a.click();
            URL.revokeObjectURL(url);
        }
    </script>
</body>
</html>