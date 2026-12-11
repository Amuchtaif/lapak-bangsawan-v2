<?php
// POST admin/do_api/deliver.php — DO dispatched → delivered, pesanan → completed. Input: do_id, receiver_name (opsional).
require_once __DIR__ . '/_guard.php';

$in = do_api_boot('POST');
$do_id = do_api_id($in['do_id'] ?? null);
if ($do_id <= 0) {
    api_error(422, 'VALIDATION', 'do_id tidak valid.');
}
do_api_assert_do_editable($conn, $do_id);
$receiver = isset($in['receiver_name']) ? (string) $in['receiver_name'] : null;
do_api_reply(do_deliver($conn, $do_id, (int) $_SESSION['user_id'], $receiver));
