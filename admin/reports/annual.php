<?php
// admin/reports/annual.php?year=YYYY — halaman Laporan Tahunan (lihat dulu, ekspor Excel lewat tombol).
// Angka memakai annual_summary() yang sama dengan file ekspor (helpers/annual_report.php).
// Tahun yang sudah DITUTUP memakai ringkasan final yang tersimpan saat tutup buku (fiscal_closings.summary_json).
require("../auth_session.php");
require_once dirname(dirname(__DIR__)) . "/config/init.php";
require_once ROOT_PATH . "helpers/annual_report.php";

$curYear = (int) date('Y');
$years = period_years($conn);
rsort($years);
$year = isset($_GET['year']) && preg_match('/^\d{4}$/', (string) $_GET['year']) ? (int) $_GET['year'] : (int) period_get()['year'];
if ($year < PERIOD_MIN_YEAR || $year > $curYear + 1) {
    $year = $curYear;
}
if (!in_array($year, $years, true)) {
    $years[] = $year;
    rsort($years);
}

$error = '';
$summary = null;
try {
    $summary = annual_summary($conn, $year);
} catch (Throwable $e) {
    error_log('annual page: ' . $e->getMessage());
    $error = 'Gagal memuat laporan tahunan. Silakan coba lagi.';
}

// Tahun ditutup: totals & ringkasan bulanan dari arsip final.
$fiscal = function_exists('fiscal_row') ? fiscal_row($conn, $year) : null;
$isClosed = $fiscal && $fiscal['status'] === 'closed';
$totals = $summary['totals'] ?? [];
$monthly = [];
$monthlyHeaders = [];
if ($summary) {
    $monthlyHeaders = $summary['sheets'][0]['headers'];
    $monthly = $summary['sheets'][0]['rows'];
}
if ($isClosed && !empty($fiscal['summary_json'])) {
    $saved = json_decode((string) $fiscal['summary_json'], true);
    if (is_array($saved) && isset($saved['totals'], $saved['ringkasan']['rows'])) {
        $totals = $saved['totals'];
        $monthly = $saved['ringkasan']['rows'];
        $monthlyHeaders = $saved['ringkasan']['headers'] ?? $monthlyHeaders;
    }
}
$monthTotal = $monthly ? array_pop($monthly) : null; // baris TOTAL
$hasCourierColumn = in_array('Biaya Kurir', $monthlyHeaders, true);

// Produk terlaris (10 teratas, pesanan selesai)
$topItems = [];
if ($summary) {
    foreach ($summary['sheets'][2]['rows'] as $r) {
        if (($r[0] ?? '') === 'TOTAL') continue;
        $topItems[] = $r;
        if (count($topItems) >= 10) break;
    }
}
// Biaya operasional per kategori (tidak termasuk TOTAL / INFO pembelian bahan baku)
$expByCat = [];
if ($summary) {
    foreach ($summary['sheets'][3]['rows'] as $r) {
        $tag = (string) ($r[0] ?? '');
        $catName = (string) ($r[1] ?? '');
        if ($tag === 'TOTAL' || $tag === 'INFO' || strpos($catName, '[INFO] ') === 0) continue;
        $k = $r[1] !== '' ? $r[1] : 'Lainnya';
        $expByCat[$k] = ($expByCat[$k] ?? 0) + (float) $r[3];
    }
    arsort($expByCat);
}
// Jumlah pesanan per status (semua pesanan tahun ini)
$byStatus = [];
if ($summary) {
    foreach ($summary['sheets'][1]['rows'] as $r) {
        $byStatus[$r[4]] = ($byStatus[$r[4]] ?? 0) + 1;
    }
}

$rp = static fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
$e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$maxOmset = 0.0;
foreach ($monthly as $m) {
    $maxOmset = max($maxOmset, (float) $m[2]);
}
$exportUrl = BASE_URL . 'admin/reports/annual_export?year=' . $year;
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Laporan Tahunan <?= $year ?> - Lapak Bangsawan</title>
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
                    fontFamily: { "display": ["Plus Jakarta Sans", "sans-serif"],
                        "mono": ["JetBrains Mono", "monospace"] },
                },
            },
        }
    </script>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display antialiased flex h-screen overflow-hidden">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col h-full relative overflow-hidden">
        <?php $page_title = "Laporan Tahunan";
        include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 overflow-y-auto p-4 md:p-8 scroll-smooth">
            <div class="w-full space-y-6">

                <!-- Judul, pilih tahun, ekspor -->
                <div class="bg-white dark:bg-surface-dark p-5 md:p-6 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm flex flex-col lg:flex-row lg:items-end gap-4">
                    <div class="flex-1 min-w-0">
                        <h1 class="text-xl md:text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2 flex-wrap">
                            Laporan Tahunan <?= $year ?>
                            <?php if ($isClosed): ?>
                                <span class="inline-flex items-center gap-1 text-xs font-bold px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">
                                    <span class="material-icons-round text-[14px]">lock</span>Buku ditutup — angka final
                                </span>
                            <?php elseif ($year === $curYear): ?>
                                <span class="inline-flex items-center gap-1 text-xs font-bold px-2.5 py-1 rounded-full bg-amber-50 text-amber-700 border border-amber-200">
                                    <span class="material-icons-round text-[14px]">schedule</span>Tahun berjalan — angka sementara
                                </span>
                            <?php endif; ?>
                        </h1>
                        <p class="text-sm text-slate-500 mt-1">Omset, HPP, dan laba dihitung dari pesanan berstatus Selesai &amp; Diterima. Biaya operasional berdasarkan tanggal biaya (di luar pembelian bahan baku).</p>
                    </div>
                    <form method="GET" class="flex items-end gap-3 flex-wrap">
                        <div>
                            <label for="year" class="block text-xs font-bold text-slate-500 uppercase mb-2">Tahun</label>
                            <select id="year" name="year" onchange="this.form.submit()"
                                class="min-w-[120px] min-h-[44px] rounded-xl border-slate-200 bg-slate-50 dark:bg-slate-900 focus:ring-primary focus:border-primary">
                                <?php foreach ($years as $y): ?>
                                    <option value="<?= (int) $y ?>" <?= (int) $y === $year ? 'selected' : '' ?>><?= (int) $y ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <noscript><button type="submit" class="min-h-[44px] px-4 rounded-xl border border-slate-300 font-semibold">Tampilkan</button></noscript>
                        <a href="<?= $e($exportUrl) ?>" <?= $error ? 'aria-disabled="true"' : '' ?>
                            class="min-h-[44px] bg-emerald-600 hover:bg-emerald-700 text-white px-5 rounded-xl font-bold flex items-center gap-2 transition-colors">
                            <span class="material-icons-round">file_download</span>
                            Ekspor Excel
                        </a>
                    </form>
                </div>

                <?php if ($error): ?>
                    <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"><?= $e($error) ?></div>
                <?php elseif (!empty($_GET['error'])): ?>
                    <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"><?= $e($_GET['error']) ?></div>
                <?php endif; ?>

                <?php if ($summary): ?>
                <!-- Kartu ringkasan -->
                <div class="grid grid-cols-2 lg:grid-cols-4 2xl:grid-cols-6 gap-3 md:gap-4">
                    <?php
                    $cards = [
                        ['Pesanan Selesai', number_format((int) ($totals['completed_orders'] ?? 0), 0, ',', '.'), 'shopping_bag', 'text-blue-600'],
                        ['Omset Produk', $rp($totals['product_revenue'] ?? 0), 'payments', 'text-blue-600'],
                        ['HPP', $rp($totals['hpp'] ?? 0), 'inventory_2', 'text-slate-600'],
                        ['Laba Kotor', $rp($totals['gross_profit'] ?? 0), 'trending_up', 'text-emerald-600'],
                        ['Biaya Operasional', $rp($totals['operational_expenses'] ?? 0), 'receipt_long', 'text-amber-600'],
                        ['Laba Bersih', $rp($totals['net_profit'] ?? 0), 'savings', ((float) ($totals['net_profit'] ?? 0)) < 0 ? 'text-red-600' : 'text-emerald-600'],
                    ];
                    foreach ($cards as [$label, $val, $icon, $color]): ?>
                        <div class="bg-white dark:bg-surface-dark p-4 md:p-5 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm min-w-0">
                            <div class="flex items-center gap-2 text-xs font-semibold text-slate-500"><span class="material-icons-round text-[18px] <?= $color ?>"><?= $icon ?></span><?= $e($label) ?></div>
                            <div class="mt-2 text-lg md:text-xl font-bold text-slate-900 dark:text-white tabular-nums break-words <?= $label === 'Laba Bersih' ? $color : '' ?>"><?= $e($val) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php
                $shipIn = (float) ($totals['shipping_income'] ?? 0);
                $shipCost = (float) ($totals['courier_cost'] ?? 0);
                $shipProfit = $shipIn - $shipCost;
                $invPurchase = (float) ($totals['inventory_purchase'] ?? 0);
                $missCourier = (int) ($totals['missing_courier_orders'] ?? 0);
                $estimatedCost = (int) ($totals['estimated_cost_items'] ?? 0);
                $noCost = (int) ($totals['no_cost_items'] ?? 0);
                ?>
                <p class="text-xs text-slate-500 -mt-3">Diskon <?= $e($rp($totals['discount'] ?? 0)) ?> · Ongkir diterima <?= $e($rp($shipIn)) ?> · Biaya kurir <?= $e($rp($shipCost)) ?> · Laba ongkir <?= $e($rp($shipProfit)) ?> · Total dibayar pelanggan <?= $e($rp($totals['total_paid'] ?? 0)) ?><?= $invPurchase > 0 ? ' · Info pembelian stok (tidak mengurangi laba): ' . $e($rp($invPurchase)) : '' ?></p>
                <?php if ($missCourier > 0 || $estimatedCost > 0 || $noCost > 0): ?>
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800 space-y-1">
                        <?php if ($missCourier > 0): ?><div><?= $missCourier ?> pesanan belum diisi biaya kurirnya (dihitung Rp 0 pada biaya kurir).</div><?php endif; ?>
                        <?php if ($estimatedCost > 0): ?><div><?= $estimatedCost ?> item memakai perkiraan modal dari harga produk.</div><?php endif; ?>
                        <?php if ($noCost > 0): ?><div><?= $noCost ?> item tidak punya modal sama sekali, dihitung Rp 0.</div><?php endif; ?>
                    </div>
                <?php endif; ?>

                <!-- Ringkasan per bulan -->
                <div class="bg-white dark:bg-surface-dark rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                    <div class="p-5 border-b border-slate-100 dark:border-slate-800">
                        <h2 class="font-bold text-slate-900 dark:text-white flex items-center gap-2"><span class="material-icons-round text-blue-500">calendar_month</span>Ringkasan per Bulan</h2>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm min-w-[900px]">
                            <thead class="bg-slate-50 dark:bg-slate-800/60 text-xs uppercase text-slate-500">
                                <tr>
                                    <th class="px-4 py-3 text-left">Bulan</th>
                                    <th class="px-4 py-3 text-right">Pesanan</th>
                                    <th class="px-4 py-3 text-right">Omset Produk</th>
                                    <th class="px-4 py-3 text-right">Diskon</th>
                                    <th class="px-4 py-3 text-right">Ongkir</th>
                                    <?php if ($hasCourierColumn): ?><th class="px-4 py-3 text-right">Biaya Kurir</th><?php endif; ?>
                                    <th class="px-4 py-3 text-right">HPP</th>
                                    <th class="px-4 py-3 text-right">Laba Kotor</th>
                                    <th class="px-4 py-3 text-right">Biaya Ops.</th>
                                    <th class="px-4 py-3 text-right">Laba Bersih</th>
                                    <th class="px-4 py-3 text-left w-40">Omset</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                <?php foreach ($monthly as $m):
                                    $pct = $maxOmset > 0 ? max(0, min(100, (float) $m[2] / $maxOmset * 100)) : 0; ?>
                                    <tr class="hover:bg-slate-50/60 dark:hover:bg-slate-800/40">
                                        <td class="px-4 py-2.5 font-medium text-slate-900 dark:text-white"><?= $e($m[0]) ?></td>
                                        <td class="px-4 py-2.5 text-right tabular-nums"><?= (int) $m[1] ?></td>
                                        <td class="px-4 py-2.5 text-right tabular-nums"><?= $e($rp($m[2])) ?></td>
                                        <td class="px-4 py-2.5 text-right tabular-nums"><?= $e($rp($m[3])) ?></td>
                                        <td class="px-4 py-2.5 text-right tabular-nums"><?= $e($rp($m[4])) ?></td>
                                        <?php if ($hasCourierColumn): ?><td class="px-4 py-2.5 text-right tabular-nums"><?= $e($rp($m[5])) ?></td><?php endif; ?>
                                        <td class="px-4 py-2.5 text-right tabular-nums"><?= $e($rp($m[$hasCourierColumn ? 7 : 6])) ?></td>
                                        <td class="px-4 py-2.5 text-right tabular-nums"><?= $e($rp($m[$hasCourierColumn ? 8 : 7])) ?></td>
                                        <td class="px-4 py-2.5 text-right tabular-nums"><?= $e($rp($m[$hasCourierColumn ? 9 : 8])) ?></td>
                                        <?php $netIx = $hasCourierColumn ? 10 : 9; ?><td class="px-4 py-2.5 text-right tabular-nums font-semibold <?= (float) $m[$netIx] < 0 ? 'text-red-600' : 'text-slate-900 dark:text-white' ?>"><?= $e($rp($m[$netIx])) ?></td>
                                        <td class="px-4 py-2.5"><div class="h-2 rounded-full bg-slate-100 dark:bg-slate-700 overflow-hidden"><div class="h-full bg-blue-500 rounded-full" style="width: <?= round($pct, 1) ?>%"></div></div></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <?php if ($monthTotal): ?>
                                <tfoot class="bg-slate-50 dark:bg-slate-800/60 font-bold text-slate-900 dark:text-white">
                                    <tr>
                                        <td class="px-4 py-3">Total</td>
                                        <td class="px-4 py-3 text-right tabular-nums"><?= (int) $monthTotal[1] ?></td>
                                        <td class="px-4 py-3 text-right tabular-nums"><?= $e($rp($monthTotal[2])) ?></td>
                                        <td class="px-4 py-3 text-right tabular-nums"><?= $e($rp($monthTotal[3])) ?></td>
                                        <td class="px-4 py-3 text-right tabular-nums"><?= $e($rp($monthTotal[4])) ?></td>
                                        <?php if ($hasCourierColumn): ?><td class="px-4 py-3 text-right tabular-nums"><?= $e($rp($monthTotal[5])) ?></td><?php endif; ?>
                                        <td class="px-4 py-3 text-right tabular-nums"><?= $e($rp($monthTotal[$hasCourierColumn ? 7 : 6])) ?></td>
                                        <td class="px-4 py-3 text-right tabular-nums"><?= $e($rp($monthTotal[$hasCourierColumn ? 8 : 7])) ?></td>
                                        <td class="px-4 py-3 text-right tabular-nums"><?= $e($rp($monthTotal[$hasCourierColumn ? 9 : 8])) ?></td>
                                        <?php $netIx = $hasCourierColumn ? 10 : 9; ?><td class="px-4 py-3 text-right tabular-nums <?= (float) $monthTotal[$netIx] < 0 ? 'text-red-600' : '' ?>"><?= $e($rp($monthTotal[$netIx])) ?></td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            <?php endif; ?>
                        </table>
                    </div>
                </div>

                <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
                    <!-- Produk terlaris -->
                    <div class="xl:col-span-2 bg-white dark:bg-surface-dark rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                        <div class="p-5 border-b border-slate-100 dark:border-slate-800">
                            <h2 class="font-bold text-slate-900 dark:text-white flex items-center gap-2"><span class="material-icons-round text-emerald-500">star</span>10 Produk Terlaris<?= $isClosed ? ' <span class="text-xs font-normal text-slate-400">(data terkini)</span>' : '' ?></h2>
                        </div>
                        <?php if (!$topItems): ?>
                            <p class="p-6 text-sm text-slate-500">Belum ada pesanan selesai di tahun <?= $year ?>.</p>
                        <?php else: ?>
                            <div class="overflow-x-auto">
                                <table class="w-full text-sm min-w-[560px]">
                                    <thead class="bg-slate-50 dark:bg-slate-800/60 text-xs uppercase text-slate-500">
                                        <tr><th class="px-4 py-3 text-left">Produk</th><th class="px-4 py-3 text-right">Terjual</th><th class="px-4 py-3 text-right">Pendapatan</th><th class="px-4 py-3 text-right">Laba Kotor</th></tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                        <?php foreach ($topItems as $it): ?>
                                            <tr>
                                                <td class="px-4 py-2.5 font-medium text-slate-900 dark:text-white"><?= $e(trim($it[0])) ?></td>
                                                <td class="px-4 py-2.5 text-right tabular-nums"><?= $e(rtrim(rtrim(number_format((float) $it[2], 2, ',', '.'), '0'), ',') . ' ' . $it[1]) ?></td>
                                                <td class="px-4 py-2.5 text-right tabular-nums"><?= $e($rp($it[3])) ?></td>
                                                <td class="px-4 py-2.5 text-right tabular-nums"><?= $e($rp($it[5])) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="space-y-6">
                        <!-- Biaya per kategori -->
                        <div class="bg-white dark:bg-surface-dark rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                            <div class="p-5 border-b border-slate-100 dark:border-slate-800">
                                <h2 class="font-bold text-slate-900 dark:text-white flex items-center gap-2"><span class="material-icons-round text-amber-500">receipt_long</span>Biaya per Kategori<?= $isClosed ? ' <span class="text-xs font-normal text-slate-400">(data terkini)</span>' : '' ?></h2>
                            </div>
                            <?php if (!$expByCat): ?>
                                <p class="p-6 text-sm text-slate-500">Belum ada biaya operasional di tahun <?= $year ?>.</p>
                            <?php else: ?>
                                <ul class="divide-y divide-slate-100 dark:divide-slate-800 text-sm">
                                    <?php foreach ($expByCat as $cat => $amt): ?>
                                        <li class="px-5 py-2.5 flex justify-between gap-3"><span class="truncate"><?= $e($cat) ?></span><span class="tabular-nums font-medium text-slate-900 dark:text-white"><?= $e($rp($amt)) ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>

                        <!-- Pesanan per status -->
                        <div class="bg-white dark:bg-surface-dark rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                            <div class="p-5 border-b border-slate-100 dark:border-slate-800">
                                <h2 class="font-bold text-slate-900 dark:text-white flex items-center gap-2"><span class="material-icons-round text-blue-500">fact_check</span>Semua Pesanan per Status<?= $isClosed ? ' <span class="text-xs font-normal text-slate-400">(data terkini)</span>' : '' ?></h2>
                            </div>
                            <?php if (!$byStatus): ?>
                                <p class="p-6 text-sm text-slate-500">Belum ada pesanan di tahun <?= $year ?>.</p>
                            <?php else: ?>
                                <ul class="divide-y divide-slate-100 dark:divide-slate-800 text-sm">
                                    <?php foreach ($byStatus as $st => $n): ?>
                                        <li class="px-5 py-2.5 flex justify-between gap-3"><span><?= $e($st) ?></span><span class="tabular-nums font-medium text-slate-900 dark:text-white"><?= number_format($n, 0, ',', '.') ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <p class="text-xs text-slate-500">File Excel berisi sheet Ringkasan, Pesanan, Item Terjual, Biaya Operasional, dan Konsinyasi.<?= $isClosed ? ' Untuk tahun yang sudah ditutup, file yang diunduh adalah arsip final saat tutup buku.' : '' ?></p>
                <?php endif; ?>
            </div>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </div>
    </main>
</body>

</html>
