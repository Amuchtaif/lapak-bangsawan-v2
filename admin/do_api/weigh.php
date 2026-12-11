<?php
// POST admin/do_api/weigh.php — simpan hasil timbang. Input: do_id, weights = {"<order_item_id>": berat_kg, ...}
// (JSON body atau form weights[ID]=...). Wajib mengisi SEMUA item ayam pada pesanan. Berat dibulatkan 0,01 kg.
require_once __DIR__ . '/_guard.php';

$in = do_api_boot('POST');
$do_id = do_api_id($in['do_id'] ?? null);
if ($do_id <= 0) {
    api_error(422, 'VALIDATION', 'do_id tidak valid.');
}
$weights = $in['weights'] ?? null;
if (!is_array($weights) || !$weights) {
    api_error(422, 'VALIDATION', 'weights wajib berisi berat aktual per item.');
}
do_api_assert_do_editable($conn, $do_id);
$courier = array_key_exists('courier_name', $in) ? (string) $in['courier_name'] : null; // opsional: perbarui kurir DO
do_api_reply(do_weigh($conn, $do_id, $weights, (int) $_SESSION['user_id'], $courier));
