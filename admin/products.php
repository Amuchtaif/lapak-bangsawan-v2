<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require_once ROOT_PATH . "helpers/short_code.php";
require_once ROOT_PATH . "helpers/image_upload.php";
require(ROOT_PATH . "includes/admin/notification_logic.php");

if (isset($_GET['ajax'])) {
    ob_start();
}

// Preserve filters/pagination in URLs
$preservable_keys = ['category_id', 'stock_status', 'status', 'search', 'sort', 'limit', 'page'];
$filter_params = [];
foreach ($preservable_keys as $key) {
    if (isset($_GET[$key]) && $_GET[$key] !== '') {
        $filter_params[$key] = $_GET[$key];
    }
}
$query_string = !empty($filter_params) ? http_build_query($filter_params) : '';
$filtered_redirect = "products" . ($query_string ? '?' . $query_string : '');

// Base query for pagination (filters without page/limit)
$base_filter_params = $filter_params;
unset($base_filter_params['page']);
unset($base_filter_params['limit']);
$base_query = !empty($base_filter_params) ? http_build_query($base_filter_params) : '';


// Delete
// Hapus hanya lewat POST + token CSRF; GET tidak melakukan apa pun.
if (isset($_GET['action']) && $_GET['action'] == 'delete') {
    $_SESSION['status_msg'] = "Aksi hapus harus lewat form (POST).";
    $_SESSION['status_type'] = "error";
    header("Location: " . $filtered_redirect);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_id'])) {
    if (!csrf_valid(csrf_request_token())) {
        $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
        $_SESSION['status_type'] = "error";
        header("Location: " . $filtered_redirect);
        exit();
    }
    $id = intval($_POST['delete_id']);
    if ($conn->query("DELETE FROM products WHERE id=$id")) {
        log_activity("DELETE_PRODUCT", "Menghapus produk ID #$id");
        $_SESSION['status_msg'] = "Produk dihapus.";
        $_SESSION['status_type'] = "success";
    } else {
        $_SESSION['status_msg'] = "Produk belum dapat dihapus. Coba lagi.";
        $_SESSION['status_type'] = "error";
    }
    header("Location: $filtered_redirect");
    exit();
}

// CSRF: tolak POST tanpa token yang valid (tanpa memproses data).
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !csrf_valid(csrf_request_token())) {
    if (isset($_POST['action']) && $_POST['action'] === 'toggle_status') {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi."]);
        exit();
    }
    $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
    $_SESSION['status_type'] = "error";
    header("Location: products");
    exit();
}

/** Konversi nilai ukuran php.ini (mis. 2M, 512K) ke byte. */
function products_ini_size_bytes(string $value): int
{
    return lb_ini_size_bytes($value);
}

/** Batas ukuran unggahan gambar produk (maks. 5 MB atau batas php.ini jika lebih kecil). */
function products_max_upload_bytes(): int
{
    return lb_max_image_upload_bytes();
}

/** Validasi ketat & simpan gambar produk (delegasi ke helpers/image_upload.php). */
function products_save_uploaded_image(array $file, string $target_dir, string &$error, bool $require_uploaded_file = true): ?string
{
    return lb_save_uploaded_image($file, $target_dir, $error, 'assets/uploads/products/', $require_uploaded_file);
}

/** Jalankan INSERT/UPDATE produk; galat database (mis. short code kembar) jadi pesan, bukan error fatal. */
function products_try_query(mysqli $conn, string $sql, string &$error): bool
{
    try {
        return (bool) $conn->query($sql);
    } catch (mysqli_sql_exception $e) {
        error_log('[products] ' . $e->getMessage());
        $error = $e->getCode() === 1062
            ? 'Short code sudah dipakai produk lain. Ganti kodenya, atau kosongkan agar dibuat otomatis.'
            : 'Produk belum tersimpan. Periksa isian lalu coba lagi.';
        return false;
    }
}

// POST
$error = '';
$success = '';
$form_data = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // AJAX: Toggle Product Status (Active / Inactive)
    if (isset($_POST['action']) && $_POST['action'] === 'toggle_status') {
        header('Content-Type: application/json');
        $id = intval($_POST['id'] ?? 0);
        $p_query = $conn->query("SELECT id, name, status FROM products WHERE id = $id");
        if ($p_query && $p_query->num_rows > 0) {
            $p_data = $p_query->fetch_assoc();
            $new_status = ($p_data['status'] === 'active') ? 'inactive' : 'active';
            $stmt = $conn->prepare("UPDATE products SET status = ? WHERE id = ?");
            $stmt->bind_param("si", $new_status, $id);
            if ($stmt->execute()) {
                $status_label = ($new_status === 'active') ? 'Aktif' : 'Nonaktif';
                log_activity("TOGGLE_PRODUCT_STATUS", "Mengubah status produk {$p_data['name']} (ID: $id) menjadi $new_status");
                echo json_encode([
                    'success' => true,
                    'new_status' => $new_status,
                    'message' => "Status produk \"{$p_data['name']}\" berhasil diubah menjadi $status_label."
                ]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Gagal mengubah status produk di database.']);
            }
            $stmt->close();
        } else {
            echo json_encode(['success' => false, 'message' => 'Produk tidak ditemukan.']);
        }
        exit();
    }

    if (isset($_POST['add_product']) || isset($_POST['update_product'])) {
        $name = mysqli_real_escape_string($conn, $_POST['name']);
        $slug = mysqli_real_escape_string($conn, strtolower(str_replace(' ', '-', $name)));
        $category_id = intval($_POST['category_id']);
        $price = floatval(preg_replace('/[^0-9]/', '', $_POST['price']));
        $buy_price = floatval(preg_replace('/[^0-9]/', '', $_POST['buy_price']));
        $stock = floatval($_POST['stock']);
        $unit = mysqli_real_escape_string($conn, $_POST['unit'] ?? 'kg');
        $description = mysqli_real_escape_string($conn, $_POST['description']);
        $status = (isset($_POST['status']) && in_array($_POST['status'], ['active', 'inactive'])) ? $_POST['status'] : 'active';

        $short_code_raw = strtoupper(trim((string) ($_POST['short_code'] ?? '')));
        if ($short_code_raw === '') {
            // Kode otomatis kosong -> S + yymmdd + 3 digit urutan (maks. 10 karakter, unik)
            $short_code_raw = generate_short_code($conn, 'S');
        } elseif (!preg_match('/^[A-Z0-9_\-]{1,10}$/', $short_code_raw)) {
            $error = 'Short code maksimal 10 karakter dan hanya boleh huruf, angka, tanda - atau _.';
        } else {
            // Short code harus unik: cek dulu agar tidak gagal di database (kolom UNIQUE).
            $self_id = isset($_POST['update_product']) ? intval($_POST['id'] ?? 0) : 0;
            $dup = $conn->prepare("SELECT id, name FROM products WHERE short_code = ? AND id <> ? LIMIT 1");
            $dup->bind_param('si', $short_code_raw, $self_id);
            $dup->execute();
            $dup_row = $dup->get_result()->fetch_assoc();
            $dup->close();
            if ($dup_row) {
                $error = 'Short code ' . $short_code_raw . ' sudah dipakai produk "' . trim($dup_row['name']) . '". Ganti kodenya, atau kosongkan agar dibuat otomatis.';
            }
        }
        $short_code = mysqli_real_escape_string($conn, $short_code_raw);
        $image_path = '';
        if ($error === '' && isset($_FILES['image'])) {
            $uploaded_path = products_save_uploaded_image($_FILES['image'], ROOT_PATH . 'assets/uploads/products/', $error);
            if ($uploaded_path !== null) {
                $image_path = mysqli_real_escape_string($conn, $uploaded_path);
            }
        }

        if ($error !== '') {
            // Validasi gagal: tidak menyimpan; form diisi ulang dari input (lihat bagian form).
        } elseif (isset($_POST['add_product'])) {
            $weight = intval($_POST['weight'] ?? 1000);
            if ($weight <= 0)
                $weight = 1000;

            $product_type = mysqli_real_escape_string($conn, $_POST['product_type'] ?? 'internal');
            $partner_id = ($product_type == 'consignment' && !empty($_POST['partner_id'])) ? intval($_POST['partner_id']) : 'NULL';

            $sql = "INSERT INTO products (category_id, partner_id, product_type, short_code, name, slug, description, price, buy_price, stock, unit, image, weight, status) VALUES ($category_id, $partner_id, '$product_type', '$short_code', '$name', '$slug', '$description', $price, $buy_price, $stock, '$unit', '$image_path', $weight, '$status')";
            if (products_try_query($conn, $sql, $error)) {
                $new_product_id = (int) $conn->insert_id;
                if ($new_product_id > 0 && $stock > 0 && !empty($_SESSION['user_id'])) {
                    $adj_admin_id = (int) $_SESSION['user_id'];
                    $adj_reason = 'Initial';
                    $adj_notes = 'Stok awal produk baru';
                    $adj_stmt = $conn->prepare("INSERT INTO stock_adjustments (product_id, qty_adjusted, reason, notes, admin_id) VALUES (?, ?, ?, ?, ?)");
                    if ($adj_stmt) {
                        $adj_stmt->bind_param("idssi", $new_product_id, $stock, $adj_reason, $adj_notes, $adj_admin_id);
                        $adj_stmt->execute();
                        $adj_stmt->close();
                    }
                }
                log_activity("ADD_PRODUCT", "Menambahkan produk baru: $name (stok awal: $stock $unit)");
                $_SESSION['status_msg'] = "Produk ditambahkan.";
                $_SESSION['status_type'] = "success";
                header("Location: $filtered_redirect");
                exit();
            } else {
                if ($error === '') {
                    $error = "Produk belum tersimpan. Periksa isian lalu coba lagi.";
                }
            }
        } elseif (isset($_POST['update_product'])) {
            $id = intval($_POST['id']);
            $weight = intval($_POST['weight'] ?? 1000);
            if ($weight <= 0)
                $weight = 1000;

            $product_type = mysqli_real_escape_string($conn, $_POST['product_type'] ?? 'internal');
            $partner_id = ($product_type == 'consignment' && !empty($_POST['partner_id'])) ? intval($_POST['partner_id']) : 'NULL';

            $sql = "UPDATE products SET category_id=$category_id, partner_id=$partner_id, product_type='$product_type', short_code='$short_code', name='$name', slug='$slug', description='$description', price=$price, buy_price=$buy_price, unit='$unit', weight=$weight, status='$status'";
            if ($image_path)
                $sql .= ", image='$image_path'";
            $sql .= " WHERE id=$id";
            if (products_try_query($conn, $sql, $error)) {
                log_activity("UPDATE_PRODUCT", "Memperbarui produk: $name (ID: $id)");
                $_SESSION['status_msg'] = "Produk diperbarui.";
                $_SESSION['status_type'] = "success";
                header("Location: $filtered_redirect");
                exit();
            } else {
                if ($error === '') {
                    $error = "Produk belum tersimpan. Periksa isian lalu coba lagi.";
                }
            }
        }
    }
}

// Fetch Products with Pagination
$limit = isset($_GET['limit']) ? intval($_GET['limit']) : 10;
if (!in_array($limit, [5, 10, 20]))
    $limit = 10;

$page = isset($_GET['page']) ? intval($_GET['page']) : 1;
if ($page < 1)
    $page = 1;

$offset = ($page - 1) * $limit;

// Filter Logic
$where = "";
$conditions = ["products.is_package = 0"];

if (isset($_GET['category_id']) && !empty($_GET['category_id'])) {
    $cat_id = intval($_GET['category_id']);
    $conditions[] = "products.category_id = $cat_id";
}

if (isset($_GET['stock_status']) && !empty($_GET['stock_status'])) {
    if ($_GET['stock_status'] == 'low_stock') {
        $conditions[] = "products.stock > 0 AND products.stock <= 5";
    } elseif ($_GET['stock_status'] == 'out_of_stock') {
        $conditions[] = "products.stock = 0";
    }
}

if (isset($_GET['status']) && in_array($_GET['status'], ['active', 'inactive'])) {
    $status_val = mysqli_real_escape_string($conn, $_GET['status']);
    $conditions[] = "products.status = '$status_val'";
}

if (isset($_GET['search']) && !empty($_GET['search'])) {
    $search = mysqli_real_escape_string($conn, $_GET['search']);
    $conditions[] = "(products.name LIKE '%$search%' OR products.description LIKE '%$search%')";
}

if (count($conditions) > 0) {
    $where = "WHERE " . implode(' AND ', $conditions);
}

// Sorting Logic
$order_by = "products.id DESC"; // Default
if (isset($_GET['sort']) && $_GET['sort'] == 'stock_desc') {
    $order_by = "products.stock DESC, products.name ASC";
}

// Count Total
$count_query = "SELECT COUNT(*) as total FROM products $where";
$total_result = $conn->query($count_query);
$total_rows = $total_result->fetch_assoc()['total'];
$total_pages = ceil($total_rows / $limit);

// Fetch Data
$q = "SELECT products.*, categories.name as category_name 
      FROM products 
      LEFT JOIN categories ON products.category_id = categories.id 
      $where 
      ORDER BY $order_by 
      LIMIT $limit OFFSET $offset";
$result = $conn->query($q);

// Fetch Categories
$cat_res = $conn->query("SELECT * FROM categories ORDER BY name ASC");
$categories = [];
while ($c = mysqli_fetch_assoc($cat_res))
    $categories[] = $c;

// Fetch Partners
$partner_res = $conn->query("SELECT * FROM partners WHERE status='active' ORDER BY name ASC");
$partners = [];
if($partner_res) {
    while ($p = mysqli_fetch_assoc($partner_res))
        $partners[] = $p;
}

// Statistics for Overview Cards
$stat_total = $conn->query("SELECT COUNT(*) as c FROM products WHERE is_package = 0")->fetch_assoc()['c'];
$stat_active = $conn->query("SELECT COUNT(*) as c FROM products WHERE is_package = 0 AND status = 'active'")->fetch_assoc()['c'];
$stat_inactive = $conn->query("SELECT COUNT(*) as c FROM products WHERE is_package = 0 AND status = 'inactive'")->fetch_assoc()['c'];
$stat_low = $conn->query("SELECT COUNT(*) as c FROM products WHERE stock > 0 AND stock <= 5 AND is_package = 0")->fetch_assoc()['c'];
$stat_out = $conn->query("SELECT COUNT(*) as c FROM products WHERE stock = 0 AND is_package = 0")->fetch_assoc()['c'];
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Product Management - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/admin.css?v=<?= @filemtime(ROOT_PATH . 'assets/css/admin.css') ?: 1 ?>">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
    <style>
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }

        ::-webkit-scrollbar-track {
            background: transparent;
        }

        ::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 3px;
        }

        .dark ::-webkit-scrollbar-thumb {
            background: #475569;
        }

        .lb-checkerboard {
            background-image:
                linear-gradient(45deg, #e2e8f0 25%, transparent 25%),
                linear-gradient(-45deg, #e2e8f0 25%, transparent 25%),
                linear-gradient(45deg, transparent 75%, #e2e8f0 75%),
                linear-gradient(-45deg, transparent 75%, #e2e8f0 75%);
            background-size: 16px 16px;
            background-position: 0 0, 0 8px, 8px -8px, -8px 0;
            background-color: #f8fafc;
        }

        .dark .lb-checkerboard {
            background-image:
                linear-gradient(45deg, #334155 25%, transparent 25%),
                linear-gradient(-45deg, #334155 25%, transparent 25%),
                linear-gradient(45deg, transparent 75%, #334155 75%),
                linear-gradient(-45deg, transparent 75%, #334155 75%);
            background-color: #1e293b;
        }

        .lb-dropzone-active {
            border-color: #1d4ed8 !important;
            background-color: rgba(13, 89, 242, 0.06) !important;
            box-shadow: 0 0 0 4px rgba(13, 89, 242, 0.12);
            transform: translateY(-1px);
        }
    </style>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php $page_title = "Produk";
        include ROOT_PATH . "includes/admin/header.php"; ?>
        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8">
            <div class="max-w-full mx-auto flex flex-col gap-6">
                <!-- Page Content -->
                <!-- Notification Area -->

                <?php if ($error !== ''): ?>
                    <div role="alert" class="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-800 dark:bg-red-950/40 dark:text-red-200">
                        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <?php if (isset($_GET['action']) && ($_GET['action'] == 'add' || $_GET['action'] == 'edit')):
                    $edit_row = null;
                    if ($_GET['action'] == 'edit' && isset($_GET['id'])) {
                        $eid = intval($_GET['id']);
                        $edit_row = mysqli_fetch_assoc($conn->query("SELECT * FROM products WHERE id=$eid"));
                    }
                    $form_value = static function (string $key, $fallback = '') use ($form_data): string {
                        $value = $form_data[$key] ?? $fallback;
                        return is_scalar($value) ? (string) $value : (string) $fallback;
                    };
                    $form_category_id = $form_value('category_id', $edit_row['category_id'] ?? '');
                    $form_product_type = $form_value('product_type', $edit_row['product_type'] ?? 'internal');
                    $form_partner_id = $form_value('partner_id', $edit_row['partner_id'] ?? '');
                    $form_unit = $form_value('unit', $edit_row['unit'] ?? 'kg');
                    $form_status = $form_value('status', $edit_row['status'] ?? 'active');
                    ?>
                    <!-- Form View -->
                    <div
                        class="lb-glass-card rounded-xl border p-6 max-w-full overflow-visible">
                        <h2 class="text-xl font-bold text-slate-900 dark:text-white mb-6">
                            <?php echo isset($edit_row) ? 'Ubah Produk' : 'Tambah Produk Baru'; ?>
                        </h2>
                        <form method="POST" enctype="multipart/form-data" class="flex flex-col gap-6">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                            <?php if (isset($edit_row)): ?>
                                <input type="hidden" name="id" value="<?php echo $edit_row['id']; ?>">
                                <input type="hidden" name="update_product" value="1">
                            <?php else: ?>
                                <input type="hidden" name="add_product" value="1">
                            <?php endif; ?>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Short
                                        Code (Unique)</label>
                                    <input type="text" name="short_code"
                                        value="<?php echo htmlspecialchars((string) ($form_data['short_code'] ?? ($edit_row['short_code'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Nama
                                        Produk</label>
                                    <input type="text" name="name" required value="<?php echo htmlspecialchars((string) ($form_data['name'] ?? ($edit_row['name'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                </div>
                                <div class="min-w-0">
                                    <label
                                        class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Kategori</label>
                                    <div class="custom-select-wrapper relative">
                                        <select name="category_id" required class="hidden">
                                            <option value="">Pilih Kategori</option>
                                            <?php foreach ($categories as $cat): ?>
                                                <option value="<?php echo $cat['id']; ?>"
                                                    data-name="<?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?>" <?php echo (string) $form_category_id === (string) $cat['id'] ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($cat['name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white px-4 py-2.5 text-sm focus:ring-primary focus:border-primary transition-all text-left">
                                            <span class="selected-label truncate">
                                                <?php
                                                $current_cat_name = 'Pilih Kategori';
                                                foreach ($categories as $cat) {
                                                    if ((string) $cat['id'] === (string) $form_category_id) {
                                                        $current_cat_name = $cat['name'];
                                                        break;
                                                    }
                                                }
                                                echo htmlspecialchars($current_cat_name, ENT_QUOTES, 'UTF-8');
                                                ?>
                                            </span>
                                            <span
                                                class="material-icons-round text-slate-400 selected-icon transition-transform shrink-0">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-xl opacity-0 translate-y-2 transition-all duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-4 py-2.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm"
                                                    data-value="">Pilih Kategori</div>
                                                <?php foreach ($categories as $cat): ?>
                                                    <div class="custom-option px-4 py-2.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?php echo (string) $form_category_id === (string) $cat['id'] ? 'bg-primary/10 text-primary font-bold' : ''; ?>"
                                                        data-value="<?php echo $cat['id']; ?>">
                                                        <?php echo htmlspecialchars($cat['name']); ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <!-- Product Type & Partner Selection -->
                                <div class="col-span-1 md:col-span-2 lg:col-span-1">
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Tipe Produk</label>
                                    <select name="product_type" id="product-type-select" onchange="togglePartnerSelect()" class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary mb-4 p-2.5">
                                        <option value="internal" <?= $form_product_type === 'internal' ? 'selected' : '' ?>>Internal (Milik Sendiri)</option>
                                        <option value="consignment" <?= $form_product_type === 'consignment' ? 'selected' : '' ?>>Mitra Laba (Konsinyasi)</option>
                                    </select>

                                    <div id="partner-select-container" class="<?= $form_product_type === 'consignment' ? '' : 'hidden' ?>">
                                        <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Pilih Mitra</label>
                                        <select name="partner_id" class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary mb-4 p-2.5">
                                            <option value="">-- Pilih Mitra --</option>
                                            <?php foreach ($partners as $p): ?>
                                                <option value="<?php echo (int) $p['id']; ?>" <?php echo (string) $form_partner_id === (string) $p['id'] ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8'); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <div>
                                    <div class="grid grid-cols-2 gap-4 mt-2">
                                        <div>
                                            <label class="block text-xs font-bold text-slate-500 uppercase mb-1" id="label-buy-price">Harga Beli / Mitra</label>
                                            <div class="relative flex items-center group">
                                                <span
                                                    class="absolute left-4 text-sm font-bold text-slate-400 group-focus-within:text-primary transition-colors">Rp</span>
                                                <input type="text" name="buy_price" id="buy-price-input"
                                                    value="<?= htmlspecialchars($form_value('buy_price', isset($edit_row['buy_price']) ? number_format((float) $edit_row['buy_price'], 0, ',', '.') : ''), ENT_QUOTES, 'UTF-8') ?>"
                                                    required
                                                    class="currency-input w-full pl-11 rounded-xl border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-4 focus:ring-primary/10 focus:border-primary font-bold transition-all">
                                            </div>
                                        </div>
                                        <div>
                                            <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Harga
                                                Jual</label>
                                            <div class="relative flex items-center group">
                                                <span
                                                    class="absolute left-4 text-sm font-bold text-slate-400 group-focus-within:text-primary transition-colors">Rp</span>
                                                <input type="text" name="price" id="price-input"
                                                    value="<?= htmlspecialchars($form_value('price', isset($edit_row['price']) ? number_format((float) $edit_row['price'], 0, ',', '.') : ''), ENT_QUOTES, 'UTF-8') ?>"
                                                    required
                                                    class="currency-input w-full pl-11 rounded-xl border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-4 focus:ring-primary/10 focus:border-primary font-bold transition-all">
                                            </div>
                                        </div>
                                    </div>
                                    <!-- Live Profit Calculator -->
                                    <div class="mt-2 text-right">
                                        <span class="text-xs text-slate-400">Estimasi Laba:</span>
                                        <span id="profit-display" class="font-bold text-green-600 dark:text-green-400">Rp 0</span>
                                    </div>
                                </div>
                                <div>
                                    <label for="stock-input"
                                        class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                                        <?= $edit_row ? 'Stok Saat Ini' : 'Stok Awal' ?>
                                    </label>
                                    <?php if ($edit_row): ?>
                                        <input type="number" step="0.5" name="stock" id="stock-input" readonly
                                            value="<?= htmlspecialchars($edit_row['stock'] ?? '0', ENT_QUOTES, 'UTF-8') ?>"
                                            class="w-full rounded-lg border-slate-200 bg-slate-100 dark:bg-slate-800/60 dark:border-slate-700 text-slate-500 dark:text-slate-400 cursor-not-allowed tabular-nums">
                                        <p class="text-xs text-slate-500 mt-1.5 leading-relaxed">
                                            Stok dikunci agar riwayat mutasi tetap tercatat.
                                            <a href="inventory/adjust?product_id=<?= (int) $edit_row['id'] ?>"
                                                class="font-semibold text-primary hover:underline">Tambah / sesuaikan stok &rarr;</a>
                                        </p>
                                    <?php else: ?>
                                        <input type="number" step="0.5" name="stock" id="stock-input" required
                                            value="<?= htmlspecialchars($form_value('stock', ''), ENT_QUOTES, 'UTF-8') ?>"
                                            class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                        <p id="stock-hint" class="text-xs text-slate-500 mt-1 hidden">Untuk produk satuan, stok harus bilangan bulat.</p>
                                        <p class="text-xs text-slate-400 mt-1">Stok awal otomatis dicatat ke riwayat mutasi stok.</p>
                                    <?php endif; ?>
                                </div>
                                <div class="min-w-0">
                                    <label
                                        class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Unit</label>
                                    <div class="custom-select-wrapper relative">
                                        <select name="unit" required class="hidden">
                                            <option value="kg" <?= $form_unit === 'kg' ? 'selected' : '' ?>>kg</option>
                                            <option value="pcs" <?= $form_unit === 'pcs' ? 'selected' : '' ?>>pcs</option>
                                            <option value="box" <?= $form_unit === 'box' ? 'selected' : '' ?>>box</option>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white px-4 py-2.5 text-sm focus:ring-primary focus:border-primary transition-all text-left">
                                            <span class="selected-label truncate">
                                                <?= htmlspecialchars($form_unit, ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                            <span
                                                class="material-icons-round text-slate-400 selected-icon transition-transform shrink-0">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-xl opacity-0 translate-y-2 transition-all duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-4 py-2.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $form_unit === 'kg' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="kg">kg</div>
                                                <div class="custom-option px-4 py-2.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $form_unit === 'pcs' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="pcs">pcs</div>
                                                <div class="custom-option px-4 py-2.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $form_unit === 'box' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="box">box</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Berat
                                        Produk (Gram)</label>
                                    <input type="number" name="weight" required
                                        value="<?= htmlspecialchars($form_value('weight', $edit_row['weight'] ?? '1000'), ENT_QUOTES, 'UTF-8') ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                    <p class="text-xs text-slate-500 mt-1">Wajib diisi dalam satuan Gram. Contoh: 1kg = 1000
                                    </p>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Status Produk</label>
                                    <select name="status" class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary p-2.5">
                                        <option value="active" <?= $form_status === 'active' ? 'selected' : '' ?>>Aktif (Tampil di Toko & Sistem)</option>
                                        <option value="inactive" <?= $form_status === 'inactive' ? 'selected' : '' ?>>Nonaktif (Sembunyikan dari Toko & Sistem)</option>
                                    </select>
                                    <p class="text-xs text-slate-500 mt-1">Produk nonaktif disembunyikan dari market, transaksi POS, dan input target.</p>
                                </div>
                            </div>

                            <div>
                                <label
                                    class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Deskripsi</label>
                                <textarea name="description" rows="4"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary"><?= htmlspecialchars($form_value('description', $edit_row['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                            </div>

                            <?php
                            $max_upload_bytes = products_max_upload_bytes();
                            $max_upload_mb = rtrim(rtrim(number_format($max_upload_bytes / (1024 * 1024), 1, '.', ''), '0'), '.');
                            $existing_image = trim((string) ($edit_row['image'] ?? ''));
                            $existing_image_ext = strtolower(pathinfo($existing_image, PATHINFO_EXTENSION));
                            $existing_is_valid_image = $existing_image !== '' && in_array($existing_image_ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true);
                            $existing_image_url = $existing_is_valid_image ? '../' . ltrim($existing_image, '/') : '';
                            $existing_image_name = $existing_image !== '' ? basename($existing_image) : '';
                            ?>
                            <div id="product-uploader-root"
                                data-max-bytes="<?= (int) $max_upload_bytes ?>"
                                data-max-label="<?= htmlspecialchars($max_upload_mb, ENT_QUOTES, 'UTF-8') ?> MB"
                                data-existing-url="<?= htmlspecialchars($existing_image_url, ENT_QUOTES, 'UTF-8') ?>"
                                data-existing-name="<?= htmlspecialchars($existing_image_name, ENT_QUOTES, 'UTF-8') ?>"
                                data-existing-invalid="<?= ($existing_image !== '' && !$existing_is_valid_image) ? '1' : '0' ?>">
                                <div class="flex items-center justify-between gap-2 mb-2">
                                    <label for="product-image-input" class="block text-sm font-semibold text-slate-700 dark:text-slate-200">
                                        Gambar Produk
                                    </label>
                                    <span class="inline-flex items-center gap-1 rounded-full bg-primary/10 px-2.5 py-0.5 text-[11px] font-semibold text-primary">
                                        <span class="material-icons-round text-[13px]">verified_user</span>
                                        Khusus Gambar
                                    </span>
                                </div>

                                <input type="file" id="product-image-input" name="image"
                                    accept="image/jpeg,image/png,image/webp,image/gif,.jpg,.jpeg,.png,.webp,.gif"
                                    class="sr-only">

                                <!-- Premium Dropzone -->
                                <div id="product-upload-dropzone" role="button" tabindex="0"
                                    aria-label="Unggah gambar produk. Klik atau seret file gambar ke area ini."
                                    class="group relative rounded-2xl border-2 border-dashed border-slate-300 dark:border-slate-700 bg-gradient-to-br from-slate-50 via-white to-blue-50/40 dark:from-slate-800/80 dark:via-slate-900/60 dark:to-blue-950/20 p-5 md:p-6 transition-all duration-200 cursor-pointer hover:border-primary/70 hover:shadow-md hover:shadow-primary/5 focus:outline-none focus:ring-4 focus:ring-primary/15 focus:border-primary">

                                    <!-- Empty State -->
                                    <div id="product-upload-empty" class="<?= $existing_is_valid_image ? 'hidden' : 'flex' ?> flex-col sm:flex-row items-center gap-4 text-center sm:text-left">
                                        <div class="relative shrink-0">
                                            <div class="h-16 w-16 rounded-2xl bg-gradient-to-br from-primary to-blue-400 text-white shadow-lg shadow-primary/25 flex items-center justify-center transition-transform duration-200 group-hover:scale-105">
                                                <span class="material-icons-round text-3xl">add_photo_alternate</span>
                                            </div>
                                            <span class="absolute -bottom-1 -right-1 flex h-6 w-6 items-center justify-center rounded-full bg-white dark:bg-slate-900 text-primary shadow border border-slate-200 dark:border-slate-700">
                                                <span class="material-icons-round text-sm">upload</span>
                                            </span>
                                        </div>
                                        <div class="flex-1 min-w-0">
                                            <p class="text-sm font-semibold text-slate-800 dark:text-slate-100">
                                                Seret &amp; lepas gambar di sini, atau
                                                <span class="text-primary underline decoration-primary/40 underline-offset-2 group-hover:decoration-primary">pilih file</span>
                                            </p>
                                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                                Rasio persegi (1:1) direkomendasikan agar tampilan di katalog tetap rapi.
                                            </p>
                                            <div class="mt-3 flex flex-wrap items-center justify-center sm:justify-start gap-1.5">
                                                <span class="rounded-md bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 px-2 py-0.5 text-[11px] font-semibold text-slate-600 dark:text-slate-300">JPG</span>
                                                <span class="rounded-md bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 px-2 py-0.5 text-[11px] font-semibold text-slate-600 dark:text-slate-300">PNG</span>
                                                <span class="rounded-md bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 px-2 py-0.5 text-[11px] font-semibold text-slate-600 dark:text-slate-300">WEBP</span>
                                                <span class="rounded-md bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 px-2 py-0.5 text-[11px] font-semibold text-slate-600 dark:text-slate-300">GIF</span>
                                                <span class="text-[11px] text-slate-400 dark:text-slate-500 ml-1">&bull; Maks. <?= htmlspecialchars($max_upload_mb, ENT_QUOTES, 'UTF-8') ?> MB</span>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Preview State -->
                                    <div id="product-upload-preview" class="<?= $existing_is_valid_image ? 'flex' : 'hidden' ?> flex-col sm:flex-row items-center gap-4">
                                        <div class="relative shrink-0 h-28 w-28 sm:h-32 sm:w-32 rounded-xl overflow-hidden lb-checkerboard border border-slate-200 dark:border-slate-700 shadow-sm">
                                            <img id="product-upload-thumb"
                                                src="<?= htmlspecialchars($existing_image_url, ENT_QUOTES, 'UTF-8') ?>"
                                                alt="Preview gambar produk"
                                                class="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105">
                                            <div class="absolute inset-0 bg-slate-900/0 group-hover:bg-slate-900/25 transition-colors flex items-center justify-center">
                                                <span class="material-icons-round text-white opacity-0 group-hover:opacity-100 transition-opacity drop-shadow text-2xl">photo_camera</span>
                                            </div>
                                        </div>
                                        <div class="flex-1 min-w-0 w-full text-center sm:text-left">
                                            <div class="flex flex-wrap items-center justify-center sm:justify-start gap-2 mb-1.5">
                                                <span id="product-upload-badge"
                                                    class="inline-flex items-center gap-1 rounded-full bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700 dark:text-emerald-300">
                                                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                                    <span id="product-upload-badge-text">Gambar saat ini</span>
                                                </span>
                                            </div>
                                            <p id="product-upload-filename" class="text-sm font-semibold text-slate-800 dark:text-slate-100 truncate">
                                                <?= htmlspecialchars($existing_image_name, ENT_QUOTES, 'UTF-8') ?>
                                            </p>
                                            <p id="product-upload-meta" class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">
                                                Seret gambar baru ke area ini atau klik tombol di bawah untuk mengganti.
                                            </p>
                                            <div class="mt-3 flex flex-wrap items-center justify-center sm:justify-start gap-2">
                                                <button type="button" id="product-upload-change-btn"
                                                    class="inline-flex items-center gap-1.5 rounded-lg bg-primary/10 hover:bg-primary/20 text-primary px-3 py-1.5 text-xs font-semibold transition-colors">
                                                    <span class="material-icons-round text-[15px]">swap_horiz</span>
                                                    Ganti Gambar
                                                </button>
                                                <button type="button" id="product-upload-clear-btn"
                                                    class="hidden inline-flex items-center gap-1.5 rounded-lg bg-slate-100 hover:bg-red-50 hover:text-red-600 dark:bg-slate-800 dark:hover:bg-red-900/30 dark:hover:text-red-300 text-slate-600 dark:text-slate-300 px-3 py-1.5 text-xs font-semibold transition-colors">
                                                    <span class="material-icons-round text-[15px]">close</span>
                                                    <span id="product-upload-clear-label">Hapus Pilihan</span>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Inline Validation Error -->
                                <div id="product-upload-error" role="alert"
                                    class="hidden mt-2.5 flex items-start gap-2 rounded-xl border border-red-200 dark:border-red-800/70 bg-red-50 dark:bg-red-950/40 px-3.5 py-2.5 text-xs font-medium text-red-700 dark:text-red-300">
                                    <span class="material-icons-round text-base shrink-0 mt-0.5">error_outline</span>
                                    <span id="product-upload-error-text"></span>
                                </div>

                                <?php if ($existing_image !== '' && !$existing_is_valid_image): ?>
                                    <div id="product-upload-legacy-warn"
                                        class="mt-2.5 flex items-start gap-2 rounded-xl border border-amber-200 dark:border-amber-800/70 bg-amber-50 dark:bg-amber-950/40 px-3.5 py-2.5 text-xs font-medium text-amber-800 dark:text-amber-200">
                                        <span class="material-icons-round text-base shrink-0 mt-0.5">warning_amber</span>
                                        <span>
                                            File produk lama (<code class="font-mono font-semibold"><?= htmlspecialchars($existing_image_name, ENT_QUOTES, 'UTF-8') ?></code>) bukan format gambar yang didukung. Silakan unggah ulang gambar JPG, PNG, WEBP, atau GIF.
                                        </span>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="flex gap-4 pt-4">
                                <button type="submit"
                                    class="bg-primary text-white px-6 py-2.5 rounded-lg hover:bg-blue-600 transition-colors font-medium">Simpan
                                    Produk</button>
                                <a href="<?php echo $filtered_redirect; ?>"
                                    class="bg-slate-100 text-slate-700 px-6 py-2.5 rounded-lg hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-300 transition-colors font-medium">Batal</a>
                            </div>
                        </form>
                    </div>
                <?php else: ?>

                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div>
                            <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white">Manajemen Produk</h1>
                            <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">Kelola katalog, harga, dan stok produk</p>
                        </div>
                        <a href="?action=add<?php echo $query_string ? '&' . $query_string : ''; ?>"
                            class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-primary px-3.5 py-2 text-sm font-medium text-white transition-colors hover:bg-blue-700 shrink-0">
                            <span class="material-icons-round text-base" aria-hidden="true">add</span>
                            <span>Tambah Produk</span>
                        </a>
                    </div>

                    <?php
                    $f_search = trim((string) ($_GET['search'] ?? ''));
                    $f_cat = trim((string) ($_GET['category_id'] ?? ''));
                    $f_stock = trim((string) ($_GET['stock_status'] ?? ''));
                    $f_status = trim((string) ($_GET['status'] ?? ''));
                    $f_sort = trim((string) ($_GET['sort'] ?? ''));
                    $has_active_filters = ($f_search !== '' || $f_cat !== '' || $f_stock !== '' || $f_status !== '' || $f_sort !== '');
                    $active_filter_count = ($f_search !== '' ? 1 : 0) + ($f_cat !== '' ? 1 : 0) + ($f_stock !== '' ? 1 : 0) + ($f_status !== '' ? 1 : 0) + ($f_sort !== '' ? 1 : 0);
                    ?>
                    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <a href="products"
                            class="lb-kpi-card lb-glass-card block p-5 rounded-xl border <?= !$has_active_filters ? '!border-primary/40 ring-1 ring-primary/15' : '' ?>">
                            <i class="fa-solid fa-boxes-stacked lb-kpi-bg-icon text-7xl text-primary" aria-hidden="true"></i>
                            <div class="relative z-10">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total produk</p>
                                <p class="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums"><?= number_format((int) $stat_total, 0, ',', '.') ?></p>
                                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">Semua produk reguler</p>
                            </div>
                        </a>
                        <a href="products?status=active"
                            class="lb-kpi-card lb-glass-card block p-5 rounded-xl border <?= $f_status === 'active' ? '!border-emerald-500/50 ring-1 ring-emerald-500/20' : '' ?>">
                            <i class="fa-solid fa-circle-check lb-kpi-bg-icon text-7xl text-emerald-500" aria-hidden="true"></i>
                            <div class="relative z-10">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Aktif / nonaktif</p>
                                <div class="mt-2 flex items-baseline gap-2 tabular-nums">
                                    <span id="stat-active-count" class="text-2xl font-bold tracking-tight text-emerald-600 dark:text-emerald-400"><?= (int) $stat_active ?></span>
                                    <span class="text-xs text-slate-400">/ <span id="stat-inactive-count"><?= (int) $stat_inactive ?></span> nonaktif</span>
                                </div>
                                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">Tampil di toko &amp; POS</p>
                            </div>
                        </a>
                        <a href="products?stock_status=low_stock"
                            class="lb-kpi-card lb-glass-card block p-5 rounded-xl border <?= $f_stock === 'low_stock' ? '!border-amber-500/60 ring-1 ring-amber-500/25' : '' ?>">
                            <i class="fa-solid fa-triangle-exclamation lb-kpi-bg-icon text-7xl text-amber-500" aria-hidden="true"></i>
                            <div class="relative z-10">
                                <div class="flex items-center justify-between gap-2">
                                    <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Stok rendah</p>
                                    <?php if ((int) $stat_low > 0): ?>
                                        <span class="text-[11px] font-medium text-amber-600 dark:text-amber-400">Pantau</span>
                                    <?php endif; ?>
                                </div>
                                <p class="mt-2 text-2xl font-bold tracking-tight <?= (int) $stat_low > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-slate-900 dark:text-white' ?> tabular-nums"><?= (int) $stat_low ?></p>
                                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">Sisa stok 1–5 unit</p>
                            </div>
                        </a>
                        <a href="products?stock_status=out_of_stock"
                            class="lb-kpi-card lb-glass-card block p-5 rounded-xl border <?= $f_stock === 'out_of_stock' ? '!border-red-500/60 ring-1 ring-red-500/25' : '' ?>">
                            <i class="fa-solid fa-circle-xmark lb-kpi-bg-icon text-7xl text-red-500" aria-hidden="true"></i>
                            <div class="relative z-10">
                                <div class="flex items-center justify-between gap-2">
                                    <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Stok habis</p>
                                    <?php if ((int) $stat_out > 0): ?>
                                        <span class="text-[11px] font-medium text-red-600 dark:text-red-400">Restock</span>
                                    <?php endif; ?>
                                </div>
                                <p class="mt-2 text-2xl font-bold tracking-tight <?= (int) $stat_out > 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-900 dark:text-white' ?> tabular-nums"><?= (int) $stat_out ?></p>
                                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">Produk stok 0</p>
                            </div>
                        </a>
                    </div>

                    <!-- Filter Bar (2 baris rapi: pencarian + 4 filter) -->
                    <div
                        class="lb-glass-card relative z-20 p-4 rounded-xl border">
                        <form action="" method="GET" class="flex flex-col gap-3">
                            <!-- Baris 1: Pencarian & Aksi -->
                            <div class="flex flex-col sm:flex-row gap-2.5">
                                <div class="relative flex-1 min-w-0">
                                    <span class="material-icons-round pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-lg" aria-hidden="true">search</span>
                                    <label for="filter-product-search" class="sr-only">Cari produk</label>
                                    <input id="filter-product-search" type="text" name="search" placeholder="Cari nama atau kode produk..."
                                        value="<?php echo htmlspecialchars($f_search, ENT_QUOTES, 'UTF-8'); ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 pl-10 pr-3 py-2 text-sm focus:ring-primary focus:border-primary text-slate-900 dark:text-white">
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <button type="submit"
                                        class="flex-1 sm:flex-none inline-flex items-center justify-center gap-1.5 px-4 py-2 text-sm font-medium text-white bg-primary hover:bg-blue-700 rounded-lg transition-colors">
                                        <span class="material-icons-round text-base" aria-hidden="true">search</span>
                                        <span>Cari</span>
                                    </button>
                                    <?php if ($has_active_filters): ?>
                                        <a href="products"
                                            class="flex-1 sm:flex-none inline-flex items-center justify-center gap-1.5 px-3.5 py-2 text-sm font-medium text-slate-600 dark:text-slate-300 bg-white dark:bg-slate-800 hover:bg-slate-50 dark:hover:bg-slate-700/70 border border-slate-200 dark:border-slate-700 rounded-lg transition-colors">
                                            <span class="material-icons-round text-base" aria-hidden="true">restart_alt</span>
                                            <span>Reset (<?= $active_filter_count ?>)</span>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <!-- Baris 2: 4 Filter sejajar -->
                            <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 pt-1 border-t border-slate-100 dark:border-slate-800/80">

                                <!-- Category Filter -->
                                <div class="min-w-0">
                                    <label
                                        class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1.5">Kategori</label>
                                    <div class="custom-select-wrapper relative"
                                        data-onchange="this.closest('form').submit()">
                                        <select name="category_id" class="hidden">
                                            <option value="">Semua Kategori</option>
                                            <?php foreach ($categories as $cat): ?>
                                                <option value="<?php echo $cat['id']; ?>" <?php echo (isset($_GET['category_id']) && $_GET['category_id'] == $cat['id']) ? 'selected' : ''; ?>>
                                                     <?php echo htmlspecialchars($cat['name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-3 py-2 text-sm focus:ring-primary focus:border-primary transition-colors text-left">
                                            <span class="selected-label truncate">
                                                <?php
                                                $current_filter_cat = 'Semua Kategori';
                                                if (isset($_GET['category_id']) && !empty($_GET['category_id'])) {
                                                    foreach ($categories as $cat) {
                                                        if ($cat['id'] == $_GET['category_id']) {
                                                            $current_filter_cat = $cat['name'];
                                                            break;
                                                        }
                                                    }
                                                }
                                                echo htmlspecialchars($current_filter_cat);
                                                ?>
                                            </span>
                                            <span
                                                class="material-icons-round text-slate-400 selected-icon transition-transform shrink-0">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg opacity-0 translate-y-2 transition-[opacity,transform] duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm"
                                                    data-value="">Semua Kategori</div>
                                                <?php foreach ($categories as $cat): ?>
                                                    <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?php echo (isset($_GET['category_id']) && $_GET['category_id'] == $cat['id']) ? 'bg-primary/10 text-primary font-semibold' : ''; ?>"
                                                        data-value="<?php echo $cat['id']; ?>">
                                                        <?php echo htmlspecialchars($cat['name']); ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Stock Status Filter -->
                                <div class="min-w-0">
                                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1.5">Status stok</label>
                                    <div class="custom-select-wrapper relative"
                                        data-onchange="this.closest('form').submit()">
                                        <select name="stock_status" class="hidden">
                                            <option value="">Semua Stok</option>
                                            <option value="low_stock" <?php echo (isset($_GET['stock_status']) && $_GET['stock_status'] == 'low_stock') ? 'selected' : ''; ?>>Stok Rendah (≤ 5)
                                            </option>
                                            <option value="out_of_stock" <?php echo (isset($_GET['stock_status']) && $_GET['stock_status'] == 'out_of_stock') ? 'selected' : ''; ?>>Stok Habis (0)
                                            </option>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-3 py-2 text-sm focus:ring-primary focus:border-primary transition-colors text-left">
                                            <span class="selected-label truncate">
                                                <?php
                                                $stock_st = $_GET['stock_status'] ?? '';
                                                if ($stock_st == 'low_stock')
                                                    echo 'Stok Rendah (≤ 5)';
                                                else if ($stock_st == 'out_of_stock')
                                                    echo 'Stok Habis (0)';
                                                else
                                                    echo 'Semua Stok';
                                                ?>
                                            </span>
                                            <span
                                                class="material-icons-round text-slate-400 selected-icon transition-transform shrink-0">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg opacity-0 translate-y-2 transition-[opacity,transform] duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $stock_st == '' ? 'bg-primary/10 text-primary font-semibold' : '' ?>"
                                                    data-value="">Semua Stok</div>
                                                <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $stock_st == 'low_stock' ? 'bg-primary/10 text-primary font-semibold' : '' ?>"
                                                    data-value="low_stock">Stok Rendah (≤ 5)</div>
                                                <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $stock_st == 'out_of_stock' ? 'bg-primary/10 text-primary font-semibold' : '' ?>"
                                                    data-value="out_of_stock">Stok Habis (0)</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Product Status Filter (Active / Inactive) -->
                                <div class="min-w-0">
                                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1.5">Status produk</label>
                                    <div class="custom-select-wrapper relative"
                                        data-onchange="this.closest('form').submit()">
                                        <select name="status" class="hidden">
                                            <option value="">Semua Status</option>
                                            <option value="active" <?php echo (isset($_GET['status']) && $_GET['status'] == 'active') ? 'selected' : ''; ?>>Aktif Saja</option>
                                            <option value="inactive" <?php echo (isset($_GET['status']) && $_GET['status'] == 'inactive') ? 'selected' : ''; ?>>Nonaktif Saja</option>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-3 py-2 text-sm focus:ring-primary focus:border-primary transition-colors text-left">
                                            <span class="selected-label truncate">
                                                <?php
                                                $prod_st = $_GET['status'] ?? '';
                                                if ($prod_st == 'active')
                                                    echo 'Aktif Saja';
                                                else if ($prod_st == 'inactive')
                                                    echo 'Nonaktif Saja';
                                                else
                                                    echo 'Semua Status';
                                                ?>
                                            </span>
                                            <span
                                                class="material-icons-round text-slate-400 selected-icon transition-transform shrink-0">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg opacity-0 translate-y-2 transition-[opacity,transform] duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $prod_st == '' ? 'bg-primary/10 text-primary font-semibold' : '' ?>"
                                                    data-value="">Semua Status</div>
                                                <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $prod_st == 'active' ? 'bg-primary/10 text-primary font-semibold' : '' ?>"
                                                    data-value="active">Aktif Saja</div>
                                                <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $prod_st == 'inactive' ? 'bg-primary/10 text-primary font-semibold' : '' ?>"
                                                    data-value="inactive">Nonaktif Saja</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Sort Order -->
                                <div class="min-w-0">
                                    <label
                                        class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1.5">Urutan</label>
                                    <div class="custom-select-wrapper relative"
                                        data-onchange="this.closest('form').submit()">
                                        <select name="sort" class="hidden">
                                            <option value="">Terbaru (Default)</option>
                                            <option value="stock_desc" <?php echo (isset($_GET['sort']) && $_GET['sort'] == 'stock_desc') ? 'selected' : ''; ?>>Stok Tertinggi</option>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-3 py-2 text-sm focus:ring-primary focus:border-primary transition-colors text-left">
                                            <span class="selected-label truncate">
                                                <?php
                                                $sort = $_GET['sort'] ?? '';
                                                if ($sort == 'stock_desc')
                                                    echo 'Stok Tertinggi';
                                                else
                                                    echo 'Terbaru (Default)';
                                                ?>
                                            </span>
                                            <span
                                                class="material-icons-round text-slate-400 selected-icon transition-transform shrink-0">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg opacity-0 translate-y-2 transition-[opacity,transform] duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $sort == '' ? 'bg-primary/10 text-primary font-semibold' : '' ?>"
                                                    data-value="">Terbaru (Default)</div>
                                                <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $sort == 'stock_desc' ? 'bg-primary/10 text-primary font-semibold' : '' ?>"
                                                    data-value="stock_desc">Stok Tertinggi</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- List View Container for AJAX -->
                    <div id="product-list-container" class="flex flex-col gap-4">
                        <?php if (isset($_GET['ajax'])):
                            ob_clean();
                        endif; ?>

                        <div
                            class="lb-glass-card rounded-xl border overflow-visible">
                            <div class="overflow-x-auto rounded-t-xl">
                                <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                                    <thead
                                        class="bg-slate-50 dark:bg-slate-800/50 text-xs font-medium text-slate-500 dark:text-slate-400">
                                        <tr>
                                            <th class="hidden xl:table-cell px-4 py-3 w-12">No</th>
                                            <th class="px-3 sm:px-5 py-3 w-14">Gambar</th>
                                            <th class="hidden md:table-cell px-4 py-3">Kode</th>
                                            <th class="px-3 sm:px-5 py-3">Produk</th>
                                            <th class="hidden sm:table-cell px-4 py-3">Kategori</th>
                                            <th class="px-3 sm:px-5 py-3 text-right">Harga &amp; Margin</th>
                                            <th class="px-3 sm:px-5 py-3 text-right">Stok</th>
                                            <th class="px-3 sm:px-5 py-3 text-center">Status</th>
                                            <th class="px-3 sm:px-5 py-3 text-right">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                        <?php
                                        $no = $offset + 1;
                                        $allowed_list_img_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
                                        while ($row = mysqli_fetch_assoc($result)):
                                            $row_img = trim((string) ($row['image'] ?? ''));
                                            $row_img_ext = strtolower(pathinfo($row_img, PATHINFO_EXTENSION));
                                            $row_img_ok = $row_img !== '' && in_array($row_img_ext, $allowed_list_img_exts, true);
                                            $row_cat = (string) ($row['category_name'] ?? '-');
                                            $row_name = (string) ($row['name'] ?? '');
                                            $row_unit = (string) ($row['unit'] ?? '');
                                            $row_code = (string) ($row['short_code'] ?? '-');
                                            $row_margin = (float) $row['price'] - (float) $row['buy_price'];
                                            ?>
                                            <tr id="product-row-<?php echo (int) $row['id']; ?>" class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors <?php echo $row['status'] === 'inactive' ? 'opacity-65 hover:opacity-100 bg-slate-50/40 dark:bg-slate-900/20' : ''; ?>">
                                                <td class="hidden xl:table-cell px-4 py-3 tabular-nums text-slate-400"><?php echo $no++; ?></td>
                                                <td class="px-3 sm:px-5 py-3">
                                                    <div
                                                        class="h-10 w-10 flex-shrink-0 overflow-hidden rounded-lg bg-slate-100 border border-slate-200/70 dark:border-slate-700/70 flex items-center justify-center dark:bg-slate-800">
                                                        <?php if ($row_img_ok): ?>
                                                            <img src="../<?php echo htmlspecialchars($row_img, ENT_QUOTES, 'UTF-8'); ?>"
                                                                alt=""
                                                                loading="lazy" decoding="async"
                                                                class="h-full w-full object-cover">
                                                        <?php else: ?>
                                                            <span class="material-icons-round text-slate-400 text-lg" aria-hidden="true">image</span>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                                <td class="hidden md:table-cell px-4 py-3 font-mono text-xs text-primary font-medium whitespace-nowrap">
                                                    <?php echo htmlspecialchars($row_code, ENT_QUOTES, 'UTF-8'); ?>
                                                </td>
                                                <td class="px-3 sm:px-5 py-3 max-w-[260px]">
                                                    <span class="block truncate font-medium text-slate-900 dark:text-white" title="<?php echo htmlspecialchars($row_name, ENT_QUOTES, 'UTF-8'); ?>">
                                                        <?php echo htmlspecialchars($row_name, ENT_QUOTES, 'UTF-8'); ?>
                                                    </span>
                                                    <div class="mt-0.5 flex flex-wrap items-center gap-1.5">
                                                        <?php if ($row_code !== '' && $row_code !== '-'): ?>
                                                            <span class="md:hidden font-mono text-[11px] text-primary font-medium">
                                                                <?php echo htmlspecialchars($row_code, ENT_QUOTES, 'UTF-8'); ?>
                                                            </span>
                                                        <?php endif; ?>
                                                        <span class="sm:hidden inline-flex items-center px-1.5 py-0.5 rounded text-[11px] font-medium bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400">
                                                            <?php echo htmlspecialchars($row_cat, ENT_QUOTES, 'UTF-8'); ?>
                                                        </span>
                                                        <?php if (($row['product_type'] ?? 'internal') == 'consignment'): ?>
                                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[11px] font-medium bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">
                                                                Mitra Laba
                                                            </span>
                                                        <?php else: ?>
                                                            <span class="text-[11px] text-slate-400">Internal</span>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                                <td class="hidden sm:table-cell px-4 py-3 whitespace-nowrap"><?php echo htmlspecialchars($row_cat, ENT_QUOTES, 'UTF-8'); ?></td>
                                                <td class="px-3 sm:px-5 py-3 text-right whitespace-nowrap tabular-nums">
                                                    <div class="text-xs font-semibold text-slate-900 dark:text-white">
                                                        Rp <?php echo number_format((float) $row['price'], 0, ',', '.'); ?> <span class="text-slate-400 font-normal">/ <?php echo htmlspecialchars($row_unit, ENT_QUOTES, 'UTF-8'); ?></span>
                                                    </div>
                                                    <div class="text-[11px] text-slate-400">
                                                        Modal Rp <?php echo number_format((float) $row['buy_price'], 0, ',', '.'); ?>
                                                        &middot;
                                                        <span class="<?= $row_margin >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-red-600 dark:text-red-400' ?> font-medium">
                                                            <?= $row_margin >= 0 ? '+' : '' ?>Rp <?php echo number_format($row_margin, 0, ',', '.'); ?>
                                                        </span>
                                                    </div>
                                                </td>
                                                <td class="px-3 sm:px-5 py-3 text-right whitespace-nowrap tabular-nums <?php
                                                if ($row['stock'] == 0) {
                                                    echo 'text-red-600 font-semibold dark:text-red-400';
                                                } elseif ($row['stock'] <= 5) {
                                                    echo 'text-amber-600 font-semibold dark:text-amber-400';
                                                } else {
                                                    echo 'text-slate-700 dark:text-slate-300';
                                                }
                                                ?>">
                                                    <?php echo htmlspecialchars((string) $row['stock'] . ' ' . $row_unit, ENT_QUOTES, 'UTF-8'); ?>
                                                </td>
                                                <td class="px-3 sm:px-5 py-3 text-center whitespace-nowrap">
                                                    <div class="inline-flex items-center justify-center gap-2">
                                                        <button type="button"
                                                            onclick="toggleProductStatus(<?php echo (int) $row['id']; ?>, this)"
                                                            data-id="<?php echo (int) $row['id']; ?>"
                                                            data-name="<?php echo htmlspecialchars($row_name, ENT_QUOTES, 'UTF-8'); ?>"
                                                            data-status="<?php echo htmlspecialchars((string) $row['status'], ENT_QUOTES, 'UTF-8'); ?>"
                                                            class="status-toggle-btn relative inline-flex h-6 w-11 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none focus:ring-2 focus:ring-primary focus:ring-offset-2 <?php echo $row['status'] === 'active' ? 'bg-emerald-500' : 'bg-slate-300 dark:bg-slate-600'; ?>"
                                                            role="switch"
                                                            aria-checked="<?php echo $row['status'] === 'active' ? 'true' : 'false'; ?>"
                                                            title="Klik untuk <?php echo $row['status'] === 'active' ? 'nonaktifkan' : 'aktifkan'; ?> produk">
                                                            <span class="sr-only">Toggle Status</span>
                                                            <span aria-hidden="true"
                                                                class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition-transform duration-200 ease-in-out <?php echo $row['status'] === 'active' ? 'translate-x-5' : 'translate-x-0'; ?>">
                                                            </span>
                                                        </button>
                                                        <span class="status-label hidden md:inline text-xs font-medium w-14 text-left <?php echo $row['status'] === 'active' ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400 dark:text-slate-500'; ?>">
                                                            <?php echo $row['status'] === 'active' ? 'Aktif' : 'Nonaktif'; ?>
                                                        </span>
                                                    </div>
                                                </td>
                                                <td class="px-3 sm:px-5 py-3 text-right whitespace-nowrap">
                                                    <div class="flex items-center justify-end gap-1">
                                                        <a href="inventory/adjust?product_id=<?php echo (int) $row['id']; ?>"
                                                            aria-label="Kelola stok <?php echo htmlspecialchars($row_name, ENT_QUOTES, 'UTF-8'); ?>"
                                                            title="Tambah / sesuaikan stok"
                                                            class="text-slate-400 hover:text-emerald-600 transition-colors p-1.5 rounded-lg hover:bg-emerald-50 dark:hover:bg-emerald-900/20">
                                                            <span class="material-icons-round text-lg block" aria-hidden="true">inventory_2</span>
                                                        </a>
                                                        <a href="?action=edit&id=<?php echo (int) $row['id'] . ($query_string ? '&' . $query_string : ''); ?>"
                                                            aria-label="Ubah <?php echo htmlspecialchars($row_name, ENT_QUOTES, 'UTF-8'); ?>"
                                                            title="Ubah produk"
                                                            class="text-slate-400 hover:text-primary transition-colors p-1.5 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800">
                                                            <span class="material-icons-round text-lg block" aria-hidden="true">edit</span>
                                                        </a>
                                                        <form method="POST" id="delete-form-<?= (int) $row['id'] ?>" class="hidden">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                                            <input type="hidden" name="delete_id" value="<?= (int) $row['id'] ?>">
                                                        </form>
                                                        <button type="button" onclick="confirmDeletePost(<?php echo (int) $row['id']; ?>);"
                                                            aria-label="Hapus <?php echo htmlspecialchars($row_name, ENT_QUOTES, 'UTF-8'); ?>"
                                                            title="Hapus produk"
                                                            class="text-slate-400 hover:text-red-600 transition-colors p-1.5 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20">
                                                            <span class="material-icons-round text-lg block" aria-hidden="true">delete</span>
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endwhile; ?>
                                        <?php if (mysqli_num_rows($result) == 0): ?>
                                            <tr>
                                                <td colspan="9" class="px-5 py-10 text-center text-sm text-slate-500 dark:text-slate-400">Tidak ada produk ditemukan</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Pagination Controls -->
                            <?php if ($total_pages > 0):
                                $pages_to_show = [];
                                if ($total_pages <= 7) {
                                    for ($i = 1; $i <= $total_pages; $i++) $pages_to_show[] = $i;
                                } else {
                                    $pages_to_show[] = 1;
                                    $range_start = max(2, $page - 1);
                                    $range_end = min($total_pages - 1, $page + 1);
                                    if ($range_start > 2) $pages_to_show[] = '...';
                                    for ($i = $range_start; $i <= $range_end; $i++) $pages_to_show[] = $i;
                                    if ($range_end < $total_pages - 1) $pages_to_show[] = '...';
                                    $pages_to_show[] = $total_pages;
                                }
                                $pag_base_url = "?limit=$limit" . ($base_query ? '&' . $base_query : '');
                            ?>
                            <div
                                class="px-4 sm:px-5 py-3.5 border-t border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-800/50 flex flex-col sm:flex-row justify-between items-center gap-4">
                                <div class="flex items-center gap-2 text-xs text-slate-500">
                                    <span>Tampilkan</span>
                                    <select
                                        onchange="const url = '?limit='+this.value+'&page=1<?= $base_query ? '&' . $base_query : '' ?>'; if(typeof loadProducts === 'function'){ loadProducts(url); } else { window.location.href=url; }"
                                        class="bg-white dark:bg-slate-800 border-slate-200 dark:border-slate-700 rounded-lg text-xs py-1.5 px-3 pr-7 focus:ring-primary focus:border-primary cursor-pointer">
                                        <option value="5" <?= $limit == 5 ? 'selected' : '' ?>>5</option>
                                        <option value="10" <?= $limit == 10 ? 'selected' : '' ?>>10</option>
                                        <option value="20" <?= $limit == 20 ? 'selected' : '' ?>>20</option>
                                    </select>
                                    <span class="text-slate-400">|</span>
                                    <span class="text-slate-500">
                                        <span class="font-semibold text-slate-700 dark:text-slate-300"><?= $total_rows > 0 ? $offset + 1 : 0 ?>–<?= min($offset + $limit, $total_rows) ?></span>
                                        dari
                                        <span class="font-semibold text-slate-700 dark:text-slate-300"><?= number_format($total_rows) ?></span>
                                    </span>
                                </div>

                                <nav class="flex items-center gap-1" aria-label="Pagination">
                                    <?php if ($page > 1): ?>
                                        <a href="<?= $pag_base_url ?>&page=<?= $page - 1 ?>"
                                            class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700 hover:text-primary transition-all"
                                            title="Halaman sebelumnya">
                                            <span class="material-icons-round text-base">chevron_left</span>
                                        </a>
                                    <?php else: ?>
                                        <span class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-900 text-slate-300 dark:text-slate-600 cursor-not-allowed">
                                            <span class="material-icons-round text-base">chevron_left</span>
                                        </span>
                                    <?php endif; ?>

                                    <?php foreach ($pages_to_show as $pg): ?>
                                        <?php if ($pg === '...'): ?>
                                            <span class="inline-flex items-center justify-center w-8 h-8 text-xs text-slate-400 select-none">&hellip;</span>
                                        <?php elseif ($pg == $page): ?>
                                            <span class="inline-flex items-center justify-center size-8 rounded-lg text-xs font-bold bg-primary text-white shadow-sm shadow-primary/30"><?= $pg ?></span>
                                        <?php else: ?>
                                            <a href="<?= $pag_base_url ?>&page=<?= $pg ?>"
                                                class="inline-flex items-center justify-center size-8 rounded-lg text-xs font-medium border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:bg-primary/5 hover:text-primary hover:border-primary/30 transition-all"><?= $pg ?></a>
                                        <?php endif; ?>
                                    <?php endforeach; ?>

                                    <?php if ($page < $total_pages): ?>
                                        <a href="<?= $pag_base_url ?>&page=<?= $page + 1 ?>"
                                            class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700 hover:text-primary transition-all"
                                            title="Halaman selanjutnya">
                                            <span class="material-icons-round text-base">chevron_right</span>
                                        </a>
                                    <?php else: ?>
                                        <span class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-900 text-slate-300 dark:text-slate-600 cursor-not-allowed">
                                            <span class="material-icons-round text-base">chevron_right</span>
                                        </span>
                                    <?php endif; ?>
                                </nav>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php if (isset($_GET['ajax'])):
                            echo ob_get_clean();
                            exit;
                        endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </div>
    </main>

    <!-- Modal Konfirmasi Nonaktifkan Produk -->
    <div id="deactivate-modal" class="fixed inset-0 z-[9999] hidden" aria-labelledby="modal-deactivate-title" role="dialog" aria-modal="true">
        <!-- Backdrop Overlay with smooth transition -->
        <div id="deactivate-backdrop" onclick="closeDeactivateModal()" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm transition-opacity duration-300 ease-out opacity-0"></div>

        <!-- Dialog Container (Scrollable & Centered) -->
        <div class="fixed inset-0 z-10 w-screen overflow-y-auto">
            <div class="flex min-h-full items-center justify-center p-4 text-center">
                <!-- Modal Panel with scale & fade transition -->
                <div id="deactivate-panel" class="lb-glass-modal relative transform rounded-2xl bg-white dark:bg-slate-900 text-left shadow-2xl border border-slate-200 dark:border-slate-700/80 transition-all duration-300 ease-out opacity-0 scale-95 translate-y-3 sm:translate-y-0 max-w-md w-full p-6 overflow-hidden my-auto">
                    
                    <div class="flex items-start gap-4">
                        <!-- Warning Icon Badge -->
                        <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-amber-100 dark:bg-amber-950/60 text-amber-600 dark:text-amber-400 border border-amber-200 dark:border-amber-800/60">
                            <span class="material-icons-round text-2xl">visibility_off</span>
                        </div>
                        
                        <div class="flex-1 min-w-0">
                            <h3 id="modal-deactivate-title" class="text-lg font-bold text-slate-900 dark:text-white leading-snug">
                                Nonaktifkan Produk?
                            </h3>
                            <p class="text-sm text-slate-600 dark:text-slate-400 mt-1">
                                Apakah Anda yakin ingin menonaktifkan <strong id="deactivate-product-name" class="text-slate-900 dark:text-white font-semibold"></strong>?
                            </p>
                        </div>
                    </div>

                    <!-- Impact Warning Box -->
                    <div class="mt-4 p-3.5 rounded-xl bg-amber-50 dark:bg-amber-950/20 border border-amber-200/80 dark:border-amber-800/40 text-xs text-amber-800 dark:text-amber-300 flex items-start gap-2.5">
                        <span class="material-icons-round text-base shrink-0 mt-0.5 text-amber-600 dark:text-amber-400">info</span>
                        <span>Produk ini tidak akan ditampilkan di katalog market, kasir POS, laporan stok, dan tidak dapat dipesan pelanggan. Anda dapat mengaktifkannya kembali kapan saja.</span>
                    </div>

                    <!-- Action Buttons -->
                    <div class="mt-6 flex flex-col-reverse sm:flex-row sm:items-center justify-end gap-2 sm:gap-2.5">
                        <button type="button" onclick="closeDeactivateModal()" class="w-full sm:w-auto px-4 py-2 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 text-sm font-medium hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors text-center">
                            Batal
                        </button>
                        <button type="button" id="confirm-deactivate-btn" onclick="executeDeactivateProduct()" class="w-full sm:w-auto px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white rounded-lg text-sm font-semibold transition-all shadow-sm shadow-amber-600/30 flex items-center justify-center gap-1.5">
                            <span id="deactivate-spinner" class="material-icons-round text-sm animate-spin hidden">refresh</span>
                            <span class="material-icons-round text-base" id="deactivate-btn-icon">visibility_off</span>
                            <span id="deactivate-btn-text">Ya, Nonaktifkan</span>
                        </button>
                    </div>

                </div>
            </div>
        </div>
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const catSelect = document.querySelector('select[name="category_id"]');
            const stockInput = document.getElementById('stock-input');
            const stockHint = document.getElementById('stock-hint');
            // Currency Input Logic
            const currencyInputs = document.querySelectorAll('.currency-input');

            function formatRupiah(angka) {
                var number_string = angka.replace(/[^0-9]/g, "").toString(),
                    sisa = number_string.length % 3,
                    rupiah = number_string.substr(0, sisa),
                    ribuan = number_string.substr(sisa).match(/\d{3}/gi);

                if (ribuan) {
                    var separator = sisa ? "." : "";
                    rupiah += separator + ribuan.join(".");
                }
                return rupiah;
            }

            currencyInputs.forEach(input => {
                const update = () => {
                    let raw = input.value.replace(/[^0-9]/g, '');
                    if (raw) {
                        let cursorSource = input.selectionStart;
                        let oldLen = input.value.length;

                        input.value = formatRupiah(raw);

                        // Fix cursor position after formatting
                        let newLen = input.value.length;
                        input.setSelectionRange(cursorSource + (newLen - oldLen), cursorSource + (newLen - oldLen));
                    }
                };

                input.addEventListener('input', update);
                // Run on load for edit form
                if (input.value) update();
            });

            function checkFrozen() {
                if (!catSelect || !stockInput) return;
                const selectedOption = catSelect.options[catSelect.selectedIndex];
                const catName = selectedOption ? selectedOption.getAttribute('data-name') : '';

                if (catName === 'Frozen Food') {
                    stockInput.setAttribute('step', '1');
                    stockHint.classList.remove('hidden');
                } else {
                    stockInput.setAttribute('step', '0.01');
                    stockHint.classList.add('hidden');
                }
            }

            if (catSelect) {
                catSelect.addEventListener('change', checkFrozen);
                checkFrozen();
            }

            // AJAX Pagination Logic
            const listContainer = document.getElementById('product-list-container');

            async function loadProducts(url) {
                if (!listContainer) return;

                // Show loading state
                listContainer.style.opacity = '0.5';
                listContainer.style.pointerEvents = 'none';

                try {
                    const ajaxUrl = new URL(url, window.location.href);
                    ajaxUrl.searchParams.set('ajax', '1');
                    ajaxUrl.searchParams.set('_t', Date.now());

                    const response = await fetch(ajaxUrl);
                    if (!response.ok) throw new Error('Network response was not ok');

                    const html = await response.text();
                    listContainer.innerHTML = html;

                    // Update URL
                    window.history.pushState({}, '', url);

                    // Re-run initialization for new elements if needed
                    // (In this case, we just need to scroll to top of table)
                    listContainer.scrollIntoView({ behavior: 'smooth', block: 'start' });
                } catch (error) {
                    console.error('Fetch error:', error);
                    window.location.href = url; // Fallback to normal load
                } finally {
                    listContainer.style.opacity = '1';
                    listContainer.style.pointerEvents = 'auto';
                }
            }

            if (listContainer) {
                listContainer.addEventListener('click', function (e) {
                    const link = e.target.closest('a');
                    const h = link.getAttribute('href');
                    const isPagination = h && (h.includes('page=') || h.includes('limit='));
                    const isAction = h && (h.includes('action='));

                    if (link && link.href && isPagination && !isAction && !link.onclick) {
                        e.preventDefault();
                        loadProducts(link.href);
                    }
                });

                // Handle select change for limit
                listContainer.addEventListener('change', function (e) {
                    if (e.target.tagName === 'SELECT' && (e.target.onchange || '').toString().includes('window.location.href')) {
                        // The existing onchange is hardcoded as: onchange="window.location.href='?limit='+this.value+'&page=1...'"
                        // We need to override it or intercept it.
                        // Since it's inline onchange, it fires before this. 
                        // Let's replace the inline onchange logic with AJAX if possible, 
                        // or just intercept the triggered change.
                    }
                });
            }

            // Simple fix for the select onchange: 
            // We'll replace the inline onchange if it exists during AJAX payload load
            // or just rely on the fact that we can re-query the select.
        });
    </script>

    <script>
        function togglePartnerSelect() {
            const type = document.getElementById('product-type-select').value;
            const container = document.getElementById('partner-select-container');
            const labelBuy = document.getElementById('label-buy-price');
            
            if (type === 'consignment') {
                container.classList.remove('hidden');
                labelBuy.innerText = 'Harga Mitra (Modal)';
            } else {
                container.classList.add('hidden');
                labelBuy.innerText = 'Harga Beli (Modal)';
            }
        }

        // Live Profit Calculation
        const buyInput = document.getElementById('buy-price-input');
        const sellInput = document.getElementById('price-input');
        const profitDisplay = document.getElementById('profit-display');

        function calculateProfit() {
            let buy = buyInput.value.replace(/[^0-9]/g, '') || 0;
            let sell = sellInput.value.replace(/[^0-9]/g, '') || 0;
            let profit = parseInt(sell) - parseInt(buy);
            
            // Format currency
            let formatted = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 }).format(profit);
            
            profitDisplay.innerText = formatted;
            
            if (profit < 0) {
                profitDisplay.classList.remove('text-green-600', 'dark:text-green-400');
                profitDisplay.classList.add('text-red-500');
            } else {
                profitDisplay.classList.add('text-green-600', 'dark:text-green-400');
                profitDisplay.classList.remove('text-red-500');
            }
        }

        if (buyInput && sellInput) {
            buyInput.addEventListener('input', calculateProfit);
            sellInput.addEventListener('input', calculateProfit);
            // Initial call
            calculateProfit();
        }

        // Pending Deactivation State
        let pendingDeactivate = null;

        // Product Status Toggle Function (Intercepts deactivation for confirmation)
        function toggleProductStatus(productId, buttonElement) {
            if (!buttonElement || buttonElement.dataset.loading === '1') return;

            const currentStatus = buttonElement.getAttribute('data-status') || 'active';
            const productName = buttonElement.getAttribute('data-name') || 'Produk ini';

            if (currentStatus === 'active') {
                // Tampilkan modal konfirmasi sebelum menonaktifkan
                openDeactivateConfirmModal(productId, buttonElement, productName);
            } else {
                // Aktifkan langsung tanpa perlu konfirmasi
                sendToggleStatusRequest(productId, buttonElement);
            }
        }

        function openDeactivateConfirmModal(productId, buttonElement, productName) {
            pendingDeactivate = { productId, buttonElement };

            const nameEl = document.getElementById('deactivate-product-name');
            if (nameEl) nameEl.textContent = `"${productName}"`;

            const modal = document.getElementById('deactivate-modal');
            const backdrop = document.getElementById('deactivate-backdrop');
            const panel = document.getElementById('deactivate-panel');

            if (!modal) return;

            modal.classList.remove('hidden');
            document.body.classList.add('overflow-hidden');

            requestAnimationFrame(() => {
                requestAnimationFrame(() => {
                    if (backdrop) {
                        backdrop.classList.remove('opacity-0');
                        backdrop.classList.add('opacity-100');
                    }
                    if (panel) {
                        panel.classList.remove('opacity-0', 'scale-95', 'translate-y-3', 'sm:translate-y-0');
                        panel.classList.add('opacity-100', 'scale-100', 'translate-y-0');
                    }
                });
            });
        }

        function closeDeactivateModal() {
            const modal = document.getElementById('deactivate-modal');
            const backdrop = document.getElementById('deactivate-backdrop');
            const panel = document.getElementById('deactivate-panel');

            if (!modal || modal.classList.contains('hidden')) return;

            if (backdrop) {
                backdrop.classList.remove('opacity-100');
                backdrop.classList.add('opacity-0');
            }
            if (panel) {
                panel.classList.remove('opacity-100', 'scale-100');
                panel.classList.add('opacity-0', 'scale-95', 'translate-y-3', 'sm:translate-y-0');
            }

            setTimeout(() => {
                modal.classList.add('hidden');
                document.body.classList.remove('overflow-hidden');
                pendingDeactivate = null;
            }, 250);
        }

        // Close deactivate modal on Escape key
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeDeactivateModal();
            }
        });

        async function executeDeactivateProduct() {
            if (!pendingDeactivate) return;
            const { productId, buttonElement } = pendingDeactivate;

            const btn = document.getElementById('confirm-deactivate-btn');
            const spinner = document.getElementById('deactivate-spinner');
            const icon = document.getElementById('deactivate-btn-icon');
            const text = document.getElementById('deactivate-btn-text');

            if (btn) btn.disabled = true;
            if (spinner) spinner.classList.remove('hidden');
            if (icon) icon.classList.add('hidden');
            if (text) text.textContent = 'Menonaktifkan...';

            try {
                await sendToggleStatusRequest(productId, buttonElement);
            } finally {
                if (btn) btn.disabled = false;
                if (spinner) spinner.classList.add('hidden');
                if (icon) icon.classList.remove('hidden');
                if (text) text.textContent = 'Ya, Nonaktifkan';
                closeDeactivateModal();
            }
        }

        // Send AJAX Request for status toggle
        async function sendToggleStatusRequest(productId, buttonElement) {
            if (!buttonElement) return;

            const knob = buttonElement.querySelector('span[aria-hidden="true"]');
            const row = document.getElementById('product-row-' + productId);
            const label = buttonElement.parentElement.querySelector('.status-label');

            buttonElement.dataset.loading = '1';
            buttonElement.style.opacity = '0.6';
            buttonElement.style.cursor = 'wait';

            try {
                const formData = new FormData();
                formData.append('action', 'toggle_status');
                formData.append('id', productId);

                const targetUrl = window.location.pathname;
                const response = await fetch(targetUrl, {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': '<?= htmlspecialchars(csrf_token()) ?>' },
                    body: formData
                });

                if (!response.ok) throw new Error('HTTP error ' + response.status);

                const data = await response.json();

                if (data.success) {
                    const isNowActive = data.new_status === 'active';

                    // Update button state
                    buttonElement.setAttribute('data-status', data.new_status);
                    buttonElement.setAttribute('aria-checked', isNowActive ? 'true' : 'false');
                    buttonElement.title = 'Klik untuk ' + (isNowActive ? 'nonaktifkan' : 'aktifkan') + ' produk';

                    const actEl = document.getElementById('stat-active-count');
                    const inactEl = document.getElementById('stat-inactive-count');

                    if (isNowActive) {
                        buttonElement.classList.remove('bg-slate-300', 'dark:bg-slate-600');
                        buttonElement.classList.add('bg-emerald-500');
                        if (knob) {
                            knob.classList.remove('translate-x-0');
                            knob.classList.add('translate-x-5');
                        }
                        if (label) {
                            label.textContent = 'Aktif';
                            label.className = 'status-label text-xs font-semibold text-emerald-600 dark:text-emerald-400';
                        }
                        if (row) {
                            row.classList.remove('opacity-65', 'bg-slate-50/50', 'dark:bg-slate-900/30');
                        }
                        if (actEl) actEl.textContent = parseInt(actEl.textContent || '0') + 1;
                        if (inactEl) inactEl.textContent = Math.max(0, parseInt(inactEl.textContent || '0') - 1);
                    } else {
                        buttonElement.classList.remove('bg-emerald-500');
                        buttonElement.classList.add('bg-slate-300', 'dark:bg-slate-600');
                        if (knob) {
                            knob.classList.remove('translate-x-5');
                            knob.classList.add('translate-x-0');
                        }
                        if (label) {
                            label.textContent = 'Nonaktif';
                            label.className = 'status-label text-xs font-semibold text-slate-400 dark:text-slate-500';
                        }
                        if (row) {
                            row.classList.add('opacity-65', 'bg-slate-50/50', 'dark:bg-slate-900/30');
                        }
                        if (actEl) actEl.textContent = Math.max(0, parseInt(actEl.textContent || '0') - 1);
                        if (inactEl) inactEl.textContent = parseInt(inactEl.textContent || '0') + 1;
                    }

                    Toast.show({ type: 'success', title: 'Status produk diperbarui', message: String(data.message || 'Status produk berhasil diperbarui') });
                } else {
                    Toast.show({ type: 'error', title: 'Gagal mengubah status', message: String(data.message || 'Gagal mengubah status') });
                }
            } catch (err) {
                console.error('Error toggling status:', err);
                Toast.show({ type: 'error', title: 'Gagal mengubah status', message: 'Gagal mengubah status produk. Silakan coba lagi.' });
            } finally {
                buttonElement.dataset.loading = '0';
                buttonElement.style.opacity = '1';
                buttonElement.style.cursor = 'pointer';
            }
        }

    </script>
<script>
    // Premium Image Uploader with Client-Side Validation & Thumbnail Preview
    (function () {
        const root = document.getElementById('product-uploader-root');
        if (!root) return;

        const input = document.getElementById('product-image-input');
        const dropzone = document.getElementById('product-upload-dropzone');
        const emptyState = document.getElementById('product-upload-empty');
        const previewState = document.getElementById('product-upload-preview');
        const thumb = document.getElementById('product-upload-thumb');
        const badge = document.getElementById('product-upload-badge');
        const badgeText = document.getElementById('product-upload-badge-text');
        const filenameEl = document.getElementById('product-upload-filename');
        const metaEl = document.getElementById('product-upload-meta');
        const changeBtn = document.getElementById('product-upload-change-btn');
        const clearBtn = document.getElementById('product-upload-clear-btn');
        const clearLabel = document.getElementById('product-upload-clear-label');
        const errorBox = document.getElementById('product-upload-error');
        const errorText = document.getElementById('product-upload-error-text');

        const maxBytes = parseInt(root.dataset.maxBytes || '2097152', 10);
        const maxLabel = root.dataset.maxLabel || '2 MB';
        const existingUrl = root.dataset.existingUrl || '';
        const existingName = root.dataset.existingName || '';

        const allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        const allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        let currentObjectUrl = null;

        function formatBytes(bytes) {
            if (!bytes || bytes <= 0) return '0 B';
            if (bytes < 1024) return bytes + ' B';
            if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
            return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
        }

        function showError(msg) {
            if (!errorBox || !errorText) return;
            errorText.textContent = msg;
            errorBox.classList.remove('hidden');
        }

        function hideError() {
            if (!errorBox) return;
            errorBox.classList.add('hidden');
            if (errorText) errorText.textContent = '';
        }

        function revokeObjectUrl() {
            if (currentObjectUrl) {
                URL.revokeObjectURL(currentObjectUrl);
                currentObjectUrl = null;
            }
        }

        function setBadgeMode(mode) {
            if (!badge || !badgeText) return;
            if (mode === 'new') {
                badge.className = 'inline-flex items-center gap-1 rounded-full bg-blue-50 dark:bg-blue-900/30 border border-blue-200 dark:border-blue-800 px-2.5 py-0.5 text-[11px] font-semibold text-primary dark:text-blue-300';
                badge.innerHTML = '<span class="h-1.5 w-1.5 rounded-full bg-primary"></span><span id="product-upload-badge-text">Siap diunggah</span>';
            } else {
                badge.className = 'inline-flex items-center gap-1 rounded-full bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700 dark:text-emerald-300';
                badge.innerHTML = '<span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span><span id="product-upload-badge-text">Gambar saat ini</span>';
            }
        }

        function restoreDefaultState() {
            revokeObjectUrl();
            if (input) input.value = '';
            if (existingUrl) {
                thumb.src = existingUrl;
                filenameEl.textContent = existingName || 'gambar-produk';
                metaEl.textContent = 'Seret gambar baru ke area ini atau klik tombol di bawah untuk mengganti.';
                setBadgeMode('existing');
                clearBtn.classList.add('hidden');
                emptyState.classList.add('hidden');
                previewState.classList.remove('hidden');
                previewState.classList.add('flex');
            } else {
                thumb.removeAttribute('src');
                filenameEl.textContent = '';
                clearBtn.classList.add('hidden');
                previewState.classList.add('hidden');
                previewState.classList.remove('flex');
                emptyState.classList.remove('hidden');
                emptyState.classList.add('flex');
            }
        }

        function validateFile(file) {
            if (!file) return 'File tidak ditemukan.';
            const ext = (file.name.split('.').pop() || '').toLowerCase();
            if (!allowedExts.includes(ext)) {
                return 'Format file "' + (ext ? '.' + ext : 'tidak dikenal') + '" tidak didukung. Gunakan JPG, PNG, WEBP, atau GIF.';
            }
            if (file.type && !allowedMimes.includes(file.type.toLowerCase())) {
                return 'Tipe file "' + file.type + '" bukan gambar yang didukung. Gunakan JPG, PNG, WEBP, atau GIF.';
            }
            if (file.size <= 0) {
                return 'File gambar kosong atau tidak dapat dibaca.';
            }
            if (file.size > maxBytes) {
                return 'Ukuran gambar (' + formatBytes(file.size) + ') melebihi batas maksimal ' + maxLabel + '.';
            }
            return '';
        }

        function showFilePreview(file) {
            revokeObjectUrl();
            currentObjectUrl = URL.createObjectURL(file);

            const probe = new Image();
            probe.onload = function () {
                thumb.src = currentObjectUrl;
                filenameEl.textContent = file.name;
                metaEl.textContent = formatBytes(file.size) + ' • ' + probe.naturalWidth + ' × ' + probe.naturalHeight + ' px';
                setBadgeMode('new');
                if (clearLabel) {
                    clearLabel.textContent = existingUrl ? 'Kembalikan Gambar Lama' : 'Hapus Pilihan';
                }
                clearBtn.classList.remove('hidden');
                emptyState.classList.add('hidden');
                emptyState.classList.remove('flex');
                previewState.classList.remove('hidden');
                previewState.classList.add('flex');
            };
            probe.onerror = function () {
                revokeObjectUrl();
                if (input) input.value = '';
                showError('File tidak dapat dibaca sebagai gambar. Pastikan file gambar JPG, PNG, WEBP, atau GIF tidak rusak.');
            };
            probe.src = currentObjectUrl;
        }

        function handleFiles(files) {
            if (!files || !files.length) return;
            const file = files[0];
            const err = validateFile(file);
            if (err) {
                showError(err);
                if (input) input.value = '';
                return;
            }
            hideError();

            // Pastikan input.files selalu terisi saat drag & drop
            if (typeof DataTransfer !== 'undefined') {
                const dt = new DataTransfer();
                dt.items.add(file);
                input.files = dt.files;
            }
            showFilePreview(file);
        }

        // Open picker
        dropzone.addEventListener('click', function (e) {
            if (e.target.closest('#product-upload-clear-btn') || e.target.closest('#product-upload-change-btn')) return;
            input.click();
        });
        dropzone.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                input.click();
            }
        });
        if (changeBtn) {
            changeBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                input.click();
            });
        }
        if (clearBtn) {
            clearBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                hideError();
                restoreDefaultState();
            });
        }

        input.addEventListener('change', function () {
            if (input.files && input.files.length > 0) {
                handleFiles(input.files);
            }
        });

        // Drag & Drop Events
        ['dragenter', 'dragover'].forEach(function (evtName) {
            dropzone.addEventListener(evtName, function (e) {
                e.preventDefault();
                e.stopPropagation();
                dropzone.classList.add('lb-dropzone-active');
            });
        });
        ['dragleave', 'drop'].forEach(function (evtName) {
            dropzone.addEventListener(evtName, function (e) {
                e.preventDefault();
                e.stopPropagation();
                dropzone.classList.remove('lb-dropzone-active');
            });
        });
        dropzone.addEventListener('drop', function (e) {
            const dt = e.dataTransfer;
            if (dt && dt.files && dt.files.length > 0) {
                handleFiles(dt.files);
            }
        });

        // Read natural dimensions of existing image on Edit
        if (existingUrl && thumb.complete && thumb.naturalWidth > 0) {
            metaEl.textContent = 'Resolusi ' + thumb.naturalWidth + ' × ' + thumb.naturalHeight + ' px • Klik atau seret gambar baru untuk mengganti.';
        } else if (existingUrl) {
            thumb.addEventListener('load', function onExistingLoad() {
                if (currentObjectUrl) return;
                if (thumb.naturalWidth > 0) {
                    metaEl.textContent = 'Resolusi ' + thumb.naturalWidth + ' × ' + thumb.naturalHeight + ' px • Klik atau seret gambar baru untuk mengganti.';
                }
            }, { once: true });
        }

        window.addEventListener('beforeunload', revokeObjectUrl);
    })();

    // Hapus lewat POST (form tersembunyi + token CSRF); konfirmasi lewat confirmDialog (assets/admin/toast.js).
    function confirmDeletePost(id) {
        confirmDialog({
            title: 'Hapus produk ini?',
            message: 'Data dihapus permanen. Tindakan ini tidak bisa dibatalkan.',
            confirmLabel: 'Hapus produk',
            tone: 'danger'
        }).then(function (ok) {
            if (ok) document.getElementById('delete-form-' + id).submit();
        });
    }
</script>
</body>
</html>
