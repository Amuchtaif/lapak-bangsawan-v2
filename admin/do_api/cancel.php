<?php
// POST admin/do_api/cancel.php — batalkan DO draft + pesanannya (PODO-02d). Input: do_id, reason (wajib, maks 500).
// Stok yang sudah dipotong saat timbang dikembalikan; DO → cancelled; pesanan → cancelled.
// Ditolak: DO dispatched/delivered (do_in_progress), order kurir Biteship sudah ada (courier_order_exists → pakai api/cancel_order.php).
require_once __DIR__ . '/_guard.php';

$in = do_api_boot('POST');
$do_id = do_api_id($in['do_id'] ?? null);
if ($do_id <= 0) {
    api_error(422, 'VALIDATION', 'do_id tidak valid.');
}
$reason = trim((string) ($in['reason'] ?? ''));
if ($reason === '') {
    api_error(422, 'reason_required', 'Alasan pembatalan wajib diisi.');
}
if (mb_strlen($reason) > 500) {
    api_error(422, 'VALIDATION', 'Alasan pembatalan maksimal 500 karakter.');
}
do_api_assert_do_editable($conn, $do_id);
do_api_reply(do_cancel($conn, $do_id, (int) $_SESSION['user_id'], $reason));
