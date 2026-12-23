<?php
// admin/preorders.php — Rekap Pre-Order ayam per tanggal kirim (PODO-04, NEXUS).
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require_once ROOT_PATH . "helpers/preorder.php";
require_once ROOT_PATH . "helpers/delivery_order.php";
require_once ROOT_PATH . "includes/admin/po_common.php";

// Jumlah PO aktif per tanggal untuk strip (hari ini … H+7)
$counts = [];
$from = po_today();
$to = po_shift_date($from, 7);
$stmt = $conn->prepare("SELECT delivery_date, COUNT(*) c FROM orders WHERE is_preorder = 1 AND status <> 'cancelled' AND delivery_date BETWEEN ? AND ? GROUP BY delivery_date");
$stmt->bind_param('ss', $from, $to);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $counts[$r['delivery_date']] = (int) $r['c'];
}
$stmt->close();

// Tanggal bawaan: besok, atau tanggal terdekat (≥ hari ini) yang punya PO.
$date = po_valid_date($_GET['date'] ?? null);
if ($date === null) {
    $date = po_shift_date($from, 1);
    if (empty($counts[$date])) {
        ksort($counts);
        foreach ($counts as $d => $n) {
            if ($n > 0) {
                $date = $d;
                break;
            }
        }
    }
}

$recap = preorder_recap($conn, $date);
$orders = $recap['orders'];

// Stok produk & kunci periode
$stock = [];
if ($recap['products']) {
    $ids = implode(',', array_map(fn($p) => (int) $p['product_id'], $recap['products']));
    $q = $conn->query("SELECT id, stock FROM products WHERE id IN ($ids)");
    while ($q && ($r = $q->fetch_assoc())) {
        $stock[(int) $r['id']] = (float) $r['stock'];
    }
}
$locked = [];
if ($orders) {
    $ids = implode(',', array_map(fn($o) => (int) $o['id'], $orders));
    $q = $conn->query("SELECT id, created_at, status FROM orders WHERE id IN ($ids)");
    while ($q && ($r = $q->fetch_assoc())) {
        $locked[(int) $r['id']] = order_is_locked((string) $r['created_at'], $r['status']);
    }
}

// Ringkasan
$cod = 0;
$trf = 0;
$noDo = 0;
foreach ($orders as $o) {
    $o['is_cod'] ? $cod++ : $trf++;
    if (empty($o['do_id'])) {
        $noDo++;
    }
}
$doCount = 0;
$qc = $conn->prepare("SELECT COUNT(*) c FROM delivery_orders WHERE delivery_date = ? AND status <> 'cancelled'");
$qc->bind_param('s', $date);
$qc->execute();
$doCount = (int) $qc->get_result()->fetch_assoc()['c'];
$qc->close();

// Filter
$fPay = in_array($_GET['pay'] ?? '', ['cod', 'transfer'], true) ? $_GET['pay'] : '';
$fDo = in_array($_GET['do'] ?? '', ['none', 'has'], true) ? $_GET['do'] : '';
$shown = array_values(array_filter($orders, function ($o) use ($fPay, $fDo) {
    if ($fPay === 'cod' && !$o['is_cod']) return false;
    if ($fPay === 'transfer' && $o['is_cod']) return false;
    if ($fDo === 'none' && !empty($o['do_id'])) return false;
    if ($fDo === 'has' && empty($o['do_id'])) return false;
    return true;
}));
$qs = function (array $over = []) use ($date, $fPay, $fDo): string {
    $p = array_merge(['date' => $date, 'pay' => $fPay, 'do' => $fDo], $over);
    return '?' . http_build_query(array_filter($p, fn($v) => $v !== ''));
};

// Item non-ayam per pesanan (info saja)
$otherItems = [];
foreach ($shown as $o) {
    foreach ($o['items'] as $it) {
        if (!$it['requires_weighing']) {
            $otherItems[$o['id']][] = $it;
        }
    }
}

$page_title = "Pre-Order & DO";
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <?php po_render_head('Rekap Pre-Order'); ?>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php include ROOT_PATH . "includes/admin/header.php"; ?>
        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8 pb-28 md:pb-28">
            <div class="w-full flex flex-col gap-5">

                <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
                    <div>
                        <h1 class="text-xl md:text-2xl font-bold text-slate-900 dark:text-white">Rekap Pre-Order</h1>
                        <p class="text-sm text-slate-500">Pesanan ayam untuk <strong class="text-slate-800 dark:text-slate-200"><?= po_e(po_id_date($date, 'full')) ?></strong></p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                    <?= po_manual_button($date) ?>
                    <a href="<?= BASE_URL ?>admin/print_do?mode=rekap&date=<?= po_e($date) ?>" target="_blank" rel="noopener"
                        class="inline-flex items-center justify-center gap-2 min-h-[44px] px-4 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm font-semibold hover:bg-slate-50 dark:hover:bg-slate-700 <?= $orders ? '' : 'pointer-events-none opacity-50' ?>">
                        <span class="material-icons-round text-[18px]">print</span> Cetak Rekap
                    </a>
                    </div>
                </div>

                <?php po_render_tabs('rekap', $date, $doCount); ?>
                <?php po_render_date_strip(BASE_URL . 'admin/preorders', $date, $counts); ?>

                <?php if (!$orders): ?>
                    <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-dashed border-slate-300 dark:border-slate-700 p-10 text-center">
                        <span class="material-icons-round text-5xl text-slate-300">event_busy</span>
                        <p class="mt-3 font-bold text-slate-900 dark:text-white">Belum ada Pre-Order untuk <?= po_e(po_id_date($date)) ?></p>
                        <p class="text-sm text-slate-500 mt-1">Pilih tanggal lain di atas.</p>
                        <?php if ($counts): ?>
                            <?php $next = null; foreach ($counts as $d => $n) { if ($n > 0 && $d !== $date) { $next = $d; break; } } ?>
                            <?php if ($next): ?>
                                <a href="?date=<?= po_e($next) ?>" class="inline-flex items-center gap-1 mt-4 min-h-[44px] px-4 rounded-lg bg-primary text-white text-sm font-semibold">Lihat <?= po_e(po_id_date($next)) ?></a>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php else: ?>

                    <!-- Ringkasan -->
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div class="lb-kpi-card lb-glass-card rounded-xl border p-4">
                            <i class="fa-solid fa-bag-shopping lb-kpi-bg-icon text-primary" aria-hidden="true"></i>
                            <div class="relative z-10">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Pesanan</p>
                                <p class="text-2xl font-bold text-slate-900 dark:text-white mt-1.5 tabular-nums"><?= (int) $recap['order_count'] ?></p>
                                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1"><?= $cod ?> COD · <?= $trf ?> Transfer</p>
                            </div>
                        </div>
                        <div class="lb-kpi-card lb-glass-card rounded-xl border p-4">
                            <i class="fa-solid fa-scale-balanced lb-kpi-bg-icon text-blue-500" aria-hidden="true"></i>
                            <div class="relative z-10">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total ayam dipesan</p>
                                <p class="text-2xl font-bold text-slate-900 dark:text-white mt-1.5 tabular-nums"><?= po_e(po_units_text($recap['totals_by_unit'] ?? ['kg' => ['ordered' => $recap['totals']['ordered_kg']]])) ?></p>
                                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1"><?php $act = po_units_text($recap['totals_by_unit'] ?? [], 'actual'); ?><?= $act !== '0' ? 'Sudah ditimbang ' . po_e($act) : 'Belum ada yang ditimbang' ?></p>
                            </div>
                        </div>
                        <div class="lb-kpi-card lb-glass-card rounded-xl border <?= $noDo > 0 ? 'border-amber-300 dark:border-amber-700' : '' ?> p-4">
                            <i class="fa-solid fa-truck-ramp-box lb-kpi-bg-icon <?= $noDo > 0 ? 'text-amber-500' : 'text-emerald-500' ?>" aria-hidden="true"></i>
                            <div class="relative z-10">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Belum dibuat DO</p>
                                <p class="text-2xl font-bold mt-1.5 tabular-nums <?= $noDo > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-emerald-600 dark:text-emerald-400' ?>"><?= $noDo ?></p>
                                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1"><?= $noDo > 0 ? 'Pilih pesanan di bawah lalu Buat DO' : 'Semua pesanan sudah punya DO' ?></p>
                            </div>
                        </div>
                    </div>

                    <!-- Kebutuhan per produk -->
                    <section class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm">
                        <div class="px-4 py-3 border-b border-slate-200 dark:border-slate-800">
                            <h2 class="font-bold text-slate-900 dark:text-white">Kebutuhan Ayam per Produk</h2>
                            <p class="text-xs text-slate-500">Untuk belanja / potong. Berat dipesan, bukan hasil timbang.</p>
                        </div>
                        <?php $prods = $recap['products'];
                        usort($prods, fn($a, $b) => $b['ordered_kg'] <=> $a['ordered_kg']); ?>
                        <?php if (!$prods): ?>
                            <p class="p-4 text-sm text-slate-500">Tidak ada produk ayam.</p>
                        <?php else: ?>
                            <ul class="divide-y divide-slate-100 dark:divide-slate-800 md:hidden">
                                <?php foreach ($prods as $p): $st = $stock[$p['product_id']] ?? 0;
                                    $short = $st + 1e-9 < $p['ordered_kg']; ?>
                                    <li class="p-4">
                                        <div class="flex justify-between gap-3">
                                            <span class="font-semibold text-slate-900 dark:text-white"><?= po_e($p['product_name']) ?></span>
                                            <span class="font-bold tabular-nums"><?= po_fmt_kg($p['ordered_kg']) ?> <?= po_e($p['unit'] ?: 'kg') ?></span>
                                        </div>
                                        <p class="text-xs mt-1 <?= $short ? 'text-red-600 font-semibold' : 'text-slate-500' ?>"><?= (int) $p['order_count'] ?> pesanan · stok <?= po_fmt_kg($st) ?> <?= po_e($p['unit'] ?: 'kg') ?><?= $short ? ' (kurang)' : '' ?></p>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <div class="hidden md:block overflow-x-auto">
                                <table class="w-full text-sm">
                                    <thead>
                                        <tr class="text-left text-xs uppercase text-slate-500 border-b border-slate-100 dark:border-slate-800">
                                            <th class="px-4 py-2 font-semibold">Produk</th>
                                            <th class="px-4 py-2 font-semibold text-right">Pesanan</th>
                                            <th class="px-4 py-2 font-semibold text-right">Dipesan</th>
                                            <th class="px-4 py-2 font-semibold text-right">Stok</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                        <?php foreach ($prods as $p): $st = $stock[$p['product_id']] ?? 0;
                                            $short = $st + 1e-9 < $p['ordered_kg']; ?>
                                            <tr>
                                                <td class="px-4 py-2.5 font-medium text-slate-900 dark:text-white"><?= po_e($p['product_name']) ?></td>
                                                <td class="px-4 py-2.5 text-right tabular-nums"><?= (int) $p['order_count'] ?></td>
                                                <td class="px-4 py-2.5 text-right font-bold tabular-nums"><?= po_fmt_kg($p['ordered_kg']) ?> <span class="text-xs font-normal text-slate-500"><?= po_e($p['unit'] ?: 'kg') ?></span></td>
                                                <td class="px-4 py-2.5 text-right tabular-nums <?= $short ? 'text-red-600 font-bold' : '' ?>"><?= po_fmt_kg($st) ?><?= $short ? ' · kurang' : '' ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                    <tfoot>
                                        <tr class="border-t-2 border-slate-200 dark:border-slate-700 font-bold">
                                            <td class="px-4 py-2.5">Total</td>
                                            <td class="px-4 py-2.5 text-right tabular-nums"><?= (int) $recap['order_count'] ?></td>
                                            <td class="px-4 py-2.5 text-right tabular-nums"><?= po_e(po_units_text($recap['totals_by_unit'] ?? ['kg' => ['ordered' => $recap['totals']['ordered_kg']]])) ?></td>
                                            <td></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>

                    <!-- Filter -->
                    <div class="flex flex-wrap gap-2" role="group" aria-label="Filter pesanan">
                        <?php
                        $pill = function (string $label, string $href, bool $on): string {
                            $cls = $on ? 'bg-primary text-white border-primary' : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:bg-slate-50';
                            return '<a href="' . $href . '" class="inline-flex items-center min-h-[40px] px-4 rounded-full border text-sm font-semibold ' . $cls . '">' . $label . '</a>';
                        };
                        echo $pill('Semua', $qs(['pay' => '', 'do' => '']), $fPay === '' && $fDo === '');
                        echo $pill('COD', $qs(['pay' => 'cod']), $fPay === 'cod');
                        echo $pill('Transfer', $qs(['pay' => 'transfer']), $fPay === 'transfer');
                        echo $pill('Belum DO', $qs(['do' => 'none']), $fDo === 'none');
                        echo $pill('Sudah DO', $qs(['do' => 'has']), $fDo === 'has');
                        ?>
                    </div>

                    <!-- Daftar pesanan -->
                    <section class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm">
                        <div class="px-4 py-3 border-b border-slate-200 dark:border-slate-800 flex items-center justify-between gap-3">
                            <label class="flex items-center gap-3 min-h-[44px] cursor-pointer select-none">
                                <input type="checkbox" id="sel-all" class="size-5 rounded border-slate-300 text-primary focus:ring-primary">
                                <span class="text-sm font-semibold text-slate-900 dark:text-white">Pilih semua yang belum DO</span>
                            </label>
                            <span class="text-xs text-slate-500"><?= count($shown) ?> pesanan</span>
                        </div>

                        <?php if (!$shown): ?>
                            <p class="p-6 text-sm text-slate-500 text-center">Tidak ada pesanan yang cocok dengan filter.</p>
                        <?php else: ?>
                            <ul class="divide-y divide-slate-100 dark:divide-slate-800">
                                <?php foreach ($shown as $o):
                                    $hasDo = !empty($o['do_id']);
                                    $isLocked = !empty($locked[(int) $o['id']]);
                                    $canSel = !$hasDo && !$isLocked;
                                    $kgByUnit = [];
                                    foreach ($o['items'] as $it) {
                                        if ($it['requires_weighing']) { $u = strtolower($it['unit'] ?: 'kg'); $kgByUnit[$u]['ordered'] = ($kgByUnit[$u]['ordered'] ?? 0) + ($it['weighed'] ? (float) $it['ordered_weight'] : (float) $it['weight']); }
                                    }
                                    ?>
                                    <li class="p-4 flex gap-3 items-start">
                                        <div class="pt-0.5">
                                            <input type="checkbox" class="row-sel size-5 rounded border-slate-300 text-primary focus:ring-primary" value="<?= (int) $o['id'] ?>"
                                                aria-label="Pilih <?= po_e($o['order_number']) ?>" <?= $canSel ? '' : 'disabled' ?>>
                                        </div>
                                        <div class="min-w-0 flex-1">
                                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                                <a href="<?= BASE_URL ?>admin/orders?action=view&id=<?= (int) $o['id'] ?>" class="font-bold text-primary hover:underline"><?= po_e($o['order_number']) ?></a>
                                                <?= po_pay_badge((bool) $o['is_cod']) ?>
                                                <?php if ($hasDo): ?>
                                                    <a href="<?= BASE_URL ?>admin/delivery_orders?date=<?= po_e($date) ?>#do-<?= (int) $o['do_id'] ?>" class="inline-flex items-center gap-1 text-[11px] font-bold px-2 py-0.5 rounded border border-indigo-200 bg-indigo-50 text-indigo-700"><span class="material-icons-round text-[12px]">local_shipping</span><?= po_e($o['do_number']) ?> · <?= po_e(ucfirst($o['do_status'])) ?></a>
                                                <?php else: ?>
                                                    <?= po_badge('Belum DO', '', 'bg-slate-50 text-slate-600 border-slate-200') ?>
                                                <?php endif; ?>
                                                <?php if ($isLocked): ?><?= po_badge('Hanya lihat', 'lock', 'bg-slate-100 text-slate-600 border-slate-200') ?><?php endif; ?>
                                            </div>
                                            <p class="mt-1 text-sm font-semibold text-slate-900 dark:text-white"><?= po_e($o['customer_name']) ?> <span class="font-normal text-slate-500">· <?= po_e($o['customer_phone']) ?></span></p>
                                            <p class="text-xs text-slate-500 break-words"><?= po_e($o['customer_address']) ?></p>
                                            <ul class="mt-2 space-y-0.5 text-sm">
                                                <?php foreach ($o['items'] as $it): if (!$it['requires_weighing']) continue; ?>
                                                    <li class="flex justify-between gap-3"><span class="min-w-0 break-words"><?= po_e(trim($it['product_name'])) ?></span>
                                                        <span class="font-semibold tabular-nums whitespace-nowrap"><?= po_fmt_kg($it['weighed'] ? $it['ordered_weight'] : $it['weight']) ?> <?= po_e($it['unit'] ?: 'kg') ?><?= $it['weighed'] ? ' <span class="text-xs text-emerald-600">→ ' . po_fmt_kg($it['weight']) . '</span>' : '' ?></span></li>
                                                <?php endforeach; ?>
                                            </ul>
                                            <?php if (!empty($otherItems[$o['id']])): ?>
                                                <p class="mt-1 text-xs text-slate-500">+ Item lain: <?= po_e(implode(', ', array_map(fn($i) => trim($i['product_name']), $otherItems[$o['id']]))) ?></p>
                                            <?php endif; ?>
                                            <p class="mt-1 text-xs text-slate-500">Total <?= po_rp($o['total_amount']) ?> · ayam <?= po_e(po_units_text($kgByUnit)) ?></p>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            </div>
        </div>

        <!-- Bilah aksi (muncul bila ada pilihan) -->
        <div id="bulk-bar" class="hidden absolute bottom-0 inset-x-0 z-20 bg-white dark:bg-slate-900 border-t border-slate-200 dark:border-slate-800 shadow-[0_-4px_12px_rgba(0,0,0,0.06)] px-4 py-3">
            <div class="w-full flex items-center justify-between gap-3">
                <p class="text-sm font-semibold text-slate-900 dark:text-white"><span id="bulk-count">0</span> pesanan dipilih</p>
                <button type="button" id="bulk-create" class="inline-flex items-center gap-2 min-h-[48px] px-5 rounded-lg bg-primary text-white font-bold text-sm hover:bg-blue-700">
                    <span class="material-icons-round text-[18px]">add_task</span> Buat DO Terpilih
                </button>
            </div>
        </div>
        <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
    </main>

    <?php po_render_common_js(po_courier_names($conn)); ?>
    <script>
        const rows = () => Array.from(document.querySelectorAll('.row-sel:not(:disabled)'));
        const sel = () => rows().filter(c => c.checked);
        function syncBar() {
            const n = sel().length;
            document.getElementById('bulk-count').textContent = n;
            document.getElementById('bulk-bar').classList.toggle('hidden', n === 0);
            const all = document.getElementById('sel-all');
            if (all) { all.checked = n > 0 && n === rows().length; all.indeterminate = n > 0 && n < rows().length; }
        }
        document.addEventListener('change', (e) => {
            if (e.target.id === 'sel-all') rows().forEach(c => c.checked = e.target.checked);
            if (e.target.id === 'sel-all' || e.target.classList.contains('row-sel')) syncBar();
        });

        document.getElementById('bulk-create')?.addEventListener('click', async function () {
            const ids = sel().map(c => parseInt(c.value, 10));
            if (!ids.length) return;
            const r = await Swal.fire({
                title: 'Buat ' + ids.length + ' DO?',
                html: '<div class="text-left text-sm space-y-3">'
                    + '<label class="block"><span class="block text-xs font-semibold text-slate-600 mb-1">Metode pengiriman</span>'
                    + '<select id="po-method" class="w-full min-h-[48px] rounded-lg border border-slate-300 px-3 text-base">'
                    + '<option value="">Otomatis (ikuti pesanan)</option><option value="internal">Kurir sendiri</option><option value="biteship">Biteship</option></select></label>'
                    + '<label class="block"><span class="block text-xs font-semibold text-slate-600 mb-1">Nama kurir (opsional)</span>'
                    + '<input id="po-courier" list="kurir-list" autocomplete="off" class="w-full min-h-[48px] rounded-lg border border-slate-300 px-3 text-base"></label></div>',
                showCancelButton: true, confirmButtonColor: '#1d4ed8', confirmButtonText: 'Buat DO', cancelButtonText: 'Batal',
                preConfirm: () => ({ method: document.getElementById('po-method').value, courier: document.getElementById('po-courier').value.trim() })
            });
            if (!r.isConfirmed) return;
            poBusy(this, true);
            let ok = 0; const fails = [];
            for (const id of ids) {
                const body = { order_id: id };
                if (r.value.method) body.method = r.value.method;
                if (r.value.courier) body.courier_name = r.value.courier;
                const res = await poPost('create.php', body);
                if (res.ok) ok++; else {
                    const num = document.querySelector('.row-sel[value="' + id + '"]')?.getAttribute('aria-label')?.replace('Pilih ', '') || ('#' + id);
                    fails.push(num + ': ' + res.message);
                }
            }
            poBusy(this, false);
            if (fails.length) {
                Toast.queue({
                    type: ok ? 'warning' : 'error',
                    title: ok ? (ok + ' DO dibuat, ' + fails.length + ' gagal') : 'Gagal membuat DO',
                    message: fails.join('; ')
                });
            } else {
                Toast.queue({ type: 'success', title: 'DO dibuat', message: ok + ' DO berhasil dibuat.' });
            }
            location.reload();
        });
        syncBar();
    </script>
</body>

</html>
