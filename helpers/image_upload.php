<?php
/**
 * Shared strict image upload helper (JPG, PNG, WEBP, GIF).
 * All accepted images are re-encoded via GD with randomized filenames.
 * Never falls back to copying raw uploaded bytes.
 */

if (!function_exists('lb_ini_size_bytes')) {
    /** Convert php.ini shorthand sizes (e.g. 2M, 512K, 1G) to bytes. */
    function lb_ini_size_bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $unit = strtolower(substr($value, -1));
        $num = (float) $value;
        switch ($unit) {
            case 'g':
                $num *= 1024;
                // fall through
            case 'm':
                $num *= 1024;
                // fall through
            case 'k':
                $num *= 1024;
                break;
        }
        return (int) round($num);
    }
}

if (!function_exists('lb_max_image_upload_bytes')) {
    /** Effective image upload limit (max 5 MB, or lower php.ini limits). */
    function lb_max_image_upload_bytes(int $app_max = 5242880): int
    {
        $ini_upload = lb_ini_size_bytes((string) ini_get('upload_max_filesize'));
        $ini_post = lb_ini_size_bytes((string) ini_get('post_max_size'));
        $limits = [$app_max];
        if ($ini_upload > 0) {
            $limits[] = $ini_upload;
        }
        if ($ini_post > 0) {
            $limits[] = $ini_post;
        }
        return min($limits);
    }
}

if (!function_exists('lb_format_upload_mb')) {
    /** Format byte limit as concise MB label (e.g. "2" or "5"). */
    function lb_format_upload_mb(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / (1024 * 1024), 1, '.', ''), '0'), '.');
    }
}

if (!function_exists('lb_save_uploaded_image')) {
    /**
     * Validate and save an uploaded image file safely.
     * Returns relative path (e.g. "assets/uploads/products/1700000000_ab12cd34ef56.jpg")
     * or null if no file was uploaded or validation/saving failed ($error is populated on failure).
     */
    function lb_save_uploaded_image(
        array $file,
        string $target_dir,
        string &$error,
        string $relative_prefix = 'assets/uploads/products/',
        bool $require_uploaded_file = true
    ): ?string {
        $err_code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err_code === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        $max_bytes = lb_max_image_upload_bytes();
        $max_mb_label = lb_format_upload_mb($max_bytes);

        if ($err_code === UPLOAD_ERR_INI_SIZE || $err_code === UPLOAD_ERR_FORM_SIZE) {
            $error = "Ukuran gambar melebihi batas maksimal {$max_mb_label} MB.";
            return null;
        }
        if ($err_code !== UPLOAD_ERR_OK) {
            $error = "Gagal mengunggah gambar (kode error: {$err_code}). Silakan coba lagi.";
            return null;
        }

        $tmp_name = (string) ($file['tmp_name'] ?? '');
        if ($tmp_name === '' || !is_file($tmp_name) || ($require_uploaded_file && !is_uploaded_file($tmp_name))) {
            $error = 'File unggahan tidak valid.';
            return null;
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $max_bytes) {
            $error = "Ukuran gambar harus lebih dari 0 byte dan maksimal {$max_mb_label} MB.";
            return null;
        }

        $original_name = (string) ($file['name'] ?? '');
        $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
        $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (!in_array($ext, $allowed_exts, true)) {
            $error = 'Format file tidak didukung. Hanya gambar JPG, PNG, WEBP, atau GIF yang diperbolehkan.';
            return null;
        }

        $allowed_mimes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];

        $detected_mime = '';
        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detected_mime = (string) ($finfo->file($tmp_name) ?: '');
        }

        $img_info = @getimagesize($tmp_name);
        if (!$img_info || empty($img_info[0]) || empty($img_info[1]) || empty($img_info['mime'])) {
            $error = 'File yang diunggah bukan gambar yang valid.';
            return null;
        }

        $info_mime = (string) $img_info['mime'];
        if (!isset($allowed_mimes[$info_mime])) {
            $error = 'Format gambar tidak didukung. Hanya JPG, PNG, WEBP, atau GIF yang diperbolehkan.';
            return null;
        }
        if ($detected_mime !== '' && (!isset($allowed_mimes[$detected_mime]) || $detected_mime !== $info_mime)) {
            $error = 'Tipe file tidak sesuai dengan isi gambar. Pastikan file berupa JPG, PNG, WEBP, atau GIF asli.';
            return null;
        }

        if (!extension_loaded('gd')) {
            $error = 'Ekstensi GD server tidak tersedia untuk memproses gambar.';
            return null;
        }

        switch ($info_mime) {
            case 'image/jpeg':
                $image = @imagecreatefromjpeg($tmp_name);
                break;
            case 'image/png':
                $image = @imagecreatefrompng($tmp_name);
                break;
            case 'image/webp':
                $image = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp_name) : false;
                break;
            case 'image/gif':
                $image = @imagecreatefromgif($tmp_name);
                break;
            default:
                $image = false;
                break;
        }

        if (!$image) {
            $error = 'Gambar rusak atau tidak dapat diproses. Gunakan file gambar lain.';
            return null;
        }

        if (!is_dir($target_dir) && !@mkdir($target_dir, 0755, true) && !is_dir($target_dir)) {
            $error = 'Folder penyimpanan gambar tidak dapat dibuat.';
            return null;
        }

        $canonical_ext = $allowed_mimes[$info_mime];
        $new_name = time() . '_' . bin2hex(random_bytes(8)) . '.' . $canonical_ext;
        $target_file = rtrim($target_dir, '/\\') . DIRECTORY_SEPARATOR . $new_name;

        $saved = false;
        switch ($canonical_ext) {
            case 'jpg':
                $saved = @imagejpeg($image, $target_file, 82);
                break;
            case 'png':
                imagepalettetotruecolor($image);
                imagealphablending($image, false);
                imagesavealpha($image, true);
                $saved = @imagepng($image, $target_file, 6);
                break;
            case 'webp':
                imagepalettetotruecolor($image);
                imagealphablending($image, false);
                imagesavealpha($image, true);
                $saved = function_exists('imagewebp') && @imagewebp($image, $target_file, 82);
                break;
            case 'gif':
                $saved = @imagegif($image, $target_file);
                break;
        }

        if (PHP_VERSION_ID < 80000) {
            $destroy_fn = 'imagedestroy';
            $destroy_fn($image);
        }

        if (!$saved || !is_file($target_file)) {
            @unlink($target_file);
            $error = 'Gagal menyimpan gambar ke server. Silakan coba lagi.';
            return null;
        }

        @chmod($target_file, 0644);
        return rtrim($relative_prefix, '/\\') . '/' . $new_name;
    }
}

if (!function_exists('lb_save_uploaded_receipt')) {
    /**
     * Validate and save an uploaded receipt/proof file safely.
     * Supports JPG, PNG, WEBP, GIF (re-encoded via GD) and PDF (MIME + %PDF- signature).
     * Never falls back to copying unvalidated bytes.
     */
    function lb_save_uploaded_receipt(
        array $file,
        string $target_dir,
        string &$error,
        string $relative_prefix = 'assets/uploads/receipts/',
        bool $require_uploaded_file = true
    ): ?string {
        $err_code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err_code === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        $max_bytes = lb_max_image_upload_bytes();
        $max_mb_label = lb_format_upload_mb($max_bytes);

        if ($err_code === UPLOAD_ERR_INI_SIZE || $err_code === UPLOAD_ERR_FORM_SIZE) {
            $error = "Ukuran file bukti melebihi batas maksimal {$max_mb_label} MB.";
            return null;
        }
        if ($err_code !== UPLOAD_ERR_OK) {
            $error = "Gagal mengunggah bukti (kode error: {$err_code}). Silakan coba lagi.";
            return null;
        }

        $tmp_name = (string) ($file['tmp_name'] ?? '');
        if ($tmp_name === '' || !is_file($tmp_name) || ($require_uploaded_file && !is_uploaded_file($tmp_name))) {
            $error = 'File unggahan bukti tidak valid.';
            return null;
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $max_bytes) {
            $error = "Ukuran file bukti harus lebih dari 0 byte dan maksimal {$max_mb_label} MB.";
            return null;
        }

        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            $detected_mime = '';
            if (class_exists('finfo')) {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $detected_mime = (string) ($finfo->file($tmp_name) ?: '');
            }
            $head = @file_get_contents($tmp_name, false, null, 0, 5);
            if ($head !== '%PDF-' || ($detected_mime !== '' && $detected_mime !== 'application/pdf')) {
                $error = 'File PDF tidak valid atau rusak. Pastikan file berupa PDF asli.';
                return null;
            }

            if (!is_dir($target_dir) && !@mkdir($target_dir, 0755, true) && !is_dir($target_dir)) {
                $error = 'Folder penyimpanan bukti tidak dapat dibuat.';
                return null;
            }

            $new_name = time() . '_' . bin2hex(random_bytes(8)) . '.pdf';
            $target_file = rtrim($target_dir, '/\\') . DIRECTORY_SEPARATOR . $new_name;
            $moved = $require_uploaded_file ? @move_uploaded_file($tmp_name, $target_file) : @copy($tmp_name, $target_file);
            if (!$moved || !is_file($target_file)) {
                @unlink($target_file);
                $error = 'Gagal menyimpan file PDF ke server. Silakan coba lagi.';
                return null;
            }
            @chmod($target_file, 0644);
            return rtrim($relative_prefix, '/\\') . '/' . $new_name;
        }

        // Non-PDF must be a strictly validated image (JPG, PNG, WEBP, GIF).
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            $error = 'Format bukti tidak didukung. Gunakan gambar (JPG, PNG, WEBP, GIF) atau PDF.';
            return null;
        }

        return lb_save_uploaded_image($file, $target_dir, $error, $relative_prefix, $require_uploaded_file);
    }
}
