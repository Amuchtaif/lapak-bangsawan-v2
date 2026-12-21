<?php
// Shared Logic for Notifications

// Ensure DB connection is available
if (!isset($conn)) {
    // init.php defines ROOT_PATH and usually handles the connection
    if (defined('ROOT_PATH')) {
        require_once ROOT_PATH . 'config/database.php';
    } else {
        // Fallback for direct or unconventional inclusion
        require_once __DIR__ . "/../../config/database.php";
    }
}

// Low Stock Threshold
$low_stock_threshold = 5;

// 1 & 2. Hitung stok habis (stock = 0) dan menipis (0 < stock <= threshold) dalam 1 query
$empty_stock_count = 0;
$low_stock_count = 0;
$stock_counts_result = mysqli_query(
    $conn,
    "SELECT
        COALESCE(SUM(CASE WHEN stock = 0 THEN 1 ELSE 0 END), 0) AS empty_cnt,
        COALESCE(SUM(CASE WHEN stock > 0 AND stock <= $low_stock_threshold THEN 1 ELSE 0 END), 0) AS low_cnt
     FROM products
     WHERE is_package = 0 AND status = 'active'"
);
if ($stock_counts_result) {
    $row = mysqli_fetch_assoc($stock_counts_result);
    $empty_stock_count = (int) ($row['empty_cnt'] ?? 0);
    $low_stock_count = (int) ($row['low_cnt'] ?? 0);
}

// 3. Fetch Empty Stock Items for Popup (Limit 5)
$empty_stock_items_query = "SELECT id, name, stock, image FROM products WHERE stock = 0 AND is_package = 0 AND status = 'active' ORDER BY name ASC LIMIT 5";
$empty_stock_items_result = mysqli_query($conn, $empty_stock_items_query);

// 4. Fetch Low Stock Items for Popup (Limit 5)
$low_stock_items_query = "SELECT id, name, stock, image FROM products WHERE stock > 0 AND stock <= $low_stock_threshold AND is_package = 0 AND status = 'active' ORDER BY stock ASC LIMIT 5";
$low_stock_items_result = mysqli_query($conn, $low_stock_items_query);

// Count Unread Messages
$unread_msg_query = "SELECT COUNT(*) as c FROM messages WHERE is_read = 0";
$unread_msg_result = mysqli_query($conn, $unread_msg_query);
$unread_msg_count = 0;
if ($unread_msg_result) {
    $row = mysqli_fetch_assoc($unread_msg_result);
    $unread_msg_count = $row['c'];
}

// Fetch Latest Unread Messages for Popup (Limit 3)
$unread_messages_query = "SELECT id, name, message, created_at FROM messages WHERE is_read = 0 ORDER BY created_at DESC LIMIT 3";
$unread_messages_result = mysqli_query($conn, $unread_messages_query);

// Daily Price Update Status Check
$price_notif_needed = false;
$price_check_res = mysqli_query($conn, "SELECT id FROM price_update_batches WHERE DATE(created_at) = CURDATE() LIMIT 1");
if ($price_check_res && mysqli_num_rows($price_check_res) == 0) {
    $price_notif_needed = true;
}
?>