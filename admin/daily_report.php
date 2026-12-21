<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";

$active_period = period_get();
$period_rng = period_range($active_period);
$p_from_date = $period_rng['from_date'];
$p_last_date = date('Y-m-d', strtotime($period_rng['to_date'] . ' -1 day'));
$today = date('Y-m-d');
$default_date = ($today >= $p_from_date && $today <= $p_last_date) ? $today : $p_last_date;

// Set Date (Default to Today if inside active period, else last day of period)
$date_param = isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date']) ? $_GET['date'] : $default_date;
$selected_date = $date_param;
$day_from = $selected_date . ' 00:00:00';
$day_to = date('Y-m-d', strtotime($selected_date . ' +1 day')) . ' 00:00:00';

// Derive Month and Year for the chart (support both YYYY-MM from local input and global period_get())
if (isset($_GET['month']) && preg_match('/^(\d{4})-(\d{2})$/', $_GET['month'], $m_match)) {
    $chart_year = (int) $m_match[1];
    $chart_month = (int) $m_match[2];
} else {
    $chart_year = (int) $active_period['year'];
    $chart_month = $active_period['month'] > 0 ? (int) $active_period['month'] : (int) date('n');
}
$selected_month_param = sprintf('%04d-%02d', $chart_year, $chart_month);

// Fetch Daily Sales Report for the selected date
$sql = "
SELECT 
    MIN(oi.product_id) AS product_id,
    oi.product_name,
    MAX(p.unit) AS unit,
    SUM(oi.weight) as total_qty,
    SUM(oi.subtotal) as total_sales
FROM order_items oi
JOIN orders o ON oi.order_id = o.id
LEFT JOIN products p ON oi.product_id = p.id
WHERE o.created_at >= ? AND o.created_at < ?
  AND " . financial_final_status_sql('o') . "
GROUP BY COALESCE(oi.product_id, oi.product_name), oi.product_name
ORDER BY total_sales DESC
";

$stmt_daily = $conn->prepare($sql);
$stmt_daily->bind_param("ss", $day_from, $day_to);
$stmt_daily->execute();
$result = $stmt_daily->get_result();

$report_data = [];
$total_day_sales = 0;
$unit_totals = [];

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $report_data[] = $row;
        $total_day_sales += $row['total_sales'];
        $u = strtolower(trim((string) ($row['unit'] ?? 'kg')));
        if ($u === '') $u = 'kg';
        $unit_totals[$u] = ($unit_totals[$u] ?? 0.0) + (float) $row['total_qty'];
    }
}
$unit_parts = [];
foreach ($unit_totals as $u => $qty) {
    $dec = $u === 'kg' ? 1 : 0;
    $unit_parts[] = number_format($qty, $dec, ',', '.') . ' ' . $u;
}
$unit_summary_text = $unit_parts ? implode(' · ', $unit_parts) : '0 kg';
$stmt_daily->close();

// Fetch Total Orders for the day
$stmt_ord = $conn->prepare("SELECT COUNT(*) as total_orders FROM orders o WHERE created_at >= ? AND created_at < ? AND " . financial_final_status_sql('o'));
$stmt_ord->bind_param("ss", $day_from, $day_to);
$stmt_ord->execute();
$total_orders = $stmt_ord->get_result()->fetch_assoc()['total_orders'] ?? 0;
$stmt_ord->close();

// Fetch Monthly Daily Sales (Entire Selected Month) using half-open range
$month_from = sprintf('%04d-%02d-01 00:00:00', $chart_year, $chart_month);
$month_to = date('Y-m-d 00:00:00', strtotime(sprintf('%04d-%02d-01 +1 month', $chart_year, $chart_month)));
$monthly_sales_sql = "
    SELECT 
        DATE(created_at) as sale_date,
        SUM(total_amount) as daily_total
    FROM orders 
    WHERE " . financial_final_status_sql('orders') . "
      AND created_at >= ?
      AND created_at < ?
    GROUP BY DATE(created_at)
    ORDER BY sale_date ASC
";
$stmt_ms = $conn->prepare($monthly_sales_sql);
$stmt_ms->bind_param("ss", $month_from, $month_to);
$stmt_ms->execute();
$monthly_result = $stmt_ms->get_result();
$chart_labels = [];
$chart_values = [];

// Initialize all days of the month with 0
$days_in_month = (int) date('t', strtotime($month_from));
for ($i = 1; $i <= $days_in_month; $i++) {
    $date_str = sprintf('%04d-%02d-%02d', $chart_year, $chart_month, $i);
    $chart_labels[$date_str] = $i;
    $chart_values[$date_str] = 0;
}

if ($monthly_result) {
    while ($row = $monthly_result->fetch_assoc()) {
        if (isset($chart_values[$row['sale_date']])) {
            $chart_values[$row['sale_date']] = (float)$row['daily_total'];
        }
    }
}
$stmt_ms->close();
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Laporan Harian - Admin Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
        <?php $page_title = "Laporan Penjualan Harian";
        include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 overflow-y-auto p-6 md:p-8 scroll-smooth">
            <div class="max-w-full mx-auto">

                <!-- Filter Header -->
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-8">
                    <div>
                        <h1 class="text-2xl font-bold text-slate-900 dark:text-white">Laporan Penjualan Harian</h1>
                        <p class="text-slate-500 dark:text-slate-400 mt-1">Laporan detail penjualan produk per hari.</p>
                        <p class="text-xs text-primary mt-1 font-bold italic bg-primary/10 px-2 py-1 rounded inline-block">
                            <?php echo format_date_id($selected_date); ?>
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <form action="" method="GET" class="flex flex-wrap items-center gap-3" id="filterForm">
                            <div class="relative">
                                <label class="text-[10px] font-bold text-slate-400 tracking-tight absolute -top-5 left-0">Pilih Bulan (Grafik)</label>
                                <span
                                    class="absolute left-3 top-1/2 -translate-y-1/2 material-icons-round text-slate-400 text-sm">calendar_month</span>
                                <input type="month" name="month" value="<?php echo $selected_month_param; ?>"
                                    class="pl-9 pr-4 py-2 text-sm bg-white dark:bg-slate-800 border-none rounded-lg focus:ring-2 focus:ring-primary shadow-sm text-slate-700 dark:text-white"
                                    onchange="this.form.submit()">
                            </div>
                            <div class="relative">
                                <label class="text-[10px] font-bold text-slate-400 tracking-tight absolute -top-5 left-0">Pilih Hari (Laporan)</label>
                                <span
                                    class="absolute left-3 top-1/2 -translate-y-1/2 material-icons-round text-slate-400 text-sm">calendar_today</span>
                                <input type="date" name="date" value="<?php echo $date_param; ?>"
                                    class="pl-9 pr-4 py-2 text-sm bg-white dark:bg-slate-800 border-none rounded-lg focus:ring-2 focus:ring-primary shadow-sm text-slate-700 dark:text-white"
                                    onchange="this.form.submit()">
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Summary Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                    <!-- Card 1: Total Sales Revenue -->
                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border border-l-4 border-l-primary">
                        <i class="fa-solid fa-wallet lb-kpi-bg-icon text-primary" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Penjualan produk</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-2 tabular-nums whitespace-nowrap">Rp <?php echo number_format($total_day_sales, 0, ',', '.'); ?></h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Sebelum diskon &amp; ongkir</p>
                        </div>
                    </div>

                    <!-- Card 2: Total Quantity Sold -->
                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                        <i class="fa-solid fa-scale-balanced lb-kpi-bg-icon text-blue-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Jumlah terjual per satuan</p>
                            <h3 class="text-xl font-bold text-slate-900 dark:text-white mt-2 tabular-nums truncate" title="<?php echo htmlspecialchars($unit_summary_text, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($unit_summary_text, ENT_QUOTES, 'UTF-8'); ?></h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Ringkasan unit terjual</p>
                        </div>
                    </div>

                    <!-- Card 3: Total Products Sold -->
                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                        <i class="fa-solid fa-tags lb-kpi-bg-icon text-indigo-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Jenis produk</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-2 tabular-nums"><?php echo count($report_data); ?></h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">SKU terjual hari ini</p>
                        </div>
                    </div>

                    <!-- Card 4: Total Orders -->
                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                        <i class="fa-solid fa-bag-shopping lb-kpi-bg-icon text-emerald-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total pesanan</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-2 tabular-nums"><?php echo number_format($total_orders, 0, ',', '.'); ?></h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Transaksi selesai</p>
                        </div>
                    </div>
                </div>

                <!-- Daily Sales Chart -->
                <div class="bg-surface-light dark:bg-surface-dark p-6 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm mb-8">
                    <div class="flex items-center justify-between mb-6">
                        <div>
                            <h2 class="text-lg font-bold text-slate-900 dark:text-white text-base">Tren Penjualan Bulan <?php echo date('F Y', strtotime($selected_month_param . '-01')); ?></h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">Total dibayar pelanggan per hari (sesudah diskon, termasuk ongkir)</p>
                        </div>
                        <div class="bg-primary/10 text-primary px-3 py-1 rounded-full text-xs font-bold">
                            Monthly View
                        </div>
                    </div>
                    <div class="h-[300px] w-full">
                        <canvas id="salesChart"></canvas>
                    </div>
                </div>

                <!-- Report Table -->
                <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                    <div class="px-6 py-4 border-b border-slate-200 dark:border-slate-800 flex justify-between items-center bg-slate-50/50 dark:bg-slate-800/50">
                        <h2 class="text-lg font-bold text-slate-900 dark:text-white">Rincian Penjualan Produk</h2>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                            <thead class="bg-slate-50 dark:bg-slate-800/50 text-xs uppercase font-semibold text-slate-500">
                                <tr>
                                    <th class="px-6 py-4">Nama Produk</th>
                                    <th class="px-6 py-4 text-center">Jumlah</th>
                                    <th class="px-6 py-4 text-right">Total Penjualan (Rp)</th>
                                    <th class="px-6 py-4 text-right">Rata-rata Harga / unit</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                <?php if (empty($report_data)): ?>
                                    <tr>
                                        <td colspan="4" class="px-6 py-12 text-center">
                                            <span class="material-icons-round text-4xl text-slate-300 mb-2">find_in_page</span>
                                            <p>Tidak ada data penjualan untuk tanggal ini.</p>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($report_data as $row): ?>
                                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors">
                                            <td class="px-6 py-4 font-medium text-slate-900 dark:text-white">
                                                <?php echo htmlspecialchars($row['product_name']); ?>
                                            </td>
                                            <td class="px-6 py-4 text-center font-bold">
                                                <?php echo number_format($row['total_qty'], strtolower((string) ($row['unit'] ?? 'kg')) === 'pcs' ? 0 : 1, ',', '.'); ?> <?php echo htmlspecialchars((string) ($row['unit'] ?: 'kg')); ?>
                                            </td>
                                            <td class="px-6 py-4 text-right font-bold text-primary">
                                                Rp <?php echo number_format($row['total_sales'], 0, ',', '.'); ?>
                                            </td>
                                            <td class="px-6 py-4 text-right text-slate-400">
                                                Rp <?php echo number_format((float) $row['total_qty'] > 0 ? $row['total_sales'] / $row['total_qty'] : 0, 0, ',', '.'); ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                            <?php if (!empty($report_data)): ?>
                                <tfoot class="bg-slate-50 dark:bg-slate-800/50 font-bold text-slate-900 dark:text-white">
                                    <tr>
                                        <td class="px-6 py-4 uppercase">Total Keseluruhan</td>
                                        <td class="px-6 py-4 text-center"><?php echo htmlspecialchars($unit_summary_text, ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td class="px-6 py-4 text-right">Rp <?php echo number_format($total_day_sales, 0, ',', '.'); ?></td>
                                        <td class="px-6 py-4"></td>
                                    </tr>
                                </tfoot>
                            <?php endif; ?>
                        </table>
                    </div>
                </div>

                <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
            </div>
        </div>
    </main>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const ctx = document.getElementById('salesChart').getContext('2d');
            
            // Create Gradient
            const gradient = ctx.createLinearGradient(0, 0, 0, 400);
            gradient.addColorStop(0, 'rgba(13, 89, 242, 0.2)');
            gradient.addColorStop(1, 'rgba(13, 89, 242, 0)');

            new Chart(ctx, {
                type: 'line',
                data: {
                    labels: <?php echo json_encode(array_values($chart_labels)); ?>,
                    datasets: [{
                        label: 'Total dibayar pelanggan (Rp)',
                        data: <?php echo json_encode(array_values($chart_values)); ?>,
                        borderColor: '#1d4ed8',
                        borderWidth: 3,
                        backgroundColor: gradient,
                        fill: true,
                        tension: 0.4,
                        pointBackgroundColor: '#1d4ed8',
                        pointBorderColor: '#fff',
                        pointBorderWidth: 2,
                        pointRadius: 4,
                        pointHoverRadius: 6
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            display: false
                        },
                        tooltip: {
                            backgroundColor: '#1e293b',
                            titleFont: { size: 14, weight: 'bold' },
                            bodyFont: { size: 13 },
                            padding: 12,
                            cornerRadius: 8,
                            displayColors: false,
                            callbacks: {
                                label: function(context) {
                                    let label = context.dataset.label || '';
                                    if (label) {
                                        label += ': ';
                                    }
                                    if (context.parsed.y !== null) {
                                        label += new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(context.parsed.y);
                                    }
                                    return label;
                                }
                            }
                        }
                    },
                    scales: {
                        x: {
                            grid: {
                                display: false
                            },
                            ticks: {
                                font: { size: 10 },
                                color: '#94a3b8',
                                maxRotation: 0,
                                autoSkip: true,
                                maxTicksLimit: 15
                            },
                            title: {
                                display: true,
                                text: 'Tanggal',
                                font: { size: 10, weight: 'bold' },
                                color: '#94a3b8'
                            }
                        },
                        y: {
                            beginAtZero: true,
                            grid: {
                                borderDash: [5, 5],
                                color: 'rgba(148, 163, 184, 0.1)'
                            },
                            ticks: {
                                font: { size: 11 },
                                color: '#94a3b8',
                                callback: function(value) {
                                    if (value >= 1000000) return 'Rp ' + (value / 1000000) + 'jt';
                                    if (value >= 1000) return 'Rp ' + (value / 1000) + 'rb';
                                    return 'Rp ' + value;
                                }
                            }
                        }
                    }
                }
            });
        });
    </script>
</body>

</html>
