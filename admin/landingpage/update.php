<?php
require_once "../../config/init.php";
require_once "../auth_session.php";

// CSRF: tolak POST tanpa token yang valid (tanpa memproses data).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_valid(csrf_request_token())) {
    $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
    $_SESSION['status_type'] = "error";
    header("Location: index.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $conn->begin_transaction();
    try {
        // 1. Handle Text Inputs
        foreach ($_POST as $key => $value) {
            if ($key === 'update_settings' || $key === 'csrf_token' || strpos($key, 'existing_') === 0 || strpos($key, '_img_url') !== false)
                continue;

            $clean_value = mysqli_real_escape_string($conn, $value);
            // Insert or Update (Upsert)
            $sql = "INSERT INTO site_settings (setting_key, setting_value) VALUES ('$key', '$clean_value') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
            $conn->query($sql);
        }

        // 1.1 Special Handle for URL Images (only if no file is uploaded for that key)
        foreach ($_POST as $key => $value) {
            if (strpos($key, '_img_url') !== false && !empty($value)) {
                $base_key = str_replace('_img_url', '', $key);
                // Check if a file was uploaded for this base_key
                if (!isset($_FILES[$base_key]) || $_FILES[$base_key]['error'] !== UPLOAD_ERR_OK) {
                    $clean_url = mysqli_real_escape_string($conn, $value);
                    $conn->query("INSERT INTO site_settings (setting_key, setting_value) VALUES ('$base_key', '$clean_url') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                }
            }
        }

        // 2. Handle File Uploads
        if (!empty($_FILES)) {
            $allowed = ['jpg', 'jpeg', 'png', 'webp'];
            $target_dir = "../../assets/uploads/";
            if (!file_exists($target_dir)) {
                mkdir($target_dir, 0777, true);
            }

            foreach ($_FILES as $key => $file) {
                if ($file['error'] === UPLOAD_ERR_OK) {
                    $filename = $file['name'];
                    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

                    if (in_array($ext, $allowed)) {
                        $new_name = $key . '-' . time() . '.' . $ext;
                        $target_file = $target_dir . $new_name;

                        if (compress_image($file['tmp_name'], $target_file, 85)) {
                            $db_path = "assets/uploads/" . $new_name;
                            $conn->query("INSERT INTO site_settings (setting_key, setting_value) VALUES ('$key', '$db_path') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                        }
                    }
                }
            }
        }

        $conn->commit();
        $_SESSION['status_msg'] = "Konten berhasil diperbarui.";
        $_SESSION['status_type'] = "success";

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