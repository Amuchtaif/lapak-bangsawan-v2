<?php
// GET admin/do_api/form_data.php[?q=cari] — data form input PO manual (PODO-07), login admin.
// Respons: {success, products:[{id,name,unit,price,stock,is_preorder}], dates:[{date,label,weekday}], customers:[{id,name,phone,address}] (hanya bila q diisi, maks 20)}.
require_once __DIR__ . '/_guard.php';

$in = do_api_boot('GET');
$products = [];
$res = $conn->query("SELECT id, name, unit, price, stock, category_id FROM products WHERE status = 'active' AND (is_package = 0 OR is_package IS NULL) ORDER BY name ASC, id ASC");
while ($p = $res->fetch_assoc()) {
    $products[] = ['id' => (int) $p['id'], 'name' => trim($p['name']), 'unit' => $p['unit'] ?: 'kg', 'price' => (float) $p['price'],
        'stock' => (float) $p['stock'], 'is_preorder' => preorder_is_poultry_category($p['category_id'])];
}
$customers = [];
$q = trim(is_scalar($in['q'] ?? null) ? (string) $in['q'] : '');
if ($q !== '') {
    $q = mb_substr($q, 0, 50);
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $digits = preg_replace('/\D/', '', $q);
    $digits = ltrim($digits, '0');
    if (strlen($digits) >= 3) {
        // Cocokkan nomor WA hanya bila ada minimal 3 digit (tanpa 0 di depan); digit tidak mengandung wildcard LIKE.
        $likeD = '%' . $digits . '%';
        $st = $conn->prepare("SELECT id, name, phone, address FROM customers WHERE name LIKE ? OR phone LIKE ? ORDER BY name ASC LIMIT 20");
        $st->bind_param('ss', $like, $likeD);
    } else {
        $st = $conn->prepare("SELECT id, name, phone, address FROM customers WHERE name LIKE ? ORDER BY name ASC LIMIT 20");
        $st->bind_param('s', $like);
    }
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
        $customers[] = ['id' => (int) $c['id'], 'name' => $c['name'], 'phone' => $c['phone'], 'address' => $c['address']];
    }
    $st->close();
}
api_json(200, ['ok' => true, 'success' => true, 'products' => $products, 'dates' => preorder_admin_dates(), 'customers' => $customers]);
