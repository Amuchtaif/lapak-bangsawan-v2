<?php
// GET admin/do_api/recap.php?date=YYYY-MM-DD — rekap PO per tanggal kirim (total per produk + daftar pesanan). Read-only, login admin.
// GET admin/do_api/recap.php?date=YYYY-MM-DD&view=do[&status=draft|dispatched|delivered] — daftar DO tanggal itu.
// GET admin/do_api/recap.php?id=<do_id> — satu DO lengkap dengan item.
require_once __DIR__ . '/_guard.php';

$in = do_api_boot('GET');

if (isset($in['id'])) {
    $do = do_get($conn, do_api_id($in['id']));
    if (!$do) {
        api_error(404, 'NOT_FOUND', 'DO tidak ditemukan.');
    }
    api_json(200, ['ok' => true, 'success' => true, 'do' => $do]);
}

$date = do_api_date($in['date'] ?? null);
if ($date === null) {
    api_error(422, 'VALIDATION', 'date wajib berformat Y-m-d.');
}
if (($in['view'] ?? '') === 'do') {
    $status = isset($in['status']) && in_array($in['status'], ['draft', 'dispatched', 'delivered', 'cancelled'], true) ? $in['status'] : null;
    api_json(200, ['ok' => true, 'success' => true, 'date' => $date, 'delivery_orders' => do_list($conn, $date, $status)]);
}
api_json(200, ['ok' => true, 'success' => true, 'recap' => preorder_recap($conn, $date)]);
