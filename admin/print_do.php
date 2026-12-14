<?php
// admin/print_do.php — cetak Surat Jalan (sj), Lembar Antar (antar), Rekap PO (rekap). PODO-04, NEXUS.
// ?mode=sj&id=ID | ?mode=sj&date=Y-m-d | ?mode=antar&date= | ?mode=rekap&date=   &size=a5|a4|a4l   &auto_print=1
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require_once ROOT_PATH . "helpers/preorder.php";
require_once ROOT_PATH . "helpers/delivery_order.php";
require_once ROOT_PATH . "includes/admin/po_common.php";

$mode = in_array($_GET['mode'] ?? '', ['sj', 'antar', 'rekap'], true) ? $_GET['mode'] : 'sj';
$id = (int) ($_GET['id'] ?? 0);
$date = po_valid_date($_GET['date'] ?? null);
$autoPrint = ($_GET['auto_print'] ?? '') === '1';

$docs = [];
$recap = null;
if ($mode === 'rekap') {
    if ($date) {
        $recap = preorder_recap($conn, $date);
    }
} elseif ($mode === 'sj' && $id > 0) {
    $d = do_get($conn, $id);
    if ($d) {
        $docs = [$d];
        $date = $d['delivery_date'];
    }
} elseif ($date) {
    $docs = array_values(array_filter(do_list($conn, $date), fn($x) => $x['status'] !== 'cancelled'));
}

$defaultSize = $mode === 'sj' ? 'a5' : ($mode === 'antar' ? 'a4l' : 'a4');
$size = in_array($_GET['size'] ?? '', ['a5', 'a4', 'a4l'], true) ? $_GET['size'] : $defaultSize;
$pageCss = ['a5' => 'A5 portrait', 'a4' => 'A4 portrait', 'a4l' => 'A4 landscape'][$size];
$storeName = function_exists('get_setting') ? get_setting('store_name') : 'Lapak Bangsawan';
$storePhone = function_exists('get_setting') ? get_setting('store_phone') : '';
$storeAddr = function_exists('get_setting') ? get_setting('store_address') : '';
$titles = ['sj' => 'Surat Jalan', 'antar' => 'Lembar Antar Kurir', 'rekap' => 'Rekap Pre-Order'];
$empty = $mode === 'rekap' ? (!$recap || !$recap['orders']) : !$docs;
$q = function (array $o) use ($mode, $id, $date): string {
    return '?' . http_build_query(array_filter(array_merge(['mode' => $mode, 'id' => $id ?: '', 'date' => $date ?: ''], $o), fn($v) => $v !== ''));
};
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/scrollbars.css?v=2">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= po_e($titles[$mode]) ?> <?= $date ? po_e($date) : '' ?></title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; color: #000; background: #e5e7eb; margin: 0; font-size: 12px; line-height: 1.35; }
        .bar { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; background: #fff; border-bottom: 1px solid #ccc; padding: 8px 12px; }
        .bar a, .bar button { min-height: 44px; padding: 0 16px; border: 1px solid #888; background: #fff; color: #000; font-size: 14px; font-weight: 700; border-radius: 6px; cursor: pointer; display: inline-flex; align-items: center; text-decoration: none; }
        .bar .on { background: #000; color: #fff; border-color: #000; }
        .bar .sp { flex: 1; }
        .sheet { background: #fff; margin: 12px auto; padding: 12mm; box-shadow: 0 1px 6px rgba(0,0,0,.2); max-width: 100%; }
        .sheet.a5 { width: 148mm; } .sheet.a4 { width: 210mm; } .sheet.a4l { width: 297mm; }
        h1 { font-size: 18px; margin: 0; } h2 { font-size: 14px; margin: 0 0 6px; }
        .head { display: flex; justify-content: space-between; gap: 12px; border-bottom: 2px solid #000; padding-bottom: 8px; margin-bottom: 8px; }
        .muted { color: #333; }
        table { width: 100%; border-collapse: collapse; margin: 8px 0; }
        th, td { border: 1px solid #000; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #fff; font-weight: 700; }
        .r { text-align: right; } .c { text-align: center; } .nb td { border: 0; padding: 2px 0; }
        .total td { font-weight: 700; font-size: 13px; }
        .box { border: 2px solid #000; padding: 6px 8px; margin: 8px 0; font-weight: 700; }
        .sign { display: flex; gap: 12px; margin-top: 14px; }
        .sign div { flex: 1; text-align: center; } .sign .line { height: 48px; border-bottom: 1px solid #000; margin-bottom: 4px; }
        .grp { margin-bottom: 14px; }
        .empty { max-width: 480px; margin: 40px auto; background: #fff; padding: 24px; text-align: center; border-radius: 8px; font-size: 14px; }
        @media (max-width: 700px) { .sheet { width: auto !important; padding: 10px; margin: 8px; overflow-x: auto; } }
        @page { size: <?= $pageCss ?>; margin: 8mm; }
        @media print {
            body { background: #fff; font-size: 11px; }
            .bar, .no-print { display: none !important; }
            .sheet { box-shadow: none; margin: 0; padding: 0; width: auto !important; }
            .pb { page-break-after: always; break-after: page; }
            .pb:last-child { page-break-after: auto; break-after: auto; }
            tr { page-break-inside: avoid; }
        }
    </style>
</head>

<body>
    <div class="bar">
        <a href="javascript:window.close()" onclick="if(history.length>1&&!window.opener){history.back();return false}">✕ Tutup</a>
        <?php if (!$empty): ?>
            <?php foreach (($mode === 'sj' ? ['a5' => 'A5', 'a4' => 'A4'] : ($mode === 'antar' ? ['a4l' => 'A4 Landscape', 'a4' => 'A4 Portrait'] : ['a4' => 'A4'])) as $k => $lbl): ?>
                <a href="<?= po_e($q(['size' => $k])) ?>" class="<?= $size === $k ? 'on' : '' ?>"><?= $lbl ?></a>
            <?php endforeach; ?>
        <?php endif; ?>
        <span class="sp"></span>
        <?php if (!$empty): ?><button type="button" class="on" onclick="window.print()">🖨 Cetak</button><?php endif; ?>
    </div>

    <?php if ($empty): ?>
        <div class="empty"><strong>Dokumen tidak ditemukan</strong><p>Belum ada data untuk dicetak<?= $date ? ' pada ' . po_e(po_id_date($date, 'full')) : '' ?>.</p></div>
    <?php elseif ($mode === 'sj'): ?>
        <?php foreach ($docs as $d):
            $sub = 0.0;
            foreach ($d['items'] as $it) $sub += (float) $it['subtotal'];
            $ship = (float) $d['shipping_cost'];
            $disc = max(0, round($sub + $ship - (float) $d['order_total']));
            $needW = array_filter($d['items'], fn($i) => $i['requires_weighing'] && !$i['weighed']);
            ?>
            <div class="sheet <?= $size ?> pb">
                <div class="head">
                    <div><h1><?= po_e($storeName) ?></h1><div class="muted"><?= po_e($storeAddr) ?><?= $storePhone ? ' · ' . po_e($storePhone) : '' ?></div></div>
                    <div style="text-align:right"><h1>SURAT JALAN</h1><strong><?= po_e($d['do_number']) ?></strong><div>Kirim: <?= po_e(po_id_date($d['delivery_date'], 'long')) ?></div></div>
                </div>
                <table class="nb"><tr><td style="width:70px">Kepada</td><td>: <strong><?= po_e($d['customer_name']) ?></strong> · <?= po_e($d['customer_phone']) ?></td></tr>
                    <tr><td>Alamat</td><td>: <?= po_e($d['customer_address']) ?></td></tr>
                    <tr><td>Pesanan</td><td>: <?= po_e($d['order_number']) ?></td></tr>
                    <?php if ($d['method'] === 'internal' && !empty($d['courier_name'])): ?><tr><td>Kurir</td><td>: <?= po_e($d['courier_name']) ?></td></tr><?php endif; ?></table>
                <table>
                    <thead><tr><th class="c" style="width:28px">No</th><th>Barang</th><th class="r">Berat/Qty</th><th class="r">Harga/kg</th><th class="r">Subtotal</th></tr></thead>
                    <tbody>
                        <?php foreach ($d['items'] as $i => $it): ?>
                            <tr><td class="c"><?= $i + 1 ?></td><td><?= po_e(trim($it['product_name'])) ?></td>
                                <td class="r"><?= po_fmt_kg($it['weight']) ?> <?= po_e($it['unit'] ?? '') ?><?= ($it['requires_weighing'] && !$it['weighed']) ? '<br><em>(belum ditimbang)</em>' : '' ?><?= ($it['requires_weighing'] && $it['weighed'] && (float) $it['ordered_weight'] !== (float) $it['weight']) ? '<br><small>dipesan ' . po_fmt_kg($it['ordered_weight']) . '</small>' : '' ?></td>
                                <td class="r"><?= po_rp($it['price_per_kg']) ?></td><td class="r"><?= po_rp($it['subtotal']) ?></td></tr>
                        <?php endforeach; ?>
                        <tr><td colspan="4" class="r">Subtotal</td><td class="r"><?= po_rp($sub) ?></td></tr>
                        <?php if ($ship > 0): ?><tr><td colspan="4" class="r">Ongkos kirim</td><td class="r"><?= po_rp($ship) ?></td></tr><?php endif; ?>
                        <?php if ($disc > 0): ?><tr><td colspan="4" class="r">Potongan</td><td class="r">− <?= po_rp($disc) ?></td></tr><?php endif; ?>
                        <tr class="total"><td colspan="4" class="r">TOTAL</td><td class="r"><?= po_rp($d['order_total']) ?></td></tr>
                    </tbody>
                </table>
                <?php if ($needW): ?><div class="box">Berat belum final: ayam belum ditimbang.</div><?php endif; ?>
                <?php if ($d['is_cod']): ?>
                    <div class="box">COD — TAGIH <?= po_rp($d['order_total']) ?> saat barang diterima</div>
                <?php else: ?>
                    <div class="box">TRANSFER — <?= ($d['payment_status'] ?? '') === 'paid' ? 'SUDAH LUNAS' : (($d['payment_status'] ?? '') === 'waiting_verification' ? 'menunggu verifikasi pembayaran' : 'BELUM LUNAS') ?> · tidak ditagih</div>
                <?php endif; ?>
                <div class="sign"><div><div class="line"></div>Pengirim</div><div><div class="line"></div>Penerima<br><small>(nama &amp; tanda tangan)</small></div></div>
            </div>
        <?php endforeach; ?>

    <?php elseif ($mode === 'antar'): ?>
        <?php
        $byCourier = [];
        foreach ($docs as $d) {
            $key = $d['method'] === 'biteship' ? 'Biteship' : (trim((string) $d['courier_name']) !== '' ? $d['courier_name'] : 'Belum ada kurir');
            $byCourier[$key][] = $d;
        }
        ksort($byCourier);
        ?>
        <?php foreach ($byCourier as $cn => $list):
            $cod = 0.0;
            foreach ($list as $d) if ($d['is_cod']) $cod += (float) $d['order_total'];
            ?>
            <div class="sheet <?= $size ?> pb">
                <div class="head">
                    <div><h1>LEMBAR ANTAR</h1><div>Kurir: <strong><?= po_e($cn) ?></strong></div></div>
                    <div style="text-align:right"><strong><?= po_e($storeName) ?></strong><div>Kirim: <?= po_e(po_id_date($date, 'long')) ?></div></div>
                </div>
                <table>
                    <thead><tr><th class="c" style="width:28px">No</th><th>DO</th><th>Penerima &amp; Alamat</th><th>Barang</th><th class="r">Tagih</th><th style="width:90px">Tanda tangan</th></tr></thead>
                    <tbody>
                        <?php foreach ($list as $i => $d): ?>
                            <tr><td class="c"><?= $i + 1 ?></td><td><?= po_e($d['do_number']) ?></td>
                                <td><strong><?= po_e($d['customer_name']) ?></strong> · <?= po_e($d['customer_phone']) ?><br><?= po_e($d['customer_address']) ?></td>
                                <td><?php foreach ($d['items'] as $it) echo po_e(trim($it['product_name'])) . ' ' . po_fmt_kg($it['weight']) . ' ' . po_e($it['unit'] ?? '') . '<br>'; ?></td>
                                <td class="r"><?= $d['is_cod'] ? '<strong>' . po_rp($d['order_total']) . '</strong>' : 'LUNAS / Transfer' ?></td><td></td></tr>
                        <?php endforeach; ?>
                        <tr class="total"><td colspan="4" class="r">Total COD yang harus disetor</td><td class="r"><?= po_rp($cod) ?></td><td></td></tr>
                    </tbody>
                </table>
                <div class="sign"><div><div class="line"></div>Kurir</div><div><div class="line"></div>Admin</div></div>
            </div>
        <?php endforeach; ?>

    <?php else: ?>
        <div class="sheet <?= $size ?>">
            <div class="head">
                <div><h1>REKAP PRE-ORDER</h1><div><?= po_e($storeName) ?></div></div>
                <div style="text-align:right">Kirim: <strong><?= po_e(po_id_date($date, 'full')) ?></strong><div><?= (int) $recap['order_count'] ?> pesanan</div></div>
            </div>
            <h2>Kebutuhan ayam</h2>
            <table>
                <thead><tr><th>Produk</th><th class="r">Pesanan</th><th class="r">Dipesan</th><th class="c" style="width:60px">Siap ☐</th></tr></thead>
                <tbody>
                    <?php foreach ($recap['products'] as $p): ?>
                        <tr><td><?= po_e($p['product_name']) ?></td><td class="r"><?= (int) $p['order_count'] ?></td><td class="r"><?= po_fmt_kg($p['ordered_kg']) ?> <?= po_e($p['unit'] ?: 'kg') ?></td><td class="c">☐</td></tr>
                    <?php endforeach; ?>
                    <tr class="total"><td>Total</td><td class="r"><?= (int) $recap['order_count'] ?></td><td class="r"><?= po_e(po_units_text($recap['totals_by_unit'] ?? ['kg' => ['ordered' => $recap['totals']['ordered_kg']]])) ?></td><td></td></tr>
                </tbody>
            </table>
            <h2>Daftar pesanan</h2>
            <table>
                <thead><tr><th class="c" style="width:28px">No</th><th>Pesanan</th><th>Pelanggan</th><th>Ayam</th><th>Bayar</th><th class="c" style="width:44px">DO ☐</th></tr></thead>
                <tbody>
                    <?php foreach ($recap['orders'] as $i => $o): ?>
                        <tr><td class="c"><?= $i + 1 ?></td><td><?= po_e($o['order_number']) ?></td>
                            <td><strong><?= po_e($o['customer_name']) ?></strong><br><?= po_e($o['customer_address']) ?></td>
                            <td><?php foreach ($o['items'] as $it) if ($it['requires_weighing']) echo po_e(trim($it['product_name'])) . ' ' . po_fmt_kg($it['weighed'] ? $it['ordered_weight'] : $it['weight']) . ' ' . po_e($it['unit'] ?: 'kg') . '<br>'; ?></td>
                            <td><?= $o['is_cod'] ? 'COD' : 'Transfer' ?></td><td class="c">☐</td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if ($autoPrint && !$empty): ?><script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script><?php endif; ?>
</body>

</html>
