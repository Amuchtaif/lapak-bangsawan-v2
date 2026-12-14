<?php
// POST admin/do_api/create_order.php — input Pre-Order manual oleh admin (PODO-07). Kontrak: Shared/LAPAK_PO_DO_API.md.
// Input: customer_id ATAU customer{name,phone,address}; items[{product_id,qty}]; delivery_date (Y-m-d, hari ini..H+7);
// payment_method (cod|transfer); shipping_cost; notes; idempotency_key. Respons {success,order_id,order_number,message,duplicate}.
require_once __DIR__ . '/_guard.php';

$in = do_api_boot('POST');
try {
    $r = preorder_create_admin_order($conn, $in, (int) $_SESSION['user_id']);
} catch (PreorderAdminException $e) {
    $status = $e->errorCode === 'server_error' ? 500 : ($e->errorCode === 'idempotency_conflict' ? 409 : 422);
    api_error($status, $e->errorCode, $e->getMessage());
}
api_json(200, [
    'ok' => true, 'success' => true,
    'order_id' => $r['order_id'], 'order_number' => $r['order_number'], 'duplicate' => $r['duplicate'],
    'delivery_date' => (string) ($in['delivery_date'] ?? ''),
    'message' => $r['duplicate'] ? 'Pesanan ' . $r['order_number'] . ' sudah dibuat sebelumnya (permintaan ganda diabaikan).' : 'Pesanan pre-order ' . $r['order_number'] . ' dibuat.',
]);
