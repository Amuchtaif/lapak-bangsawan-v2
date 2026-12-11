<?php
// POST admin/do_api/create.php — buat DO. Input: order_id (satuan) ATAU delivery_date (massal, Y-m-d);
// method (internal|biteship, default internal), courier_name (opsional), notes (opsional, satuan).
require_once __DIR__ . '/_guard.php';

$in = do_api_boot('POST');
// method tidak dikirim → diturunkan dari pesanan (courier_company 'local' → internal, kurir Biteship → biteship, kosong → internal)
$method = isset($in['method']) && $in['method'] !== '' ? (string) $in['method'] : null;
$courier = isset($in['courier_name']) ? (string) $in['courier_name'] : null;
$uid = (int) $_SESSION['user_id'];

$order_id = do_api_id($in['order_id'] ?? null);
if ($order_id > 0) {
    order_assert_editable($conn, $order_id);
    $notes = isset($in['notes']) ? mb_substr(trim((string) $in['notes']), 0, 1000) : null;
    $r = do_create($conn, $order_id, $uid, $method, $courier, $notes);
    do_api_reply($r);
}

$date = do_api_date($in['delivery_date'] ?? null);
if ($date === null) {
    api_error(422, 'VALIDATION', 'Isi order_id (satuan) atau delivery_date Y-m-d (massal).');
}
do_api_reply(do_create_bulk($conn, $date, $uid, $method, $courier));
