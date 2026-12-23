<?php
// admin/delivery_orders.php — daftar Delivery Order per tanggal + form timbang (PODO-04, NEXUS).
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require_once ROOT_PATH . "helpers/preorder.php";
require_once ROOT_PATH . "helpers/delivery_order.php";
require_once ROOT_PATH . "includes/admin/po_common.php";

$counts = [];
$from = po_today();
$to = po_shift_date($from, 7);
$stmt = $conn->prepare("SELECT delivery_date, COUNT(*) c FROM delivery_orders WHERE status <> 'cancelled' AND delivery_date BETWEEN ? AND ? GROUP BY delivery_date");
$stmt->bind_param('ss', $from, $to);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $counts[$r['delivery_date']] = (int) $r['c'];
}
$stmt->close();

$action = $_GET['action'] ?? '';

// ============ FORM TIMBANG ============
if ($action === 'weigh') {
    $doId = (int) ($_GET['id'] ?? 0);
    $do = $doId > 0 ? do_get($conn, $doId) : null;
    $page_title = "Timbang DO";
    ?>
    <!DOCTYPE html>
    <html class="light" lang="id">

    <head>
        <?php po_render_head('Timbang DO'); ?>
    </head>

    <body class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
        <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
        <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
            <?php include ROOT_PATH . "includes/admin/header.php"; ?>
            <?php if (!$do): ?>
                <div class="flex-1 lg:overflow-y-auto p-4 md:p-6">
                    <div class="max-w-xl mx-auto bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 p-8 text-center">
                        <span class="material-icons-round text-5xl text-slate-300">search_off</span>
                        <p class="mt-3 font-bold text-slate-900 dark:text-white">DO tidak ditemukan</p>
                        <a href="<?= BASE_URL ?>admin/delivery_orders" class="inline-flex items-center mt-4 min-h-[44px] px-4 rounded-lg bg-primary text-white text-sm font-semibold">Kembali ke daftar DO</a>
                    </div>
                </div>
            <?php else:
                $isCod = (bool) $do['is_cod'];
                $isLocked = order_is_locked((string) $do['order_created_at'], $do['order_status']);
                $readOnly = $do['status'] !== 'draft' || $isLocked;
                $st = po_do_state($do);
                $wItems = array_values(array_filter($do['items'], fn($i) => $i['requires_weighing']));
                $otherItems = array_values(array_filter($do['items'], fn($i) => !$i['requires_weighing']));
                $stockMap = [];
                foreach ($wItems as $it) {
                    $q = $conn->query("SELECT stock FROM products WHERE id = " . (int) $it['product_id']);
                    $stockMap[(int) $it['product_id']] = $q && ($r = $q->fetch_assoc()) ? (float) $r['stock'] : 0.0;
                }
                // DO berikutnya yang belum ditimbang (tanggal sama)
                $nextId = 0;
                foreach (do_list($conn, $do['delivery_date'], 'draft') as $cand) {
                    if ((int) $cand['id'] !== $doId && po_do_state($cand)['key'] === 'weigh') {
                        $nextId = (int) $cand['id'];
                        break;
                    }
                }
                $backUrl = BASE_URL . 'admin/delivery_orders?date=' . $do['delivery_date'];
                $baseTotal = (float) $do['original_total'] > 0 ? (float) $do['original_total'] : (float) $do['order_total'];
                ?>
                <div class="flex-1 lg:overflow-y-auto p-4 md:p-8 pb-40 md:pb-40">
                    <div class="w-full flex flex-col gap-4">
                        <a href="<?= po_e($backUrl) ?>" class="inline-flex items-center gap-1 text-sm font-semibold text-slate-500 hover:text-slate-800 min-h-[44px]"><span class="material-icons-round text-[18px]">arrow_back</span> Daftar DO <?= po_e(po_id_date($do['delivery_date'])) ?></a>

                        <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                            <div class="flex flex-wrap items-center gap-2">
                                <h1 class="text-lg font-bold text-slate-900 dark:text-white"><?= po_e($do['do_number']) ?></h1>
                                <?= po_badge($st['label'], $st['icon'], $st['cls']) ?>
                                <?= po_pay_badge($isCod) ?>
                            </div>
                            <p class="mt-2 font-semibold text-slate-900 dark:text-white"><?= po_e($do['customer_name']) ?> <span class="font-normal text-slate-500">· <?= po_e($do['customer_phone']) ?></span></p>
                            <p class="text-sm text-slate-500 break-words"><?= po_e($do['customer_address']) ?></p>
                            <p class="text-xs text-slate-500 mt-1">Pesanan <a class="text-primary font-semibold" href="<?= BASE_URL ?>admin/orders?action=view&id=<?= (int) $do['order_id'] ?>"><?= po_e($do['order_number']) ?></a> · Kirim <?= po_e(po_id_date($do['delivery_date'], 'mid')) ?></p>
                        </div>

                        <?php if ($isLocked): ?>
                            <div class="rounded-xl border border-slate-300 bg-slate-100 p-3 text-sm text-slate-700 flex gap-2"><span class="material-icons-round text-[18px]">lock</span> Pesanan periode ini hanya bisa dilihat.</div>
                        <?php elseif ($do['status'] !== 'draft'): ?>
                            <div class="rounded-xl border border-blue-200 bg-blue-50 p-3 text-sm text-blue-800 flex gap-2"><span class="material-icons-round text-[18px]">info</span> DO sudah <?= $do['status'] === 'delivered' ? 'diterima' : 'dikirim' ?>. Berat tidak bisa diubah lagi.</div>
                        <?php endif; ?>

                        <div class="rounded-xl border p-3 text-sm flex gap-2 <?= $isCod ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-blue-200 bg-blue-50 text-blue-900' ?>">
                            <span class="material-icons-round text-[18px]"><?= $isCod ? 'payments' : 'account_balance' ?></span>
                            <span><?= $isCod ? '<strong>COD:</strong> total ikut menyesuaikan berat timbang. Itu yang ditagih ke pelanggan.' : '<strong>Transfer:</strong> harga tetap sesuai pesanan; berat timbang hanya dicatat.' ?></span>
                        </div>

                        <form id="weigh-form" onsubmit="return false" class="grid grid-cols-1 md:grid-cols-2 2xl:grid-cols-3 gap-3 items-start">
                            <?php foreach ($wItems as $it):
                                $orderedW = $it['ordered_weight'] !== null ? (float) $it['ordered_weight'] : (float) $it['weight'];
                                $curVal = $it['weighed'] ? (float) $it['weight'] : null;
                                $avail = ($stockMap[(int) $it['product_id']] ?? 0) + ($it['weighed'] ? (float) $it['weight'] : 0);
                                $unit = strtolower(trim((string) ($it['unit'] ?? 'kg'))) ?: 'kg';
                                $isInt = $unit !== 'kg';   // M-05: satuan pcs/paket/dll = bilangan bulat
                                ?>
                                <div class="item-card bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 p-4"
                                    data-id="<?= (int) $it['id'] ?>" data-ordered="<?= $orderedW ?>" data-price="<?= (float) $it['price_per_kg'] ?>" data-avail="<?= $avail ?>" data-unit="<?= po_e($unit) ?>" data-int="<?= $isInt ? '1' : '0' ?>" data-name="<?= po_e(trim($it['product_name'])) ?>">
                                    <div class="flex justify-between gap-3 items-start">
                                        <div class="min-w-0">
                                            <p class="font-bold text-slate-900 dark:text-white break-words"><?= po_e(trim($it['product_name'])) ?></p>
                                            <p class="text-xs text-slate-500 mt-0.5">Dipesan <strong><?= po_fmt_kg($orderedW) ?> <?= po_e($unit) ?></strong> · <?= po_rp($it['price_per_kg']) ?>/<?= po_e($unit) ?></p>
                                        </div>
                                        <?php if ($it['weighed']): ?><?= po_badge('Ditimbang', 'check', 'bg-green-50 text-green-700 border-green-200') ?><?php endif; ?>
                                    </div>
                                    <div class="mt-3 flex items-stretch gap-2">
                                        <button type="button" class="step min-w-[48px] min-h-[48px] rounded-lg border border-slate-300 text-xl font-bold disabled:opacity-40" data-step="<?= $isInt ? '-1' : '-0.05' ?>" aria-label="Kurangi <?= $isInt ? '1' : '0,05' ?> <?= po_e($unit) ?>" <?= $readOnly ? 'disabled' : '' ?>>−</button>
                                        <div class="relative flex-1">
                                            <input type="text" inputmode="<?= $isInt ? 'numeric' : 'decimal' ?>" autocomplete="off" class="w-input w-full min-h-[48px] rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-center text-xl font-bold tabular-nums pr-10"
                                                value="<?= $curVal !== null ? po_fmt_kg($curVal) : '' ?>" placeholder="<?= $isInt ? '0' : '0,00' ?>" aria-label="<?= $isInt ? 'Jumlah' : 'Berat timbang' ?> <?= po_e(trim($it['product_name'])) ?> (<?= po_e($unit) ?>)" <?= $readOnly ? 'readonly' : '' ?>>
                                            <span class="absolute right-3 top-1/2 -translate-y-1/2 text-sm text-slate-500 pointer-events-none"><?= po_e($unit) ?></span>
                                        </div>
                                        <button type="button" class="step min-w-[48px] min-h-[48px] rounded-lg border border-slate-300 text-xl font-bold disabled:opacity-40" data-step="<?= $isInt ? '1' : '0.05' ?>" aria-label="Tambah <?= $isInt ? '1' : '0,05' ?> <?= po_e($unit) ?>" <?= $readOnly ? 'disabled' : '' ?>>+</button>
                                    </div>
                                    <?php if (!$readOnly): ?>
                                        <button type="button" class="same mt-2 inline-flex items-center min-h-[40px] px-3 rounded-lg text-xs font-semibold text-primary bg-primary/5 hover:bg-primary/10">Sama dengan pesanan (<?= po_fmt_kg($orderedW) ?> <?= po_e($unit) ?>)</button>
                                    <?php endif; ?>
                                    <p class="delta mt-2 text-sm min-h-[20px]" aria-live="polite"></p>
                                    <p class="stockmsg text-xs mt-0.5 text-slate-500"></p>
                                </div>
                            <?php endforeach; ?>

                            <?php if ($otherItems): ?>
                                <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                                    <p class="text-xs font-semibold text-slate-500 mb-1">Item lain (tidak ditimbang)</p>
                                    <?php foreach ($otherItems as $it): ?>
                                        <p class="text-sm flex justify-between gap-3"><span><?= po_e(trim($it['product_name'])) ?></span><span class="tabular-nums"><?= po_fmt_kg($it['weight']) ?> <?= po_e($it['unit'] ?? '') ?></span></p>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($do['method'] === 'internal'): ?>
                                <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                                    <label for="courier" class="block text-sm font-semibold text-slate-900 dark:text-white">Kurir</label>
                                    <p class="text-xs text-slate-500 mb-2">Wajib diisi sebelum DO dikirim.</p>
                                    <input id="courier" list="kurir-list" autocomplete="off" value="<?= po_e($do['courier_name'] ?? '') ?>" placeholder="Nama kurir" class="w-full min-h-[48px] rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-3 text-base" <?= $readOnly ? 'readonly' : '' ?>>
                                </div>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>

                <?php if (!$readOnly): ?>
                    <div class="absolute bottom-0 inset-x-0 z-20 bg-white dark:bg-slate-900 border-t border-slate-200 dark:border-slate-800 shadow-[0_-4px_12px_rgba(0,0,0,0.06)] px-4 py-3">
                        <div class="w-full">
                            <div class="flex justify-between items-baseline mb-2 text-sm">
                                <span class="text-slate-500"><?= $isCod ? 'Total tagihan COD' : 'Total (transfer, tetap)' ?></span>
                                <span id="grand" class="text-lg font-bold text-slate-900 dark:text-white tabular-nums"><?= po_rp($baseTotal) ?></span>
                            </div>
                            <button type="button" id="save-btn" class="w-full min-h-[52px] rounded-lg bg-primary text-white font-bold text-base hover:bg-blue-700 disabled:opacity-60">
                                <?= $nextId ? 'Simpan &amp; Lanjut ke DO Berikutnya' : 'Simpan Timbangan' ?>
                            </button>
                        </div>
                    </div>
                <?php endif; ?>

                <?php po_render_common_js(po_courier_names($conn)); ?>
                <script>
                    const IS_COD = <?= $isCod ? 'true' : 'false' ?>;
                    const BASE_TOTAL = <?= json_encode($baseTotal) ?>;
                    const DO_ID = <?= (int) $doId ?>;
                    const NEXT_ID = <?= (int) $nextId ?>;
                    const BACK_URL = <?= json_encode($backUrl) ?>;
                    const READONLY = <?= $readOnly ? 'true' : 'false' ?>;
                    const fmtKg = (n) => (Math.round(n * 1000) / 1000).toString().replace('.', ',');
                    const parseKg = (s) => {
                        s = String(s).trim().replace(/\s/g, '');
                        if (!s) return null;
                        if (/^\d+(\.\d{3})+(,\d+)?$/.test(s)) s = s.replace(/\./g, '');
                        s = s.replace(',', '.');
                        const n = Number(s);
                        return isFinite(n) && n >= 0 ? Math.round(n * 100) / 100 : NaN;
                    };
                    const cards = Array.from(document.querySelectorAll('.item-card'));
                    const MAX_QTY = 999.99;   // selaras server (M-04)
                    const MAX_RATIO = 3;
                    const unitOf = (c) => c.dataset.unit || 'kg';
                    const isInt = (c) => c.dataset.int === '1';
                    // Mengembalikan teks galat (Indonesia) atau null bila nilai sah
                    function validateItem(c, v) {
                        const u = unitOf(c), ord = parseFloat(c.dataset.ordered);
                        if (v === null) return 'Isi ' + (isInt(c) ? 'jumlah' : 'berat') + ' ' + c.dataset.name + '.';
                        if (Number.isNaN(v)) return 'Isi angka yang benar' + (isInt(c) ? ' (bilangan bulat).' : ', mis. 1,25.');
                        if (v <= 0) return 'Nilai harus lebih dari 0.';
                        if (isInt(c) && !Number.isInteger(v)) return 'Satuan ' + u + ' harus bilangan bulat.';
                        if (v > MAX_QTY) return 'Maksimal ' + fmtKg(MAX_QTY) + ' ' + u + ' per item.';
                        if (ord > 0 && v > ord * MAX_RATIO + 1e-9) return 'Terlalu besar: maksimal ' + MAX_RATIO + '× pesanan (' + fmtKg(ord * MAX_RATIO) + ' ' + u + '). Periksa kembali angkanya.';
                        if (v > parseFloat(c.dataset.avail) + 1e-9) return 'Stok tidak cukup (tersedia ' + fmtKg(parseFloat(c.dataset.avail)) + ' ' + u + '). Catat stok masuk dulu.';
                        return null;
                    }

                    function recalc() {
                        let sumDelta = 0;
                        cards.forEach(c => {
                            const inp = c.querySelector('.w-input');
                            const v = parseKg(inp.value);
                            const ord = parseFloat(c.dataset.ordered), price = parseFloat(c.dataset.price), avail = parseFloat(c.dataset.avail);
                            const d = c.querySelector('.delta'), sm = c.querySelector('.stockmsg');
                            c.classList.remove('ring-2', 'ring-red-300');
                            sm.textContent = '';
                            if (v === null) { d.textContent = ''; return; }
                            const verr = validateItem(c, v);
                            if (verr && !verr.startsWith('Stok')) { d.innerHTML = '<span class="text-red-600 font-semibold">' + poEsc(verr) + '</span>'; c.classList.add('ring-2', 'ring-red-300'); return; }
                            const diff = v - ord, money = diff * price;
                            sumDelta += money;
                            const sign = diff > 0 ? '+' : (diff < 0 ? '−' : '');
                            const col = diff === 0 ? 'text-slate-500' : (diff > 0 ? 'text-amber-700' : 'text-emerald-700');
                            let txt = diff === 0 ? 'Sama dengan pesanan' : 'Selisih ' + sign + fmtKg(Math.abs(diff)) + ' ' + unitOf(c);
                            if (diff !== 0 && IS_COD) txt += ' → ' + sign + poRp(Math.abs(money)) + (isInt(c) ? ' (' + poRp(price) + '/' + unitOf(c) + ')' : '');
                            d.innerHTML = '<span class="font-semibold ' + col + '">' + txt + '</span>';
                            if (ord > 0 && Math.abs(diff) / ord > 0.2) d.innerHTML += ' <span class="text-xs text-amber-700">· beda lebih dari 20%</span>';
                            if (v > avail + 1e-9) {
                                sm.innerHTML = '<span class="text-red-600 font-semibold">Stok tersedia ' + fmtKg(avail) + ' ' + unitOf(c) + '. Catat stok masuk dulu.</span>';
                                c.classList.add('ring-2', 'ring-red-300');
                            } else sm.textContent = 'Stok tersedia ' + fmtKg(avail) + ' ' + unitOf(c);
                        });
                        const g = document.getElementById('grand');
                        if (g && IS_COD) g.textContent = poRp(BASE_TOTAL + sumDelta);
                    }
                    cards.forEach(c => {
                        const inp = c.querySelector('.w-input');
                        inp.addEventListener('input', recalc);
                        inp.addEventListener('blur', () => { const v = parseKg(inp.value); if (v !== null && !Number.isNaN(v)) inp.value = fmtKg(v); });
                        c.querySelectorAll('.step').forEach(b => b.addEventListener('click', () => {
                            let v = parseKg(inp.value); if (v === null || Number.isNaN(v)) v = parseFloat(c.dataset.ordered);
                            v = Math.max(0, Math.round((v + parseFloat(b.dataset.step)) * 100) / 100);
                            if (isInt(c)) v = Math.round(v);
                            inp.value = fmtKg(v); recalc();
                        }));
                        c.querySelector('.same')?.addEventListener('click', () => { inp.value = fmtKg(parseFloat(c.dataset.ordered)); recalc(); inp.focus(); });
                    });
                    recalc();

                    document.getElementById('save-btn')?.addEventListener('click', async function () {
                        const weights = {}; let bad = null, badMsg = '', warn = [];
                        for (const c of cards) {
                            const inp = c.querySelector('.w-input'); const v = parseKg(inp.value);
                            const verr = validateItem(c, v);
                            if (verr) { bad = c; badMsg = verr; break; }
                            const ord = parseFloat(c.dataset.ordered);
                            if (ord > 0 && Math.abs(v - ord) / ord > 0.2) warn.push(c.dataset.name + ': dipesan ' + fmtKg(ord) + ' ' + unitOf(c) + ', ditimbang ' + fmtKg(v) + ' ' + unitOf(c));
                            weights[c.dataset.id] = v;
                        }
                        if (bad) {
                            bad.scrollIntoView({ block: 'center', behavior: 'smooth' });
                            bad.querySelector('.w-input').focus();
                            return poToast(badMsg || 'Lengkapi berat semua ayam dengan benar.', 'warning');
                        }
                        if (warn.length) {
                            const okWarn = await confirmDialog({
                                title: 'Selisih berat besar',
                                message: 'Selisih lebih dari 20% dari pesanan. Sudah benar? ' + warn.join('; '),
                                confirmLabel: 'Ya, simpan',
                                cancelLabel: 'Cek lagi',
                                tone: 'primary'
                            });
                            if (!okWarn) return;
                        }
                        const body = { do_id: DO_ID, weights };
                        const cr = document.getElementById('courier');
                        if (cr && cr.value.trim()) body.courier_name = cr.value.trim();
                        poBusy(this, true);
                        const res = await poPost('weigh.php', body);
                        poBusy(this, false);
                        if (!res.ok) return Toast.error(res.message, 'Gagal menyimpan timbangan');
                        poFlash('Timbangan <?= po_e($do['do_number']) ?> tersimpan.');
                        location.href = NEXT_ID ? (PO_BASE + 'delivery_orders?action=weigh&id=' + NEXT_ID) : BACK_URL;
                    });
                </script>
            <?php endif; ?>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </main>
    </body>

    </html>
    <?php
    exit;
}

// ============ DAFTAR DO ============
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
$all = do_list($conn, $date);
$groups = ['weigh' => 0, 'ready' => 0, 'dispatched' => 0, 'delivered' => 0];
$codCollect = 0.0;
foreach ($all as &$d) {
    $d['_st'] = po_do_state($d);
    $groups[$d['_st']['key']] = ($groups[$d['_st']['key']] ?? 0) + 1;
    if ($d['is_cod'] && $d['status'] !== 'delivered') {
        $codCollect += (float) $d['order_total'];
    }
}
unset($d);
$fSt = $_GET['st'] ?? '';
$shown = $fSt && isset($groups[$fSt]) ? array_values(array_filter($all, fn($d) => $d['_st']['key'] === $fSt)) : $all;
$page_title = "Pre-Order & DO";
$cardDefs = [
    'weigh' => ['Perlu ditimbang', 'scale', 'text-amber-600'],
    'ready' => ['Siap kirim', 'inventory_2', 'text-cyan-600'],
    'dispatched' => ['Dikirim', 'local_shipping', 'text-blue-600'],
    'delivered' => ['Diterima', 'check_circle', 'text-green-600'],
];
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <?php po_render_head('Delivery Order'); ?>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php include ROOT_PATH . "includes/admin/header.php"; ?>
        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8">
            <div class="w-full flex flex-col gap-5">
                <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
                    <div>
                        <h1 class="text-xl md:text-2xl font-bold text-slate-900 dark:text-white">Delivery Order</h1>
                        <p class="text-sm text-slate-500">Pengiriman <strong class="text-slate-800 dark:text-slate-200"><?= po_e(po_id_date($date, 'full')) ?></strong></p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                    <?= po_manual_button($date) ?>
                    <?php if ($all): ?>
                            <a href="<?= BASE_URL ?>admin/print_do?mode=sj&date=<?= po_e($date) ?>" target="_blank" rel="noopener" class="inline-flex items-center gap-2 min-h-[44px] px-4 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm font-semibold hover:bg-slate-50"><span class="material-icons-round text-[18px]">description</span> Cetak Surat Jalan</a>
                            <a href="<?= BASE_URL ?>admin/print_do?mode=antar&date=<?= po_e($date) ?>" target="_blank" rel="noopener" class="inline-flex items-center gap-2 min-h-[44px] px-4 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm font-semibold hover:bg-slate-50"><span class="material-icons-round text-[18px]">route</span> Lembar Antar</a>
                    <?php endif; ?>
                    </div>
                </div>

                <?php po_render_tabs('do', $date, count($all)); ?>
                <?php po_render_date_strip(BASE_URL . 'admin/delivery_orders', $date, $counts); ?>

                <?php if (!$all): ?>
                    <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-dashed border-slate-300 dark:border-slate-700 p-10 text-center">
                        <span class="material-icons-round text-5xl text-slate-300">local_shipping</span>
                        <p class="mt-3 font-bold text-slate-900 dark:text-white">Belum ada DO untuk <?= po_e(po_id_date($date)) ?></p>
                        <p class="text-sm text-slate-500 mt-1">Buat DO dari tab Rekap PO.</p>
                        <a href="<?= BASE_URL ?>admin/preorders?date=<?= po_e($date) ?>" class="inline-flex items-center mt-4 min-h-[44px] px-4 rounded-lg bg-primary text-white text-sm font-semibold">Buka Rekap PO</a>
                    </div>
                <?php else: ?>
                    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
                        <?php foreach ($cardDefs as $k => [$lbl, $ic, $tc]): $on = $fSt === $k; ?>
                            <a href="?date=<?= po_e($date) ?><?= $on ? '' : '&st=' . $k ?>" class="rounded-xl border p-4 min-h-[88px] bg-surface-light dark:bg-surface-dark <?= $on ? 'border-primary ring-1 ring-primary' : 'border-slate-200 dark:border-slate-800 hover:bg-slate-50' ?>" <?= $on ? 'aria-current="true"' : '' ?>>
                                <p class="text-xs font-medium text-slate-500 flex items-center gap-1"><span class="material-icons-round text-[16px] <?= $tc ?>"><?= $ic ?></span><?= $lbl ?></p>
                                <p class="text-2xl font-bold text-slate-900 dark:text-white mt-1"><?= (int) $groups[$k] ?></p>
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($codCollect > 0): ?>
                        <div class="rounded-xl border border-emerald-200 bg-emerald-50 dark:bg-emerald-900/10 p-4 flex items-center gap-3 text-emerald-900 dark:text-emerald-200">
                            <span class="material-icons-round">payments</span>
                            <p class="text-sm">Tagihan COD yang harus diterima kurir: <strong class="text-base"><?= po_rp($codCollect) ?></strong></p>
                        </div>
                    <?php endif; ?>

                    <?php if ($fSt): ?>
                        <p class="text-sm text-slate-500">Filter: <strong><?= po_e($cardDefs[$fSt][0] ?? '') ?></strong> · <a class="text-primary font-semibold" href="?date=<?= po_e($date) ?>">Tampilkan semua</a></p>
                    <?php endif; ?>

                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        <?php foreach ($shown as $d):
                            $st = $d['_st'];
                            $locked = order_is_locked((string) $d['order_created_at'], $d['order_status']);
                            $js = json_encode([
                                'id' => (int) $d['id'], 'orderId' => (int) $d['order_id'], 'number' => $d['do_number'], 'customer' => $d['customer_name'],
                                'method' => $d['method'], 'courier' => $d['courier_name'], 'isCod' => (bool) $d['is_cod'], 'total' => (float) $d['order_total'],
                                'weighed' => (bool) array_filter($d['items'], fn($i) => !empty($i['requires_weighing']) && !empty($i['weighed'])),
                            ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
                            ?>
                            <article id="do-<?= (int) $d['id'] ?>" class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm p-4 flex flex-col gap-3 scroll-mt-4">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-bold text-slate-900 dark:text-white"><?= po_e($d['do_number']) ?></span>
                                    <?= po_badge($st['label'], $st['icon'], $st['cls']) ?>
                                    <?= po_pay_badge((bool) $d['is_cod']) ?>
                                    <?php if ($d['method'] === 'biteship'): ?><?= po_badge('Biteship', '', 'bg-purple-50 text-purple-700 border-purple-200') ?><?php endif; ?>
                                    <?php if ($locked): ?><?= po_badge('Hanya lihat', 'lock', 'bg-slate-100 text-slate-600 border-slate-200') ?><?php endif; ?>
                                </div>
                                <div>
                                    <p class="font-semibold text-slate-900 dark:text-white"><?= po_e($d['customer_name']) ?> <span class="font-normal text-slate-500">· <?= po_e($d['customer_phone']) ?></span></p>
                                    <p class="text-xs text-slate-500 break-words"><?= po_e($d['customer_address']) ?></p>
                                </div>
                                <ul class="text-sm space-y-0.5">
                                    <?php foreach ($d['items'] as $it): ?>
                                        <li class="flex justify-between gap-3"><span class="min-w-0 break-words"><?= po_e(trim($it['product_name'])) ?></span>
                                            <span class="tabular-nums whitespace-nowrap font-semibold"><?php
                                            $lu = po_e($it['unit'] ?: 'kg');
                                            if ($it['requires_weighing'] && $it['weighed']) echo po_fmt_kg($it['weight']) . ' ' . $lu . ' <span class="text-xs font-normal text-slate-400">(' . po_fmt_kg($it['ordered_weight']) . ')</span>';
                                            elseif ($it['requires_weighing']) echo po_fmt_kg($it['weight']) . ' ' . $lu . ' <span class="text-xs font-normal text-amber-600">belum ditimbang</span>';
                                            else echo po_fmt_kg($it['weight']) . ' ' . po_e($it['unit'] ?? '');
                                            ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                                <div class="flex items-center justify-between text-sm border-t border-slate-100 dark:border-slate-800 pt-2">
                                    <span class="text-slate-500"><?= $d['is_cod'] ? 'Tagih COD' : 'Total' ?></span>
                                    <span class="font-bold text-slate-900 dark:text-white tabular-nums"><?= po_rp($d['order_total']) ?></span>
                                </div>
                                <?php if ($d['method'] === 'internal' && !empty($d['courier_name'])): ?>
                                    <p class="text-xs text-slate-500">Kurir: <strong><?= po_e($d['courier_name']) ?></strong></p>
                                <?php endif; ?>
                                <?php if (!empty($d['receiver_name'])): ?><p class="text-xs text-slate-500">Diterima oleh: <strong><?= po_e($d['receiver_name']) ?></strong></p><?php endif; ?>
                                <div class="flex flex-wrap gap-2">
                                    <?php if ($st['key'] === 'weigh' && !$locked): ?>
                                        <a href="?action=weigh&id=<?= (int) $d['id'] ?>" class="flex-1 min-w-[140px] inline-flex items-center justify-center gap-2 min-h-[48px] rounded-lg bg-primary text-white text-sm font-bold"><span class="material-icons-round text-[18px]">scale</span> Timbang</a>
                                    <?php elseif ($st['key'] === 'ready' && !$locked): ?>
                                        <button type="button" onclick='poDispatch(<?= $js ?>, this)' class="flex-1 min-w-[140px] inline-flex items-center justify-center gap-2 min-h-[48px] rounded-lg bg-primary text-white text-sm font-bold"><span class="material-icons-round text-[18px]">local_shipping</span> <?= $d['method'] === 'biteship' ? 'Pesan Biteship' : 'Kirim' ?></button>
                                        <a href="?action=weigh&id=<?= (int) $d['id'] ?>" class="inline-flex items-center justify-center min-h-[48px] px-4 rounded-lg border border-slate-300 text-sm font-semibold">Ubah Timbangan</a>
                                    <?php elseif ($st['key'] === 'dispatched' && !$locked): ?>
                                        <button type="button" onclick='poDeliver(<?= $js ?>, this)' class="flex-1 min-w-[140px] inline-flex items-center justify-center gap-2 min-h-[48px] rounded-lg bg-emerald-600 text-white text-sm font-bold"><span class="material-icons-round text-[18px]">check_circle</span> Diterima</button>
                                    <?php else: ?>
                                        <a href="?action=weigh&id=<?= (int) $d['id'] ?>" class="inline-flex items-center justify-center min-h-[48px] px-4 rounded-lg border border-slate-300 text-sm font-semibold">Lihat Detail</a>
                                    <?php endif; ?>
                                    <?php if ($d['status'] === 'draft' && !$locked): ?>
                                        <button type="button" onclick='poCancelDo(<?= $js ?>, this)' class="inline-flex items-center justify-center gap-1 min-h-[48px] px-4 rounded-lg border border-red-300 text-red-700 text-sm font-semibold hover:bg-red-50"><span class="material-icons-round text-[18px]">cancel</span> Batalkan</button>
                                    <?php endif; ?>
                                    <a href="<?= BASE_URL ?>admin/print_do?mode=sj&id=<?= (int) $d['id'] ?>" target="_blank" rel="noopener" class="inline-flex items-center justify-center gap-1 min-h-[48px] px-4 rounded-lg border border-slate-300 dark:border-slate-700 text-sm font-semibold hover:bg-slate-50"><span class="material-icons-round text-[18px]">print</span> Surat Jalan</a>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </div>
    </main>
    <?php po_render_common_js(po_courier_names($conn)); ?>
</body>

</html>
