<?php
header('Content-Type: application/json');
require_once dirname(__DIR__) . "/config/init.php";
require_once dirname(__DIR__) . "/includes/cart_helper.php";
require_once dirname(__DIR__) . "/helpers/preorder.php"; // Pre-Order ayam (PODO-02)

$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    echo json_encode(['success' => false, 'message' => 'Invalid JSON input']);
    exit;
}

// 1. Basic Input Sanitization (Clean Strings)
$name = isset($input['name']) ? trim($input['name']) : '';
$phone = isset($input['phone']) ? format_phone($input['phone']) : '';
$address = isset($input['address']) ? trim($input['address']) : '';
$order_notes = isset($input['order_notes']) ? trim($input['order_notes']) : '';
$payment_method = isset($input['payment_method']) ? $input['payment_method'] : 'transfer';
$order_token = isset($input['order_token']) ? $input['order_token'] : null;
$email = isset($input['email']) ? trim($input['email']) : '';

// Shipping Data
$courier_company = $input['courier_company'] ?? '';
$courier_type = $input['courier_type'] ?? '';
$courier_price = floatval($input['courier_price'] ?? 0);
$shipping_cost = floatval($input['shipping_cost'] ?? 0);
$destination_area_id = $input['destination_area_id'] ?? '';
$dest_lat = !empty($input['dest_lat']) ? floatval($input['dest_lat']) : null;
$dest_lng = !empty($input['dest_lng']) ? floatval($input['dest_lng']) : null;

// Items Input
$items_input = $input['items'] ?? [];

// Validation: Critical Fields
if (!$name || !$phone || !$address || empty($items_input)) {
    echo json_encode(['success' => false, 'message' => 'Nama, Telepon, Alamat, dan Produk tidak boleh kosong.']);
    exit;
}

// Validation: WhatsApp Phone Number Format Check
if (!preg_match('/^(08|628|8)\d{7,12}$/', $phone)) {
    echo json_encode(['success' => false, 'message' => 'Format Nomor WhatsApp tidak valid! Harus berupa nomor Indonesia yang benar (contoh: 08123456789) dengan panjang 9 hingga 14 angka.']);
    exit;
}

// Validation: Shipping Cost
if ($shipping_cost < 0)
    $shipping_cost = 0;

// 2. Idempotency Check (Prevent Double Submit)
if ($order_token) {
    $stmt = $conn->prepare("SELECT id FROM orders WHERE order_token = ? LIMIT 1");
    $stmt->bind_param("s", $order_token);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res->num_rows > 0) {
        $existing = $res->fetch_assoc();
        echo json_encode([
            'success' => true,
            'order_id' => $existing['id'],
            'message' => 'Order already processed',
            // Ideally return full details, but for now simple success
            'redirect_url' => BASE_URL . "payment?id=" . $existing['id']
        ]);
        exit;
    }
}

// 3. Customer Creation / Update
// We use phone as unique identifier for simplicity here
$stmt = $conn->prepare("SELECT id FROM customers WHERE phone = ? LIMIT 1");
$stmt->bind_param("s", $phone);
$stmt->execute();
$res = $stmt->get_result();
if ($res->num_rows == 0) {
    // New Customer
    $stmt = $conn->prepare("INSERT INTO customers (name, email, phone, address) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("ssss", $name, $email, $phone, $address);
    $stmt->execute();
    $cust_id = $conn->insert_id;
} else {
    // Existing Customer - Update address? Optional. For now just get ID.
    $row = $res->fetch_assoc();
    $cust_id = $row['id'];
}

// 4. Start Transaction (CRITICAL)
$conn->begin_transaction();

try {
    // 5. Item Validation & Stock Check & Price Verification (SECURITY)
    $verified_items = [];
    $has_preorder = false;

    foreach ($items_input as $item) {
        $pid = intval($item['product_id']);
        $reqWeight = floatval($item['weight']);
        $reqUnit = $item['unit'] ?? 'kg';

        if ($reqWeight <= 0)
            continue; // Skip invalid weights

        // Lock Product Row !
        $stmt = $conn->prepare("SELECT id, name, price, buy_price, stock, category_id, unit, is_package, status FROM products WHERE id = ? FOR UPDATE");
        $stmt->bind_param("i", $pid);
        $stmt->execute();
        $res = $stmt->get_result();

        if ($res->num_rows === 0) {
            throw new Exception("Produk dengan ID $pid tidak ditemukan (mungkin sudah dihapus).");
        }

        $product = $res->fetch_assoc();
        if (($product['status'] ?? 'active') !== 'active') {
            throw new Exception("Produk [" . $product['name'] . "] sedang nonaktif dan tidak dapat dipesan.");
        }

        $is_pkg = (bool)$product['is_package'];
        $real_price = floatval($product['price']);
        $real_buy_price = floatval($product['buy_price']);

        if ($is_pkg) {
            // Get package components and lock them
            $comp_stmt = $conn->prepare("
                SELECT pi.product_id, pi.quantity, p.name, p.stock, p.status 
                FROM package_items pi
                JOIN products p ON pi.product_id = p.id
                WHERE pi.package_id = ?
                FOR UPDATE
            ");
            $comp_stmt->bind_param("i", $pid);
            $comp_stmt->execute();
            $comp_res = $comp_stmt->get_result();
            if ($comp_res->num_rows === 0) {
                throw new Exception("Paket [" . $product['name'] . "] tidak memiliki komponen produk.");
            }

            $components_list = [];
            while ($comp = $comp_res->fetch_assoc()) {
                if (($comp['status'] ?? 'active') !== 'active') {
                    throw new Exception("Komponen [" . $comp['name'] . "] dari paket [" . $product['name'] . "] sedang nonaktif.");
                }
                $req_comp_qty = floatval($comp['quantity']) * $reqWeight;
                $current_comp_stock = floatval($comp['stock']);
                if ($current_comp_stock < $req_comp_qty) {
                    throw new Exception("Stok tidak mencukupi untuk komponen [" . $comp['name'] . "] dari paket [" . $product['name'] . "]. Sisa stok: " . $current_comp_stock);
                }
                $components_list[] = [
                    'product_id' => $comp['product_id'],
                    'name' => $comp['name'],
                    'required_qty' => $req_comp_qty,
                    'current_stock' => $current_comp_stock
                ];
            }

            $verified_items[] = [
                'product_id' => $pid,
                'name' => $product['name'],
                'price' => $real_price,
                'buy_price' => $real_buy_price,
                'weight' => $reqWeight,
                'stock' => 999999, // dummy high stock
                'category' => 'Paket',
                'unit' => $reqUnit,
                'is_package' => true,
                'components' => $components_list
            ];
        } else {
            $current_stock = floatval($product['stock']);

            // PODO-02: item ayam = pre-order → tanpa cek/potong stok (stok dipotong saat DO ditimbang).
            $is_poultry = preorder_is_poultry_category($product['category_id']);
            if ($is_poultry) {
                $has_preorder = true;
            }

            // Check Stock
            if (!$is_poultry && $current_stock < $reqWeight) {
                throw new Exception("Stok tidak mencukupi untuk item: " . $product['name'] . ". Sisa stok: " . $current_stock);
            }

            // Fetch Category Name for Cart Calculation Helper
            $cat_name = 'Uncategorized';
            if ($product['category_id']) {
                $cRes = $conn->query("SELECT name FROM categories WHERE id = " . $product['category_id']);
                if ($cRes->num_rows > 0)
                    $cat_name = $cRes->fetch_assoc()['name'];
            }

            $verified_items[] = [
                'product_id' => $pid,
                'name' => $product['name'], // Trust DB name
                'price' => $real_price,     // Trust DB price
                'buy_price' => $real_buy_price,
                'weight' => $reqWeight,
                'stock' => $current_stock,
                'category' => $cat_name,
                'unit' => $reqUnit,
                'is_package' => false,
                'is_poultry' => $is_poultry
            ];
        }
    }

    if (empty($verified_items)) {
        throw new Exception("Tidak ada item yang valid dalam pesanan.");
    }

    // PODO-02: pesanan berisi ayam → pre-order, tanggal kirim wajib & divalidasi server (WIB, cut-off).
    $delivery_date = null;
    if ($has_preorder) {
        $dv = preorder_validate_delivery_date($input['delivery_date'] ?? null);
        if (!$dv['ok']) {
            throw new PreorderDateException($dv['message'], $dv['code']);
        }
        $delivery_date = $dv['date'];
    }

    // 6. Calculate Totals (Using Verified Data)
    // We reuse calculateCartTotal because it handles Wholesale Logic
    $calculation = calculateCartTotal($verified_items); // Now safe because $items has real DB prices

    $subtotal = $calculation['subtotal'];
    $total_discount = $calculation['total_discount'];
    $discounts_detail = $calculation['discounts_detail'];
    $final_product_total = $calculation['total'];

    $grand_total = $final_product_total + $shipping_cost;
    $weight_total_grams = getCartTotalWeight($verified_items); // Logic uses verified units

    // 7. Generate Order Number (LAPAK-TB)
    // ID memakai AUTO_INCREMENT + insert_id (L-03: dulu MAX(id)+1, bisa bentrok saat checkout bersamaan).
    // created_at diisi eksplisit dengan waktu yang SAMA dengan yang menentukan tahun nomor pesanan (M-02).
    $created_at = date('Y-m-d H:i:s');
    $order_number = next_order_number($conn, $created_at);

    // 8. Insert Order Header
    $status = 'pending';

    $stmt = $conn->prepare("INSERT INTO orders (order_number, customer_id, customer_name, customer_phone, customer_address, destination_area_id, destination_latitude, destination_longitude, total_amount, shipping_cost, status, payment_method, order_token, order_notes, courier_company, courier_type, weight_total, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    $stmt->bind_param(
        "ssssssdddsssssssis",
        $order_number,
        $cust_id,
        $name,
        $phone,
        $address,
        $destination_area_id,
        $dest_lat,
        $dest_lng,
        $grand_total,
        $shipping_cost,
        $status,
        $payment_method,
        $order_token,
        $order_notes,
        $courier_company,
        $courier_type,
        $weight_total_grams,
        $created_at
    );

    if (!$stmt->execute()) {
        throw new Exception("Gagal membuat pesanan: " . $stmt->error);
    }

    $order_id = (int) $conn->insert_id;

    if ($has_preorder) {
        $pst = $conn->prepare("UPDATE orders SET is_preorder = 1, delivery_date = ? WHERE id = ?");
        $pst->bind_param("si", $delivery_date, $order_id);
        $pst->execute();
        $pst->close();
    }

    // 9. Insert Order Items & Deduct Stock
    foreach ($verified_items as $item) {
        $p_id = $item['product_id'];
        $qty = $item['weight'];
        $price = $item['price'];
        $buy_price = $item['buy_price'];
        $subtotal_item = $price * $qty;

        // Deduct Stock
        if (!empty($item['is_package'])) {
            foreach ($item['components'] as $comp) {
                $new_comp_stock = $comp['current_stock'] - $comp['required_qty'];
                $upd = $conn->prepare("UPDATE products SET stock = ? WHERE id = ?");
                $upd->bind_param("di", $new_comp_stock, $comp['product_id']);
                $upd->execute();
            }
        } elseif (empty($item['is_poultry'])) {
            $new_stock = $item['stock'] - $qty;
            $upd = $conn->prepare("UPDATE products SET stock = ? WHERE id = ?");
            $upd->bind_param("di", $new_stock, $p_id);
            $upd->execute();
        }

        // Insert Item (item ayam: requires_weighing=1, stok dipotong nanti saat timbang DO)
        $needs_weigh = !empty($item['is_poultry']) ? 1 : 0;
        $ins = $conn->prepare("INSERT INTO order_items (order_id, product_id, product_name, weight, price_per_kg, buy_price, subtotal, requires_weighing) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $ins->bind_param("iisddddi", $order_id, $p_id, $item['name'], $qty, $price, $buy_price, $subtotal_item, $needs_weigh);
        $ins->execute();
    }

    // 10. Success! Commit.
    $conn->commit();

    // 11. Cleanup Session (If used)
    if (isset($_SESSION['cart'])) {
        unset($_SESSION['cart']);
    }

    // 12. Response
    if ($payment_method === 'transfer') {
        echo json_encode([
            'success' => true,
            'order_id' => $order_id,
            'payment_method' => 'transfer',
            'redirect_url' => BASE_URL . "payment?id=" . $order_id
        ]);
    } else {
        // WhatsApp Message Construction
        $msg = "Halo Lapak Bangsawan, saya ingin konfirmasi pesanan saya:\n\n";
        $msg .= "*Order ID:* #$order_number\n";
        $msg .= "*Nama:* $name\n";
        $msg .= "*Total:* Rp " . number_format($grand_total, 0, ',', '.') . "\n\n";
        $msg .= "*Detail Item:*\n";
        foreach ($verified_items as $vi) {
            $msg .= "- " . $vi['name'] . " (" . $vi['weight'] . " " . $vi['unit'] . ")\n";
        }

        if ($total_discount > 0) {
            $msg .= "\n*Info Diskon:*\n";
            foreach ($discounts_detail as $dd) {
                $msg .= "- " . $dd['label'] . ": -Rp " . number_format($dd['amount'], 0, ',', '.') . "\n";
            }
        }

        if ($delivery_date) {
            $msg .= "\n*Tanggal Kirim (Pre-Order):* " . date('d-m-Y', strtotime($delivery_date)) . "\n";
            $msg .= "_Harga ayam final mengikuti berat timbang._\n";
        }

        $msg .= "\n*Alamat:* " . $address . "\n";
        $msg .= "*Pembayaran:* " . (($payment_method == 'cod') ? 'COD (Bayar Ditempat)' : $payment_method) . "\n";

        if ($courier_company) {
            $msg .= "*Kurir:* " . strtoupper($courier_company) . " ($courier_type) - Rp " . number_format($shipping_cost, 0, ',', '.') . "\n";
        }

        $msg .= "\nMohon diproses. Terima kasih!";

        echo json_encode([
            'success' => true,
            'order_id' => $order_id,
            'payment_method' => 'cod',
            'whatsapp_url' => "https://wa.me/62859110022099?text=" . urlencode($msg)
        ]);
    }

} catch (PreorderDateException $e) {
    $conn->rollback();
    // Kode galat untuk UI + tanggal tersedia terbaru agar chip bisa disegarkan.
    echo json_encode(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage(), 'dates' => preorder_available_dates()]);
} catch (Exception $e) {
    $conn->rollback();
    error_log("Checkout Error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>