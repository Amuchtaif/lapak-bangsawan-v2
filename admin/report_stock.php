<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";

$active_period = period_get();

// Set Week (Default to Today's Week if active period matches current year/month, else first week of active period)
// Format YYYY-Www (ISO-8601 week date)
if (isset($_GET['week']) && preg_match('/^\d{4}-W\d{2}$/', $_GET['week'])) {
    $week_param = $_GET['week'];
} else {
    $cur_y = (int) date('Y');
    $cur_m = (int) date('n');
    if ((int) $active_period['year'] === $cur_y && ($active_period['month'] === 0 || (int) $active_period['month'] === $cur_m)) {
        $week_param = date('Y-\WW');
    } else {
        $ref_month = $active_period['month'] > 0 ? (int) $active_period['month'] : 1;
        $week_param = date('o-\WW', strtotime(sprintf('%04d-%02d-04', (int) $active_period['year'], $ref_month)));
    }
}

// Parse Week to get Monday and Sunday
$dto = new DateTime();
// Set ISO week
$parts = explode('-W', $week_param);
$year = isset($parts[0]) ? (int)$parts[0] : (int)date('Y');
$week = isset($parts[1]) ? (int)$parts[1] : (int)date('W');
// Force to Monday of that week
$dto->setISODate($year, $week, 1); 
$monday_date = $dto->format('Y-m-d');
// Calculate Sunday (6 days later)
$dto->modify('+6 days');
$sunday_date = $dto->format('Y-m-d');

$selected_date = $monday_date;
$week_from = $monday_date . ' 00:00:00';
$week_to = date('Y-m-d', strtotime($sunday_date . ' +1 day')) . ' 00:00:00';

// --- 1. Complex SQL Query (stok saat ini TIDAK difilter periode; hanya penjualan & target berbasis tanggal) ---
$sql = "
SELECT 
    p.id as product_id,
    p.name as product_name,
    p.image as product_image,
    p.price as product_price,
    p.stock as current_stock,
    c.name as category_name,
    c.id as category_id,
    COALESCE(wst.target_qty_kg, 0) as target_qty,
    COALESCE(sales.sold_qty, 0) as realized_qty
FROM products p
LEFT JOIN categories c ON p.category_id = c.id
LEFT JOIN weekly_sales_targets wst ON p.id = wst.product_id AND wst.start_date = ?
LEFT JOIN (
    SELECT 
        product_id, 
        SUM(weight) as sold_qty 
    FROM order_items oi
    JOIN orders o ON oi.order_id = o.id
    WHERE o.created_at >= ? AND o.created_at < ?
      AND " . financial_final_status_sql('o') . "
    GROUP BY product_id
) sales ON p.id = sales.product_id
WHERE p.status = 'active'
ORDER BY wst.target_qty_kg DESC, p.name ASC
";

$stmt_stock = $conn->prepare($sql);
$stmt_stock->bind_param("sss", $selected_date, $week_from, $week_to);
$stmt_stock->execute();
$result = $stmt_stock->get_result();

$products_data = [];
$summary = [
    'total_stock_value_target' => 0,
    'total_realized_value' => 0,
    'total_target_weight' => 0,
    'total_realized_weight' => 0,
];

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $target = (float) $row['target_qty'];
        $realized = (float) $row['realized_qty'];
        $price = (float) $row['product_price'];

        $gap = $target - $realized;
        // Avoid division by zero
        $pct = ($target > 0) ? ($realized / $target) * 100 : 0;

        // Status Progress Target ke Realisasi
        if ($target <= 0) {
            $status_label = 'Menunggu Target';
            $status_class = 'bg-slate-100 text-slate-800';
        } elseif ($pct >= 100) {
            $status_label = 'Target Tercapai';
            $status_class = 'bg-green-100 text-green-800';
        } elseif ($pct >= 50) {
            $status_label = 'Mengejar Target';
            $status_class = 'bg-amber-100 text-amber-800';
        } else {
            $status_label = 'Belum Tercapai';
            $status_class = 'bg-red-100 text-red-800';
        }

        $row['gap'] = $gap;
        $row['percentage'] = $pct;
        $row['revenue_target'] = $target * $price;
        $row['revenue_realized'] = $realized * $price;
        $row['status_label'] = $status_label;
        $row['status_class'] = $status_class;

        $products_data[] = $row;

        // Summary Accumulation
        $summary['total_stock_value_target'] += $row['revenue_target'];
        $summary['total_realized_value'] += $row['revenue_realized'];
        $summary['total_target_weight'] += $target;
        $summary['total_realized_weight'] += $realized;
    }
}

// Efficiency Calculation
$efficiency = ($summary['total_target_weight'] > 0)
    ? ($summary['total_realized_weight'] / $summary['total_target_weight']) * 100
    : 0;

// --- 2. Mutasi Stok (dari stock_adjustments) untuk pekan yang dipilih ---
$reason_labels = [
    'Restock'   => ['label' => 'Stok Masuk',   'class' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'],
    'Initial'   => ['label' => 'Stok Awal',    'class' => 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300'],
    'Return'    => ['label' => 'Retur',        'class' => 'bg-sky-100 text-sky-700 dark:bg-sky-900/30 dark:text-sky-300'],
    'Opname'    => ['label' => 'Opname',       'class' => 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300'],
    'Shrinkage' => ['label' => 'Susut Air',    'class' => 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300'],
    'Spoilage'  => ['label' => 'Mati / Busuk', 'class' => 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'],
];
$stock_mutations = [];
$mutation_in = 0.0;
$mutation_out = 0.0;
$stmt_mut = $conn->prepare("
    SELECT sa.id, sa.product_id, sa.qty_adjusted, sa.reason, sa.notes, sa.date,
           p.name AS product_name, p.unit, u.full_name AS admin_name
    FROM stock_adjustments sa
    JOIN products p ON sa.product_id = p.id
    LEFT JOIN users u ON sa.admin_id = u.id
    WHERE sa.date >= ? AND sa.date < ?
    ORDER BY sa.date DESC
");
if ($stmt_mut) {
    $stmt_mut->bind_param("ss", $week_from, $week_to);
    $stmt_mut->execute();
    $res_mut = $stmt_mut->get_result();
    while ($m = $res_mut->fetch_assoc()) {
        $qty = (float) $m['qty_adjusted'];
        if ($qty > 0) {
            $mutation_in += $qty;
        } else {
            $mutation_out += abs($qty);
        }
        $stock_mutations[] = $m;
    }
    $stmt_mut->close();
}
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Laporan Stok Mingguan - Admin Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
    <script id="tailwind-config">
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#1d4ed8",
                        "background-light": "#f5f6f8",
                        "background-dark": "#101622",
                        "surface-light": "#ffffff",
                        "surface-dark": "#1e293b",
                    },
                    fontFamily: {
                        "display": ["Plus Jakarta Sans", "sans-serif"],
                        "mono": ["JetBrains Mono", "monospace"]
                    },
                },
            },
        }
    </script>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">

    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>

    <main class="flex-1 flex flex-col h-full relative overflow-hidden">
        <?php $page_title = "Laporan Stok & Realisasi Mingguan";
        include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 overflow-y-auto p-6 md:p-8 scroll-smooth">
            <div class="max-w-full mx-auto">

                <!-- Filter Header -->
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-8">
                    <div>
                        <h1 class="text-2xl font-bold text-slate-900 dark:text-white">Laporan Nilai Stok Mingguan</h1>
                        <p class="text-slate-500 dark:text-slate-400 mt-1">Ringkasan nilai aset stok dan realisasi
                            penjualan mingguan.</p>
                        <p class="text-xs text-primary mt-1 font-bold">
                            Periode: <?php echo date('d M Y', strtotime($monday_date)); ?> s/d <?php echo date('d M Y', strtotime($sunday_date)); ?>
                        </p>
                    </div>
                    <div class="flex items-center gap-3">
                        <form action="" method="GET" class="flex items-center gap-2">
                            <div class="relative">
                                <span
                                    class="absolute left-3 top-1/2 -translate-y-1/2 material-icons-round text-slate-400 text-sm">date_range</span>
                                <input type="week" name="week" value="<?php echo $week_param; ?>"
                                    class="pl-9 pr-4 py-2 text-sm bg-white dark:bg-slate-800 border-none rounded-lg focus:ring-2 focus:ring-primary shadow-sm text-slate-700 dark:text-white"
                                    onchange="this.form.submit()">
                            </div>
                        </form>
                        <button
                            class="px-4 py-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors shadow-sm flex items-center gap-2">
                            <span class="material-icons-round text-sm">download</span>
                            Export
                        </button>
                    </div>
                </div>

                <!-- A. Summary Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">

                    <!-- Card 1: Total Stock Value -->
                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border border-l-4 border-l-emerald-500">
                        <i class="fa-solid fa-warehouse lb-kpi-bg-icon text-emerald-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total nilai stok (target)</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-2 tabular-nums whitespace-nowrap">Rp <?php echo number_format($summary['total_stock_value_target'], 0, ',', '.'); ?></h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5">Estimasi aset target</p>
                        </div>
                    </div>

                    <!-- Card 2: Realization Value -->
                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                        <i class="fa-solid fa-wallet lb-kpi-bg-icon text-blue-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total realisasi penjualan</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-2 tabular-nums whitespace-nowrap">Rp <?php echo number_format($summary['total_realized_value'], 0, ',', '.'); ?></h3>
                            <p class="text-xs mt-1.5 <?= $efficiency >= 100 ? 'text-emerald-600 dark:text-emerald-400 font-medium' : 'text-slate-500 dark:text-slate-400' ?>">
                                <?= $efficiency >= 100 ? 'Target tercapai' : 'Sedang berjalan' ?>
                            </p>
                        </div>
                    </div>

                    <!-- Card 3: Weight Target -->
                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                        <i class="fa-solid fa-scale-balanced lb-kpi-bg-icon text-indigo-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Target berat mingguan</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-2 tabular-nums whitespace-nowrap"><?php echo number_format($summary['total_target_weight'], 1, ',', '.'); ?> <span class="text-sm font-medium text-slate-500">kg</span></h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5 tabular-nums">Terjual: <?php echo number_format($summary['total_realized_weight'], 1, ',', '.'); ?> kg</p>
                        </div>
                    </div>

                    <!-- Card 4: Total Stok Terjual -->
                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                        <i class="fa-solid fa-circle-check lb-kpi-bg-icon text-emerald-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total stok terjual</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-2 tabular-nums whitespace-nowrap"><?php echo number_format($summary['total_realized_weight'], 1, ',', '.'); ?> <span class="text-sm font-medium text-slate-500">kg</span></h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5">Realisasi pekan ini</p>
                        </div>
                    </div>

                </div>

                <!-- B. Detail Table -->
                <div
                    class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                    <div
                        class="px-6 py-4 border-b border-slate-200 dark:border-slate-800 flex justify-between items-center bg-slate-50/50 dark:bg-slate-800/50">
                        <h2 class="text-lg font-bold text-slate-900 dark:text-white">Detail Produk & Nilai</h2>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                            <thead
                                class="bg-slate-50 dark:bg-slate-800/50 text-xs uppercase font-semibold text-slate-500">
                                <tr>
                                    <th class="px-6 py-4">Produk</th>
                                    <th class="px-6 py-4">Kategori</th>
                                    <th class="px-6 py-4 text-center">Stok Terkini</th>
                                    <th class="px-6 py-4 text-right">Target (Kg)</th>
                                    <th class="px-6 py-4 pl-10">Realisasi (Kg)</th>
                                    <th class="px-6 py-4 text-right">Selisih</th>
                                    <th class="px-6 py-4 text-center">Status Progress</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                <?php if (empty($products_data)): ?>
                                    <tr>
                                        <td colspan="7" class="px-6 py-12 text-center text-slate-500 dark:text-slate-400">
                                            <span
                                                class="material-icons-round text-4xl text-slate-300 mb-2">assignment_late</span>
                                            <p>Belum ada target stok untuk tanggal ini.</p>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($products_data as $item): ?>
                                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors">
                                            <!-- Product -->
                                            <td class="px-6 py-4">
                                                <div class="flex items-center gap-3">
                                                    <div
                                                        class="size-10 rounded-lg bg-slate-100 dark:bg-slate-700 shrink-0 overflow-hidden">
                                                        <?php if ($item['product_image']): ?>
                                                            <img class="w-full h-full object-cover"
                                                                src="../<?php echo htmlspecialchars((string) $item['product_image'], ENT_QUOTES, 'UTF-8'); ?>" alt="">
                                                        <?php else: ?>
                                                            <span
                                                                class="material-icons-round text-slate-400 text-lg w-full h-full flex items-center justify-center">image</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <div>
                                                        <div class="font-medium text-slate-900 dark:text-white">
                                                            <?php echo htmlspecialchars($item['product_name']); ?>
                                                        </div>
                                                        <div class="text-xs text-slate-500">ID:
                                                            <?php echo $item['product_id']; ?>
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <!-- Category -->
                                            <td class="px-6 py-4 text-slate-500 dark:text-slate-400">
                                                <?php echo htmlspecialchars($item['category_name']); ?>
                                            </td>
                                            <!-- Current Stock -->
                                            <td class="px-6 py-4 text-center font-medium text-slate-700 dark:text-slate-300">
                                                <?php echo number_format($item['current_stock'], 0, ',', '.'); ?>
                                            </td>
                                            <!-- Target -->
                                            <td class="px-6 py-4 text-right font-medium text-slate-900 dark:text-white">
                                                <?php echo number_format($item['target_qty'], 1, ',', '.'); ?>
                                            </td>
                                            <!-- Realization & Progress -->
                                            <td class="px-6 py-4 align-middle">
                                                <div class="w-full max-w-xs">
                                                    <div class="flex items-center justify-between mb-1">
                                                        <span
                                                            class="text-sm font-bold text-slate-900 dark:text-white"><?php echo number_format($item['realized_qty'], 1, ',', '.'); ?>
                                                            kg</span>
                                                        <span
                                                            class="text-xs font-semibold <?php echo ($item['percentage'] >= 100) ? 'text-green-600' : 'text-slate-500'; ?>">
                                                            <?php echo number_format($item['percentage'], 1); ?>%
                                                        </span>
                                                    </div>
                                                    <div class="w-full bg-slate-200 dark:bg-slate-700 rounded-full h-2">
                                                        <div class="<?php
                                                        if ($item['percentage'] >= 100)
                                                            echo 'bg-green-500';
                                                        elseif ($item['percentage'] >= 50)
                                                            echo 'bg-amber-500';
                                                        else
                                                            echo 'bg-red-500';
                                                        ?> h-2 rounded-full transition-all duration-500"
                                                            style="width: <?php echo min($item['percentage'], 100); ?>%"></div>
                                                    </div>
                                                </div>
                                            </td>
                                            <!-- Gap -->
                                            <td class="px-6 py-4 text-right font-medium">
                                                <?php $text_color = ($item['gap'] > 0) ? 'text-red-500' : 'text-green-500'; ?>
                                                <span class="<?php echo $text_color; ?>">
                                                    <?php echo ($item['gap'] > 0 ? '-' : '+') . number_format(abs($item['gap']), 1, ',', '.'); ?>
                                                </span>
                                            </td>
                                            <!-- Status -->
                                            <td class="px-6 py-4 text-center">
                                                <span
                                                    class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium <?php echo $item['status_class']; ?> dark:bg-opacity-20">
                                                    <?php echo $item['status_label']; ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- C. Riwayat Mutasi Stok Pekan Ini -->
                <div
                    class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden mt-6">
                    <div
                        class="px-6 py-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap justify-between items-center gap-3 bg-slate-50/50 dark:bg-slate-800/50">
                        <div>
                            <h2 class="text-lg font-bold text-slate-900 dark:text-white">Riwayat Mutasi Stok Pekan Ini</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5 tabular-nums">
                                Masuk: <span class="font-semibold text-emerald-600">+<?php echo rtrim(rtrim(number_format($mutation_in, 2, ',', '.'), '0'), ','); ?></span>
                                &middot;
                                Keluar / Susut: <span class="font-semibold text-red-600">-<?php echo rtrim(rtrim(number_format($mutation_out, 2, ',', '.'), '0'), ','); ?></span>
                            </p>
                        </div>
                        <a href="inventory/adjust"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-primary hover:bg-blue-700 text-white text-xs font-semibold transition-colors">
                            <span class="material-icons-round text-sm" aria-hidden="true">add</span>
                            Tambah / Sesuaikan Stok
                        </a>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                            <thead class="bg-slate-50 dark:bg-slate-800/50 text-xs uppercase font-semibold text-slate-500">
                                <tr>
                                    <th class="px-6 py-3.5">Tanggal</th>
                                    <th class="px-6 py-3.5">Produk</th>
                                    <th class="px-6 py-3.5">Jumlah</th>
                                    <th class="px-6 py-3.5">Jenis</th>
                                    <th class="px-6 py-3.5">Catatan</th>
                                    <th class="px-6 py-3.5">Admin</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                <?php if (empty($stock_mutations)): ?>
                                    <tr>
                                        <td colspan="6" class="px-6 py-8 text-center text-slate-500 dark:text-slate-400">
                                            Belum ada catatan mutasi stok pada pekan ini.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($stock_mutations as $mut):
                                        $m_meta = $reason_labels[$mut['reason']] ?? ['label' => $mut['reason'], 'class' => 'bg-slate-100 text-slate-700'];
                                        $m_qty = (float) $mut['qty_adjusted'];
                                        ?>
                                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors">
                                            <td class="px-6 py-3.5 whitespace-nowrap tabular-nums">
                                                <?php echo date('d/m/Y H:i', strtotime($mut['date'])); ?>
                                            </td>
                                            <td class="px-6 py-3.5 font-medium text-slate-900 dark:text-white">
                                                <?php echo htmlspecialchars($mut['product_name'], ENT_QUOTES, 'UTF-8'); ?>
                                            </td>
                                            <td class="px-6 py-3.5 whitespace-nowrap font-bold tabular-nums <?php echo $m_qty < 0 ? 'text-red-600' : 'text-emerald-600'; ?>">
                                                <?php echo ($m_qty > 0 ? '+' : '') . rtrim(rtrim(number_format($m_qty, 2, ',', '.'), '0'), ',') . ' ' . htmlspecialchars($mut['unit'], ENT_QUOTES, 'UTF-8'); ?>
                                            </td>
                                            <td class="px-6 py-3.5 whitespace-nowrap">
                                                <span class="px-2 py-1 rounded text-[11px] font-semibold <?php echo $m_meta['class']; ?>">
                                                    <?php echo htmlspecialchars($m_meta['label'], ENT_QUOTES, 'UTF-8'); ?>
                                                </span>
                                            </td>
                                            <td class="px-6 py-3.5 text-xs text-slate-500 dark:text-slate-400 max-w-[240px]">
                                                <?php echo $mut['notes'] ? htmlspecialchars($mut['notes'], ENT_QUOTES, 'UTF-8') : '-'; ?>
                                            </td>
                                            <td class="px-6 py-3.5 whitespace-nowrap">
                                                <?php echo htmlspecialchars($mut['admin_name'] ?: '-', ENT_QUOTES, 'UTF-8'); ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
            </div>
        </div>
    </main>
</body>

</html>