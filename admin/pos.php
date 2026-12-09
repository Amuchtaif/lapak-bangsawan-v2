<?php
require("auth_session.php"); // gerbang halaman: tanpa sesi login -> redirect ke admin/login
require_once dirname(__DIR__) . "/config/init.php";
require_once ROOT_PATH . 'helpers/pos_transaction.php';

// Halaman kasir: jangan tampilkan warning PHP ke layar dan jangan di-cache (token CSRF per sesi).
ini_set('display_errors', '0');
header('Cache-Control: no-store');

// Nama kasir (akun admin yang login).
$cashier = (string) ($_SESSION['username'] ?? 'Kasir');
$stmt_user = $conn->prepare("SELECT full_name FROM users WHERE id = ? LIMIT 1");
if ($stmt_user) {
    $uid = (int) $_SESSION['user_id'];
    $stmt_user->bind_param("i", $uid);
    $stmt_user->execute();
    $row_user = $stmt_user->get_result()->fetch_assoc();
    if (!empty($row_user['full_name'])) {
        $cashier = (string) $row_user['full_name'];
    }
}

// Katalog dirender di halaman (pencarian di memori, tanpa request per ketukan).
$catalog = null;
try {
    $catalog = pos_catalog($conn);
} catch (Throwable $e) {
    error_log('[POS page] ' . $e->getMessage());
}

$customers = [];
$cust_res = $conn->query("SELECT id, name, phone FROM customers ORDER BY name ASC");
if ($cust_res) {
    while ($c = $cust_res->fetch_assoc()) {
        $customers[] = ['id' => (int) $c['id'], 'name' => (string) $c['name'], 'phone' => (string) $c['phone']];
    }
}

// Gambar produk untuk latar kartu (peta id => path relatif). Query terpisah supaya katalog/API tidak berubah;
// hanya path di assets/ yang filenya ada yang dipakai.
$images = [];
$img_res = $conn->query("SELECT id, image FROM products WHERE status = 'active' AND image IS NOT NULL AND image <> ''");
if ($img_res) {
    while ($im = $img_res->fetch_assoc()) {
        $path = ltrim(str_replace('\\', '/', (string) $im['image']), '/');
        if (strpos($path, 'assets/') === 0 && strpos($path, '..') === false && is_file(ROOT_PATH . $path)) {
            $images[(int) $im['id']] = $path;
        }
    }
}

$boot = [
    'base_url' => BASE_URL,
    'user' => $cashier,
    'catalog' => $catalog,
    'customers' => $customers,
    'images' => (object) $images,
];
$asset_ver = @filemtime(ROOT_PATH . 'assets/pos/pos.js') ?: 1;
$css_ver = @filemtime(ROOT_PATH . 'assets/pos/pos.css') ?: 1;
$json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token()) ?>">
    <title>Kasir (POS) - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/pos/pos.css?v=<?= $css_ver ?>">
</head>
<body>
<!-- Ikon SVG lokal (tanpa font ikon dari CDN). -->
<svg width="0" height="0" style="position:absolute" aria-hidden="true">
    <symbol id="i-search" viewBox="0 0 24 24"><path fill="currentColor" d="M15.5 14h-.8l-.3-.3A6.5 6.5 0 1 0 9.5 16a6.5 6.5 0 0 0 4.2-1.6l.3.3v.8l5 5 1.5-1.5-5-5zm-6 0a4.5 4.5 0 1 1 0-9 4.5 4.5 0 0 1 0 9z"/></symbol>
    <symbol id="i-close" viewBox="0 0 24 24"><path fill="currentColor" d="M19 6.4 17.6 5 12 10.6 6.4 5 5 6.4 10.6 12 5 17.6 6.4 19 12 13.4 17.6 19 19 17.6 13.4 12z"/></symbol>
    <symbol id="i-del" viewBox="0 0 24 24"><path fill="currentColor" d="M6 19a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></symbol>
    <symbol id="i-more" viewBox="0 0 24 24"><path fill="currentColor" d="M12 8a2 2 0 1 0 0-4 2 2 0 0 0 0 4zm0 2a2 2 0 1 0 0 4 2 2 0 0 0 0-4zm0 6a2 2 0 1 0 0 4 2 2 0 0 0 0-4z"/></symbol>
    <symbol id="i-chev" viewBox="0 0 24 24"><path fill="currentColor" d="M10 6 8.6 7.4 13.2 12l-4.6 4.6L10 18l6-6z"/></symbol>
    <symbol id="i-help" viewBox="0 0 24 24"><path fill="currentColor" d="M11 18h2v-2h-2v2zm1-16a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 18a8 8 0 1 1 0-16 8 8 0 0 1 0 16zm0-14a4 4 0 0 0-4 4h2a2 2 0 1 1 4 0c0 2-3 1.8-3 5h2c0-2.3 3-2.5 3-5a4 4 0 0 0-4-4z"/></symbol>
    <symbol id="i-dash" viewBox="0 0 24 24"><path fill="currentColor" d="M3 13h8V3H3v10zm0 8h8v-6H3v6zm10 0h8V11h-8v10zm0-18v6h8V3h-8z"/></symbol>
    <symbol id="i-logout" viewBox="0 0 24 24"><path fill="currentColor" d="M10.1 15.6 11.5 17l5-5-5-5-1.4 1.4 2.6 2.6H3v2h9.7l-2.6 2.6zM19 3H5a2 2 0 0 0-2 2v4h2V5h14v14H5v-4H3v4a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2z"/></symbol>
    <symbol id="i-check" viewBox="0 0 24 24"><path fill="currentColor" d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z"/></symbol>
    <symbol id="i-cart" viewBox="0 0 24 24"><path fill="currentColor" d="M7 18a2 2 0 1 0 0 4 2 2 0 0 0 0-4zM1 2v2h2l3.6 7.6L5.2 14A2 2 0 0 0 7 17h12v-2H7.4l1.1-2h7.5a2 2 0 0 0 1.7-1l3.6-6.5A1 1 0 0 0 20.4 4H5.2l-.9-2H1zm16 16a2 2 0 1 0 0 4 2 2 0 0 0 0-4z"/></symbol>
    <symbol id="i-wifi-off" viewBox="0 0 24 24"><path fill="currentColor" d="M2.3 3.7 3.7 2.3l18 18-1.4 1.4-6.3-6.3-1.9 2-2-2-3.6 3.6-1.4-1.4 3.6-3.6L4.3 9.7a13 13 0 0 0-1.2 1L1.7 9.3c.4-.4.9-.8 1.3-1.1L2.3 3.7zM12 4c4.3 0 8.2 1.7 11 4.5l-1.4 1.4A13.5 13.5 0 0 0 9.4 6.2L7.7 4.5C9.1 4.2 10.5 4 12 4z"/></symbol>
    <symbol id="i-info" viewBox="0 0 24 24"><path fill="currentColor" d="M11 7h2v2h-2zm0 4h2v6h-2zm1-9a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 18a8 8 0 1 1 0-16 8 8 0 0 1 0 16z"/></symbol>
</svg>

<div id="app">
    <header class="pos-header">
        <div class="brand"><img class="brand-logo" src="<?= BASE_URL ?>assets/images/logo-laba-sm.webp" alt="Logo Lapak Bangsawan" width="32" height="32" decoding="async"><span class="brand-name">Lapak Bangsawan <span class="sub">· Kasir</span></span></div>
        <div class="conn" id="conn" role="status"><span class="dot"></span><span class="conn-t" id="conn-t">Online</span></div>
        <div class="spacer"></div>
        <div class="user" title="<?= htmlspecialchars($cashier) ?>"><?= htmlspecialchars($cashier) ?></div>
        <button type="button" class="btn btn-ghost" data-act="shortcuts" aria-label="Daftar shortcut"><svg class="ico"><use href="#i-help"/></svg></button>
        <a class="btn btn-ghost" href="<?= BASE_URL ?>admin/dashboard" aria-label="Kembali ke Admin"><svg class="ico"><use href="#i-dash"/></svg><span class="hdr-label">Admin</span></a>
        <button type="button" class="btn" data-act="logout" aria-label="Keluar"><svg class="ico"><use href="#i-logout"/></svg><span class="hdr-label">Keluar</span></button>
    </header>

    <div id="banners"></div>

    <div class="pos-body">
        <main class="products" id="products-panel">
            <div class="search">
                <svg class="ico muted" aria-hidden="true"><use href="#i-search"/></svg>
                <label class="sr-only" for="q">Cari produk</label>
                <input id="q" type="search" inputmode="search" enterkeyhint="search" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Scan kode atau cari nama produk">
                <button type="button" class="icon-btn" id="q-clear" data-act="clear-search" aria-label="Kosongkan pencarian" hidden><svg class="ico muted"><use href="#i-close"/></svg></button>
            </div>
            <div class="chips" id="chips" role="group" aria-label="Kategori"></div>
            <p class="result-note" id="result-note" aria-live="polite" hidden></p>
            <div class="grid" id="grid"></div>
        </main>

        <aside class="cart" id="cart" aria-label="Keranjang">
            <div id="cart-view">
                <div class="cart-head">
                    <h2>Pesanan baru</h2>
                    <div class="tools">
                        <button type="button" class="icon-btn" id="cart-menu-btn" data-act="cart-menu" aria-label="Menu keranjang" aria-haspopup="true" aria-expanded="false"><svg class="ico"><use href="#i-more"/></svg></button>
                        <button type="button" class="icon-btn cart-close" data-act="close-cart" aria-label="Tutup keranjang"><svg class="ico"><use href="#i-close"/></svg></button>
                    </div>
                    <div class="menu" id="cart-menu" hidden><button type="button" data-act="clear-cart">Kosongkan keranjang</button></div>
                </div>
                <button type="button" class="cust" id="cust-btn" data-act="customers"></button>
                <div id="cart-alert" class="banner err" role="alert" hidden><span class="txt">Stok berubah. Ubah item yang ditandai lalu bayar lagi.</span></div>
                <div class="items" id="items"></div>
                <div class="summary">
                    <div class="row num" id="row-sub" hidden><span>Subtotal</span><span id="v-sub"></span></div>
                    <div class="row disc num" id="row-sys" hidden><span>Diskon grosir (perkiraan)</span><span id="v-sys"></span></div>
                    <div class="row disc num" id="row-man" hidden><span>Diskon</span><span id="v-man"></span></div>
                    <button type="button" class="link-btn" id="disc-toggle" data-act="disc-toggle" aria-expanded="false">+ Diskon</button>
                    <div id="disc-wrap" hidden>
                        <div class="disc-field">
                            <span class="rp">Rp</span>
                            <label class="sr-only" for="disc">Diskon dalam rupiah</label>
                            <input id="disc" class="field-input num" type="text" inputmode="numeric" autocomplete="off" placeholder="0">
                        </div>
                        <p class="field-err" id="disc-err" role="alert" hidden></p>
                    </div>
                    <div class="total"><span class="lbl">TOTAL</span><span class="val num" id="v-total" aria-live="polite">Rp0</span></div>
                    <p class="fine" id="fine" hidden>Total final dihitung ulang server.</p>
                    <button type="button" class="btn btn-primary btn-lg btn-block" id="pay-btn" data-act="pay" disabled>Bayar <kbd class="kbd-hint">F8</kbd></button>
                    <p class="help" id="pay-help" hidden>Menunggu koneksi</p>
                </div>
            </div>
            <div id="success-view" aria-live="polite"></div>
        </aside>
    </div>

    <div class="cartbar" id="cartbar" aria-label="Ringkasan keranjang">
        <div class="info"><span class="cnt" id="bar-cnt">Keranjang kosong</span><span class="tot num" id="bar-tot">Rp0</span></div>
        <button type="button" class="btn" data-act="open-cart" id="bar-view">Lihat</button>
        <button type="button" class="btn btn-primary" data-act="pay" id="bar-pay" disabled>Bayar</button>
    </div>
</div>
<div class="backdrop" id="backdrop" data-act="close-cart"></div>
<div id="modal-root"></div>
<div id="toast-root"></div>

<script type="application/json" id="pos-boot"><?= json_encode($boot, $json_flags) ?></script>
<script src="<?= BASE_URL ?>assets/pos/pos.js?v=<?= $asset_ver ?>"></script>
</body>
</html>
