<?php
// GET api/delivery_dates.php — tanggal kirim pre-order yang tersedia (publik, read-only; PODO-02).
// Respons: {success, now, cutoff_hour, max_days, earliest, latest, dates:[{date,label,weekday}]}
date_default_timezone_set('Asia/Jakarta');
require_once dirname(__DIR__) . '/helpers/preorder.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Gunakan metode GET.']);
    exit;
}

$now = preorder_now();
echo json_encode([
    'success' => true,
    'now' => $now->format('Y-m-d H:i:s'),
    'cutoff_hour' => PREORDER_CUTOFF_HOUR,
    'max_days' => PREORDER_MAX_DAYS,
    'earliest' => preorder_earliest_date($now),
    'latest' => preorder_latest_date($now),
    'dates' => preorder_available_dates($now),
    'delivery' => preorder_delivery_block($now), // blok kontrak §8.1 (H+1..H+max dengan flag available)
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
