<?php
require_once dirname(__DIR__) . '/config/init.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['submit_message'])) {
    header("Location: " . BASE_URL . "public/about.php");
    exit();
}

if (!csrf_valid(csrf_request_token())) {
    http_response_code(403);
    die('Sesi formulir tidak valid. Silakan kembali, muat ulang halaman, lalu coba lagi.');
}

$name = trim((string) ($_POST['name'] ?? ''));
$email = trim((string) ($_POST['email'] ?? ''));
$message = trim((string) ($_POST['message'] ?? ''));

if ($name === '' || $email === '' || $message === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(422);
    die('Mohon lengkapi nama, email yang valid, dan pesan.');
}

$name = mb_substr($name, 0, 120);
$email = mb_substr($email, 0, 180);
$message = mb_substr($message, 0, 4000);

$stmt = $conn->prepare("INSERT INTO messages (name, email, message) VALUES (?, ?, ?)");
if (!$stmt) {
    error_log('[save_message] prepare failed: ' . $conn->error);
    http_response_code(500);
    die('Pesan belum dapat dikirim. Silakan coba lagi nanti.');
}
$stmt->bind_param("sss", $name, $email, $message);
if ($stmt->execute()) {
    $stmt->close();
    header("Location: " . BASE_URL . "public/thank_you.php");
    exit();
}

error_log('[save_message] execute failed: ' . $stmt->error);
$stmt->close();
http_response_code(500);
die('Pesan belum dapat dikirim. Silakan coba lagi nanti.');
?>