<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require(ROOT_PATH . "includes/admin/notification_logic.php");

$active_period = period_get();
$period_rng = period_range($active_period);
$active_period_label = period_label($active_period);
$p_from = $period_rng['from'];
$p_to = $period_rng['to'];

// Revenue (Completed) within active period
$stmt_rev = $conn->prepare("SELECT COALESCE(SUM(total_amount), 0) as r FROM orders WHERE " . financial_final_status_sql('orders') . " AND created_at >= ? AND created_at < ?");
$stmt_rev->bind_param("ss", $p_from, $p_to);
$stmt_rev->execute();
$revenue = $stmt_rev->get_result()->fetch_assoc()['r'] ?? 0;
$stmt_rev->close();

// Active / Unfinished orders (not filtered by period so pending/in-progress orders are never hidden)
$pending_query = "SELECT COUNT(*) as c FROM orders WHERE status IN ('pending', 'confirmed', 'ready_to_ship', 'shipped')";
$pending_orders = (int) (mysqli_fetch_assoc(mysqli_query($conn, $pending_query))['c'] ?? 0);

// Total Customers
$customer_query = "SELECT COUNT(*) as c FROM customers";
$total_customers = mysqli_fetch_assoc(mysqli_query($conn, $customer_query))['c'];

// Total Products
$prod_query = "SELECT COUNT(*) as c FROM products WHERE status = 'active'";
$total_products = mysqli_fetch_assoc(mysqli_query($conn, $prod_query))['c'];

// Recent Orders (with Pagination) within active period
$recent_limit = 5;
$recent_page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$recent_start = ($recent_page - 1) * $recent_limit;

// Filter Recent Orders
$recent_status_filter = isset($_GET['recent_status']) ? trim((string) $_GET['recent_status']) : '';
$allowed_recent_statuses = ['pending', 'confirmed', 'ready_to_ship', 'shipped', 'delivered', 'completed', 'cancelled'];
if ($recent_status_filter !== '' && $recent_status_filter !== 'all' && in_array($recent_status_filter, $allowed_recent_statuses, true)) {
    $stmt_cnt = $conn->prepare("SELECT COUNT(*) as count FROM orders WHERE created_at >= ? AND created_at < ? AND status = ?");
    $stmt_cnt->bind_param("sss", $p_from, $p_to, $recent_status_filter);
    $stmt_cnt->execute();
    $total_orders_count = $stmt_cnt->get_result()->fetch_assoc()['count'] ?? 0;
    $stmt_cnt->close();

    $stmt_rec = $conn->prepare("SELECT * FROM orders WHERE created_at >= ? AND created_at < ? AND status = ? ORDER BY created_at DESC LIMIT ?, ?");
    $stmt_rec->bind_param("sssii", $p_from, $p_to, $recent_status_filter, $recent_start, $recent_limit);
    $stmt_rec->execute();
    $recent_orders = $stmt_rec->get_result();
} else {
    $stmt_cnt = $conn->prepare("SELECT COUNT(*) as count FROM orders WHERE created_at >= ? AND created_at < ?");
    $stmt_cnt->bind_param("ss", $p_from, $p_to);
    $stmt_cnt->execute();
    $total_orders_count = $stmt_cnt->get_result()->fetch_assoc()['count'] ?? 0;
    $stmt_cnt->close();

    $stmt_rec = $conn->prepare("SELECT * FROM orders WHERE created_at >= ? AND created_at < ? ORDER BY created_at DESC LIMIT ?, ?");
    $stmt_rec->bind_param("ssii", $p_from, $p_to, $recent_start, $recent_limit);
    $stmt_rec->execute();
    $recent_orders = $stmt_rec->get_result();
}
$total_pages = ceil($total_orders_count / $recent_limit);

// Monthly Revenue Analytics (Filterable)
$period = isset($_GET['period']) ? $_GET['period'] : 'this_year';
$revenue_data = [];
$prev_revenue_data = [];
$has_prev_year = false;
$labels = [];
$selected_year = (int) $active_period['year'];
$prev_year = $selected_year - 1;

if ($period == '7_days') {
    $stmt_day = $conn->prepare("SELECT COALESCE(SUM(total_amount), 0) as total FROM orders WHERE " . financial_final_status_sql('orders') . " AND created_at >= ? AND created_at < ?");
    for ($i = 6; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i days"));
        $d_from = $date . ' 00:00:00';
        $d_to = date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00';
        $stmt_day->bind_param("ss", $d_from, $d_to);
        $stmt_day->execute();
        $res = $stmt_day->get_result()->fetch_assoc();
        $revenue_data[$date] = (float) ($res['total'] ?? 0);
        $labels[] = date('d M', strtotime($date));
    }
    $stmt_day->close();
} elseif ($period == '30_days') {
    $stmt_day = $conn->prepare("SELECT COALESCE(SUM(total_amount), 0) as total FROM orders WHERE " . financial_final_status_sql('orders') . " AND created_at >= ? AND created_at < ?");
    for ($i = 29; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i days"));
        $d_from = $date . ' 00:00:00';
        $d_to = date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00';
        $stmt_day->bind_param("ss", $d_from, $d_to);
        $stmt_day->execute();
        $res = $stmt_day->get_result()->fetch_assoc();
        $revenue_data[$date] = (float) ($res['total'] ?? 0);
        $labels[] = ($i % 5 == 0) ? date('d M', strtotime($date)) : '';
    }
    $stmt_day->close();
} else {
    $period = 'this_year';
    $yr_from = sprintf('%04d-01-01 00:00:00', $selected_year);
    $yr_to = sprintf('%04d-01-01 00:00:00', $selected_year + 1);
    $stmt_yr = $conn->prepare("SELECT MONTH(created_at) as m, COALESCE(SUM(total_amount), 0) as total FROM orders WHERE " . financial_final_status_sql('orders') . " AND created_at >= ? AND created_at < ? GROUP BY MONTH(created_at)");
    $stmt_yr->bind_param("ss", $yr_from, $yr_to);
    $stmt_yr->execute();
    $res_yr = $stmt_yr->get_result();
    $monthly_revenue = array_fill(1, 12, 0.0);
    while ($row = $res_yr->fetch_assoc()) {
        $monthly_revenue[(int) $row['m']] = (float) $row['total'];
    }
    $stmt_yr->close();
    $revenue_data = $monthly_revenue;

    // Previous year comparison if data exists
    $prev_from = sprintf('%04d-01-01 00:00:00', $prev_year);
    $prev_to = sprintf('%04d-01-01 00:00:00', $selected_year);
    $stmt_prev = $conn->prepare("SELECT MONTH(created_at) as m, COALESCE(SUM(total_amount), 0) as total FROM orders WHERE " . financial_final_status_sql('orders') . " AND created_at >= ? AND created_at < ? GROUP BY MONTH(created_at)");
    $stmt_prev->bind_param("ss", $prev_from, $prev_to);
    $stmt_prev->execute();
    $res_prev = $stmt_prev->get_result();
    $prev_monthly = array_fill(1, 12, 0.0);
    while ($row = $res_prev->fetch_assoc()) {
        $prev_monthly[(int) $row['m']] = (float) $row['total'];
    }
    $stmt_prev->close();
    if (array_sum($prev_monthly) > 0) {
        $has_prev_year = true;
        $prev_revenue_data = $prev_monthly;
    }

    $labels = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
}

$max_curr = !empty($revenue_data) ? max($revenue_data) : 0;
$max_prev = ($has_prev_year && !empty($prev_revenue_data)) ? max($prev_revenue_data) : 0;
$max_revenue = max($max_curr, $max_prev, 1);

$new_prod_query = "SELECT COUNT(*) as c FROM products WHERE status = 'active' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
$new_prod_count = mysqli_fetch_assoc(mysqli_query($conn, $new_prod_query))['c'];
$new_prod_percentage = ($total_products > 0) ? round(($new_prod_count / $total_products) * 100, 1) : 0;

// Daily Price Update Status Check (Section 11)
$today_price_batch_res = $conn->query("SELECT * FROM price_update_batches WHERE DATE(created_at) = CURDATE() ORDER BY created_at DESC LIMIT 1");
$today_price_batch = ($today_price_batch_res && $today_price_batch_res->num_rows > 0) ? $today_price_batch_res->fetch_assoc() : null;

// Latest Price Batch Overall
$last_price_batch_res = $conn->query("SELECT * FROM price_update_batches ORDER BY created_at DESC LIMIT 1");
$last_price_batch = ($last_price_batch_res && $last_price_batch_res->num_rows > 0) ? $last_price_batch_res->fetch_assoc() : null;

// Fetch configured reminder hours from site_settings (or defaults)
$rem_start = get_setting('price_reminder_start_time', '06:00');
$rem_warning = get_setting('price_reminder_warning_time', '08:00');
$rem_urgent = get_setting('price_reminder_urgent_time', '10:00');

$current_time = date('H:i');

$price_status = 'not_updated';
$price_urgency = 'normal';

if ($today_price_batch) {
    $price_status = 'updated';
    $price_urgency = 'safe';
} else {
    $price_status = 'not_updated';
    if ($current_time >= $rem_urgent) {
        $price_urgency = 'urgent';
    } elseif ($current_time >= $rem_warning) {
        $price_urgency = 'warning';
    } elseif ($current_time >= $rem_start) {
        $price_urgency = 'attention';
    } else {
        $price_urgency = 'normal';
    }
}
?>
<!DOCTYPE html>
<html class="light" lang="en">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Dashboard Admin - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap"
        rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link
        href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=swap"
        rel="stylesheet" />
    <script id="tailwind-config">
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#0d59f2",
                        "background-light": "#f5f6f8",
                        "background-dark": "#101622",
                        "surface-light": "#ffffff",
                        "surface-dark": "#1e293b",
                    },
                    fontFamily: {
                        "display": ["Inter", "sans-serif"]
                    },
                    borderRadius: { "DEFAULT": "0.25rem", "lg": "0.5rem", "xl": "0.75rem", "2xl": "1rem", "full": "9999px" },
                },
            },
        }
    </script>
    <style>
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }

        ::-webkit-scrollbar-track {
            background: transparent;
        }

        ::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 3px;
        }

        .dark ::-webkit-scrollbar-thumb {
            background: #475569;
        }
    </style>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased overflow-hidden h-screen flex">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col h-full relative overflow-hidden">
        <?php $page_title = "Dashboard";
        include ROOT_PATH . "includes/admin/header.php"; ?>
        <div class="flex-1 overflow-y-auto p-6 md:p-8 scroll-smooth">
            <div class="max-w-full mx-auto">
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-8">
                    <div>
                        <h1 class="text-2xl font-bold text-slate-900 dark:text-white">Dashboard</h1>
                        <p class="text-slate-500 dark:text-slate-400 mt-1">Pantau kinerja toko dan kelola tugas harian.
                        </p>
                    </div>
                    <div class="flex gap-3">
                        <!-- <button
                            class="px-4 py-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors shadow-sm">
                            Download Report
                        </button> -->
                        <a href="products?action=add"
                            class="px-4 py-2 bg-primary hover:bg-blue-600 text-white rounded-lg text-sm font-medium transition-colors shadow-sm shadow-blue-500/30 flex items-center gap-2">
                            <span class="material-icons-round text-sm">add</span>
                            Tambah Produk
                        </a>
                    </div>
                </div>

                <!-- SECTION 11.1 - 11.3: BANNER REMINDER UPDATE HARGA (PRIORITAS #1) -->
                <?php if ($price_status === 'not_updated'): ?>
                    <?php 
                    $banner_classes = 'bg-blue-50 dark:bg-blue-950/40 border-blue-200 dark:border-blue-800 text-blue-900 dark:text-blue-200';
                    $badge_class = 'bg-blue-100 text-blue-700 dark:bg-blue-900/50 dark:text-blue-300';
                    $btn_class = 'bg-primary hover:bg-blue-600 text-white';
                    $icon_str = 'notifications_active';
                    $title_str = 'Peringatan Update Harga';
                    $badge_text = 'Perlu Update';
                    $desc_str = 'Harga produk belum diperbarui hari ini. Pastikan harga pasar sudah sesuai sebelum membuka transaksi hari ini.';

                    if ($price_urgency === 'urgent') {
                        $banner_classes = 'bg-red-50 dark:bg-red-950/40 border-red-300 dark:border-red-800 text-red-950 dark:text-red-200 ring-2 ring-red-500/20';
                        $badge_class = 'bg-red-100 text-red-700 dark:bg-red-900/50 dark:text-red-300 animate-pulse';
                        $btn_class = 'bg-red-600 hover:bg-red-700 text-white shadow-lg shadow-red-500/30';
                        $icon_str = 'error';
                        $title_str = 'Mendesak: Update Harga Belum Dilakukan!';
                        $badge_text = '🔴 Mendesak';
                        $desc_str = 'Transaksi sudah berjalan, tetapi harga pasar belum dikonfirmasi hari ini. Segera lakukan pembaruan harga untuk menghindari kesalahan harga.';
                    } elseif ($price_urgency === 'warning') {
                        $banner_classes = 'bg-amber-50 dark:bg-amber-950/40 border-amber-300 dark:border-amber-800 text-amber-950 dark:text-amber-200';
                        $badge_class = 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300';
                        $btn_class = 'bg-amber-600 hover:bg-amber-700 text-white shadow-lg shadow-amber-500/30';
                        $icon_str = 'warning';
                        $title_str = 'Peringatan Update Harga Pasar';
                        $badge_text = '🟡 Peringatan';
                        $desc_str = 'Harga produk belum diperbarui hari ini. Jam operasional mulai berjalan, pastikan harga pasar terkini sebelum transaksi ramai.';
                    } elseif ($price_urgency === 'attention') {
                        $banner_classes = 'bg-amber-50/70 dark:bg-amber-950/30 border-amber-200 dark:border-amber-800 text-amber-900 dark:text-amber-200';
                        $badge_class = 'bg-amber-100 text-amber-700 dark:bg-amber-900/50 dark:text-amber-300';
                        $btn_class = 'bg-amber-500 hover:bg-amber-600 text-white';
                        $icon_str = 'schedule';
                        $title_str = 'Update Harga Pasar Harian';
                        $badge_text = '🟡 Perlu Perhatian';
                        $desc_str = 'Harga belum diperbarui hari ini. Silakan cek harga pasar sebelum memulai transaksi.';
                    }
                    ?>
                    <div class="p-5 rounded-2xl border <?= $banner_classes ?> shadow-sm mb-8 flex flex-col md:flex-row md:items-center justify-between gap-4 relative overflow-hidden animate-fade-in">
                        <div class="flex items-start gap-4">
                            <div class="p-3 rounded-xl bg-white dark:bg-slate-800 shadow-sm shrink-0">
                                <span class="material-icons-round text-3xl <?= $price_urgency === 'urgent' ? 'text-red-500 animate-bounce' : ($price_urgency === 'warning' ? 'text-amber-500' : 'text-primary') ?>"><?= $icon_str ?></span>
                            </div>
                            <div>
                                <div class="flex items-center gap-2.5">
                                    <h3 class="font-bold text-base md:text-lg"><?= $title_str ?></h3>
                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold <?= $badge_class ?>"><?= $badge_text ?></span>
                                </div>
                                <p class="text-xs md:text-sm mt-1 opacity-90"><?= $desc_str ?></p>
                                <div class="flex items-center gap-4 mt-2 text-xs opacity-75">
                                    <span>🕒 Terakhir diperbarui: <strong><?= $last_price_batch ? date('d M Y, H:i', strtotime($last_price_batch['created_at'])) . ' (' . htmlspecialchars($last_price_batch['admin_name']) . ')' : 'Belum pernah' ?></strong></span>
                                </div>
                            </div>
                        </div>
                        <div class="flex items-center gap-2.5 shrink-0">
                            <a href="<?= BASE_URL ?>admin/daily-price-update" class="px-5 py-2.5 rounded-xl text-sm font-bold flex items-center gap-2 transition-all <?= $btn_class ?>">
                                <span class="material-icons-round text-lg">price_change</span>
                                Update Harga Sekarang
                            </a>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="p-4 rounded-2xl border border-emerald-200 dark:border-emerald-800 bg-emerald-50 dark:bg-emerald-950/30 text-emerald-900 dark:text-emerald-200 shadow-sm mb-8 flex flex-col sm:flex-row sm:items-center justify-between gap-3 animate-fade-in">
                        <div class="flex items-center gap-3">
                            <div class="p-2 rounded-xl bg-emerald-100 dark:bg-emerald-900/50 text-emerald-600 dark:text-emerald-300 shrink-0">
                                <span class="material-icons-round text-2xl">check_circle</span>
                            </div>
                            <div>
                                <div class="flex items-center gap-2">
                                    <h3 class="font-bold text-sm md:text-base">Harga Sudah Diperbarui Hari Ini</h3>
                                    <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 dark:bg-emerald-900 text-emerald-700 dark:text-emerald-300">🟢 Aman</span>
                                </div>
                                <p class="text-xs text-emerald-700 dark:text-emerald-300 mt-0.5">
                                    Terakhir Update: <strong><?= date('d M Y, H:i', strtotime($today_price_batch['created_at'])) ?></strong> • Produk: <strong><?= $today_price_batch['total_products'] ?> item</strong> • Admin: <strong><?= htmlspecialchars($today_price_batch['admin_name']) ?></strong> (<?= htmlspecialchars($today_price_batch['batch_code']) ?>)
                                </p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <a href="<?= BASE_URL ?>admin/price-history" class="px-3 py-1.5 rounded-lg border border-emerald-300 dark:border-emerald-700 bg-white/50 dark:bg-slate-800/50 hover:bg-white dark:hover:bg-slate-800 text-xs font-semibold text-emerald-800 dark:text-emerald-200 transition-colors">
                                Lihat Riwayat
                            </a>
                            <a href="<?= BASE_URL ?>admin/daily-price-update" class="px-3.5 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold flex items-center gap-1 transition-colors shadow-sm">
                                <span class="material-icons-round text-sm">edit</span>
                                Update Lagi
                            </a>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6 mb-10">
                    <div
                        class="bg-surface-light dark:bg-surface-dark p-6 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm relative overflow-hidden group">
                        <div class="absolute right-0 top-0 p-4 opacity-10 group-hover:opacity-20 transition-opacity">
                            <span class="material-icons-round text-6xl text-primary">payments</span>
                        </div>
                        <p class="text-sm font-medium text-slate-500 dark:text-slate-400">Total Pendapatan <span class="text-xs font-normal text-slate-400">(<?= htmlspecialchars($active_period_label) ?>)</span></p>
                        <div class="mt-2 flex items-baseline gap-2">
                            <span class="text-3xl font-bold text-slate-900 dark:text-white">Rp
                                <?php echo number_format($revenue, 0, ',', '.'); ?></span>
                        </div>
                    </div>

                    <div
                        class="bg-surface-light dark:bg-surface-dark p-6 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm relative overflow-hidden group">
                        <div class="absolute right-0 top-0 p-4 opacity-10 group-hover:opacity-20 transition-opacity">
                            <span class="material-icons-round text-6xl text-amber-500">local_shipping</span>
                        </div>
                        <p class="text-sm font-medium text-slate-500 dark:text-slate-400">Pesanan Aktif</p>
                        <div class="mt-2 flex items-baseline gap-2">
                            <span
                                class="text-3xl font-bold text-slate-900 dark:text-white"><?php echo $pending_orders; ?></span>
                            <span
                                class="text-xs font-bold px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400">Pending</span>
                        </div>
                        <div class="mt-4 flex items-center text-sm">
                            <!-- <span class="text-slate-500 dark:text-slate-400">4 awaiting shipment</span> -->
                        </div>
                    </div>
                    <div
                        class="bg-surface-light dark:bg-surface-dark p-6 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm relative overflow-hidden group">
                        <div class="absolute right-0 top-0 p-4 opacity-10 group-hover:opacity-20 transition-opacity">
                            <span class="material-icons-round text-6xl text-blue-500">groups</span>
                        </div>
                        <p class="text-sm font-medium text-slate-500 dark:text-slate-400">Total Pelanggan</p>
                        <div class="mt-2 flex items-baseline gap-2">
                            <span
                                class="text-3xl font-bold text-slate-900 dark:text-white"><?php echo $total_customers; ?></span>
                        </div>
                        <div class="mt-4 flex items-center text-sm">
                            <a href="customers" class="text-blue-500 font-medium hover:underline cursor-pointer">Lihat
                                detail</a>
                        </div>
                    </div>
                    <div
                        class="bg-surface-light dark:bg-surface-dark p-6 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm relative overflow-hidden group">
                        <div class="absolute right-0 top-0 p-4 opacity-10 group-hover:opacity-20 transition-opacity">
                            <span class="material-icons-round text-6xl text-purple-500">inventory_2</span>
                        </div>
                        <p class="text-sm font-medium text-slate-500 dark:text-slate-400">Total Produk</p>
                        <div class="mt-2 flex items-baseline gap-2">
                            <span
                                class="text-3xl font-bold text-slate-900 dark:text-white"><?php echo $total_products; ?></span>
                        </div>
                        <div class="mt-4 flex items-center text-sm">
                            <span class="text-green-500 font-medium flex items-center">
                                <span class="material-icons-round text-sm">trending_up</span>
                                <?php echo $new_prod_percentage; ?>%
                            </span>
                            <span class="text-slate-400 ml-2">produk baru</span>
                        </div>
                    </div>

                    <!-- Low Stock Card -->
                    <div
                        class="bg-surface-light dark:bg-surface-dark p-6 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm relative overflow-hidden group">
                        <div class="absolute right-0 top-0 p-4 opacity-10 group-hover:opacity-20 transition-opacity">
                            <span class="material-icons-round text-6xl text-amber-500">warning</span>
                        </div>
                        <p class="text-sm font-medium text-slate-500 dark:text-slate-400">Stok Menipis</p>
                        <div class="mt-2 flex items-baseline gap-2">
                            <span
                                class="text-3xl font-bold text-slate-900 dark:text-white"><?php echo $low_stock_count; ?></span>
                            <?php if ($low_stock_count > 0): ?>
                                <span
                                    class="text-xs font-bold px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400">Pantau
                                    Stok</span>
                            <?php endif; ?>
                        </div>
                        <div class="mt-4 flex items-center text-sm">
                            <a href="products" class="text-amber-500 font-medium hover:underline cursor-pointer">Lihat
                                detail</a>
                            <span class="text-slate-400 ml-2">(1-5 items)</span>
                        </div>
                    </div>

                    <!-- Empty Stock Card -->
                    <div
                        class="bg-surface-light dark:bg-surface-dark p-6 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm relative overflow-hidden group">
                        <div class="absolute right-0 top-0 p-4 opacity-10 group-hover:opacity-20 transition-opacity">
                            <span class="material-icons-round text-6xl text-red-500">report_problem</span>
                        </div>
                        <p class="text-sm font-medium text-slate-500 dark:text-slate-400">Stok Habis</p>
                        <div class="mt-2 flex items-baseline gap-2">
                            <span class="text-3xl font-bold text-slate-900 dark:text-white">
                                <?php echo isset($empty_stock_count) ? $empty_stock_count : 0; ?>
                            </span>
                            <?php if (isset($empty_stock_count) && $empty_stock_count > 0): ?>
                                <span
                                    class="text-xs font-bold px-2 py-0.5 rounded-full bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400">Segera
                                    Restock</span>
                            <?php endif; ?>
                        </div>
                        <div class="mt-4 flex items-center text-sm">
                            <a href="products" class="text-red-500 font-medium hover:underline cursor-pointer">Lihat
                                detail</a>
                        </div>
                    </div>
                </div>
                <div class="grid grid-cols-1 lg:grid-cols-4 gap-6 mb-10">
                    <div
                        class="lg:col-span-3 bg-surface-light dark:bg-surface-dark p-6 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm">
                        <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
                            <div>
                                <h2 class="text-lg font-bold text-slate-900 dark:text-white">Analisis Pendapatan</h2>
                                <?php if ($period === 'this_year' && $has_prev_year): ?>
                                    <div class="flex items-center gap-4 mt-1 text-xs text-slate-500 dark:text-slate-400">
                                        <span class="inline-flex items-center gap-1.5">
                                            <span class="w-2.5 h-2.5 rounded-sm bg-primary inline-block"></span>
                                            <?= $selected_year ?>
                                        </span>
                                        <span class="inline-flex items-center gap-1.5">
                                            <span class="w-2.5 h-2.5 rounded-sm bg-slate-300 dark:bg-slate-600 inline-block"></span>
                                            <?= $prev_year ?> (Pembanding)
                                        </span>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <select onchange="window.location.href='?year=<?= (int) $active_period['year'] ?>&month=<?= (int) $active_period['month'] ?>&period='+this.value"
                                class="text-sm border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 rounded-lg text-slate-600 dark:text-slate-400 focus:ring-primary focus:border-primary">
                                <option value="this_year" <?php echo $period == 'this_year' ? 'selected' : ''; ?>>Tahun <?= $selected_year ?> (Bulanan)</option>
                                <option value="30_days" <?php echo $period == '30_days' ? 'selected' : ''; ?>>30 Hari
                                    Terakhir
                                </option>
                                <option value="7_days" <?php echo $period == '7_days' ? 'selected' : ''; ?>>7 Hari
                                    Terakhir
                                </option>
                            </select>
                        </div>
                        <div class="relative h-64 w-full flex items-end justify-between gap-2 pt-8">
                            <div
                                class="absolute inset-0 flex flex-col justify-between text-xs text-slate-400 pointer-events-none pb-6">
                                <div class="border-b border-slate-100 dark:border-slate-700/50 w-full h-0"></div>
                                <div class="border-b border-slate-100 dark:border-slate-700/50 w-full h-0"></div>
                                <div class="border-b border-slate-100 dark:border-slate-700/50 w-full h-0"></div>
                                <div class="border-b border-slate-100 dark:border-slate-700/50 w-full h-0"></div>
                                <div class="border-b border-slate-100 dark:border-slate-700/50 w-full h-0"></div>
                            </div>
                            <?php
                            foreach ($revenue_data as $key => $total):
                                $height_percentage = ($max_revenue > 0) ? ($total / $max_revenue) * 100 : 0;
                                $height_percentage = $height_percentage == 0 ? 0 : max($height_percentage, 5);
                                $is_selected_month = ($period === 'this_year' && (int) $active_period['month'] > 0 && (int) $key === (int) $active_period['month']);
                                $bar_color_cls = $is_selected_month ? 'bg-primary' : 'bg-primary/25 hover:bg-primary';
                                $prev_total = ($period === 'this_year' && $has_prev_year) ? ($prev_revenue_data[$key] ?? 0) : null;
                                $prev_height = ($prev_total !== null && $max_revenue > 0) ? ($prev_total / $max_revenue) * 100 : 0;
                                $prev_height = $prev_height == 0 ? 0 : max($prev_height, 5);
                                ?>
                                <div class="w-full h-full flex items-end justify-center gap-0.5 relative group cursor-pointer">
                                    <?php if ($prev_total !== null): ?>
                                        <div style="height: <?php echo $prev_height; ?>%"
                                            class="w-1/2 bg-slate-300/70 dark:bg-slate-600/70 rounded-t-sm transition-all duration-300"></div>
                                    <?php endif; ?>
                                    <div style="height: <?php echo $height_percentage; ?>%"
                                        class="<?= $prev_total !== null ? 'w-1/2' : 'w-full' ?> <?= $bar_color_cls ?> rounded-t-sm transition-all duration-300"></div>
                                    <div
                                        class="hidden group-hover:block absolute -top-10 left-1/2 -translate-x-1/2 bg-slate-900 text-white text-xs py-1 px-2 rounded shadow-lg z-10 whitespace-nowrap">
                                        <?= $period === 'this_year' ? $selected_year . ': ' : '' ?>Rp <?php echo number_format($total, 0, ',', '.'); ?>
                                        <?php if ($prev_total !== null): ?>
                                            <br><span class="text-slate-300"><?= $prev_year ?>: Rp <?php echo number_format($prev_total, 0, ',', '.'); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="flex justify-between text-xs text-slate-400 mt-2">
                            <?php foreach ($labels as $lbl): ?>
                                <span class="w-full text-center truncate"><?php echo $lbl; ?></span>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- SECTION 11.5: WIDGET DASHBOARD QUICK PRICE STATUS -->
                    <div class="lg:col-span-1 bg-surface-light dark:bg-surface-dark p-6 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between pb-4 border-b border-slate-100 dark:border-slate-800">
                                <h3 class="text-xs font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wider flex items-center gap-1.5">
                                    <span class="material-icons-round text-base text-primary">price_change</span>
                                    Status Harga Hari Ini
                                </h3>
                                <span class="w-2.5 h-2.5 rounded-full <?= $price_status === 'updated' ? 'bg-emerald-500' : 'bg-red-500 animate-ping' ?>"></span>
                            </div>

                            <div class="py-5">
                                <?php if ($price_status === 'not_updated'): ?>
                                    <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-red-100 dark:bg-red-950/50 text-red-700 dark:text-red-400 text-xs font-bold mb-3">
                                        <span class="w-2 h-2 rounded-full bg-red-500"></span>
                                        🔴 Belum Diperbarui
                                    </div>
                                    <div class="text-xs text-slate-500 dark:text-slate-400 mb-1">Terakhir Update</div>
                                    <div class="text-sm font-bold text-slate-800 dark:text-slate-200 mb-3">
                                        <?= $last_price_batch ? date('d M Y, H:i', strtotime($last_price_batch['created_at'])) : 'Belum pernah update' ?>
                                    </div>
                                    <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed">
                                        Pastikan harga pasar sudah sesuai sebelum membuka transaksi hari ini agar margin keuntungan tetap terjaga.
                                    </p>
                                <?php else: ?>
                                    <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-emerald-100 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-400 text-xs font-bold mb-3">
                                        <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
                                        🟢 Harga Sudah Diperbarui
                                    </div>
                                    <div class="text-xs text-slate-500 dark:text-slate-400 mb-1">Update Terakhir Hari Ini</div>
                                    <div class="text-sm font-bold text-slate-800 dark:text-slate-200 mb-2">
                                        <?= date('H:i', strtotime($today_price_batch['created_at'])) ?> WIB
                                    </div>
                                    <div class="space-y-1 text-xs text-slate-600 dark:text-slate-400 mb-2">
                                        <div>Produk Diperbarui: <strong class="text-slate-900 dark:text-white"><?= $today_price_batch['total_products'] ?> Produk</strong></div>
                                        <div>Admin: <strong class="text-slate-900 dark:text-white"><?= htmlspecialchars($today_price_batch['admin_name']) ?></strong></div>
                                        <div class="text-[11px] font-mono text-primary truncate">Batch: <?= htmlspecialchars($today_price_batch['batch_code']) ?></div>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="pt-4 border-t border-slate-100 dark:border-slate-800">
                            <?php if ($price_status === 'not_updated'): ?>
                                <a href="<?= BASE_URL ?>admin/daily-price-update" class="w-full py-2.5 px-4 bg-primary hover:bg-primary-dark text-white rounded-lg text-xs font-bold flex items-center justify-center gap-1.5 transition-colors shadow-sm shadow-blue-500/20">
                                    <span class="material-icons-round text-base">price_change</span>
                                    Update Harga Sekarang
                                </a>
                            <?php else: ?>
                                <div class="flex items-center gap-2">
                                    <a href="<?= BASE_URL ?>admin/price-history" class="flex-1 py-2 px-3 border border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-300 rounded-lg text-xs font-semibold text-center transition-colors">
                                        Riwayat
                                    </a>
                                    <a href="<?= BASE_URL ?>admin/daily-price-update" class="flex-1 py-2 px-3 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold text-center transition-colors shadow-sm">
                                        Update Lagi
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div
                    class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                    <div
                        class="px-6 py-5 border-b border-slate-200 dark:border-slate-800 flex flex-col md:flex-row md:items-center justify-between gap-4">
                        <h2 class="text-lg font-bold text-slate-900 dark:text-white">Pesanan Terbaru</h2>
                        <div class="flex gap-2">
                            <select onchange="window.location.href='?recent_status='+this.value"
                                class="px-7 py-1.5 text-sm bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors focus:ring-primary focus:border-primary">
                                <option value="all">Semua Status</option>
                                <option value="pending" <?php echo (isset($_GET['recent_status']) && $_GET['recent_status'] == 'pending') ? 'selected' : ''; ?>>Pending</option>
                                <option value="completed" <?php echo (isset($_GET['recent_status']) && $_GET['recent_status'] == 'completed') ? 'selected' : ''; ?>>Selesai</option>
                                <option value="cancelled" <?php echo (isset($_GET['recent_status']) && $_GET['recent_status'] == 'cancelled') ? 'selected' : ''; ?>>Batal</option>
                            </select>

                            <select onchange="if(this.value) window.open(this.value, '_blank')"
                                class="px-6 py-1.5 text-sm bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors focus:ring-primary focus:border-primary">
                                <option value="">Export</option>
                                <option value="export_dashboard?type=excel">Excel (CSV)</option>
                                <option value="export_dashboard?type=pdf">Print / PDF</option>
                            </select>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                            <thead
                                class="bg-slate-50 dark:bg-slate-800/50 text-xs uppercase font-semibold text-slate-500">
                                <tr>
                                    <th class="px-6 py-4">ID Pesanan</th>
                                    <th class="px-6 py-4">Pelanggan</th>
                                    <th class="px-6 py-4">Produk</th>
                                    <th class="px-6 py-4">Tanggal</th>
                                    <th class="px-6 py-4">Total</th>
                                    <th class="px-6 py-4">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                <?php if (mysqli_num_rows($recent_orders) > 0): ?>
                                    <?php while ($row = mysqli_fetch_assoc($recent_orders)):
                                        $status_color = 'bg-slate-100 text-slate-800';
                                        if ($row['status'] == 'completed')
                                            $status_color = 'bg-green-100 text-green-800';
                                        if ($row['status'] == 'pending')
                                            $status_color = 'bg-amber-100 text-amber-800';
                                        if ($row['status'] == 'cancelled')
                                            $status_color = 'bg-red-100 text-red-800';
                                        ?>
                                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors group">
                                            <td class="px-6 py-4 font-medium text-slate-900 dark:text-white">
                                                #<?php echo $row['id']; ?></td>
                                            <td class="px-6 py-4">
                                                <div class="flex items-center gap-3">
                                                    <div
                                                        class="w-8 h-8 rounded-full bg-blue-100 dark:bg-blue-900/30 text-blue-600 dark:text-blue-400 flex items-center justify-center font-bold text-xs uppercase">
                                                        <?php echo substr($row['customer_name'], 0, 2); ?>
                                                    </div>
                                                    <span
                                                        class="font-medium text-slate-700 dark:text-slate-200"><?php echo htmlspecialchars($row['customer_name']); ?></span>
                                                </div>
                                            </td>
                                            <td class="px-6 py-4 truncate max-w-xs text-xs text-slate-500">
                                                (Lihat detail)
                                            </td>
                                            <td class="px-6 py-4"><?php echo date('M d, Y', strtotime($row['created_at'])); ?>
                                            </td>
                                            <td class="px-6 py-4 font-medium text-slate-900 dark:text-white">Rp
                                                <?php echo number_format($row['total_amount'], 0, ',', '.'); ?>
                                            </td>
                                            <td class="px-6 py-4">
                                                <span
                                                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-medium <?php echo $status_color; ?> dark:bg-opacity-30">
                                                    <span class="w-1.5 h-1.5 rounded-full bg-current"></span>
                                                    <?php echo ucfirst($row['status']); ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="px-6 py-4 text-center text-slate-500">Tidak ada pesanan
                                            ditemukan.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($total_pages > 0):
                        $dash_pages_to_show = [];
                        if ($total_pages <= 7) {
                            for ($i = 1; $i <= $total_pages; $i++) $dash_pages_to_show[] = $i;
                        } else {
                            $dash_pages_to_show[] = 1;
                            $range_start = max(2, $recent_page - 1);
                            $range_end = min($total_pages - 1, $recent_page + 1);
                            if ($range_start > 2) $dash_pages_to_show[] = '...';
                            for ($i = $range_start; $i <= $range_end; $i++) $dash_pages_to_show[] = $i;
                            if ($range_end < $total_pages - 1) $dash_pages_to_show[] = '...';
                            $dash_pages_to_show[] = $total_pages;
                        }
                        $dash_base_url = "?" . ($recent_status_filter ? "recent_status=" . urlencode($recent_status_filter) . "&" : "") . ($period ? "period=" . urlencode($period) . "&" : "");
                    ?>
                    <div
                        class="px-6 py-4 border-t border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-800/50 flex flex-col sm:flex-row justify-between items-center gap-4">
                        <span class="text-xs text-slate-500">
                            <span class="font-semibold text-slate-700 dark:text-slate-300"><?= $recent_start + 1 ?>–<?= min($recent_start + $recent_limit, $total_orders_count) ?></span>
                            dari
                            <span class="font-semibold text-slate-700 dark:text-slate-300"><?= number_format($total_orders_count) ?></span>
                            pesanan
                        </span>
                        <nav class="flex items-center gap-1" aria-label="Pagination">
                            <?php if ($recent_page > 1): ?>
                                <a href="<?= $dash_base_url ?>page=<?= $recent_page - 1 ?>"
                                    class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700 hover:text-primary transition-all"
                                    title="Halaman sebelumnya">
                                    <span class="material-icons-round text-base">chevron_left</span>
                                </a>
                            <?php else: ?>
                                <span class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-900 text-slate-300 dark:text-slate-600 cursor-not-allowed">
                                    <span class="material-icons-round text-base">chevron_left</span>
                                </span>
                            <?php endif; ?>

                            <?php foreach ($dash_pages_to_show as $pg): ?>
                                <?php if ($pg === '...'): ?>
                                    <span class="inline-flex items-center justify-center w-8 h-8 text-xs text-slate-400 select-none">•••</span>
                                <?php elseif ($pg == $recent_page): ?>
                                    <span class="inline-flex items-center justify-center size-8 rounded-lg text-xs font-bold bg-primary text-white shadow-sm shadow-primary/30"><?= $pg ?></span>
                                <?php else: ?>
                                    <a href="<?= $dash_base_url ?>page=<?= $pg ?>"
                                        class="inline-flex items-center justify-center size-8 rounded-lg text-xs font-medium border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:bg-primary/5 hover:text-primary hover:border-primary/30 transition-all"><?= $pg ?></a>
                                <?php endif; ?>
                            <?php endforeach; ?>

                            <?php if ($recent_page < $total_pages): ?>
                                <a href="<?= $dash_base_url ?>page=<?= $recent_page + 1 ?>"
                                    class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700 hover:text-primary transition-all"
                                    title="Halaman selanjutnya">
                                    <span class="material-icons-round text-base">chevron_right</span>
                                </a>
                            <?php else: ?>
                                <span class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-900 text-slate-300 dark:text-slate-600 cursor-not-allowed">
                                    <span class="material-icons-round text-base">chevron_right</span>
                                </span>
                            <?php endif; ?>
                        </nav>
                    </div>
                    <?php endif; ?>
                </div>
                <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
            </div>
        </div>
    </main>
</body>

</html>
