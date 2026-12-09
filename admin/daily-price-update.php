<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require(ROOT_PATH . "includes/admin/notification_logic.php");

// CSRF: tolak POST tanpa token yang valid (tanpa memproses data).
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !csrf_valid(csrf_request_token())) {
    $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
    $_SESSION['status_type'] = "error";
    header("Location: daily-price-update");
    exit();
}

// Handle POST: Bulk Price Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_all_prices'])) {
    $items = isset($_POST['items']) && is_array($_POST['items']) ? $_POST['items'] : [];
    $notes = isset($_POST['batch_notes']) ? trim($_POST['batch_notes']) : '';
    
    // Fetch current prices of all active products for comparison
    $curr_products = [];
    $p_res = $conn->query("SELECT id, name, buy_price, price FROM products WHERE status = 'active'");
    if ($p_res) {
        while ($row = $p_res->fetch_assoc()) {
            $curr_products[$row['id']] = $row;
        }
    }

    $changed_items = [];
    foreach ($items as $pid => $data) {
        $pid = intval($pid);
        if (!isset($curr_products[$pid])) continue;

        $curr_buy = floatval($curr_products[$pid]['buy_price']);
        $curr_sell = floatval($curr_products[$pid]['price']);

        $raw_new_buy = isset($data['new_buy_price']) ? trim($data['new_buy_price']) : '';
        $raw_new_sell = isset($data['new_sell_price']) ? trim($data['new_sell_price']) : '';

        // Clean values
        $clean_new_buy = $raw_new_buy !== '' ? floatval(preg_replace('/[^0-9]/', '', $raw_new_buy)) : $curr_buy;
        $clean_new_sell = $raw_new_sell !== '' ? floatval(preg_replace('/[^0-9]/', '', $raw_new_sell)) : $curr_sell;

        // Check if either changed
        $is_buy_changed = ($raw_new_buy !== '' && $clean_new_buy != $curr_buy);
        $is_sell_changed = ($raw_new_sell !== '' && $clean_new_sell != $curr_sell);

        if ($is_buy_changed || $is_sell_changed) {
            $changed_items[] = [
                'product_id' => $pid,
                'name' => $curr_products[$pid]['name'],
                'old_cost_price' => $curr_buy,
                'new_cost_price' => $clean_new_buy,
                'old_selling_price' => $curr_sell,
                'new_selling_price' => $clean_new_sell
            ];
        }
    }

    if (empty($changed_items)) {
        $_SESSION['status_msg'] = "Tidak ada harga yang diubah. Silakan isi harga baru sebelum menyimpan.";
        $_SESSION['status_type'] = "warning";
        header("Location: " . BASE_URL . "admin/daily-price-update");
        exit();
    }

    // Generate batch code: PRICE-YYYYMMDD-XXX
    $today_str = date('Ymd');
    $b_count_res = $conn->query("SELECT COUNT(*) as c FROM price_update_batches WHERE DATE(created_at) = CURDATE()");
    $b_count = ($b_count_res && $row = $b_count_res->fetch_assoc()) ? intval($row['c']) : 0;
    $batch_seq = $b_count + 1;
    $batch_code = "PRICE-" . $today_str . "-" . str_pad($batch_seq, 3, "0", STR_PAD_LEFT);

    $user_id = $_SESSION['user_id'] ?? 0;
    $admin_name = $_SESSION['username'] ?? 'Administrator';
    // Get full name if available
    if ($user_id > 0) {
        $u_res = $conn->query("SELECT full_name FROM users WHERE id = $user_id LIMIT 1");
        if ($u_res && $u_row = $u_res->fetch_assoc()) {
            if (!empty($u_row['full_name'])) {
                $admin_name = $u_row['full_name'];
            }
        }
    }

    // Database Transaction
    $conn->begin_transaction();
    try {
        $total_changed = count($changed_items);
        $stmt_batch = $conn->prepare("INSERT INTO price_update_batches (batch_code, updated_by, admin_name, total_products, notes, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt_batch->bind_param("sisss", $batch_code, $user_id, $admin_name, $total_changed, $notes);
        if (!$stmt_batch->execute()) {
            throw new Exception("Gagal menyimpan batch update: " . $stmt_batch->error);
        }
        $batch_id = $conn->insert_id;

        $stmt_update_prod = $conn->prepare("UPDATE products SET buy_price = ?, price = ? WHERE id = ?");
        $stmt_insert_hist = $conn->prepare("INSERT INTO price_histories (batch_id, product_id, old_cost_price, new_cost_price, old_selling_price, new_selling_price, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");

        foreach ($changed_items as $item) {
            // Update product
            $stmt_update_prod->bind_param("ddi", $item['new_cost_price'], $item['new_selling_price'], $item['product_id']);
            if (!$stmt_update_prod->execute()) {
                throw new Exception("Gagal update produk ID #" . $item['product_id'] . ": " . $stmt_update_prod->error);
            }

            // Insert history
            $stmt_insert_hist->bind_param("iidddd", 
                $batch_id, 
                $item['product_id'], 
                $item['old_cost_price'], 
                $item['new_cost_price'], 
                $item['old_selling_price'], 
                $item['new_selling_price']
            );
            if (!$stmt_insert_hist->execute()) {
                throw new Exception("Gagal menyimpan riwayat harga produk ID #" . $item['product_id'] . ": " . $stmt_insert_hist->error);
            }
        }

        $conn->commit();

        log_activity("BULK_PRICE_UPDATE", "Berhasil memperbarui harga $total_changed produk dengan batch $batch_code");
        $_SESSION['status_msg'] = "Berhasil memperbarui harga $total_changed produk. (Batch: $batch_code)";
        $_SESSION['status_type'] = "success";
        $_SESSION['latest_batch_id'] = $batch_id;
        $_SESSION['latest_batch_code'] = $batch_code;
    } catch (Exception $e) {
        $conn->rollback();
        $_SESSION['status_msg'] = "Terjadi kesalahan saat memperbarui harga: " . $e->getMessage();
        $_SESSION['status_type'] = "error";
    }

    header("Location: " . BASE_URL . "admin/daily-price-update");
    exit();
}

// Stats Queries
// 1. Total Active Products
$res_active = $conn->query("SELECT COUNT(*) as c FROM products WHERE status = 'active'");
$total_active = ($res_active && $r = $res_active->fetch_assoc()) ? intval($r['c']) : 0;

// 2. Total Products Updated Today
$res_today_updated = $conn->query("SELECT COUNT(DISTINCT ph.product_id) as c FROM price_histories ph JOIN price_update_batches pub ON ph.batch_id = pub.id WHERE DATE(pub.created_at) = CURDATE()");
$total_updated_today = ($res_today_updated && $r = $res_today_updated->fetch_assoc()) ? intval($r['c']) : 0;

// 3. Last Batch Update Overall
$res_last_batch = $conn->query("SELECT * FROM price_update_batches ORDER BY created_at DESC LIMIT 1");
$last_batch = ($res_last_batch && $res_last_batch->num_rows > 0) ? $res_last_batch->fetch_assoc() : null;

// 4. Batch Count Today
$res_batches_today = $conn->query("SELECT COUNT(*) as c FROM price_update_batches WHERE DATE(created_at) = CURDATE()");
$batches_today_count = ($res_batches_today && $r = $res_batches_today->fetch_assoc()) ? intval($r['c']) : 0;

// Fetch Categories
$categories = [];
$cat_res = $conn->query("SELECT id, name FROM categories ORDER BY name ASC");
if ($cat_res) {
    while ($crow = $cat_res->fetch_assoc()) {
        $categories[] = $crow;
    }
}

// Fetch Active Products with Category
$products = [];
$prod_query = "
    SELECT p.*, c.name AS category_name,
    (SELECT ph.new_selling_price FROM price_histories ph JOIN price_update_batches pub ON ph.batch_id = pub.id WHERE ph.product_id = p.id AND DATE(pub.created_at) = CURDATE() ORDER BY pub.created_at DESC LIMIT 1) AS updated_today_price
    FROM products p 
    LEFT JOIN categories c ON p.category_id = c.id 
    WHERE p.status = 'active' 
    ORDER BY c.name ASC, p.name ASC
";
$p_res = $conn->query($prod_query);
if ($p_res) {
    while ($prow = $p_res->fetch_assoc()) {
        $products[] = $prow;
    }
}

// Check if we should open broadcast modal automatically
$open_broadcast_after_update = false;
$highlight_batch_id = 0;
if (isset($_SESSION['latest_batch_id'])) {
    $highlight_batch_id = intval($_SESSION['latest_batch_id']);
    $open_broadcast_after_update = true;
    unset($_SESSION['latest_batch_id']);
}
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Quick Update Harga Harian - Lapak Bangsawan</title>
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
    <style>
        .table-input:focus {
            outline: none;
            box-shadow: 0 0 0 2px rgba(13, 89, 242, 0.25);
            border-color: #0d59f2;
        }
        .row-changed {
            background-color: rgba(13, 89, 242, 0.05) !important;
            border-left: 4px solid #0d59f2;
        }
        .dark .row-changed {
            background-color: rgba(13, 89, 242, 0.15) !important;
            border-left: 4px solid #3b82f6;
        }
        .sticky-prod-col {
            position: sticky;
            left: 0;
            z-index: 10;
            background-color: #ffffff;
        }
        .dark .sticky-prod-col {
            background-color: #1e293b;
        }
        .product-row:hover .sticky-prod-col {
            background-color: #f8fafc !important;
        }
        .dark .product-row:hover .sticky-prod-col {
            background-color: #243248 !important;
        }
        .row-changed .sticky-prod-col {
            background-color: #eff6ff !important;
        }
        .dark .row-changed .sticky-prod-col {
            background-color: #1e293b !important;
        }
    </style>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display antialiased flex h-screen overflow-hidden">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>

    <main class="flex-1 flex flex-col h-full relative overflow-hidden">
        <?php 
        $page_title = "Update Harga Harian";
        include ROOT_PATH . "includes/admin/header.php"; 
        ?>

        <div class="flex-1 overflow-y-auto p-4 md:p-6 lg:p-8 scroll-smooth">
            <div class="max-w-full mx-auto space-y-6">

                <!-- Alert Messages -->
                <?php if (isset($_SESSION['status_msg'])): ?>
                    <?php 
                    $st_type = $_SESSION['status_type'] ?? 'info';
                    $bg_color = ($st_type === 'success') ? 'bg-emerald-50 dark:bg-emerald-950/40 border-emerald-200 dark:border-emerald-800 text-emerald-800 dark:text-emerald-300' : 
                               (($st_type === 'warning') ? 'bg-amber-50 dark:bg-amber-950/40 border-amber-200 dark:border-amber-800 text-amber-800 dark:text-amber-300' : 
                               'bg-red-50 dark:bg-red-950/40 border-red-200 dark:border-red-800 text-red-800 dark:text-red-300');
                    $icon_name = ($st_type === 'success') ? 'check_circle' : (($st_type === 'warning') ? 'warning' : 'error');
                    ?>
                    <div class="flex items-center justify-between p-4 rounded-xl border <?= $bg_color ?> shadow-sm animate-fade-in">
                        <div class="flex items-center gap-3">
                            <span class="material-icons-round text-2xl"><?= $icon_name ?></span>
                            <div>
                                <p class="text-sm font-semibold"><?= htmlspecialchars($_SESSION['status_msg']) ?></p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            <?php if ($st_type === 'success' && isset($_SESSION['latest_batch_code'])): ?>
                                <button onclick="openBroadcastModal('batch', <?= $highlight_batch_id ?>)" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold flex items-center gap-1.5 transition-colors shadow-sm">
                                    <span class="material-icons-round text-sm">share</span>
                                    Broadcast WhatsApp
                                </button>
                            <?php endif; ?>
                            <button onclick="this.parentElement.parentElement.remove()" class="text-slate-400 hover:text-slate-600 dark:hover:text-slate-200">
                                <span class="material-icons-round text-lg">close</span>
                            </button>
                        </div>
                    </div>
                    <?php 
                    unset($_SESSION['status_msg']);
                    unset($_SESSION['status_type']);
                    unset($_SESSION['latest_batch_code']);
                    ?>
                <?php endif; ?>

                <!-- Top Header Title & Quick Actions -->
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="p-2 rounded-lg bg-primary/10 text-primary">
                                <span class="material-icons-round text-2xl">price_change</span>
                            </span>
                            <div>
                                <h1 class="text-2xl font-bold text-slate-900 dark:text-white">Quick Update Harga Harian</h1>
                                <p class="text-sm text-slate-500 dark:text-slate-400">Pembaruan cepat harga modal & harga jual pasar untuk seluruh produk aktif.</p>
                            </div>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2.5">
                        <a href="<?= BASE_URL ?>admin/price-history" class="px-3.5 py-2 rounded-lg bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 text-sm font-medium flex items-center gap-1.5 transition-colors shadow-sm">
                            <span class="material-icons-round text-lg text-slate-400">history</span>
                            Riwayat Update
                        </a>
                        <button type="button" onclick="openBroadcastModal()" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm font-medium transition-colors shadow-sm flex items-center gap-2">
                            <span class="material-icons-round text-lg">send_to_mobile</span>
                            Generate Broadcast WA
                        </button>
                    </div>
                </div>

                <!-- Section 8: Dashboard Ringkasan / Summary Metrics Cards -->
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <!-- Total Produk Aktif -->
                    <div class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm relative overflow-hidden">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">Total Produk Aktif</p>
                                <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-1"><?= number_format($total_active) ?></h3>
                                <p class="text-xs text-slate-400 mt-0.5">Produk siap dijual</p>
                            </div>
                            <div class="w-12 h-12 rounded-xl bg-blue-50 dark:bg-blue-900/30 flex items-center justify-center text-primary">
                                <span class="material-icons-round text-2xl">inventory_2</span>
                            </div>
                        </div>
                    </div>

                    <!-- Produk Diupdate Hari Ini -->
                    <div class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm relative overflow-hidden">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">Diupdate Hari Ini</p>
                                <div class="flex items-baseline gap-2 mt-1">
                                    <h3 class="text-2xl font-bold <?= $total_updated_today > 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400' ?>">
                                        <?= number_format($total_updated_today) ?>
                                    </h3>
                                    <span class="text-xs text-slate-400">/ <?= $total_active ?> produk</span>
                                </div>
                                <p class="text-xs text-slate-400 mt-0.5"><?= $batches_today_count ?> batch update hari ini</p>
                            </div>
                            <div class="w-12 h-12 rounded-xl <?= $total_updated_today > 0 ? 'bg-emerald-50 dark:bg-emerald-900/30 text-emerald-600' : 'bg-amber-50 dark:bg-amber-900/30 text-amber-600' ?> flex items-center justify-center">
                                <span class="material-icons-round text-2xl"><?= $total_updated_today > 0 ? 'check_circle' : 'pending_actions' ?></span>
                            </div>
                        </div>
                    </div>

                    <!-- Update Terakhir -->
                    <div class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm relative overflow-hidden">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">Update Terakhir</p>
                                <h3 class="text-lg font-bold text-slate-900 dark:text-white mt-1 truncate">
                                    <?php 
                                    if ($last_batch) {
                                        $b_time = strtotime($last_batch['created_at']);
                                        if (date('Y-m-d', $b_time) === date('Y-m-d')) {
                                            echo "Hari Ini, " . date('H:i', $b_time);
                                        } else {
                                            echo date('d M Y, H:i', $b_time);
                                        }
                                    } else {
                                        echo "Belum ada";
                                    }
                                    ?>
                                </h3>
                                <p class="text-xs text-slate-400 mt-0.5 truncate">
                                    <?= $last_batch ? htmlspecialchars($last_batch['batch_code']) : 'Belum pernah update' ?>
                                </p>
                            </div>
                            <div class="w-12 h-12 rounded-xl bg-purple-50 dark:bg-purple-900/30 flex items-center justify-center text-purple-600">
                                <span class="material-icons-round text-2xl">schedule</span>
                            </div>
                        </div>
                    </div>

                    <!-- Admin Terakhir -->
                    <div class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm relative overflow-hidden">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">Admin Terakhir</p>
                                <h3 class="text-lg font-bold text-slate-900 dark:text-white mt-1 truncate">
                                    <?= $last_batch ? htmlspecialchars($last_batch['admin_name']) : '-' ?>
                                </h3>
                                <p class="text-xs text-slate-400 mt-0.5">
                                    <?= $last_batch ? $last_batch['total_products'] . " produk diubah" : 'Menunggu update' ?>
                                </p>
                            </div>
                            <div class="w-12 h-12 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center text-slate-600 dark:text-slate-300">
                                <span class="material-icons-round text-2xl">person</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Main Form for Bulk Update -->
                <form id="bulk-price-form" method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <input type="hidden" name="save_all_prices" value="1">

                    <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                        
                        <!-- Filter and Search Toolbar -->
                        <div class="p-4 border-b border-slate-200 dark:border-slate-800 flex flex-col md:flex-row md:items-center justify-between gap-3 bg-slate-50/50 dark:bg-slate-850/50">
                            <div class="flex flex-wrap items-center gap-3 flex-1">
                                <!-- Search -->
                                <div class="relative w-full sm:w-64">
                                    <span class="material-icons-round absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-lg">search</span>
                                    <input type="text" id="filter-search" placeholder="Cari nama produk / SKU..." class="w-full pl-9 pr-3 py-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-900 dark:text-white placeholder-slate-400 focus:ring-2 focus:ring-primary/50 transition-all">
                                </div>

                                <!-- Category Filter -->
                                <div class="w-full sm:w-48">
                                    <select id="filter-category" class="w-full py-2 px-3 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-700 dark:text-slate-200 focus:ring-2 focus:ring-primary/50">
                                        <option value="">Semua Kategori</option>
                                        <?php foreach ($categories as $cat): ?>
                                            <option value="<?= htmlspecialchars($cat['name']) ?>"><?= htmlspecialchars($cat['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <!-- Filter only changed -->
                                <label class="inline-flex items-center gap-2 cursor-pointer text-xs font-medium text-slate-600 dark:text-slate-300 select-none">
                                    <input type="checkbox" id="filter-changed-only" class="rounded border-slate-300 dark:border-slate-700 text-primary focus:ring-primary/50">
                                    Hanya yang Diubah
                                </label>
                            </div>

                            <!-- Form Action Bar -->
                            <div class="flex flex-wrap items-center justify-between sm:justify-end gap-2.5 sm:gap-3 w-full md:w-auto">
                                <div id="changed-counter-badge" class="hidden px-2.5 py-1 bg-primary/10 text-primary rounded-full text-xs font-semibold flex items-center gap-1.5 animate-pulse">
                                    <span class="w-2 h-2 rounded-full bg-primary"></span>
                                    <span id="changed-count-text">0</span> produk diubah
                                </div>

                                <div class="flex items-center gap-2 ml-auto sm:ml-0">
                                    <button type="button" onclick="resetAllInputs()" class="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-700 text-xs font-medium text-slate-600 dark:text-slate-300 transition-colors">
                                        Reset
                                    </button>

                                    <button type="submit" id="btn-save-prices" class="px-4 sm:px-5 py-2 bg-primary hover:bg-primary-dark text-white rounded-lg text-sm font-semibold transition-all shadow-sm shadow-blue-500/30 flex items-center justify-center gap-2">
                                        <span class="material-icons-round text-lg">save</span>
                                        <span>Simpan Semua Harga</span>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Mobile Swipe Hint -->
                        <div class="sm:hidden px-4 py-2 bg-blue-50/70 dark:bg-blue-950/40 border-b border-slate-200 dark:border-slate-800 text-[11px] text-blue-600 dark:text-blue-400 flex items-center gap-1.5 select-none">
                            <span class="material-icons-round text-sm">swipe</span>
                            <span>Geser tabel ke kanan untuk melihat & mengubah harga jual / modal</span>
                        </div>

                        <!-- Table -->
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse" id="products-table">
                                <thead>
                                    <tr class="border-b border-slate-200 dark:border-slate-800 bg-slate-100/70 dark:bg-slate-800/60 text-slate-700 dark:text-slate-300 text-xs font-semibold uppercase tracking-wider">
                                        <th class="hidden sm:table-cell py-3 px-4 w-12 text-center">No</th>
                                        <th class="sticky-prod-col py-3 px-4 min-w-[190px] sm:min-w-[220px] shadow-[2px_0_5px_-2px_rgba(0,0,0,0.1)] z-20 bg-slate-100 dark:bg-slate-800">Produk</th>
                                        <th class="py-3 px-4 min-w-[140px]">Harga Modal Saat Ini</th>
                                        <th class="py-3 px-4 min-w-[170px] bg-blue-50/50 dark:bg-blue-950/20">Harga Modal Baru</th>
                                        <th class="py-3 px-4 min-w-[140px]">Harga Jual Saat Ini</th>
                                        <th class="py-3 px-4 min-w-[170px] bg-emerald-50/50 dark:bg-emerald-950/20">Harga Jual Baru</th>
                                        <th class="py-3 px-4 min-w-[130px] text-right">Margin / Status</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-sm">
                                    <?php if (empty($products)): ?>
                                        <tr>
                                            <td colspan="7" class="py-12 text-center text-slate-400">
                                                <span class="material-icons-round text-4xl block mb-2">inventory_2</span>
                                                Tidak ada produk aktif yang ditemukan.
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php $no = 1; foreach ($products as $p): 
                                            $curr_buy = floatval($p['buy_price']);
                                            $curr_sell = floatval($p['price']);
                                            $curr_margin = $curr_sell - $curr_buy;
                                            $curr_margin_pct = ($curr_buy > 0) ? round(($curr_margin / $curr_buy) * 100, 1) : 0;
                                        ?>
                                            <tr class="product-row hover:bg-slate-50 dark:hover:bg-slate-800/40 transition-colors" 
                                                data-id="<?= $p['id'] ?>"
                                                data-name="<?= strtolower(htmlspecialchars($p['name'])) ?>"
                                                data-sku="<?= strtolower(htmlspecialchars($p['short_code'] ?? '')) ?>"
                                                data-category="<?= htmlspecialchars($p['category_name'] ?? 'Umum') ?>"
                                                data-buy="<?= $curr_buy ?>"
                                                data-sell="<?= $curr_sell ?>">
                                                
                                                <!-- No -->
                                                <td class="hidden sm:table-cell py-3 px-4 text-center text-slate-400 font-mono text-xs row-no">
                                                    <?= $no++ ?>
                                                </td>

                                                <!-- Produk Info (Sticky on mobile scroll) -->
                                                <td class="sticky-prod-col py-3 px-4 shadow-[2px_0_5px_-2px_rgba(0,0,0,0.08)]">
                                                    <div class="flex items-center gap-3">
                                                        <div class="size-10 rounded-lg bg-slate-100 dark:bg-slate-800 shrink-0 overflow-hidden border border-slate-200 dark:border-slate-700">
                                                            <?php if (!empty($p['image'])): ?>
                                                                <img src="<?= BASE_URL . htmlspecialchars($p['image']) ?>" alt="" class="w-full h-full object-cover">
                                                            <?php else: ?>
                                                                <div class="w-full h-full flex items-center justify-center text-slate-400">
                                                                    <span class="material-icons-round text-lg">image</span>
                                                                </div>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="min-w-0">
                                                            <div class="font-medium text-slate-900 dark:text-white truncate">
                                                                <?= htmlspecialchars($p['name']) ?>
                                                            </div>
                                                            <div class="flex items-center gap-1.5 mt-0.5 text-xs">
                                                                <span class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-400 border border-slate-200 dark:border-slate-700 font-medium text-[11px]">
                                                                    <?= htmlspecialchars($p['category_name'] ?? 'Umum') ?>
                                                                </span>
                                                                <span class="text-slate-400">/ <?= htmlspecialchars($p['unit'] ?? 'kg') ?></span>
                                                                <?php if (!empty($p['updated_today_price'])): ?>
                                                                    <span class="text-[10px] text-emerald-600 font-medium flex items-center gap-0.5" title="Diupdate hari ini">
                                                                        <span class="material-icons-round text-[12px]">done_all</span> Hari ini
                                                                    </span>
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </td>

                                                <!-- Harga Modal Saat Ini -->
                                                <td class="py-3 px-4 font-mono font-medium text-slate-700 dark:text-slate-300">
                                                    Rp <?= number_format($curr_buy, 0, ',', '.') ?>
                                                </td>

                                                <!-- Input Harga Modal Baru -->
                                                <td class="py-3 px-4 bg-blue-50/30 dark:bg-blue-950/10">
                                                    <div class="relative">
                                                        <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-xs font-semibold text-slate-400">Rp</span>
                                                        <input type="text" 
                                                            inputmode="numeric"
                                                            name="items[<?= $p['id'] ?>][new_buy_price]" 
                                                            data-type="buy"
                                                            data-pid="<?= $p['id'] ?>"
                                                            placeholder="<?= number_format($curr_buy, 0, ',', '.') ?>" 
                                                            class="table-input w-full pl-8 pr-2.5 py-1.5 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-900 dark:text-white font-mono transition-all rupiah-input">
                                                    </div>
                                                </td>

                                                <!-- Harga Jual Saat Ini -->
                                                <td class="py-3 px-4 font-mono font-semibold text-slate-900 dark:text-white">
                                                    Rp <?= number_format($curr_sell, 0, ',', '.') ?>
                                                </td>

                                                <!-- Input Harga Jual Baru -->
                                                <td class="py-3 px-4 bg-emerald-50/30 dark:bg-emerald-950/10">
                                                    <div class="relative">
                                                        <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-xs font-semibold text-slate-400">Rp</span>
                                                        <input type="text" 
                                                            inputmode="numeric"
                                                            name="items[<?= $p['id'] ?>][new_sell_price]" 
                                                            data-type="sell"
                                                            data-pid="<?= $p['id'] ?>"
                                                            placeholder="<?= number_format($curr_sell, 0, ',', '.') ?>" 
                                                            class="table-input w-full pl-8 pr-2.5 py-1.5 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm text-slate-900 dark:text-white font-mono transition-all rupiah-input">
                                                    </div>
                                                </td>

                                                <!-- Margin / Status -->
                                                <td class="py-3 px-4 text-right font-mono text-xs">
                                                    <div class="margin-container">
                                                        <div class="font-medium text-slate-700 dark:text-slate-300 margin-diff">
                                                            +Rp <?= number_format($curr_margin, 0, ',', '.') ?>
                                                        </div>
                                                        <div class="text-[11px] <?= $curr_margin >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-red-500' ?> margin-pct">
                                                            <?= $curr_margin_pct ?>% margin
                                                        </div>
                                                    </div>
                                                    <span class="change-badge hidden px-2 py-0.5 rounded-full text-[10px] font-bold bg-primary text-white mt-1 inline-block">
                                                        Diubah
                                                    </span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Footer Info -->
                        <div class="p-4 border-t border-slate-200 dark:border-slate-800 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs text-slate-500 bg-slate-50/40 dark:bg-slate-900/40">
                            <div>
                                Menampilkan <span id="visible-count"><?= count($products) ?></span> dari <?= count($products) ?> produk aktif.
                            </div>
                            <div class="flex items-center gap-2">
                                <span class="inline-block w-2 h-2 rounded-full bg-blue-500"></span> Input harga baru opsional (hanya diisi jika berubah).
                            </div>
                        </div>
                    </div>
                </form>

                <!-- Floating Action Bar for Mobile & Quick Save -->
                <div id="floating-save-bar" class="fixed bottom-4 left-4 right-4 sm:left-auto sm:right-6 z-40 bg-slate-900/95 dark:bg-slate-800/95 text-white backdrop-blur-md px-4 py-3 rounded-2xl shadow-2xl border border-slate-700/60 dark:border-slate-700 flex items-center justify-between gap-3 transition-all duration-300 transform translate-y-28 opacity-0 pointer-events-none">
                    <div class="flex items-center gap-2">
                        <span class="w-2.5 h-2.5 rounded-full bg-emerald-400 animate-pulse"></span>
                        <span class="text-xs sm:text-sm font-medium"><strong id="floating-count-text">0</strong> produk diubah</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <button type="button" onclick="resetAllInputs()" class="px-3 py-1.5 text-xs rounded-lg border border-slate-700 hover:bg-slate-800 text-slate-300 transition-colors">
                            Reset
                        </button>
                        <button type="button" onclick="document.getElementById('bulk-price-form').submit()" class="px-4 py-1.5 bg-primary hover:bg-primary-dark text-white text-xs font-semibold rounded-lg flex items-center gap-1.5 shadow-md shadow-blue-500/30 transition-all">
                            <span class="material-icons-round text-base">save</span>
                            <span>Simpan</span>
                        </button>
                    </div>
                </div>

            </div>
        </div>
    </main>

    <!-- Modal Generate Broadcast WhatsApp (Section 5, 6, 7) -->
    <div id="broadcast-modal" class="fixed inset-0 z-[9999] hidden" aria-labelledby="modal-broadcast-title" role="dialog" aria-modal="true">
        <!-- Backdrop Overlay with smooth transition -->
        <div id="broadcast-backdrop" onclick="closeBroadcastModal()" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm transition-opacity duration-300 ease-out opacity-0"></div>

        <!-- Dialog Container (Scrollable) -->
        <div class="fixed inset-0 z-10 w-screen overflow-y-auto">
            <div class="flex min-h-full items-center justify-center p-3 sm:p-6 text-center">
                <!-- Modal Panel with scale & fade transition -->
                <div id="broadcast-panel" class="relative transform rounded-2xl bg-white dark:bg-slate-900 text-left shadow-2xl border border-slate-200 dark:border-slate-800 transition-all duration-300 ease-out opacity-0 scale-95 translate-y-3 sm:translate-y-0 max-w-2xl w-full flex flex-col max-h-[85vh] overflow-hidden my-auto">
                    
                    <!-- Modal Header -->
                    <div class="p-4 sm:p-5 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between bg-emerald-600 text-white shrink-0">
                        <div class="flex items-center gap-2.5">
                            <span class="p-2 rounded-lg bg-white/20">
                                <span class="material-icons-round text-xl">send_to_mobile</span>
                            </span>
                            <div>
                                <h3 id="modal-broadcast-title" class="font-bold text-base sm:text-lg leading-tight">Generate Broadcast WhatsApp</h3>
                                <p class="text-xs text-emerald-100">Susun daftar harga terkini siap kirim ke pelanggan.</p>
                            </div>
                        </div>
                        <button type="button" onclick="closeBroadcastModal()" class="text-white/80 hover:text-white p-1 rounded-lg hover:bg-white/10 transition-colors">
                            <span class="material-icons-round text-2xl">close</span>
                        </button>
                    </div>

                    <!-- Modal Body -->
                    <div class="p-4 sm:p-5 overflow-y-auto space-y-4 text-sm flex-1 min-h-0">
                        
                        <!-- Options Row -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 sm:gap-4">
                            <!-- Source Selection -->
                            <div>
                                <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 uppercase tracking-wider mb-1.5">
                                    Pilihan Produk
                                </label>
                                <select id="bc-source" onchange="generateBroadcastText()" class="w-full text-sm border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 rounded-lg text-slate-700 dark:text-slate-200 focus:ring-emerald-500 focus:border-emerald-500">
                                    <?php if ($last_batch): ?>
                                        <option value="last_batch">Batch Terakhir (<?= htmlspecialchars($last_batch['batch_code']) ?>)</option>
                                    <?php endif; ?>
                                    <option value="all_active" selected>Semua Produk Aktif</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="cat_<?= $cat['id'] ?>">Kategori: <?= htmlspecialchars($cat['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <!-- Format Selection -->
                            <div>
                                <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 uppercase tracking-wider mb-1.5">
                                    Format Teks
                                </label>
                                <select id="bc-format" onchange="generateBroadcastText()" class="w-full text-sm border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 rounded-lg text-slate-700 dark:text-slate-200 focus:ring-emerald-500 focus:border-emerald-500">
                                    <option value="category" selected>Format Kategori (Rekomendasi)</option>
                                    <option value="detail">Format Detail (Dengan Satuan)</option>
                                    <option value="compact">Format Ringkas (Nama - Harga)</option>
                                </select>
                            </div>
                        </div>

                        <!-- Custom Header Greeting Input (Optional) -->
                        <div>
                            <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 uppercase tracking-wider mb-1.5">
                                Salam / Header Pesan
                            </label>
                            <input type="text" id="bc-header-text" oninput="generateBroadcastText()" value="*HARGA UPDATE PRODUK LAPAK BANGSAWAN (LaBa)*" class="w-full text-sm border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 rounded-lg text-slate-700 dark:text-slate-200 focus:ring-emerald-500 focus:border-emerald-500">
                        </div>

                        <!-- Preview Area -->
                        <div>
                            <div class="flex items-center justify-between mb-1.5">
                                <label class="text-xs font-bold text-slate-700 dark:text-slate-300 uppercase tracking-wider flex items-center gap-1.5">
                                    <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
                                    Preview Pesan WhatsApp
                                </label>
                                <span id="bc-item-count" class="text-xs text-slate-400 font-medium">0 produk</span>
                            </div>

                            <!-- WhatsApp Mock Bubble -->
                            <div class="p-3 sm:p-4 rounded-xl bg-[#efeae2] dark:bg-slate-950 border border-slate-200 dark:border-slate-800 relative">
                                <div class="bg-white dark:bg-[#1f2c34] p-3.5 rounded-lg shadow-sm text-slate-800 dark:text-slate-100 font-sans text-xs leading-relaxed max-h-52 overflow-y-auto whitespace-pre-wrap font-mono select-all" id="bc-preview-content">
                                </div>
                            </div>
                        </div>

                    </div>

                    <!-- Modal Footer -->
                    <div class="p-4 border-t border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-850 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 sm:gap-3 shrink-0">
                        <span id="copy-feedback" class="text-xs font-semibold text-emerald-600 hidden flex items-center gap-1">
                            <span class="material-icons-round text-sm">check</span> Tersalin ke Clipboard!
                        </span>
                        <div class="flex items-center gap-2 w-full sm:w-auto justify-end ml-auto">
                            <button type="button" onclick="closeBroadcastModal()" class="flex-1 sm:flex-none px-4 py-2 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 text-sm font-medium hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors text-center">
                                Tutup
                            </button>
                            <button type="button" onclick="copyBroadcastText()" class="flex-1 sm:flex-none px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm font-semibold transition-colors flex items-center justify-center gap-1.5 shadow-sm shadow-emerald-500/30">
                                <span class="material-icons-round text-base">content_copy</span>
                                <span>Copy Pesan</span>
                            </button>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <!-- Client-side script for dynamic formatting, margin calculation, and WhatsApp generator -->
    <script>
        // Products data loaded in JS for fast live generation
        const allProductsData = <?= json_encode($products) ?>;
        const lastBatchInfo = <?= json_encode($last_batch) ?>;
        let lastBatchItems = [];

        // Number formatter
        const idrFormatter = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });

        function formatRupiah(num) {
            return idrFormatter.format(num);
        }

        // Handle typing in rupiah input
        document.querySelectorAll('.rupiah-input').forEach(input => {
            input.addEventListener('input', function(e) {
                let clean = this.value.replace(/[^0-9]/g, '');
                if (clean) {
                    this.value = formatRupiah(parseInt(clean));
                } else {
                    this.value = '';
                }
                updateRowState(this.closest('tr'));
                updateChangedCounter();
            });

            // Enter key navigation to next row same column
            input.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    const currentType = this.getAttribute('data-type');
                    const currentRow = this.closest('tr');
                    const nextRow = currentRow.nextElementSibling;
                    if (nextRow) {
                        const targetInput = nextRow.querySelector(`input[data-type="${currentType}"]`);
                        if (targetInput) targetInput.focus();
                    }
                }
            });
        });

        function updateRowState(row) {
            if (!row) return;
            const buyOld = parseFloat(row.getAttribute('data-buy')) || 0;
            const sellOld = parseFloat(row.getAttribute('data-sell')) || 0;

            const buyInput = row.querySelector('input[data-type="buy"]');
            const sellInput = row.querySelector('input[data-type="sell"]');

            const buyValClean = buyInput.value.replace(/[^0-9]/g, '');
            const sellValClean = sellInput.value.replace(/[^0-9]/g, '');

            const buyNew = buyValClean !== '' ? parseFloat(buyValClean) : buyOld;
            const sellNew = sellValClean !== '' ? parseFloat(sellValClean) : sellOld;

            const isChanged = (buyValClean !== '' && buyNew !== buyOld) || (sellValClean !== '' && sellNew !== sellOld);

            const badge = row.querySelector('.change-badge');
            const marginContainer = row.querySelector('.margin-container');
            const marginDiff = row.querySelector('.margin-diff');
            const marginPct = row.querySelector('.margin-pct');

            if (isChanged) {
                row.classList.add('row-changed');
                if (badge) badge.classList.remove('hidden');
                if (marginContainer) marginContainer.classList.add('hidden');
            } else {
                row.classList.remove('row-changed');
                if (badge) badge.classList.add('hidden');
                if (marginContainer) marginContainer.classList.remove('hidden');
            }

            // Calculate live margin
            const newMargin = sellNew - buyNew;
            const newMarginPct = buyNew > 0 ? ((newMargin / buyNew) * 100).toFixed(1) : 0;

            if (marginDiff) {
                marginDiff.textContent = `${newMargin >= 0 ? '+' : ''}Rp ${formatRupiah(newMargin)}`;
            }
            if (marginPct) {
                marginPct.textContent = `${newMarginPct}% margin`;
                if (newMargin < 0) {
                    marginPct.className = 'text-[11px] text-red-500 margin-pct';
                } else {
                    marginPct.className = 'text-[11px] text-emerald-600 dark:text-emerald-400 margin-pct';
                }
            }
        }

        function updateChangedCounter() {
            const changedRows = document.querySelectorAll('.product-row.row-changed');
            const count = changedRows.length;
            const badge = document.getElementById('changed-counter-badge');
            const countText = document.getElementById('changed-count-text');
            const floatingBar = document.getElementById('floating-save-bar');
            const floatingCount = document.getElementById('floating-count-text');

            if (count > 0) {
                badge.classList.remove('hidden');
                countText.textContent = count;
                if (floatingBar) {
                    floatingBar.classList.remove('translate-y-28', 'opacity-0', 'pointer-events-none');
                    floatingBar.classList.add('translate-y-0', 'opacity-100', 'pointer-events-auto');
                }
                if (floatingCount) floatingCount.textContent = count;
            } else {
                badge.classList.add('hidden');
                countText.textContent = '0';
                if (floatingBar) {
                    floatingBar.classList.remove('translate-y-0', 'opacity-100', 'pointer-events-auto');
                    floatingBar.classList.add('translate-y-28', 'opacity-0', 'pointer-events-none');
                }
                if (floatingCount) floatingCount.textContent = '0';
            }
        }

        function resetAllInputs() {
            if (confirm("Reset semua input harga baru?")) {
                document.querySelectorAll('.rupiah-input').forEach(input => {
                    input.value = '';
                });
                document.querySelectorAll('.product-row').forEach(row => {
                    updateRowState(row);
                });
                updateChangedCounter();
            }
        }

        // Live Search & Category Filter
        const searchInput = document.getElementById('filter-search');
        const categorySelect = document.getElementById('filter-category');
        const filterChangedOnly = document.getElementById('filter-changed-only');

        function applyFilters() {
            const query = searchInput.value.toLowerCase().trim();
            const cat = categorySelect.value;
            const onlyChanged = filterChangedOnly.checked;

            let visibleCount = 0;
            let displayNo = 1;

            document.querySelectorAll('.product-row').forEach(row => {
                const name = row.getAttribute('data-name') || '';
                const sku = row.getAttribute('data-sku') || '';
                const category = row.getAttribute('data-category') || '';
                const isChanged = row.classList.contains('row-changed');

                const matchQuery = !query || name.includes(query) || sku.includes(query);
                const matchCat = !cat || category === cat;
                const matchChanged = !onlyChanged || isChanged;

                if (matchQuery && matchCat && matchChanged) {
                    row.style.display = '';
                    const noEl = row.querySelector('.row-no');
                    if (noEl) noEl.textContent = displayNo++;
                    visibleCount++;
                } else {
                    row.style.display = 'none';
                }
            });

            const countEl = document.getElementById('visible-count');
            if (countEl) countEl.textContent = visibleCount;
        }

        if (searchInput) searchInput.addEventListener('input', applyFilters);
        if (categorySelect) categorySelect.addEventListener('change', applyFilters);
        if (filterChangedOnly) filterChangedOnly.addEventListener('change', applyFilters);

        // WhatsApp Broadcast Generation
        function openBroadcastModal(sourceType, batchId) {
            const modal = document.getElementById('broadcast-modal');
            const backdrop = document.getElementById('broadcast-backdrop');
            const panel = document.getElementById('broadcast-panel');
            if (!modal) return;

            if (sourceType === 'batch' && batchId) {
                const sourceSelect = document.getElementById('bc-source');
                if (sourceSelect) sourceSelect.value = 'last_batch';
            }
            generateBroadcastText();

            // Open modal container & lock body scrolling
            modal.classList.remove('hidden');
            document.body.classList.add('overflow-hidden');

            // Force reflow for smooth animation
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
            const modal = document.getElementById('broadcast-modal');
            const backdrop = document.getElementById('broadcast-backdrop');
            const panel = document.getElementById('broadcast-panel');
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
                document.body.classList.remove('overflow-hidden');
            }, 250);
        }

        // Close on Escape key
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeBroadcastModal();
            }
        });

        // Category helper with icon and title according to Lapak Bangsawan broadcast template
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

        let generatedMessageRaw = '';

        function generateBroadcastText() {
            const source = document.getElementById('bc-source').value;
            const format = document.getElementById('bc-format').value;
            const headerTitle = (document.getElementById('bc-header-text')?.value || '').trim() || '*HARGA UPDATE PRODUK LAPAK BANGSAWAN (LaBa)*';

            let targetProducts = [];

            if (source === 'last_batch') {
                // If last batch products or all updated today
                targetProducts = allProductsData.filter(p => p.updated_today_price !== null && p.updated_today_price !== undefined);
                if (targetProducts.length === 0) {
                    targetProducts = allProductsData;
                }
            } else if (source.startsWith('cat_')) {
                const catId = source.replace('cat_', '');
                targetProducts = allProductsData.filter(p => p.category_id == catId);
            } else {
                targetProducts = allProductsData;
            }

            document.getElementById('bc-item-count').textContent = `${targetProducts.length} produk`;

            const todayFormatted = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date());

            let msg = `${headerTitle}\n📅 ${todayFormatted}\n\n`;

            if (format === 'category') {
                // Group by category
                const groups = {};
                targetProducts.forEach(p => {
                    const cname = p.category_name || 'Lainnya';
                    if (!groups[cname]) groups[cname] = [];
                    groups[cname].push(p);
                });

                for (const cname in groups) {
                    const catInfo = getCategoryInfo(cname);
                    msg += `${catInfo.emoji} ${catInfo.title}\n`;
                    groups[cname].forEach(item => {
                        const prc = formatRupiah(item.price);
                        const unit = formatUnitSuffix(item.unit);
                        msg += `✅ ${item.name} — Rp${prc}${unit}\n`;
                    });
                    msg += `\n`;
                }
            } else if (format === 'detail') {
                targetProducts.forEach(item => {
                    const prc = formatRupiah(item.price);
                    const unit = formatUnitSuffix(item.unit);
                    msg += `✅ ${item.name} — Rp${prc}${unit}\n`;
                });
                msg += `\n`;
            } else {
                // Compact format
                targetProducts.forEach(item => {
                    const prc = formatRupiah(item.price);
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

            generatedMessageRaw = msg;
            document.getElementById('bc-preview-content').textContent = msg;
        }

        function copyBroadcastText() {
            if (!generatedMessageRaw) return;
            navigator.clipboard.writeText(generatedMessageRaw).then(() => {
                const fb = document.getElementById('copy-feedback');
                if (fb) {
                    fb.classList.remove('hidden');
                    setTimeout(() => fb.classList.add('hidden'), 3000);
                }
            }).catch(err => {
                alert("Gagal menyalin. Silakan seleksi teks manual.");
            });
        }

        function sendViaWhatsApp() {
            if (!generatedMessageRaw) return;
            const encoded = encodeURIComponent(generatedMessageRaw);
            window.open(`https://api.whatsapp.com/send?text=${encoded}`, '_blank');
        }

        // Auto open broadcast modal if just updated
        <?php if ($open_broadcast_after_update): ?>
        window.addEventListener('DOMContentLoaded', () => {
            openBroadcastModal('batch', <?= $highlight_batch_id ?>);
        });
        <?php endif; ?>
    </script>
</body>

</html>
