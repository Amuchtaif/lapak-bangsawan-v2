<?php
header('Content-Type: application/json');
require_once dirname(__DIR__) . "/config/init.php";
ini_set('display_errors', '0'); // init.php menyalakannya; jangan bocorkan peringatan/path ke respons JSON

$input = json_decode(file_get_contents('php://input'), true);

if (!$input || !isset($input['items']) || !is_array($input['items'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid input']);
    exit;
}

// Enrich items with verified category from database
$enriched_items = [];
$preorder_ids = [];
$has_non_preorder = false;
foreach ($input['items'] as $item) {
    if (!is_array($item)) {
        continue;
    }
    $item['price'] = floatval($item['price'] ?? 0);
    $pid = intval($item['product_id'] ?? 0);
    $category = $item['category'] ?? 'Uncategorized';
    $is_po_item = false;

    // Fetch real category from database if product_id exists
    if ($pid > 0) {
        $stmt = $conn->prepare("SELECT p.price, p.category_id, p.is_package, c.name as category_name
                                FROM products p 
                                LEFT JOIN categories c ON p.category_id = c.id 
                                WHERE p.id = ? AND p.status = 'active'");
        $stmt->bind_param("i", $pid);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res->num_rows > 0) {
            $row = $res->fetch_assoc();
            $category = $row['category_name'] ?? 'Uncategorized';
            // Optionally verify price from DB for security
            $item['price'] = floatval($row['price']);
            // Pre-order ayam: sama dengan aturan public/save_order.php (bukan paket, kategori ayam)
            $is_po_item = !(int) $row['is_package'] && preorder_is_poultry_category($row['category_id']);
        } else {
            $stmt->close();
            continue; // produk tidak ada/nonaktif: tidak ikut dihitung
        }
        $stmt->close();
    }
    if ($is_po_item) {
        $preorder_ids[$pid] = true;
    } else {
        $has_non_preorder = true;
    }

    $item['category'] = $category;
    $enriched_items[] = $item;
}

$calculation = calculateCartTotal($enriched_items);

// Format rupiah for JS display
$calculation['subtotal_formatted'] = 'Rp ' . number_format($calculation['subtotal'], 0, ',', '.');
$calculation['total_discount_formatted'] = 'Rp ' . number_format($calculation['total_discount'], 0, ',', '.');
$calculation['total_formatted'] = 'Rp ' . number_format($calculation['total'], 0, ',', '.');

foreach ($calculation['discounts_detail'] as &$detail) {
    $detail['amount_formatted'] = '-Rp ' . number_format($detail['amount'], 0, ',', '.');
}

// Pre-order ayam (PODO): UI tidak menghitung tanggal sendiri.
$calculation['has_preorder'] = !empty($preorder_ids);
$calculation['preorder_product_ids'] = array_map('intval', array_keys($preorder_ids));
$calculation['has_non_preorder'] = $has_non_preorder;
$calculation['delivery'] = preorder_delivery_block();

echo json_encode($calculation);
?>