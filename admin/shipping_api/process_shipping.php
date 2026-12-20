<?php
header('Content-Type: application/json');
require_once dirname(__DIR__, 2) . "/config/init.php";
require_once ROOT_PATH . "helpers/BiteshipService.php";
require_once ROOT_PATH . "helpers/api_guard.php";
api_require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

api_require_csrf();

$order_id = intval($_POST['order_id'] ?? 0);

if (!$order_id) {
    echo json_encode(['success' => false, 'message' => 'Invalid Order ID']);
    exit;
}

// LAPAK-TB: pesanan tahun sebelumnya hanya bisa dilihat (403 JSON).
order_assert_editable($conn, $order_id);

// 1. Fetch Order Data
$order_query = $conn->query("SELECT * FROM orders WHERE id = $order_id LIMIT 1");
if ($order_query->num_rows === 0) {
    echo json_encode(['success' => false, 'message' => 'Order not found']);
    exit;
}
$order = $order_query->fetch_assoc();
if (in_array($order['status'], ['cancelled', 'completed', 'delivered'], true)) {
    echo json_encode(['success' => false, 'message' => 'Pesanan berstatus ' . $order['status'] . ' dan tidak dapat dikirim ke kurir.']);
    exit;
}

// Check if already has tracking
if (!empty($order['tracking_id'])) {
    echo json_encode(['success' => true, 'tracking_id' => $order['tracking_id'], 'message' => 'Order already processed']);
    exit;
}

// PODO-02: pesanan pre-order ayam wajib sudah ditimbang (DO) agar Biteship memakai berat aktual & total COD final.
$po_weighed = false;
if ((int) ($order['is_preorder'] ?? 0) === 1) {
    $po = $conn->query("SELECT d.weighed_at,
                               (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = $order_id AND oi.requires_weighing = 1) AS need_weigh
                          FROM orders o LEFT JOIN delivery_orders d ON d.order_id = o.id WHERE o.id = $order_id LIMIT 1")->fetch_assoc();
    if ($po && (int) $po['need_weigh'] > 0) {
        if (empty($po['weighed_at'])) {
            echo json_encode(['success' => false, 'message' => 'Pesanan pre-order ayam belum ditimbang. Buat DO dan simpan berat aktual dulu sebelum order kurir.']);
            exit;
        }
        $po_weighed = true;
    }
}

// 2. Fetch Order Items
$items_query = $conn->query("SELECT * FROM order_items WHERE order_id = $order_id");
$items = [];
$total_weight_grams = 0;

while ($item = $items_query->fetch_assoc()) {
    $weight_grams = floatval($item['weight']) * 1000;
    $total_weight_grams += $weight_grams;

    $items[] = [
        'name' => $item['product_name'],
        'description' => $item['product_name'],
        'value' => (int) $item['subtotal'],
        'quantity' => 1, // We treat the weight as the quantity unit in some cases, but for Biteship list it's usually 1 item of X weight
        'weight' => (int) $weight_grams
    ];
}

// Sudah ditimbang: berat total = berat aktual (orders.weight_total, gram; diisi saat timbang). Item di atas juga memakai berat aktual.
if ($po_weighed && (int) $order['weight_total'] > 0) {
    $total_weight_grams = (int) $order['weight_total'];
}

// 3. Prepare Biteship Payload
$biteship = new BiteshipService();

// We need destination_area_id. If missing in order, try to search it?
// Usually, it should be saved during checkout.
$destination_area_id = $order['destination_area_id'] ?? '';

if (empty($destination_area_id)) {
    // Fallback: Try to find Area ID using Postal Code or Address
    $search_query = '';
    
    // 1. Try extracting Postal Code
    if (preg_match('/\[Kode Pos: (\d+)\]/', $order['customer_address'], $matches)) {
        $search_query = $matches[1];
    } 
    // 2. Try cleaning address (take text inside parentheses if exists, e.g. Kecamatan/Kota)
    elseif (preg_match('/\((.*?)\)/', $order['customer_address'], $matches)) {
        $search_query = $matches[1];
    }
    
    // 3. Search using Query (Postal Code or Address Text)
    if ($search_query && empty($destination_area_id)) {
        $area_result = $biteship->searchArea($search_query);
        if ($area_result['success'] && !empty($area_result['data']['areas'])) {
            $destination_area_id = (string) $area_result['data']['areas'][0]['id'];
            $upd = $conn->prepare("UPDATE orders SET destination_area_id = ? WHERE id = ?");
            $upd->bind_param("si", $destination_area_id, $order_id);
            $upd->execute();
        }
    }

    // 4. Fallback: Use Coordinates (Reverse Geocoding)
    // If ID is STILL empty, try using lat/long
    if (empty($destination_area_id) && $order['destination_latitude'] && $order['destination_longitude']) {
        $foundAreaId = $biteship->retrieveAreaIdFromCoordinates($order['destination_latitude'], $order['destination_longitude']);
        if ($foundAreaId) {
             $destination_area_id = (string) $foundAreaId;
             $upd = $conn->prepare("UPDATE orders SET destination_area_id = ? WHERE id = ?");
             $upd->bind_param("si", $destination_area_id, $order_id);
             $upd->execute();
        }
    }
    
    // If still empty, then fail
    if (empty($destination_area_id)) {
        echo json_encode(['success' => false, 'message' => 'Destination Area ID is missing and auto-search failed. Please update address with a valid area.']);
        exit;
    }
}

$dest_lat = $order['destination_latitude'] ? (float) $order['destination_latitude'] : null;
$dest_lng = $order['destination_longitude'] ? (float) $order['destination_longitude'] : null;

// Fallback: If coordinates missing, try to fetch from address
if (!$dest_lat || !$dest_lng) {
    // 1. Try full address
    $coords = $biteship->getCoordinatesFromArea($order['customer_address']);

    // 2. If failed, try extracting text inside parentheses (e.g., "Detail (Kecamatan, Kota, Prov)")
    if (!$coords && preg_match('/\((.*?)\)/', $order['customer_address'], $matches)) {
        $cleanAddr = $matches[1];
        $coords = $biteship->getCoordinatesFromArea($cleanAddr);
    }

    if ($coords) {
        $dest_lat = $coords['latitude'];
        $dest_lng = $coords['longitude'];
        // Update DB for future reference
        $conn->query("UPDATE orders SET destination_latitude = $dest_lat, destination_longitude = $dest_lng WHERE id = $order_id");
    }
}

    // Extract Postal Code if present in address
    $postal_code = '';
    if (preg_match('/\[Kode Pos: (\d+)\]/', $order['customer_address'], $matches)) {
        $postal_code = $matches[1];
    }

    $payload = [
        'shipper_contact_name' => 'Lapak Bangsawan',
        'shipper_contact_phone' => '0859110022099',
        'shipper_contact_email' => 'lapakbangsawan@gmail.com',
        'origin_contact_name' => 'Lapak Bangsawan',
        'origin_contact_phone' => '0859110022099',
        'origin_address' => 'Jl. Wanagati, Karyamulya, Kesambi, Kota Cirebon, Jawa Barat',
        'origin_area_id' => BITESHIP_ORIGIN_AREA_ID,
        'origin_latitude' => BITESHIP_ORIGIN_LAT,
        'origin_longitude' => BITESHIP_ORIGIN_LNG,
        'origin_coordinate' => [
            'latitude' => BITESHIP_ORIGIN_LAT,
            'longitude' => BITESHIP_ORIGIN_LNG
        ],
        'destination_contact_name' => $order['customer_name'],
        'destination_contact_phone' => $order['customer_phone'],
        'destination_address' => $order['customer_address'],
        'destination_postal_code' => $postal_code, // Added Postal Code
        'destination_area_id' => $destination_area_id,
        'destination_latitude' => $dest_lat,
        'destination_longitude' => $dest_lng,
        'destination_coordinate' => [
        'latitude' => $dest_lat,
        'longitude' => $dest_lng
    ],
    'courier_company' => $order['courier_company'] ?: 'jne', // Fallback
    'courier_type' => strtolower($order['courier_type'] ?: 'reg'),     // Fallback & Lowercase
    'delivery_type' => 'now', // or 'scheduled'
    'order_note' => $order['order_notes'] ?? '',
    'reference_id' => (string) $order_id . '-' . time(), // Append time to allow retries
    'weight' => $total_weight_grams,
    'items' => $items
];

// Add COD Parameters if Payment Method is 'cod'
$payment_method_normalized = strtolower(trim($order['payment_method'] ?? ''));

if ($payment_method_normalized === 'cod') {
    // Correct structure based on Biteship API for COD
    $payload['cash_on_delivery'] = [
        'amount' => (int) $order['total_amount'],
        'type' => 'cash',
        'note' => 'Tagihan COD Order #' . ($order['order_number'] ?: $order['id'])
    ];
}

// DEBUG: Log the payload request
@file_put_contents('biteship_request_log.txt', print_r($payload, true), FILE_APPEND);

// 4. Call Biteship API
$response = $biteship->createOrder($payload);

if ($response['success']) {
    $biteship_data = $response['data'];
    $tracking_id = $biteship_data['courier']['waybill_id'] ?? $biteship_data['id'] ?? '';
    $quotedCourierCost = $biteship_data['price'] ?? ($biteship_data['courier']['price'] ?? ($biteship_data['shipping_fee'] ?? null));
    $courier_cost = null;
    if (is_numeric($quotedCourierCost)) {
        $rounded = round((float) $quotedCourierCost);
        if ($rounded >= 0 && $rounded <= 99999999) {
            $courier_cost = (int) $rounded;
        }
    }

    if ($tracking_id) {
        // DEBUG: Log the entire response to a file to verify the field name
        @file_put_contents('biteship_response_log.txt', print_r($biteship_data, true), FILE_APPEND);

        // Extract Shipping Label URL
        // We ONLY want the PDF/Image label. Do NOT fallback to tracking links here.
        $shipping_label_url = $biteship_data['shipping_label_url'] ?? $biteship_data['shipping_label_link'] ?? null;

        $shipping_label_sql = $shipping_label_url ? "'$shipping_label_url'" : "NULL";

        // Get Biteship Order ID
        $biteship_order_id = $biteship_data['id'] ?? '';

        // Update order with tracking ID, Shipping Label, and Biteship ID (isolated from courier_cost)
        $updateStmt = $conn->prepare("UPDATE orders SET tracking_id = ?, shipping_label_url = ?, biteship_order_id = ?, status = IF(status IN ('pending','confirmed'), 'ready_to_ship', status) WHERE id = ?"); // L-02: jangan menurunkan status (mis. shipped)
        $updateStmt->bind_param("sssi", $tracking_id, $shipping_label_url, $biteship_order_id, $order_id);
        $updateStmt->execute();
        $updateStmt->close();

        // Save courier_cost in a separate statement so missing column or DB failure never breaks tracking
        if ($courier_cost !== null && function_exists('financial_has_courier_cost_column') && financial_has_courier_cost_column($conn)) {
            try {
                $costStmt = $conn->prepare("UPDATE orders SET courier_cost = IF(courier_cost IS NULL, ?, courier_cost) WHERE id = ?");
                $courier_cost_db = (string) $courier_cost;
                $costStmt->bind_param("si", $courier_cost_db, $order_id);
                $costStmt->execute();
                $costStmt->close();
            } catch (Throwable $ce) {
                error_log('process_shipping courier_cost #' . $order_id . ': ' . $ce->getMessage());
            }
        }

        echo json_encode([
            'success' => true,
            'tracking_id' => $tracking_id,
            'message' => 'Pickup request successful, Label Generated.',
            'debug_label' => $shipping_label_url // Return this to frontend too for quick check
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => 'Failed to retrieve tracking ID from response',
            'debug' => $biteship_data
        ]);
    }
} else {
    echo json_encode([
        'success' => false,
        'message' => $response['message'] ?? 'Biteship API Error',
        'raw' => $response['raw'] ?? null
    ]);
}
