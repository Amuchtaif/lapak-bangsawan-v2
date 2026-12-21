<?php
require_once "../../config/init.php";
require_once "../auth_session.php";
require_once ROOT_PATH . "helpers/image_upload.php";

// CSRF: tolak POST tanpa token yang valid (tanpa memproses data).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_valid(csrf_request_token())) {
    $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
    $_SESSION['status_type'] = "error";
    header("Location: index.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $upload_errors = [];
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        if (!$stmt) {
            throw new Exception('Gagal menyiapkan query site_settings.');
        }

        // 1. Handle Text Inputs (hanya key alfanumerik + underscore)
        foreach ($_POST as $key => $value) {
            $key_str = (string) $key;
            if (
                $key_str === 'update_settings'
                || $key_str === 'csrf_token'
                || strpos($key_str, 'existing_') === 0
                || strpos($key_str, '_img_url') !== false
                || !preg_match('/^[a-zA-Z0-9_]{1,100}$/', $key_str)
            ) {
                continue;
            }
            if (is_array($value)) {
                continue;
            }
            $val_str = (string) $value;
            $stmt->bind_param('ss', $key_str, $val_str);
            $stmt->execute();
        }

        // 1.1 Special Handle for URL Images (only if no file is uploaded for that key)
        foreach ($_POST as $key => $value) {
            $key_str = (string) $key;
            if (strpos($key_str, '_img_url') === false || is_array($value)) {
                continue;
            }
            $val_str = trim((string) $value);
            if ($val_str === '') {
                continue;
            }
            // Hanya izinkan URL http(s) atau path relatif lokal
            if (!preg_match('#^(https?://|/)#i', $val_str) && strpos($val_str, '..') !== false) {
                continue;
            }
            $base_key = str_replace('_img_url', '', $key_str);
            if (!preg_match('/^[a-zA-Z0-9_]{1,100}$/', $base_key)) {
                continue;
            }
            if (!isset($_FILES[$base_key]) || (int) ($_FILES[$base_key]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                $stmt->bind_param('ss', $base_key, $val_str);
                $stmt->execute();
            }
        }

        // 2. Handle File Uploads (validasi ketat khusus gambar via GD)
        if (!empty($_FILES)) {
            $target_dir = ROOT_PATH . "assets/uploads/";
            foreach ($_FILES as $key => $file) {
                $key_str = (string) $key;
                if (!preg_match('/^[a-zA-Z0-9_]{1,100}$/', $key_str) || !is_array($file)) {
                    continue;
                }
                $err = '';
                $db_path = lb_save_uploaded_image($file, $target_dir, $err, 'assets/uploads/');
                if ($err !== '') {
                    $upload_errors[] = $err;
                    continue;
                }
                if ($db_path !== null) {
                    $stmt->bind_param('ss', $key_str, $db_path);
                    $stmt->execute();
                }
            }
        }

        $stmt->close();

        if (!empty($upload_errors)) {
            $conn->rollback();
            $_SESSION['status_msg'] = implode(' ', array_unique($upload_errors));
            $_SESSION['status_type'] = "error";
        } else {
            $conn->commit();
            $_SESSION['status_msg'] = "Konten berhasil diperbarui.";
            $_SESSION['status_type'] = "success";
        }
    } catch (Exception $e) {
        $conn->rollback();
        error_log('[update] ' . $e->getMessage());
        $_SESSION['status_msg'] = "Konten landing page belum tersimpan. Coba lagi.";
        $_SESSION['status_type'] = "error";
    }

    header("Location: index.php");
    exit();
}
?>
