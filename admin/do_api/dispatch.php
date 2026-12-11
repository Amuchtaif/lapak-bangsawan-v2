<?php
// POST admin/do_api/dispatch.php — DO draft → dispatched, pesanan → shipped. Input: do_id. Semua item ayam harus sudah ditimbang.
require_once __DIR__ . '/_guard.php';

$in = do_api_boot('POST');
$do_id = do_api_id($in['do_id'] ?? null);
if ($do_id <= 0) {
    api_error(422, 'VALIDATION', 'do_id tidak valid.');
}
do_api_assert_do_editable($conn, $do_id);
$courier = array_key_exists('courier_name', $in) ? (string) $in['courier_name'] : null; // opsional: perbarui kurir DO
do_api_reply(do_dispatch($conn, $do_id, (int) $_SESSION['user_id'], $courier));
