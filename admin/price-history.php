<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require(ROOT_PATH . "includes/admin/notification_logic.php");

// AJAX endpoint to get batch items
if (isset($_GET['ajax']) && $_GET['ajax'] === 'batch_items' && isset($_GET['batch_id'])) {
    header('Content-Type: application/json');
    $b_id = intval($_GET['batch_id']);
    
    // Batch info
    $b_info = null;
    $b_stmt = $conn->prepare("SELECT * FROM price_update_batches WHERE id = ?");
    $b_stmt->bind_param("i", $b_id);
    $b_stmt->execute();
    $b_res = $b_stmt->get_result();
    if ($b_res && $b_row = $b_res->fetch_assoc()) {
        $b_info = $b_row;
    }

    if (!$b_info) {
        echo json_encode(['success' => false, 'message' => 'Batch tidak ditemukan.']);
        exit();
    }

    // Items
    $items = [];
    $i_stmt = $conn->prepare("
        SELECT ph.*, p.name, p.unit, p.image, c.name AS category_name 
        FROM price_histories ph 
        JOIN products p ON ph.product_id = p.id 
        LEFT JOIN categories c ON p.category_id = c.id 
        WHERE ph.batch_id = ? 
        ORDER BY p.name ASC
    ");
    $i_stmt->bind_param("i", $b_id);
    $i_stmt->execute();
    $i_res = $i_stmt->get_result();
    while ($row = $i_res->fetch_assoc()) {
        $items[] = $row;
    }

    echo json_encode(['success' => true, 'batch' => $b_info, 'items' => $items]);
    exit();
}

// Active Tab
$tab = isset($_GET['tab']) && in_array($_GET['tab'], ['batches', 'items']) ? $_GET['tab'] : 'batches';

// Fetch Categories & Admins for Filters
$categories = [];
$c_res = $conn->query("SELECT id, name FROM categories ORDER BY name ASC");
if ($c_res) {
    while ($r = $c_res->fetch_assoc()) $categories[] = $r;
}

$admins = [];
$a_res = $conn->query("SELECT DISTINCT admin_name FROM price_update_batches WHERE admin_name != '' ORDER BY admin_name ASC");
if ($a_res) {
    while ($r = $a_res->fetch_assoc()) $admins[] = $r['admin_name'];
}

// Stats
$total_batches_all = $conn->query("SELECT COUNT(*) as c FROM price_update_batches")->fetch_assoc()['c'] ?? 0;
$total_histories_all = $conn->query("SELECT COUNT(*) as c FROM price_histories")->fetch_assoc()['c'] ?? 0;
$today_batches = $conn->query("SELECT COUNT(*) as c FROM price_update_batches WHERE DATE(created_at) = CURDATE()")->fetch_assoc()['c'] ?? 0;

// Pagination
$limit = 15;
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($page - 1) * $limit;

// Queries based on Tab
if ($tab === 'batches') {
    // Filter Batches
    $b_search = isset($_GET['search']) ? trim($_GET['search']) : '';
    $b_date = isset($_GET['date']) ? trim($_GET['date']) : '';
    $b_admin = isset($_GET['admin']) ? trim($_GET['admin']) : '';

    $where_parts = ["1=1"];
    if ($b_search !== '') {
        $esc_s = mysqli_real_escape_string($conn, $b_search);
        $where_parts[] = "(batch_code LIKE '%$esc_s%' OR notes LIKE '%$esc_s%')";
    }
    if ($b_date !== '') {
        $esc_d = mysqli_real_escape_string($conn, $b_date);
        $where_parts[] = "DATE(created_at) = '$esc_d'";
    }
    if ($b_admin !== '') {
        $esc_a = mysqli_real_escape_string($conn, $b_admin);
        $where_parts[] = "admin_name = '$esc_a'";
    }
    $where_sql = implode(' AND ', $where_parts);

    $count_res = $conn->query("SELECT COUNT(*) as c FROM price_update_batches WHERE $where_sql");
    $total_records = ($count_res && $row = $count_res->fetch_assoc()) ? intval($row['c']) : 0;
    $total_pages = max(1, ceil($total_records / $limit));

    $batches_list = [];
    $b_query = "SELECT * FROM price_update_batches WHERE $where_sql ORDER BY created_at DESC LIMIT $offset, $limit";
    $b_result = $conn->query($b_query);
    if ($b_result) {
        while ($brow = $b_result->fetch_assoc()) {
            $batches_list[] = $brow;
        }
    }
} else {
    // Filter Items
    $i_search = isset($_GET['search']) ? trim($_GET['search']) : '';
    $i_date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
    $i_date_to = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';
    $i_category = isset($_GET['category']) ? intval($_GET['category']) : 0;
    $i_admin = isset($_GET['admin']) ? trim($_GET['admin']) : '';

    $where_parts = ["1=1"];
    if ($i_search !== '') {
        $esc_s = mysqli_real_escape_string($conn, $i_search);
        $where_parts[] = "(p.name LIKE '%$esc_s%' OR pub.batch_code LIKE '%$esc_s%')";
    }
    if ($i_date_from !== '') {
        $esc_df = mysqli_real_escape_string($conn, $i_date_from);
        $where_parts[] = "DATE(ph.created_at) >= '$esc_df'";
    }
    if ($i_date_to !== '') {
        $esc_dt = mysqli_real_escape_string($conn, $i_date_to);
        $where_parts[] = "DATE(ph.created_at) <= '$esc_dt'";
    }
    if ($i_category > 0) {
        $where_parts[] = "p.category_id = $i_category";
    }
    if ($i_admin !== '') {
        $esc_a = mysqli_real_escape_string($conn, $i_admin);
        $where_parts[] = "pub.admin_name = '$esc_a'";
    }
    $where_sql = implode(' AND ', $where_parts);

    $count_res = $conn->query("
        SELECT COUNT(*) as c 
        FROM price_histories ph 
        JOIN products p ON ph.product_id = p.id 
        JOIN price_update_batches pub ON ph.batch_id = pub.id 
        WHERE $where_sql
    ");
    $total_records = ($count_res && $row = $count_res->fetch_assoc()) ? intval($row['c']) : 0;
    $total_pages = max(1, ceil($total_records / $limit));

    $items_list = [];
    $i_query = "
        SELECT ph.*, p.name, p.unit, p.image, c.name AS category_name, pub.batch_code, pub.admin_name 
        FROM price_histories ph 
        JOIN products p ON ph.product_id = p.id 
        JOIN price_update_batches pub ON ph.batch_id = pub.id 
        LEFT JOIN categories c ON p.category_id = c.id 
        WHERE $where_sql 
        ORDER BY ph.created_at DESC 
        LIMIT $offset, $limit
    ";
    $i_result = $conn->query($i_query);
    if ($i_result) {
        while ($irow = $i_result->fetch_assoc()) {
            $items_list[] = $irow;
        }
    }
}
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Riwayat Update Harga - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <script>
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#0d59f2",
                        "primary-dark": "#0a47c2",
                        "surface-light": "#ffffff",
                        "surface-dark": "#1e293b",
                        "background-light": "#f5f6f8",
                        "background-dark": "#101622",
                    },
                    fontFamily: { "display": ["Inter", "sans-serif"] },
                },
            },
        }
    </script>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display antialiased flex h-screen overflow-hidden">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>

    <main class="flex-1 flex flex-col h-full relative overflow-hidden">
        <?php 
        $page_title = "Riwayat Update Harga";
        include ROOT_PATH . "includes/admin/header.php"; 
        ?>

        <div class="flex-1 overflow-y-auto p-4 md:p-6 lg:p-8 scroll-smooth">
            <div class="max-w-full mx-auto space-y-6">

                <!-- Header Title & Action -->
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div class="flex items-center gap-2.5">
                        <span class="p-2 rounded-lg bg-primary/10 text-primary">
                            <span class="material-icons-round text-2xl">history_toggle_off</span>
                        </span>
                        <div>
                            <h1 class="text-2xl font-bold text-slate-900 dark:text-white">Riwayat Update Harga</h1>
                            <p class="text-sm text-slate-500 dark:text-slate-400">Log audit riwayat perubahan harga modal & jual produk di Lapak Bangsawan.</p>
                        </div>
                    </div>
                    <div>
                        <a href="<?= BASE_URL ?>admin/daily-price-update" class="px-4 py-2 bg-primary hover:bg-primary-dark text-white rounded-lg text-sm font-semibold transition-all shadow-sm shadow-blue-500/30 flex items-center gap-2">
                            <span class="material-icons-round text-lg">price_change</span>
                            Update Harga Harian
                        </a>
                    </div>
                </div>

                <!-- Stats Cards -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">Total Batch Update</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-1"><?= number_format($total_batches_all) ?></h3>
                            <p class="text-xs text-slate-400 mt-0.5"><?= $today_batches ?> batch update hari ini</p>
                        </div>
                        <div class="w-12 h-12 rounded-xl bg-blue-50 dark:bg-blue-900/30 text-primary flex items-center justify-center">
                            <span class="material-icons-round text-2xl">layers</span>
                        </div>
                    </div>

                    <div class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">Total Perubahan Harga</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-1"><?= number_format($total_histories_all) ?></h3>
                            <p class="text-xs text-slate-400 mt-0.5">Catatan modifikasi produk</p>
                        </div>
                        <div class="w-12 h-12 rounded-xl bg-purple-50 dark:bg-purple-900/30 text-purple-600 flex items-center justify-center">
                            <span class="material-icons-round text-2xl">timeline</span>
                        </div>
                    </div>

                    <div class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">Admin Aktif</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-1"><?= count($admins) ?></h3>
                            <p class="text-xs text-slate-400 mt-0.5">Pengelola update pasar</p>
                        </div>
                        <div class="w-12 h-12 rounded-xl bg-emerald-50 dark:bg-emerald-900/30 text-emerald-600 flex items-center justify-center">
                            <span class="material-icons-round text-2xl">people</span>
                        </div>
                    </div>
                </div>

                <!-- Navigation Tabs -->
                <div class="flex items-center gap-2 border-b border-slate-200 dark:border-slate-800">
                    <a href="?tab=batches" class="px-4 py-2.5 text-sm font-semibold border-b-2 transition-colors flex items-center gap-2 <?= $tab === 'batches' ? 'border-primary text-primary' : 'border-transparent text-slate-500 hover:text-slate-700 dark:hover:text-slate-300' ?>">
                        <span class="material-icons-round text-lg">folder</span>
                        Daftar Batch Update
                    </a>
                    <a href="?tab=items" class="px-4 py-2.5 text-sm font-semibold border-b-2 transition-colors flex items-center gap-2 <?= $tab === 'items' ? 'border-primary text-primary' : 'border-transparent text-slate-500 hover:text-slate-700 dark:hover:text-slate-300' ?>">
                        <span class="material-icons-round text-lg">format_list_bulleted</span>
                        Semua Riwayat Item
                    </a>
                </div>

                <?php if ($tab === 'batches'): ?>
                    <!-- TAB 1: DAFTAR BATCH UPDATE -->
                    <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                        
                        <!-- Filter Form -->
                        <form method="GET" action="" class="p-4 border-b border-slate-200 dark:border-slate-800 bg-slate-50/50 dark:bg-slate-850/50 flex flex-wrap items-center gap-3">
                            <input type="hidden" name="tab" value="batches">
                            
                            <div class="w-full sm:w-64">
                                <input type="text" name="search" value="<?= htmlspecialchars($b_search ?? '') ?>" placeholder="Cari kode batch / catatan..." class="w-full py-2 px-3 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-900 dark:text-white placeholder-slate-400 focus:ring-2 focus:ring-primary/50">
                            </div>

                            <div class="w-full sm:w-44">
                                <input type="date" name="date" value="<?= htmlspecialchars($b_date ?? '') ?>" class="w-full py-2 px-3 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/50">
                            </div>

                            <div class="w-full sm:w-44">
                                <select name="admin" class="w-full py-2 px-3 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-700 dark:text-slate-200 focus:ring-2 focus:ring-primary/50">
                                    <option value="">Semua Admin</option>
                                    <?php foreach ($admins as $ad): ?>
                                        <option value="<?= htmlspecialchars($ad) ?>" <?= (isset($b_admin) && $b_admin === $ad) ? 'selected' : '' ?>><?= htmlspecialchars($ad) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <button type="submit" class="px-4 py-2 bg-primary hover:bg-primary-dark text-white rounded-lg text-sm font-semibold transition-colors flex items-center gap-1.5 shadow-sm">
                                <span class="material-icons-round text-base">filter_alt</span>
                                Filter
                            </button>

                            <?php if (!empty($b_search) || !empty($b_date) || !empty($b_admin)): ?>
                                <a href="?tab=batches" class="px-3 py-2 text-xs font-semibold text-slate-500 hover:text-slate-800 dark:hover:text-slate-200">
                                    Reset
                                </a>
                            <?php endif; ?>
                        </form>

                        <!-- Batch Table -->
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse">
                                <thead>
                                    <tr class="border-b border-slate-200 dark:border-slate-800 bg-slate-100/70 dark:bg-slate-800/60 text-slate-700 dark:text-slate-300 text-xs font-semibold uppercase tracking-wider">
                                        <th class="py-3 px-4 w-12 text-center">No</th>
                                        <th class="py-3 px-4 min-w-[160px]">Kode Batch</th>
                                        <th class="py-3 px-4 min-w-[150px]">Waktu Update</th>
                                        <th class="py-3 px-4 min-w-[140px]">Admin</th>
                                        <th class="py-3 px-4 text-center min-w-[120px]">Jumlah Produk</th>
                                        <th class="py-3 px-4 min-w-[180px]">Catatan</th>
                                        <th class="py-3 px-4 text-right min-w-[170px]">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-sm">
                                    <?php if (empty($batches_list)): ?>
                                        <tr>
                                            <td colspan="7" class="py-12 text-center text-slate-400">
                                                <span class="material-icons-round text-4xl block mb-2">history</span>
                                                Belum ada riwayat batch update.
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php $no = $offset + 1; foreach ($batches_list as $batch): ?>
                                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40 transition-colors">
                                                <td class="py-3.5 px-4 text-center text-slate-400 font-mono text-xs"><?= $no++ ?></td>
                                                <td class="py-3.5 px-4">
                                                    <span class="font-mono font-bold text-primary dark:text-blue-400 text-xs px-2.5 py-1 rounded-md bg-blue-50 dark:bg-blue-900/30 border border-blue-200 dark:border-blue-800">
                                                        <?= htmlspecialchars($batch['batch_code']) ?>
                                                    </span>
                                                </td>
                                                <td class="py-3.5 px-4 text-xs text-slate-700 dark:text-slate-300">
                                                    <div class="font-medium"><?= date('d M Y', strtotime($batch['created_at'])) ?></div>
                                                    <div class="text-slate-400"><?= date('H:i:s', strtotime($batch['created_at'])) ?> WIB</div>
                                                </td>
                                                <td class="py-3.5 px-4 font-medium text-slate-900 dark:text-white text-xs">
                                                    <div class="flex items-center gap-1.5">
                                                        <span class="material-icons-round text-slate-400 text-sm">person</span>
                                                        <?= htmlspecialchars($batch['admin_name']) ?>
                                                    </div>
                                                </td>
                                                <td class="py-3.5 px-4 text-center">
                                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-emerald-100 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-400">
                                                        <?= $batch['total_products'] ?> Produk
                                                    </span>
                                                </td>
                                                <td class="py-3.5 px-4 text-xs text-slate-500 dark:text-slate-400 truncate max-w-xs">
                                                    <?= !empty($batch['notes']) ? htmlspecialchars($batch['notes']) : '-' ?>
                                                </td>
                                                <td class="py-3.5 px-4 text-right">
                                                    <div class="flex items-center justify-end gap-1.5">
                                                        <button type="button" onclick="showBatchDetail(<?= $batch['id'] ?>, '<?= htmlspecialchars($batch['batch_code']) ?>')" class="px-2.5 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-xs font-medium text-slate-700 dark:text-slate-200 flex items-center gap-1 transition-colors">
                                                            <span class="material-icons-round text-sm text-slate-400">visibility</span>
                                                            Detail
                                                        </button>
                                                        <button type="button" onclick="generateBatchBroadcast(<?= $batch['id'] ?>)" class="px-2.5 py-1.5 bg-emerald-50 dark:bg-emerald-950/40 hover:bg-emerald-100 dark:hover:bg-emerald-900/50 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800 rounded-lg text-xs font-medium flex items-center gap-1 transition-colors">
                                                            <span class="material-icons-round text-sm">share</span>
                                                            WA
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Pagination -->
                        <?php if ($total_pages > 1): ?>
                            <div class="p-4 border-t border-slate-200 dark:border-slate-800 flex items-center justify-between text-xs text-slate-500">
                                <div>Halaman <?= $page ?> dari <?= $total_pages ?> (Total <?= $total_records ?> batch)</div>
                                <div class="flex items-center gap-1">
                                    <?php if ($page > 1): ?>
                                        <a href="?tab=batches&page=<?= $page - 1 ?>&search=<?= urlencode($b_search) ?>&date=<?= urlencode($b_date) ?>&admin=<?= urlencode($b_admin) ?>" class="px-2.5 py-1.5 rounded-md border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800">Sebelumnya</a>
                                    <?php endif; ?>
                                    <?php if ($page < $total_pages): ?>
                                        <a href="?tab=batches&page=<?= $page + 1 ?>&search=<?= urlencode($b_search) ?>&date=<?= urlencode($b_date) ?>&admin=<?= urlencode($b_admin) ?>" class="px-2.5 py-1.5 rounded-md border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800">Berikutnya</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                    </div>
                <?php else: ?>
                    <!-- TAB 2: SEMUA RIWAYAT ITEM -->
                    <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                        
                        <!-- Filter Form -->
                        <form method="GET" action="" class="p-4 border-b border-slate-200 dark:border-slate-800 bg-slate-50/50 dark:bg-slate-850/50 flex flex-wrap items-center gap-3">
                            <input type="hidden" name="tab" value="items">

                            <div class="w-full sm:w-56">
                                <input type="text" name="search" value="<?= htmlspecialchars($i_search ?? '') ?>" placeholder="Cari nama / kode batch..." class="w-full py-2 px-3 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-900 dark:text-white placeholder-slate-400 focus:ring-2 focus:ring-primary/50">
                            </div>

                            <div class="w-full sm:w-40">
                                <select name="category" class="w-full py-2 px-3 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-700 dark:text-slate-200 focus:ring-2 focus:ring-primary/50">
                                    <option value="">Semua Kategori</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?= $cat['id'] ?>" <?= (isset($i_category) && $i_category == $cat['id']) ? 'selected' : '' ?>><?= htmlspecialchars($cat['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="w-full sm:w-36">
                                <input type="date" name="date_from" value="<?= htmlspecialchars($i_date_from ?? '') ?>" title="Dari Tanggal" class="w-full py-2 px-3 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/50">
                            </div>

                            <div class="w-full sm:w-36">
                                <input type="date" name="date_to" value="<?= htmlspecialchars($i_date_to ?? '') ?>" title="Sampai Tanggal" class="w-full py-2 px-3 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/50">
                            </div>

                            <div class="w-full sm:w-40">
                                <select name="admin" class="w-full py-2 px-3 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-700 dark:text-slate-200 focus:ring-2 focus:ring-primary/50">
                                    <option value="">Semua Admin</option>
                                    <?php foreach ($admins as $ad): ?>
                                        <option value="<?= htmlspecialchars($ad) ?>" <?= (isset($i_admin) && $i_admin === $ad) ? 'selected' : '' ?>><?= htmlspecialchars($ad) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <button type="submit" class="px-4 py-2 bg-primary hover:bg-primary-dark text-white rounded-lg text-sm font-semibold transition-colors flex items-center gap-1.5 shadow-sm">
                                <span class="material-icons-round text-base">filter_alt</span>
                                Filter
                            </button>

                            <?php if (!empty($i_search) || !empty($i_date_from) || !empty($i_date_to) || !empty($i_category) || !empty($i_admin)): ?>
                                <a href="?tab=items" class="px-3 py-2 text-xs font-semibold text-slate-500 hover:text-slate-800 dark:hover:text-slate-200">
                                    Reset
                                </a>
                            <?php endif; ?>
                        </form>

                        <!-- Items Table -->
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse">
                                <thead>
                                    <tr class="border-b border-slate-200 dark:border-slate-800 bg-slate-100/70 dark:bg-slate-800/60 text-slate-700 dark:text-slate-300 text-xs font-semibold uppercase tracking-wider">
                                        <th class="py-3 px-4 w-12 text-center">No</th>
                                        <th class="py-3 px-4 min-w-[200px]">Produk</th>
                                        <th class="py-3 px-4 min-w-[180px]">Harga Modal (Lama ➔ Baru)</th>
                                        <th class="py-3 px-4 min-w-[180px]">Harga Jual (Lama ➔ Baru)</th>
                                        <th class="py-3 px-4 min-w-[130px]">Selisih Margin</th>
                                        <th class="py-3 px-4 min-w-[140px]">Batch / Admin</th>
                                        <th class="py-3 px-4 min-w-[130px]">Waktu</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-sm">
                                    <?php if (empty($items_list)): ?>
                                        <tr>
                                            <td colspan="7" class="py-12 text-center text-slate-400">
                                                <span class="material-icons-round text-4xl block mb-2">find_in_page</span>
                                                Tidak ada riwayat perubahan produk yang sesuai kriteria.
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php $no = $offset + 1; foreach ($items_list as $item): 
                                            $old_cost = floatval($item['old_cost_price']);
                                            $new_cost = floatval($item['new_cost_price']);
                                            $cost_diff = $new_cost - $old_cost;

                                            $old_sell = floatval($item['old_selling_price']);
                                            $new_sell = floatval($item['new_selling_price']);
                                            $sell_diff = $new_sell - $old_sell;

                                            $old_margin = $old_sell - $old_cost;
                                            $new_margin = $new_sell - $new_cost;
                                            $margin_diff = $new_margin - $old_margin;
                                        ?>
                                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40 transition-colors">
                                                <td class="py-3 px-4 text-center text-slate-400 font-mono text-xs"><?= $no++ ?></td>
                                                <td class="py-3 px-4">
                                                    <div class="font-medium text-slate-900 dark:text-white">
                                                        <?= htmlspecialchars($item['name']) ?>
                                                    </div>
                                                    <div class="text-xs text-slate-400">
                                                        <?= htmlspecialchars($item['category_name'] ?? 'Umum') ?> (<?= htmlspecialchars($item['unit'] ?? 'kg') ?>)
                                                    </div>
                                                </td>
                                                <!-- Modal -->
                                                <td class="py-3 px-4 font-mono text-xs">
                                                    <div class="flex items-center gap-1.5">
                                                        <span class="text-slate-400 line-through">Rp <?= number_format($old_cost, 0, ',', '.') ?></span>
                                                        <span class="text-slate-400">➔</span>
                                                        <span class="font-semibold text-slate-800 dark:text-slate-100">Rp <?= number_format($new_cost, 0, ',', '.') ?></span>
                                                    </div>
                                                    <?php if ($cost_diff != 0): ?>
                                                        <span class="text-[10px] font-bold <?= $cost_diff > 0 ? 'text-red-500' : 'text-emerald-600' ?>">
                                                            <?= $cost_diff > 0 ? '▲ +' : '▼ -' ?>Rp <?= number_format(abs($cost_diff), 0, ',', '.') ?>
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="text-[10px] text-slate-400">Tetap</span>
                                                    <?php endif; ?>
                                                </td>
                                                <!-- Jual -->
                                                <td class="py-3 px-4 font-mono text-xs">
                                                    <div class="flex items-center gap-1.5">
                                                        <span class="text-slate-400 line-through">Rp <?= number_format($old_sell, 0, ',', '.') ?></span>
                                                        <span class="text-slate-400">➔</span>
                                                        <span class="font-semibold text-slate-800 dark:text-slate-100">Rp <?= number_format($new_sell, 0, ',', '.') ?></span>
                                                    </div>
                                                    <?php if ($sell_diff != 0): ?>
                                                        <span class="text-[10px] font-bold <?= $sell_diff > 0 ? 'text-emerald-600' : 'text-red-500' ?>">
                                                            <?= $sell_diff > 0 ? '▲ +' : '▼ -' ?>Rp <?= number_format(abs($sell_diff), 0, ',', '.') ?>
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="text-[10px] text-slate-400">Tetap</span>
                                                    <?php endif; ?>
                                                </td>
                                                <!-- Margin -->
                                                <td class="py-3 px-4 font-mono text-xs">
                                                    <div class="font-semibold text-slate-800 dark:text-slate-200">
                                                        Rp <?= number_format($new_margin, 0, ',', '.') ?>
                                                    </div>
                                                    <span class="text-[10px] <?= $margin_diff >= 0 ? 'text-emerald-600' : 'text-red-500' ?>">
                                                        <?= $margin_diff >= 0 ? '+' : '' ?>Rp <?= number_format($margin_diff, 0, ',', '.') ?>
                                                    </span>
                                                </td>
                                                <!-- Batch -->
                                                <td class="py-3 px-4 text-xs">
                                                    <div class="font-mono font-medium text-primary dark:text-blue-400 truncate max-w-[130px]">
                                                        <?= htmlspecialchars($item['batch_code']) ?>
                                                    </div>
                                                    <div class="text-slate-400 text-[11px] truncate">
                                                        <?= htmlspecialchars($item['admin_name']) ?>
                                                    </div>
                                                </td>
                                                <!-- Waktu -->
                                                <td class="py-3 px-4 text-xs text-slate-500">
                                                    <div><?= date('d M Y', strtotime($item['created_at'])) ?></div>
                                                    <div class="text-slate-400 text-[11px]"><?= date('H:i', strtotime($item['created_at'])) ?></div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Pagination -->
                        <?php if ($total_pages > 1): ?>
                            <div class="p-4 border-t border-slate-200 dark:border-slate-800 flex items-center justify-between text-xs text-slate-500">
                                <div>Halaman <?= $page ?> dari <?= $total_pages ?> (Total <?= $total_records ?> riwayat)</div>
                                <div class="flex items-center gap-1">
                                    <?php if ($page > 1): ?>
                                        <a href="?tab=items&page=<?= $page - 1 ?>&search=<?= urlencode($i_search) ?>&category=<?= $i_category ?>&date_from=<?= urlencode($i_date_from) ?>&date_to=<?= urlencode($i_date_to) ?>&admin=<?= urlencode($i_admin) ?>" class="px-2.5 py-1.5 rounded-md border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800">Sebelumnya</a>
                                    <?php endif; ?>
                                    <?php if ($page < $total_pages): ?>
                                        <a href="?tab=items&page=<?= $page + 1 ?>&search=<?= urlencode($i_search) ?>&category=<?= $i_category ?>&date_from=<?= urlencode($i_date_from) ?>&date_to=<?= urlencode($i_date_to) ?>&admin=<?= urlencode($i_admin) ?>" class="px-2.5 py-1.5 rounded-md border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800">Berikutnya</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                    </div>
                <?php endif; ?>

            </div>
        </div>
    </main>

    <!-- Modal Detail Batch -->
    <div id="batch-detail-modal" class="fixed inset-0 z-[9999] hidden" aria-labelledby="modal-batch-code" role="dialog" aria-modal="true">
        <!-- Backdrop Overlay -->
        <div id="batch-detail-backdrop" onclick="closeBatchDetail()" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm transition-opacity duration-300 ease-out opacity-0"></div>

        <!-- Dialog Container -->
        <div class="fixed inset-0 z-10 w-screen overflow-y-auto">
            <div class="flex min-h-full items-center justify-center p-3 sm:p-6 text-center">
                <!-- Modal Panel -->
                <div id="batch-detail-panel" class="relative transform rounded-2xl bg-white dark:bg-slate-900 text-left shadow-2xl border border-slate-200 dark:border-slate-800 transition-all duration-300 ease-out opacity-0 scale-95 translate-y-3 sm:translate-y-0 max-w-3xl w-full flex flex-col max-h-[85vh] overflow-hidden my-auto">
                    <div class="p-5 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between bg-slate-50 dark:bg-slate-850 shrink-0">
                        <div>
                            <h3 class="font-bold text-lg text-slate-900 dark:text-white flex items-center gap-2">
                                <span class="material-icons-round text-primary text-xl">folder_open</span>
                                Detail Batch: <span id="modal-batch-code" class="text-primary font-mono font-bold"></span>
                            </h3>
                            <p class="text-xs text-slate-500 mt-0.5" id="modal-batch-info"></p>
                        </div>
                        <button type="button" onclick="closeBatchDetail()" class="text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 p-1 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors">
                            <span class="material-icons-round text-2xl">close</span>
                        </button>
                    </div>
                    <div class="p-5 overflow-y-auto flex-1 min-h-0">
                        <div id="modal-loading" class="py-12 text-center text-slate-400">
                            <span class="material-icons-round text-3xl animate-spin block mb-2">refresh</span>
                            Memuat data produk...
                        </div>
                        <div id="modal-items-container" class="hidden overflow-x-auto">
                            <table class="w-full text-left border-collapse text-xs">
                                <thead>
                                    <tr class="border-b border-slate-200 dark:border-slate-800 bg-slate-100/60 dark:bg-slate-800/40 text-slate-600 dark:text-slate-400 uppercase font-semibold">
                                        <th class="py-2.5 px-3">Produk</th>
                                        <th class="py-2.5 px-3">Modal Lama ➔ Baru</th>
                                        <th class="py-2.5 px-3">Jual Lama ➔ Baru</th>
                                        <th class="py-2.5 px-3">Margin Baru</th>
                                    </tr>
                                </thead>
                                <tbody id="modal-items-tbody" class="divide-y divide-slate-100 dark:divide-slate-800 font-mono">
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="p-4 border-t border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-850 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 sm:gap-3 shrink-0">
                        <button type="button" id="modal-btn-wa" class="w-full sm:w-auto px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold flex items-center justify-center gap-1.5 transition-colors shadow-sm">
                            <span class="material-icons-round text-base">share</span>
                            Generate Broadcast WhatsApp Batch Ini
                        </button>
                        <button type="button" onclick="closeBatchDetail()" class="w-full sm:w-auto px-4 py-2 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 text-xs font-medium hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors text-center">
                            Tutup
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal WhatsApp Broadcast (Batch Specific) -->
    <div id="batch-broadcast-modal" class="fixed inset-0 z-[9999] hidden" aria-labelledby="modal-broadcast-batch-title" role="dialog" aria-modal="true">
        <!-- Backdrop Overlay -->
        <div id="batch-broadcast-backdrop" onclick="closeBroadcastModal()" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm transition-opacity duration-300 ease-out opacity-0"></div>

        <!-- Dialog Container -->
        <div class="fixed inset-0 z-10 w-screen overflow-y-auto">
            <div class="flex min-h-full items-center justify-center p-3 sm:p-6 text-center">
                <!-- Modal Panel -->
                <div id="batch-broadcast-panel" class="relative transform rounded-2xl bg-white dark:bg-slate-900 text-left shadow-2xl border border-slate-200 dark:border-slate-800 transition-all duration-300 ease-out opacity-0 scale-95 translate-y-3 sm:translate-y-0 max-w-2xl w-full flex flex-col max-h-[85vh] overflow-hidden my-auto">
                    <div class="p-4 sm:p-5 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between bg-emerald-600 text-white shrink-0">
                        <div class="flex items-center gap-2">
                            <span class="material-icons-round text-2xl">send_to_mobile</span>
                            <h3 id="modal-broadcast-batch-title" class="font-bold text-base sm:text-lg">Broadcast WhatsApp Batch</h3>
                        </div>
                        <button type="button" onclick="closeBroadcastModal()" class="text-white/80 hover:text-white p-1 rounded-lg hover:bg-white/10 transition-colors">
                            <span class="material-icons-round text-2xl">close</span>
                        </button>
                    </div>
                    <div class="p-4 sm:p-5 overflow-y-auto space-y-4 text-sm flex-1 min-h-0">
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-slate-300 mb-1">
                                Format Pesan
                            </label>
                            <select id="bbc-format" onchange="renderBatchBroadcast()" class="w-full text-sm border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 rounded-lg text-slate-700 dark:text-slate-200 focus:ring-emerald-500 focus:border-emerald-500">
                                <option value="category">Format Kategori (Emoji Kategori)</option>
                                <option value="detail">Format Detail</option>
                                <option value="compact">Format Ringkas</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-slate-300 mb-1">
                                Preview WhatsApp
                            </label>
                            <div class="p-3 sm:p-4 rounded-xl bg-[#efeae2] dark:bg-slate-950 border border-slate-200 dark:border-slate-800">
                                <div class="bg-white dark:bg-[#1f2c34] p-3.5 rounded-lg shadow-sm text-slate-800 dark:text-slate-100 font-mono text-xs leading-relaxed max-h-52 overflow-y-auto whitespace-pre-wrap select-all" id="bbc-preview">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="p-4 border-t border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-850 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 sm:gap-3 shrink-0">
                        <span id="bbc-feedback" class="text-xs font-semibold text-emerald-600 hidden">Tersalin ke Clipboard!</span>
                        <div class="flex items-center gap-2 w-full sm:w-auto justify-end ml-auto">
                            <button type="button" onclick="closeBroadcastModal()" class="flex-1 sm:flex-none px-4 py-2 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 text-xs font-medium hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors text-center">Tutup</button>
                            <button type="button" onclick="copyBatchBroadcast()" class="flex-1 sm:flex-none px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold transition-colors flex items-center justify-center gap-1.5 shadow-sm shadow-emerald-500/30">
                                <span class="material-icons-round text-sm">content_copy</span>
                                Copy Pesan
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        const idrFormatter = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });
        let currentBatchData = null;
        let currentBatchItems = [];
        let broadcastTextRaw = '';

        function showBatchDetail(batchId, batchCode) {
            const modal = document.getElementById('batch-detail-modal');
            const backdrop = document.getElementById('batch-detail-backdrop');
            const panel = document.getElementById('batch-detail-panel');

            document.getElementById('modal-batch-code').textContent = batchCode;
            document.getElementById('modal-loading').classList.remove('hidden');
            document.getElementById('modal-items-container').classList.add('hidden');

            if (modal) {
                modal.classList.remove('hidden');
                document.body.classList.add('overflow-hidden');

                requestAnimationFrame(() => {
                    requestAnimationFrame(() => {
                        if (backdrop) {
                            backdrop.classList.remove('opacity-0');
                            backdrop.classList.add('opacity-100');
                        }
                        if (panel) {
                            panel.classList.remove('opacity-0', 'scale-95', 'translate-y-3', 'sm:translate-y-0');
                            panel.classList.add('opacity-100', 'scale-100', 'translate-y-0');
                        }
                    });
                });
            }

            fetch(`?ajax=batch_items&batch_id=${batchId}`)
                .then(res => res.json())
                .then(data => {
                    document.getElementById('modal-loading').classList.add('hidden');
                    if (data.success) {
                        currentBatchData = data.batch;
                        currentBatchItems = data.items;

                        document.getElementById('modal-batch-info').textContent = `Dibuat pada ${data.batch.created_at} oleh ${data.batch.admin_name} (${data.batch.total_products} produk diubah)`;
                        document.getElementById('modal-btn-wa').onclick = () => generateBatchBroadcast(batchId);

                        const tbody = document.getElementById('modal-items-tbody');
                        tbody.innerHTML = '';

                        data.items.forEach(item => {
                            const oldC = parseFloat(item.old_cost_price);
                            const newC = parseFloat(item.new_cost_price);
                            const oldS = parseFloat(item.old_selling_price);
                            const newS = parseFloat(item.new_selling_price);
                            const margin = newS - newC;
                            const marginPct = newC > 0 ? ((margin / newC) * 100).toFixed(1) : 0;

                            const tr = document.createElement('tr');
                            tr.className = 'hover:bg-slate-50 dark:hover:bg-slate-800/40';
                            tr.innerHTML = `
                                <td class="py-2.5 px-3">
                                    <div class="font-sans font-medium text-slate-900 dark:text-white">${item.name}</div>
                                    <div class="text-[10px] text-slate-400 font-sans">${item.category_name || 'Umum'} / ${item.unit}</div>
                                </td>
                                <td class="py-2.5 px-3">
                                    <span class="text-slate-400 line-through">Rp ${idrFormatter.format(oldC)}</span> ➔ 
                                    <span class="font-bold text-slate-800 dark:text-slate-100">Rp ${idrFormatter.format(newC)}</span>
                                </td>
                                <td class="py-2.5 px-3">
                                    <span class="text-slate-400 line-through">Rp ${idrFormatter.format(oldS)}</span> ➔ 
                                    <span class="font-bold text-slate-800 dark:text-slate-100">Rp ${idrFormatter.format(newS)}</span>
                                </td>
                                <td class="py-2.5 px-3">
                                    <span class="font-bold text-slate-800 dark:text-slate-100">Rp ${idrFormatter.format(margin)}</span>
                                    <span class="text-[10px] text-emerald-600 block">(${marginPct}%)</span>
                                </td>
                            `;
                            tbody.appendChild(tr);
                        });

                        document.getElementById('modal-items-container').classList.remove('hidden');
                    } else {
                        Toast.error(data.message || 'Gagal memuat detail batch.', 'Gagal memuat batch');
                    }
                })
                .catch(err => {
                    document.getElementById('modal-loading').classList.add('hidden');
                    Toast.error('Terjadi kesalahan jaringan. Periksa koneksi lalu coba lagi.', 'Gagal memuat');
                });
        }

        function closeBatchDetail() {
            const modal = document.getElementById('batch-detail-modal');
            const backdrop = document.getElementById('batch-detail-backdrop');
            const panel = document.getElementById('batch-detail-panel');
            if (!modal || modal.classList.contains('hidden')) return;

            if (backdrop) {
                backdrop.classList.remove('opacity-100');
                backdrop.classList.add('opacity-0');
            }
            if (panel) {
                panel.classList.remove('opacity-100', 'scale-100');
                panel.classList.add('opacity-0', 'scale-95', 'translate-y-3', 'sm:translate-y-0');
            }

            setTimeout(() => {
                modal.classList.add('hidden');
                const otherModal = document.getElementById('batch-broadcast-modal');
                if (!otherModal || otherModal.classList.contains('hidden')) {
                    document.body.classList.remove('overflow-hidden');
                }
            }, 250);
        }

        function generateBatchBroadcast(batchId) {
            closeBatchDetail();
            // Fetch items if not already loaded
            if (currentBatchData && currentBatchData.id == batchId && currentBatchItems.length > 0) {
                setTimeout(() => openBatchBroadcastModal(), 200);
            } else {
                fetch(`?ajax=batch_items&batch_id=${batchId}`)
                    .then(res => res.json())
                    .then(data => {
                        if (data.success) {
                            currentBatchData = data.batch;
                            currentBatchItems = data.items;
                            setTimeout(() => openBatchBroadcastModal(), 200);
                        } else {
                            Toast.warning('Batch belum dapat dimuat. Coba lagi.', 'Gagal memuat batch');
                        }
                    });
            }
        }

        function openBatchBroadcastModal() {
            const modal = document.getElementById('batch-broadcast-modal');
            const backdrop = document.getElementById('batch-broadcast-backdrop');
            const panel = document.getElementById('batch-broadcast-panel');
            if (!modal) return;

            modal.classList.remove('hidden');
            document.body.classList.add('overflow-hidden');
            renderBatchBroadcast();

            requestAnimationFrame(() => {
                requestAnimationFrame(() => {
                    if (backdrop) {
                        backdrop.classList.remove('opacity-0');
                        backdrop.classList.add('opacity-100');
                    }
                    if (panel) {
                        panel.classList.remove('opacity-0', 'scale-95', 'translate-y-3', 'sm:translate-y-0');
                        panel.classList.add('opacity-100', 'scale-100', 'translate-y-0');
                    }
                });
            });
        }

        function closeBroadcastModal() {
            const modal = document.getElementById('batch-broadcast-modal');
            const backdrop = document.getElementById('batch-broadcast-backdrop');
            const panel = document.getElementById('batch-broadcast-panel');
            if (!modal || modal.classList.contains('hidden')) return;

            if (backdrop) {
                backdrop.classList.remove('opacity-100');
                backdrop.classList.add('opacity-0');
            }
            if (panel) {
                panel.classList.remove('opacity-100', 'scale-100');
                panel.classList.add('opacity-0', 'scale-95', 'translate-y-3', 'sm:translate-y-0');
            }

            setTimeout(() => {
                modal.classList.add('hidden');
                const otherModal = document.getElementById('batch-detail-modal');
                if (!otherModal || otherModal.classList.contains('hidden')) {
                    document.body.classList.remove('overflow-hidden');
                }
            }, 250);
        }

        // Close on Escape key
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeBatchDetail();
                closeBroadcastModal();
            }
        });

        function getCategoryInfo(catName) {
            const lower = (catName || '').toLowerCase();
            if (lower.includes('ayam') || lower.includes('unggas')) {
                return { emoji: '🍗', title: 'AYAM SEGAR' };
            }
            if (lower.includes('ikan')) {
                return { emoji: '🐟', title: 'IKAN AIR TAWAR & LAUT' };
            }
            if (lower.includes('seafood') || lower.includes('udang') || lower.includes('cumi') || lower.includes('gurita') || lower.includes('laut')) {
                return { emoji: '🦐', title: 'SEAFOOD PILIHAN' };
            }
            if (lower.includes('frozen') || lower.includes('beku')) {
                return { emoji: '❄️', title: 'FROZEN FOOD FAVORIT' };
            }
            if (lower.includes('daging') || lower.includes('sapi') || lower.includes('kambing')) {
                return { emoji: '🥩', title: 'DAGING SAPI & KAMBING' };
            }
            if (lower.includes('sayur') || lower.includes('bumbu')) {
                return { emoji: '🥬', title: 'SAYUR & BUMBU SEGAR' };
            }
            if (lower.includes('buah')) {
                return { emoji: '🍎', title: 'BUAH SEGAR' };
            }
            if (lower.includes('telur')) {
                return { emoji: '🥚', title: 'TELUR PILIHAN' };
            }
            if (lower.includes('paket') || lower.includes('promo')) {
                return { emoji: '🎁', title: 'PAKET SPESIAL' };
            }
            return { emoji: '📦', title: (catName || 'LAINNYA').toUpperCase() };
        }

        function formatUnitSuffix(unit) {
            if (!unit) return '';
            const u = unit.trim().toLowerCase();
            if (u === 'pcs' || u === 'pack' || u === 'box' || u === 'porsi') {
                return '';
            }
            if (u.startsWith('/')) {
                return u;
            }
            return `/${unit.trim()}`;
        }

        function renderBatchBroadcast() {
            if (!currentBatchItems || currentBatchItems.length === 0) return;
            const format = document.getElementById('bbc-format').value;
            const batchDate = currentBatchData?.created_at ? new Date(currentBatchData.created_at) : new Date();
            const todayFormatted = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }).format(batchDate);

            let msg = `*HARGA UPDATE PRODUK LAPAK BANGSAWAN (LaBa)*\n📅 ${todayFormatted}\n\n`;

            if (format === 'category') {
                const groups = {};
                currentBatchItems.forEach(item => {
                    const cname = item.category_name || 'Lainnya';
                    if (!groups[cname]) groups[cname] = [];
                    groups[cname].push(item);
                });

                for (const cname in groups) {
                    const catInfo = getCategoryInfo(cname);
                    msg += `${catInfo.emoji} ${catInfo.title}\n`;
                    groups[cname].forEach(item => {
                        const prc = idrFormatter.format(item.new_selling_price);
                        const unit = formatUnitSuffix(item.unit);
                        msg += `✅ ${item.name} — Rp${prc}${unit}\n`;
                    });
                    msg += `\n`;
                }
            } else if (format === 'detail') {
                currentBatchItems.forEach(item => {
                    const prc = idrFormatter.format(item.new_selling_price);
                    const unit = formatUnitSuffix(item.unit);
                    msg += `✅ ${item.name} — Rp${prc}${unit}\n`;
                });
                msg += `\n`;
            } else {
                currentBatchItems.forEach(item => {
                    const prc = idrFormatter.format(item.new_selling_price);
                    const unit = formatUnitSuffix(item.unit);
                    msg += `✅ ${item.name} — Rp${prc}${unit}\n`;
                });
                msg += `\n`;
            }

            // Append Standard Lapak Bangsawan Footer
            msg += `✨ Pilih Menunya\n`;
            msg += `🛒 Order Barangnya\n`;
            msg += `🚚 Kami Siap Proses & Kirim!\n\n`;
            msg += `📲 Hubungi / WhatsApp Lapak Bangsawan:\nhttps://wa.me/62859110022099\n`;
            msg += `📍 *Maps Lapak Bangsawan:*\nhttps://maps.app.goo.gl/kmEC6A7c4PRm279x7\n\n`;
            msg += `📢 Jangan Ketinggalan Info Harga Terbaru!\n`;
            msg += `📲 *Ikuti Saluran Lapak Bangsawan:*\nhttps://whatsapp.com/channel/0029VbCi7htKrWQtftyJxQ3e\n`;
            msg += `👥 *Gabung Group Lapak Bangsawan:*\nhttps://chat.whatsapp.com/FkznV5TH45QIndTRcbFhVf?s=cl&p=a&ilr=1\n`;
            msg += `🌐 *Website Lapak Bangsawan:*\nhttps://lapakbangsawan.com\n`;
            msg += `📘 *Facebook Lapak Bangsawan:*\nhttps://www.facebook.com/share/19GAzbBWwE/\n\n`;
            msg += `📸 *Instagram Lapak Bangsawan:*\nhttps://www.instagram.com/bangsawanlapak?igsi=MTMydGc1ZHUzMjZzcA==\n\n`;
            msg += `👑 *LAPAK BANGSAWAN* (LaBa)\n`;
            msg += `✨ Produk Mewah • Harga Murah ✨`;

            broadcastTextRaw = msg;
            document.getElementById('bbc-preview').textContent = msg;
        }

        function copyBatchBroadcast() {
            if (!broadcastTextRaw) return;
            navigator.clipboard.writeText(broadcastTextRaw).then(() => {
                const fb = document.getElementById('bbc-feedback');
                if (fb) {
                    fb.classList.remove('hidden');
                    setTimeout(() => fb.classList.add('hidden'), 3000);
                }
            });
        }

        function sendBatchWA() {
            if (!broadcastTextRaw) return;
            window.open(`https://api.whatsapp.com/send?text=${encodeURIComponent(broadcastTextRaw)}`, '_blank');
        }
    </script>
</body>

</html>
