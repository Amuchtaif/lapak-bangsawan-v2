<?php
require("../auth_session.php");
require_once dirname(dirname(__DIR__)) . "/config/init.php";

$page_title = "Laporan Mitra Laba";
$current_page = "consignment_report.php";

$active_period = period_get();
$period_rng = period_range($active_period);
$month = (int) $active_period['month'];
$year = (int) $active_period['year'];
$p_from = $period_rng['from'];
$p_to = $period_rng['to'];
$available_years = period_years($conn);

// Array of months for dropdown
$months = [
    0 => 'Semua Bulan',
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];

// Calculations
$grand_total_debt = 0;
$grand_total_profit = 0;
$report_data = [];

// Utang mitra memakai modal saat terjual, dengan perkiraan harga produk saat ini bila data lama kosong.
$sql = "
    SELECT 
        p.id AS product_id,
        p.name AS product_name,
        p.unit, 
        p.stock AS current_stock,
        p.price AS current_selling_price,
        pt.name AS partner_name,
        SUM(oi.weight) AS total_qty_sold,
        SUM(oi.subtotal) AS total_revenue_real, -- Real revenue from transaction (price at that time)
        SUM(" . financial_partner_cost_expression('oi', 'p') . ") AS total_debt,
        CASE WHEN SUM(oi.weight)>0 THEN SUM(" . financial_partner_cost_expression('oi', 'p') . ") / SUM(oi.weight) ELSE 0 END AS partner_price,
        SUM(CASE WHEN (oi.buy_price IS NULL OR oi.buy_price=0) AND COALESCE(p.buy_price,0)>0 THEN 1 ELSE 0 END) AS estimated_cost_items,
        SUM(CASE WHEN (oi.buy_price IS NULL OR oi.buy_price=0) AND COALESCE(p.buy_price,0)<=0 THEN 1 ELSE 0 END) AS no_cost_items
    FROM products p
    JOIN partners pt ON p.partner_id = pt.id
    JOIN order_items oi ON p.id = oi.product_id
    JOIN orders o ON oi.order_id = o.id
    WHERE p.product_type = 'consignment'
      AND " . financial_final_status_sql('o') . "
      AND o.created_at >= ?
      AND o.created_at < ?
    GROUP BY p.id, p.name, p.unit, p.stock, p.price, pt.name
    ORDER BY pt.name ASC, p.name ASC
";

$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param("ss", $p_from, $p_to);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        // Calculate Internal Profit: (Real Revenue - Calculated Debt)
        // This is more accurate than (Selling Price - Buy Price) * Qty because it respects the price AT TIME OF SALE for revenue.
        $internal_profit = $row['total_revenue_real'] - $row['total_debt'];
        
        $row['internal_profit'] = $internal_profit;
        $report_data[] = $row;
        
        $grand_total_debt += $row['total_debt'];
        $grand_total_profit += $internal_profit;
    }
    $stmt->close();
} else {
    error_log('[consignment_report] ' . $conn->error);
    $error_msg = "Laporan belum dapat dimuat. Coba muat ulang halaman.";
}

?>
<!DOCTYPE html>
<html class="light" lang="id">
<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Laporan Mitra Laba - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
    <script>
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
                    }
                },
            },
        }
    </script>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative overflow-hidden">
        <?php include ROOT_PATH . "includes/admin/header.php"; ?>
        
        <div class="flex-1 overflow-y-auto p-4 md:p-8 scroll-smooth">
            <div class="max-w-full mx-auto flex flex-col gap-6">

                <!-- Header & Filter -->
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div>
                        <h2 class="text-2xl font-bold tracking-tight text-slate-900 dark:text-white">Laporan Bulanan Mitra Laba</h2>
                        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Rekapitulasi penjualan konsinyasi dan bagi hasil.</p>
                    </div>
                    
                    <form action="" method="GET" class="relative z-20 flex flex-wrap gap-2 items-center bg-white dark:bg-surface-dark p-2 rounded-lg border border-slate-200 dark:border-slate-800 shadow-sm">
                        
                        <!-- Month Select -->
                        <div class="custom-select-wrapper relative min-w-[140px]" data-input-name="month">
                            <input type="hidden" name="month" value="<?= $month ?>">
                            <button type="button" class="custom-select-trigger w-full flex items-center justify-between px-3 py-2 text-sm bg-transparent border-0 focus:ring-0 text-slate-700 dark:text-slate-300 font-medium cursor-pointer">
                                <span class="selected-label truncate"><?= $months[$month] ?></span>
                                <span class="material-icons-round text-slate-400 text-lg selected-icon transition-transform ml-2 shrink-0">expand_more</span>
                            </button>
                            <div class="custom-select-options hidden absolute z-[110] left-0 right-0 mt-1 bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-800 rounded-lg shadow-xl max-h-60 overflow-y-auto">
                                <?php foreach ($months as $m_num => $m_name): ?>
                                    <div class="custom-option px-4 py-2 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer text-sm <?= $month == $m_num ? 'bg-primary/5 text-primary font-bold' : 'text-slate-600 dark:text-slate-400' ?>" 
                                         data-value="<?= $m_num ?>">
                                        <?= $m_name ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        
                        <div class="h-6 w-px bg-slate-200 dark:bg-slate-700"></div>

                        <!-- Year Select -->
                        <div class="custom-select-wrapper relative min-w-[100px]" data-input-name="year">
                            <input type="hidden" name="year" value="<?= $year ?>">
                            <button type="button" class="custom-select-trigger w-full flex items-center justify-between px-3 py-2 text-sm bg-transparent border-0 focus:ring-0 text-slate-700 dark:text-slate-300 font-medium cursor-pointer">
                                <span class="selected-label truncate"><?= $year ?></span>
                                <span class="material-icons-round text-slate-400 text-lg selected-icon transition-transform ml-2 shrink-0">expand_more</span>
                            </button>
                            <div class="custom-select-options hidden absolute z-[110] left-0 right-0 mt-1 bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-800 rounded-lg shadow-xl max-h-60 overflow-y-auto">
                                <?php foreach ($available_years as $y): ?>
                                    <div class="custom-option px-4 py-2 hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer text-sm <?= $year == $y ? 'bg-primary/5 text-primary font-bold' : 'text-slate-600 dark:text-slate-400' ?>" 
                                         data-value="<?= $y ?>">
                                        <?= $y ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <button type="submit" class="p-2 ml-1 bg-primary text-white rounded-md hover:bg-blue-600 transition-colors shadow-sm shadow-primary/30">
                            <span class="material-icons-round text-lg block">filter_list</span>
                        </button>
                    </form>
                </div>

                <!-- Report Table -->
                <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                                <thead class="bg-slate-50 dark:bg-slate-800/50 text-xs uppercase font-semibold text-slate-500">
                                    <tr>
                                        <th class="px-6 py-4 w-16 text-center">No</th>
                                        <th class="px-6 py-4">Nama Mitra</th>
                                        <th class="px-6 py-4">Produk</th>
                                        <th class="px-6 py-4 text-center">Sisa Stok</th>
                                        <th class="px-6 py-4 text-center">Terjual</th>
                                        <th class="px-6 py-4 text-right">Harga Rata-rata Saat Terjual</th>
                                        <th class="px-6 py-4 text-right">Total Hutang (Mitra)</th>
                                        <th class="px-6 py-4 text-right">Laba Internal</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                    <?php if (count($report_data) > 0): ?>
                                        <?php $no = 1; foreach ($report_data as $row): ?>
                                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors">
                                                <td class="px-6 py-4 text-center font-mono text-xs font-bold text-slate-400">
                                                    <?= $no++ ?>
                                                </td>
                                                <td class="px-6 py-4 font-medium text-slate-900 dark:text-white">
                                                    <?= htmlspecialchars($row['partner_name']) ?>
                                                </td>
                                                <td class="px-6 py-4">
                                                    <div class="flex flex-col">
                                                        <span class="font-medium"><?= htmlspecialchars($row['product_name']) ?></span>
                                                        <?php if ((int) $row['estimated_cost_items'] > 0): ?><small class="block text-amber-700"><?= (int) $row['estimated_cost_items'] ?> item memakai perkiraan modal dari harga produk.</small><?php endif; ?>
                                                        <?php if ((int) $row['no_cost_items'] > 0): ?><small class="block text-amber-700"><?= (int) $row['no_cost_items'] ?> item tidak punya modal sama sekali, dihitung Rp 0.</small><?php endif; ?>
                                                    </div>
                                                </td>
                                                <td class="px-6 py-4 text-center">
                                                    <?php 
                                                        $stock_class = $row['current_stock'] <= 5 ? 'text-amber-500 font-bold' : '';
                                                        if ($row['current_stock'] == 0) $stock_class = 'text-red-500 font-bold';
                                                    ?>
                                                    <span class="<?= $stock_class ?>"><?= $row['current_stock'] ?></span>
                                                </td>
                                                <td class="px-6 py-4 text-center font-bold text-slate-700 dark:text-slate-300">
                                                    <?= $row['total_qty_sold'] ?>
                                                </td>
                                                <td class="px-6 py-4 text-right">
                                                    Rp <?= number_format($row['partner_price'], 2, ',', '.') ?>
                                                </td>
                                                <td class="px-6 py-4 text-right font-medium text-red-600 dark:text-red-400 bg-red-50/50 dark:bg-red-900/10">
                                                    Rp <?= number_format($row['total_debt'], 0, ',', '.') ?>
                                                </td>
                                                <td class="px-6 py-4 text-right font-bold text-green-600 dark:text-green-400 bg-green-50/50 dark:bg-green-900/10">
                                                    Rp <?= number_format($row['internal_profit'], 0, ',', '.') ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="7" class="px-6 py-12 text-center text-slate-400">
                                                Tidak ada data penjualan konsinyasi pada periode ini.
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                                <tfoot class="bg-slate-50 dark:bg-slate-800/50 font-bold text-slate-900 dark:text-white border-t-2 border-slate-200 dark:border-slate-700">
                                    <tr>
                                        <td colspan="5" class="px-6 py-4 text-right uppercase text-xs tracking-wider">Total Keseluruhan</td>
                                        <td class="px-6 py-4 text-right text-red-600 dark:text-red-400 text-base">
                                            Rp <?= number_format($grand_total_debt, 0, ',', '.') ?>
                                        </td>
                                        <td class="px-6 py-4 text-right text-green-600 dark:text-green-400 text-base">
                                            Rp <?= number_format($grand_total_profit, 0, ',', '.') ?>
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                </div>

                <!-- Print Action (Optional) -->
                <div class="flex justify-end">
                    <button onclick="window.print()" class="flex items-center gap-2 px-4 py-2 text-sm font-medium text-slate-600 dark:text-slate-300 bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-800 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors shadow-sm no-print">
                        <span class="material-icons-round text-lg">print</span> Cetak Laporan
                    </button>
                </div>

            </div>
        </div>
    </main>

    <style>
        @media print {
            .no-print, aside, header { display: none !important; }
            main { margin: 0; padding: 0; overflow: visible !important; height: auto !important; }
            body { background: white !important; -webkit-print-color-adjust: exact; }
            table th, table td { color: black !important; }
        }
    </style>
    <script>
        // Custom Select Logic
        document.querySelectorAll('.custom-select-wrapper').forEach(wrapper => {
            const button = wrapper.querySelector('.custom-select-trigger');
            const options = wrapper.querySelector('.custom-select-options');
            const hiddenInput = wrapper.querySelector('input[type="hidden"]');
            const label = wrapper.querySelector('.selected-label');
            const icon = wrapper.querySelector('.material-icons-round');

            // Toggle Dropdown
            button.addEventListener('click', (e) => {
                e.stopPropagation();
                // Close other dropdowns
                document.querySelectorAll('.custom-select-wrapper').forEach(w => {
                    if (w !== wrapper) {
                        w.classList.remove('custom-select-active');
                        const o = w.querySelector('.custom-select-options');
                        if (o) o.classList.add('hidden');
                        const ic = w.querySelector('.material-icons-round');
                        if (ic) ic.classList.remove('rotate-180');
                    }
                });
                const isHidden = options.classList.toggle('hidden');
                wrapper.classList.toggle('custom-select-active', !isHidden);
                if (icon) icon.classList.toggle('rotate-180', !isHidden);
            });

            // Select Option
            wrapper.querySelectorAll('.custom-option').forEach(option => {
                option.addEventListener('click', (e) => {
                    e.stopPropagation();
                    const value = option.dataset.value;
                    const text = option.textContent.trim();
                    
                    const hiddenInput = wrapper.querySelector('input[type="hidden"]');
                    const label = wrapper.querySelector('.selected-label');
                    const icon = wrapper.querySelector('.material-icons-round');

                    hiddenInput.value = value;
                    label.textContent = text;
                    
                    // Visual feedback
                    wrapper.querySelectorAll('.custom-option').forEach(opt => {
                        opt.classList.remove('bg-primary/5', 'text-primary', 'font-bold');
                        opt.classList.add('text-slate-600', 'dark:text-slate-400');
                    });
                    option.classList.remove('text-slate-600', 'dark:text-slate-400');
                    option.classList.add('bg-primary/5', 'text-primary', 'font-bold');

                    wrapper.classList.remove('custom-select-active');
                    wrapper.querySelector('.custom-select-options').classList.add('hidden');
                    if (icon) icon.classList.remove('rotate-180');
                });
            });
        });

        // Close dropdowns when clicking outside
        document.addEventListener('click', () => {
            document.querySelectorAll('.custom-select-wrapper').forEach(w => w.classList.remove('custom-select-active'));
            document.querySelectorAll('.custom-select-options').forEach(opt => opt.classList.add('hidden'));
            document.querySelectorAll('.custom-select-trigger .material-icons-round').forEach(icon => icon.classList.remove('rotate-180'));
        });
    </script>
</body>
</html>
