<?php
// admin/preorder_new.php — Input Pre-Order manual oleh admin (PODO-08, NEXUS). Simpan → admin/do_api/create_order.php.
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require_once ROOT_PATH . "helpers/preorder.php";
require_once ROOT_PATH . "includes/admin/po_common.php";

// Produk aktif (harga/stok/satuan dari DB; tampilan saja, harga final dihitung server)
$products = [];
$q = $conn->query("SELECT id, name, unit, price, stock, category_id FROM products WHERE status = 'active' AND (is_package = 0 OR is_package IS NULL) ORDER BY name");
while ($q && ($r = $q->fetch_assoc())) {
    $products[] = [
        'id' => (int) $r['id'],
        'name' => trim($r['name']),
        'unit' => strtolower(trim((string) $r['unit'])) ?: 'kg',
        'price' => (float) $r['price'],
        'stock' => (float) $r['stock'],
        'po' => preorder_is_poultry_category((int) $r['category_id']),
    ];
}
$today = po_today();
$dates = [];
for ($i = 0; $i <= 7; $i++) {
    $d = po_shift_date($today, $i);
    $dates[] = ['date' => $d, 'label' => $i === 0 ? 'Hari ini' : ($i === 1 ? 'Besok' : explode(', ', po_id_date($d))[0]), 'sub' => po_id_date($d)];
}
$defDate = po_valid_date($_GET['date'] ?? null);
if ($defDate === null || $defDate < $today || $defDate > po_shift_date($today, 7)) {
    $defDate = po_shift_date($today, 1);
}
$page_title = "Input PO Manual";
$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <?php po_render_head('Input PO Manual'); ?>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php include ROOT_PATH . "includes/admin/header.php"; ?>
        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8 pb-36 md:pb-36" style="overflow-anchor:none">
            <div class="w-full flex flex-col gap-5">
                <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
                    <div>
                        <a href="<?= BASE_URL ?>admin/preorders?date=<?= po_e($defDate) ?>" class="inline-flex items-center gap-1 text-sm font-semibold text-slate-500 hover:text-slate-800 min-h-[40px]"><span class="material-icons-round text-[18px]">arrow_back</span> Rekap PO</a>
                        <h1 class="text-xl md:text-2xl font-bold text-slate-900 dark:text-white">Input Pre-Order Manual</h1>
                        <p class="text-sm text-slate-500">Untuk pesanan lewat WhatsApp / telepon. Pesanan masuk ke Rekap PO dan bisa dibuatkan DO.</p>
                    </div>
                </div>

                <div class="grid grid-cols-1 xl:grid-cols-3 gap-5 items-start">
                    <div class="xl:col-span-2 flex flex-col gap-5">

                        <!-- Pelanggan -->
                        <section class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm p-4 md:p-5">
                            <h2 class="font-bold text-slate-900 dark:text-white mb-3">1. Pelanggan</h2>
                            <div class="relative">
                                <label for="cust-search" class="block text-xs font-semibold text-slate-600 mb-1">Cari pelanggan lama (nama / WhatsApp)</label>
                                <input id="cust-search" type="search" autocomplete="off" placeholder="Ketik minimal 2 huruf" class="w-full min-h-[48px] rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-3 text-base">
                                <ul id="cust-results" class="hidden absolute z-30 left-0 right-0 mt-1 max-h-64 overflow-y-auto bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg shadow-lg divide-y divide-slate-100"></ul>
                            </div>
                            <div id="cust-chosen" class="hidden mt-3 rounded-lg bg-emerald-50 border border-emerald-200 p-3 text-sm text-emerald-900 flex items-center justify-between gap-3">
                                <span>Pelanggan lama: <strong id="cust-chosen-name"></strong></span>
                                <button type="button" id="cust-clear" class="min-h-[40px] px-3 rounded-lg border border-emerald-300 text-xs font-semibold">Ganti / isi baru</button>
                            </div>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mt-4">
                                <div>
                                    <label for="c-name" class="block text-xs font-semibold text-slate-600 mb-1">Nama</label>
                                    <input id="c-name" autocomplete="off" class="w-full min-h-[48px] rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-3 text-base">
                                </div>
                                <div>
                                    <label for="c-phone" class="block text-xs font-semibold text-slate-600 mb-1">Nomor WhatsApp</label>
                                    <input id="c-phone" type="tel" inputmode="tel" autocomplete="off" placeholder="08123456789" class="w-full min-h-[48px] rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-3 text-base">
                                </div>
                                <div class="md:col-span-2">
                                    <label for="c-addr" class="block text-xs font-semibold text-slate-600 mb-1">Alamat lengkap</label>
                                    <textarea id="c-addr" rows="2" class="w-full rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-3 py-2 text-base"></textarea>
                                </div>
                            </div>
                        </section>

                        <!-- Item -->
                        <section class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm p-4 md:p-5">
                            <h2 class="font-bold text-slate-900 dark:text-white mb-1">2. Item Pesanan</h2>
                            <p class="text-xs text-slate-500 mb-3">Minimal 1 produk ayam (Pre-Order). Boleh dicampur produk lain.</p>
                            <div class="relative">
                                <label for="prod-search" class="block text-xs font-semibold text-slate-600 mb-1">Cari produk</label>
                                <input id="prod-search" type="search" autocomplete="off" placeholder="Ketik nama produk" class="w-full min-h-[48px] rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-3 text-base">
                                <ul id="prod-results" class="hidden absolute z-30 left-0 right-0 mt-1 max-h-72 overflow-y-auto bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg shadow-lg divide-y divide-slate-100"></ul>
                            </div>
                            <ul id="items" class="mt-4 grid grid-cols-1 md:grid-cols-2 gap-3"></ul>
                            <p id="items-empty" class="mt-4 text-sm text-slate-500 text-center py-6 border border-dashed border-slate-300 rounded-lg">Belum ada item. Cari produk di atas.</p>
                        </section>

                        <!-- Tanggal -->
                        <section class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm p-4 md:p-5">
                            <h2 class="font-bold text-slate-900 dark:text-white mb-1">3. Tanggal Kirim</h2>
                            <p class="text-xs text-slate-500 mb-3">Admin bisa memilih hari ini sampai H+7 (tanpa batas jam 17:00).</p>
                            <fieldset class="grid grid-cols-4 md:grid-cols-8 gap-2" id="date-chips" role="radiogroup" aria-label="Tanggal kirim">
                                <legend class="sr-only">Pilih tanggal kirim</legend>
                                <?php foreach ($dates as $d): ?>
                                    <button type="button" role="radio" aria-checked="<?= $d['date'] === $defDate ? 'true' : 'false' ?>" tabindex="<?= $d['date'] === $defDate ? '0' : '-1' ?>" data-date="<?= po_e($d['date']) ?>" class="date-choice flex flex-col items-center justify-center min-h-[64px] rounded-xl border border-slate-200 dark:border-slate-700 text-center px-1 focus-visible:ring-2 focus-visible:ring-primary <?= $d['date'] === $defDate ? 'border-primary bg-primary/5 ring-1 ring-primary' : '' ?>">
                                            <span class="text-[11px] font-semibold text-slate-500"><?= po_e($d['label']) ?></span>
                                            <span class="text-sm font-bold text-slate-900 dark:text-white"><?= po_e(explode(', ', $d['sub'])[1] ?? $d['sub']) ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </fieldset>
                        </section>
                    </div>

                    <div class="flex flex-col gap-5 xl:sticky xl:top-0">
                        <!-- Pembayaran -->
                        <section class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm p-4 md:p-5">
                            <h2 class="font-bold text-slate-900 dark:text-white mb-3">4. Pembayaran &amp; Ongkir</h2>
                            <fieldset class="grid grid-cols-2 gap-2" id="pay-choices" role="radiogroup" aria-label="Metode pembayaran">
                                <legend class="sr-only">Metode pembayaran</legend>
                                <button type="button" role="radio" aria-checked="true" tabindex="0" data-pay="cod" class="pay-choice flex flex-col min-h-[64px] justify-center rounded-xl border border-slate-200 dark:border-slate-700 px-3 text-left focus-visible:ring-2 focus-visible:ring-primary border-primary bg-primary/5 ring-1 ring-primary"><strong class="text-sm text-slate-900 dark:text-white">COD</strong><span class="text-xs text-slate-500">Bayar saat diterima</span></button>
                                <button type="button" role="radio" aria-checked="false" tabindex="-1" data-pay="transfer" class="pay-choice flex flex-col min-h-[64px] justify-center rounded-xl border border-slate-200 dark:border-slate-700 px-3 text-left focus-visible:ring-2 focus-visible:ring-primary"><strong class="text-sm text-slate-900 dark:text-white">Transfer</strong><span class="text-xs text-slate-500">Belum dibayar</span></button>
                            </fieldset>
                            <p id="pay-note" class="mt-2 text-xs text-slate-500"></p>
                            <label for="ship" class="block text-xs font-semibold text-slate-600 mt-4 mb-1">Ongkir (Rp, kurir toko)</label>
                            <input id="ship" type="text" inputmode="numeric" value="0" class="w-full min-h-[48px] rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-3 text-base tabular-nums">
                            <label for="notes" class="block text-xs font-semibold text-slate-600 mt-4 mb-1">Catatan (opsional)</label>
                            <textarea id="notes" rows="2" maxlength="500" class="w-full rounded-lg border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-3 py-2 text-base"></textarea>
                        </section>

                        <section class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm p-4 md:p-5">
                            <h2 class="font-bold text-slate-900 dark:text-white mb-3">Ringkasan</h2>
                            <dl class="text-sm space-y-1.5">
                                <div class="flex justify-between"><dt class="text-slate-500">Subtotal</dt><dd id="s-sub" class="font-semibold tabular-nums">Rp 0</dd></div>
                                <div class="flex justify-between"><dt class="text-slate-500">Ongkir</dt><dd id="s-ship" class="font-semibold tabular-nums">Rp 0</dd></div>
                                <div class="flex justify-between"><dt class="text-slate-500">Tanggal kirim</dt><dd id="s-date" class="font-semibold"></dd></div>
                                <div class="flex justify-between border-t border-slate-200 pt-2 text-base"><dt id="s-total-l" class="font-bold text-slate-900 dark:text-white">Estimasi total</dt><dd id="s-total" class="font-black text-slate-900 dark:text-white tabular-nums">Rp 0</dd></div>
                            </dl>
                            <p class="mt-2 text-xs text-slate-500">Estimasi. Harga final dihitung server (termasuk diskon grosir); ayam COD mengikuti berat timbang.</p>
                        </section>
                    </div>
                </div>
            </div>
        </div>

        <div class="absolute bottom-0 inset-x-0 z-20 bg-white dark:bg-slate-900 border-t border-slate-200 dark:border-slate-800 shadow-[0_-4px_12px_rgba(0,0,0,0.06)] px-4 py-3">
            <div class="w-full flex items-center justify-between gap-3">
                <div class="text-sm"><span class="text-slate-500">Estimasi</span> <strong id="bar-total" class="text-lg text-slate-900 dark:text-white tabular-nums">Rp 0</strong></div>
                <button type="button" id="save" class="min-h-[52px] px-6 rounded-lg bg-primary text-white font-bold hover:bg-blue-700 disabled:opacity-60">Simpan Pesanan</button>
            </div>
        </div>
        <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
    </main>

    <?php po_render_common_js([]); ?>
    <script>
        const PRODUCTS = <?= json_encode($products, $flags) ?>;
        const DATE_LABELS = <?= json_encode(array_column($dates, 'sub', 'date'), $flags) ?>;
        let selectedDate = <?= json_encode($defDate, $flags) ?>;
        let selectedPay = 'cod';
        const FORM_DATA_URL = PO_BASE + 'do_api/form_data.php';
        const newKey = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2);
        let idemKey = newKey();
        // M-01: halaman dipulihkan dari cache (tombol Back) → kunci baru agar pesanan berikutnya tidak tertukar dengan yang lama.
        window.addEventListener('pageshow', (e) => { if (e.persisted) idemKey = newKey(); });
        const items = []; // {id, qty}
        let customerId = null;

        const $ = (id) => document.getElementById(id);
        // Gulir hanya panel konten PO, bukan dokumen/halaman utama. scrollIntoView() bisa
        // ikut memindahkan ancestor dan menggeser viewport saat kartu item berubah tinggi.
        const revealList = (ul, input) => requestAnimationFrame(() => {
            const bar = document.querySelector('.absolute.bottom-0.inset-x-0');
            const limit = bar ? bar.getBoundingClientRect().top : window.innerHeight;
            const pane = input.closest('main')?.querySelector('.flex-1.overflow-y-auto');
            const overflow = ul.getBoundingClientRect().bottom - (limit - 12);
            if (pane && overflow > 0) pane.scrollTop += overflow;
        });
        const fmtQty = (n) => (Math.round(n * 1000) / 1000).toString().replace('.', ',');
        const parseQty = (s) => { s = String(s).trim().replace(',', '.'); if (!s) return null; const n = Number(s); return isFinite(n) ? n : NaN; };
        const prod = (id) => PRODUCTS.find(p => p.id === id);
        const isInt = (p) => p.unit !== 'kg';

        // Pesan galat per kode (Bahasa Indonesia)
        const ERR = {
            no_preorder_item: 'Tambahkan minimal 1 produk ayam (Pre-Order).',
            delivery_date_invalid: 'Tanggal kirim tidak valid. Pilih hari ini sampai H+7.',
            delivery_date_required: 'Pilih tanggal kirim.',
            invalid_phone: 'Nomor WhatsApp tidak valid. Contoh: 08123456789.',
            invalid_item: 'Ada item yang tidak valid. Periksa produk dan jumlahnya.',
            insufficient_stock: 'Stok produk non-ayam tidak cukup. Kurangi jumlah atau catat stok masuk.',
            customer_required: 'Isi data pelanggan (nama, WhatsApp, alamat) atau pilih pelanggan lama.',
            invalid_payment: 'Metode pembayaran tidak valid. Pilih COD atau Transfer.',
            invalid_shipping: 'Ongkir tidak valid. Isi angka 0 atau lebih.',
            invalid_key: 'Permintaan tidak valid. Muat ulang halaman lalu coba lagi.',
            idempotency_conflict: 'Form ini sudah dipakai untuk pesanan sebelumnya. Muat ulang halaman untuk membuat pesanan baru.',
            CSRF: 'Sesi formulir habis. Muat ulang halaman lalu coba lagi.',
            UNAUTHENTICATED: 'Sesi login habis. Login ulang lalu coba lagi.'
        };

        // ---- Pelanggan ----
        let custTimer = null;
        let custSearchSeq = 0;
        $('cust-search').addEventListener('input', () => {
            clearTimeout(custTimer);
            const seq = ++custSearchSeq;
            const ul = $('cust-results');
            ul.classList.add('hidden');
            ul.replaceChildren();
            const q = $('cust-search').value.trim();
            if (q.length < 2) return;
            custTimer = setTimeout(async () => {
                try {
                    const res = await fetch(FORM_DATA_URL + '?q=' + encodeURIComponent(q), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
                    const j = await res.json();
                    // Respons pencarian lama tidak boleh menimpa hasil untuk ketikan terbaru.
                    if (seq !== custSearchSeq || q !== $('cust-search').value.trim()) return;
                    const list = j.customers || (j.data && j.data.customers) || [];
                    const ul = $('cust-results'); ul.innerHTML = '';
                    if (!list.length) { ul.innerHTML = '<li class="px-3 py-3 text-sm text-slate-500">Tidak ada pelanggan cocok. Isi data baru di bawah.</li>'; }
                    list.forEach(c => {
                        const li = document.createElement('li');
                        li.innerHTML = '<button type="button" class="w-full text-left px-3 py-3 min-h-[48px] hover:bg-slate-50"><strong class="block text-sm text-slate-900"></strong><span class="text-xs text-slate-500"></span></button>';
                        li.querySelector('strong').textContent = c.name || '';
                        li.querySelector('span').textContent = [c.phone, c.address].filter(Boolean).join(' · ');
                        li.firstChild.addEventListener('click', () => chooseCustomer(c));
                        ul.appendChild(li);
                    });
                    ul.classList.remove('hidden'); revealList(ul, $('cust-search'));
                } catch (e) {
                    if (seq === custSearchSeq) poToast('Gagal mencari pelanggan. Isi data baru secara manual.', 'warning');
                }
            }, 300);
        });
        function chooseCustomer(c) {
            custSearchSeq++;
            clearTimeout(custTimer);
            customerId = parseInt(c.id, 10) || null;
            $('c-name').value = c.name || ''; $('c-phone').value = c.phone || ''; $('c-addr').value = c.address || '';
            ['c-name', 'c-phone', 'c-addr'].forEach(i => $(i).readOnly = true);
            $('cust-chosen-name').textContent = c.name || ''; $('cust-chosen').classList.remove('hidden');
            $('cust-results').classList.add('hidden'); $('cust-search').value = '';
        }
        $('cust-clear').addEventListener('click', () => {
            customerId = null; ['c-name', 'c-phone', 'c-addr'].forEach(i => { $(i).readOnly = false; $(i).value = ''; });
            $('cust-chosen').classList.add('hidden'); $('c-name').focus();
        });

        // ---- Item ----
        $('prod-search').addEventListener('input', renderProdResults);
        $('prod-search').addEventListener('focus', renderProdResults);
        document.addEventListener('click', (e) => {
            if (!e.target.closest('#prod-results') && e.target.id !== 'prod-search') $('prod-results').classList.add('hidden');
            if (!e.target.closest('#cust-results') && e.target.id !== 'cust-search') $('cust-results').classList.add('hidden');
        });
        function renderProdResults() {
            const q = $('prod-search').value.trim().toLowerCase();
            const ul = $('prod-results'); ul.innerHTML = '';
            const list = PRODUCTS.filter(p => !items.some(i => i.id === p.id) && (!q || p.name.toLowerCase().includes(q))).slice(0, 30);
            if (!list.length) { ul.innerHTML = '<li class="px-3 py-3 text-sm text-slate-500">Produk tidak ditemukan.</li>'; }
            list.forEach(p => {
                const li = document.createElement('li');
                li.innerHTML = '<button type="button" class="w-full text-left px-3 py-3 min-h-[48px] hover:bg-slate-50 flex items-center justify-between gap-3"><span class="min-w-0"><strong class="block text-sm text-slate-900 break-words"></strong><span class="text-xs text-slate-500"></span></span><span class="badge shrink-0"></span></button>';
                li.querySelector('strong').textContent = p.name;
                li.querySelector('span span').textContent = poRp(p.price) + '/' + p.unit;
                const b = li.querySelector('.badge');
                if (p.po) { b.className = 'badge shrink-0 text-[10px] font-bold px-2 py-0.5 rounded bg-amber-100 text-amber-800 border border-amber-200'; b.textContent = 'Pre-Order'; }
                else { b.className = 'badge shrink-0 text-[10px] font-bold px-2 py-0.5 rounded border ' + (p.stock > 0 ? 'bg-slate-50 text-slate-600 border-slate-200' : 'bg-red-50 text-red-700 border-red-200'); b.textContent = 'Stok ' + fmtQty(p.stock) + ' ' + p.unit; }
                li.firstChild.addEventListener('click', () => { items.push({ id: p.id, qty: isInt(p) ? 1 : 1 }); $('prod-search').value = ''; ul.classList.add('hidden'); renderItems(); });
                ul.appendChild(li);
            });
            ul.classList.remove('hidden'); revealList(ul, $('prod-search'));
        }
        function itemError(it) {
            const p = prod(it.id); const q = it.qty;
            if (q === null || Number.isNaN(q) || q <= 0) return 'Isi jumlah lebih dari 0.';
            if (isInt(p) && !Number.isInteger(q)) return 'Satuan ' + p.unit + ' harus bilangan bulat.';
            if (q > 999.99) return 'Maksimal 999,99 per item.';
            if (!p.po && q > p.stock + 1e-9) return 'Stok tersedia ' + fmtQty(p.stock) + ' ' + p.unit + '.';
            return null;
        }
        function renderItems() {
            const ul = $('items'); ul.innerHTML = '';
            $('items-empty').classList.toggle('hidden', items.length > 0);
            items.forEach((it, idx) => {
                const p = prod(it.id); const li = document.createElement('li');
                li.className = 'rounded-xl border border-slate-200 dark:border-slate-700 p-3';
                li.innerHTML = '<div class="flex justify-between gap-2 items-start"><div class="min-w-0"><p class="font-bold text-sm text-slate-900 dark:text-white break-words n"></p><p class="text-xs text-slate-500 pr"></p></div><button type="button" class="rm min-w-[40px] min-h-[40px] rounded-lg text-red-600 hover:bg-red-50" aria-label="Hapus item"><span class="material-icons-round">delete</span></button></div>'
                    + '<div class="mt-2 flex items-stretch gap-2"><button type="button" class="dec min-w-[44px] min-h-[44px] rounded-lg border border-slate-300 text-xl font-bold">−</button>'
                    + '<div class="relative flex-1"><input class="q w-full min-h-[44px] rounded-lg border border-slate-300 text-center text-lg font-bold tabular-nums pr-10" autocomplete="off"><span class="absolute right-3 top-1/2 -translate-y-1/2 text-sm text-slate-500 pointer-events-none u"></span></div>'
                    + '<button type="button" class="inc min-w-[44px] min-h-[44px] rounded-lg border border-slate-300 text-xl font-bold">+</button></div><p class="err mt-1 text-xs min-h-[16px]"></p><p class="sub mt-1 text-sm font-semibold text-right tabular-nums"></p>';
                li.querySelector('.n').textContent = p.name;
                li.querySelector('.pr').textContent = poRp(p.price) + '/' + p.unit + (p.po ? ' · Pre-Order (tanpa potong stok)' : ' · stok ' + fmtQty(p.stock));
                li.querySelector('.u').textContent = p.unit;
                const inp = li.querySelector('.q'); inp.value = fmtQty(it.qty); inp.inputMode = isInt(p) ? 'numeric' : 'decimal';
                const step = isInt(p) ? 1 : 0.5;
                const upd = () => { const e = itemError(it); li.querySelector('.err').innerHTML = e ? '<span class="text-red-600 font-semibold"></span>' : ''; if (e) li.querySelector('.err span').textContent = e; li.querySelector('.sub').textContent = it.qty > 0 ? poRp(it.qty * p.price) : ''; recalc(); };
                inp.addEventListener('input', () => { it.qty = parseQty(inp.value); upd(); });
                li.querySelector('.dec').addEventListener('click', () => { const b = (it.qty > 0 ? it.qty : 0); it.qty = Math.max(step, Math.round((b - step) * 100) / 100); inp.value = fmtQty(it.qty); upd(); });
                li.querySelector('.inc').addEventListener('click', () => { it.qty = Math.round(((it.qty > 0 ? it.qty : 0) + step) * 100) / 100; inp.value = fmtQty(it.qty); upd(); });
                li.querySelector('.rm').addEventListener('click', () => { items.splice(idx, 1); renderItems(); });
                ul.appendChild(li); upd();
            });
            recalc();
        }

        // ---- Ringkasan ----
        const shipVal = () => { const s = String($('ship').value).trim().replace(/[.,]\d{1,2}$/, ''); const n = parseInt(s.replace(/\D/g, ''), 10); return Number.isFinite(n) ? n : 0; }; // L-03/F-02: "15.000,50" & "15000.50" → 15000 (sen dibuang), "15.000" → 15000
        const payVal = () => selectedPay;
        const dateVal = () => selectedDate;
        function bindChoiceGroup(container, selector, onSelect) {
            const buttons = Array.from(container.querySelectorAll(selector));
            const select = (button, focus = false) => {
                buttons.forEach((item) => {
                    const active = item === button;
                    item.setAttribute('aria-checked', active ? 'true' : 'false');
                    item.tabIndex = active ? 0 : -1;
                    item.classList.toggle('border-primary', active);
                    item.classList.toggle('bg-primary/5', active);
                    item.classList.toggle('ring-1', active);
                    item.classList.toggle('ring-primary', active);
                });
                onSelect(button);
                recalc();
                if (focus) button.focus({ preventScroll: true });
            };
            buttons.forEach((button, index) => {
                button.addEventListener('click', () => select(button));
                button.addEventListener('keydown', (event) => {
                    let next = index;
                    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') next = (index + 1) % buttons.length;
                    else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') next = (index - 1 + buttons.length) % buttons.length;
                    else if (event.key === 'Home') next = 0;
                    else if (event.key === 'End') next = buttons.length - 1;
                    else return;
                    event.preventDefault();
                    select(buttons[next], true);
                });
            });
        }
        function recalc() {
            let sub = 0; items.forEach(it => { const p = prod(it.id); if (it.qty > 0) sub += it.qty * p.price; });
            const ship = shipVal(), tot = sub + ship;
            $('s-sub').textContent = poRp(sub); $('s-ship').textContent = poRp(ship); $('s-total').textContent = poRp(tot); $('bar-total').textContent = poRp(tot);
            $('s-date').textContent = DATE_LABELS[dateVal()] || '-';
            const hasPo = items.some(i => prod(i.id).po);
            $('s-total-l').textContent = (payVal() === 'cod' && hasPo) ? 'Estimasi total (ikut timbang)' : 'Estimasi total';
            $('pay-note').textContent = payVal() === 'cod'
                ? (hasPo ? 'COD: total ayam menyesuaikan berat timbang saat DO.' : 'COD: dibayar saat barang diterima.')
                : 'Transfer: harga tetap; berat timbang hanya dicatat. Status pembayaran: belum dibayar.';
        }
        $('ship').addEventListener('input', recalc);
        bindChoiceGroup($('date-chips'), '.date-choice', (button) => { selectedDate = button.dataset.date; });
        bindChoiceGroup($('pay-choices'), '.pay-choice', (button) => { selectedPay = button.dataset.pay; });

        // ---- Simpan ----
        $('save').addEventListener('click', async function () {
            if (!items.length) return Toast.warning ? Toast.warning('Tambahkan item dulu.') : poToast('Tambahkan item dulu.', 'warning');
            if (!items.some(i => prod(i.id).po)) return poToast(ERR.no_preorder_item, 'warning');
            for (const it of items) { const e = itemError(it); if (e) return poToast(prod(it.id).name + ': ' + e, 'warning'); }
            if (!dateVal()) return poToast(ERR.delivery_date_required, 'warning');
            const body = {
                items: items.map(i => ({ product_id: i.id, qty: i.qty })),
                delivery_date: dateVal(), payment_method: payVal(), shipping_cost: shipVal(),
                notes: $('notes').value.trim(), idempotency_key: idemKey
            };
            if (customerId) body.customer_id = customerId;
            else {
                const c = { name: $('c-name').value.trim(), phone: $('c-phone').value.trim(), address: $('c-addr').value.trim() };
                if (!c.name || !c.phone || !c.address) return poToast(ERR.customer_required, 'warning');
                body.customer = c;
            }
            poBusy(this, true);
            const res = await poPost('create_order.php', body);
            poBusy(this, false);
            if (!res.ok) {
                const msg = ERR[res.code] || res.message;
                return Toast.error ? Toast.error(msg, 'Pesanan belum tersimpan') : poToast(msg, 'error');
            }
            const num = res.data.order_number || '';
            idemKey = newKey();
            poFlash(res.data.duplicate ? ('Pesanan ' + num + ' sudah tersimpan sebelumnya (tidak dibuat ulang).') : ('Pesanan ' + num + ' tersimpan.'));
            location.href = PO_BASE + 'preorders?date=' + encodeURIComponent(res.data.delivery_date || dateVal());
        });
        renderItems();
    </script>
</body>

</html>
