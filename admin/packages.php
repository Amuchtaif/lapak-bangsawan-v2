<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require_once ROOT_PATH . "helpers/short_code.php";
require_once ROOT_PATH . "helpers/image_upload.php";
require(ROOT_PATH . "includes/admin/notification_logic.php");

// Preserve filters
$preservable_keys = ['search', 'status', 'page'];
$filter_params = [];
foreach ($preservable_keys as $key) {
    if (isset($_GET[$key]) && $_GET[$key] !== '') {
        $filter_params[$key] = $_GET[$key];
    }
}
$query_string = !empty($filter_params) ? http_build_query($filter_params) : '';
$filtered_redirect = "packages.php" . ($query_string ? '?' . $query_string : '');

// Delete package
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
    // Since foreign key has ON DELETE CASCADE, deleting a package from products
    // will automatically delete its components mapping in package_items!
    if ($conn->query("DELETE FROM products WHERE id=$id AND is_package=1")) {
        log_activity("DELETE_PACKAGE", "Menghapus produk paket ID #$id");
        $_SESSION['status_msg'] = "Produk paket berhasil dihapus.";
        $_SESSION['status_type'] = "success";
    } else {
        $_SESSION['status_msg'] = "Gagal menghapus produk paket.";
        $_SESSION['status_type'] = "error";
    }
    header("Location: packages.php");
    exit();
}

$error = '';
$success = '';
$form_data = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];

// CSRF: tolak POST tanpa token yang valid (tanpa memproses data).
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !csrf_valid(csrf_request_token())) {
    $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
    $_SESSION['status_type'] = "error";
    header("Location: packages.php");
    exit();
}

// Handle POST request
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (isset($_POST['add_package']) || isset($_POST['update_package'])) {
        $name = mysqli_real_escape_string($conn, $_POST['name']);
        $slug = mysqli_real_escape_string($conn, strtolower(str_replace(' ', '-', $name)));
        $category_id = intval($_POST['category_id']);
        $price = floatval(preg_replace('/[^0-9]/', '', $_POST['price']));
        $buy_price = floatval(preg_replace('/[^0-9]/', '', $_POST['buy_price']));
        $unit = mysqli_real_escape_string($conn, $_POST['unit'] ?? 'paket');
        $description = mysqli_real_escape_string($conn, $_POST['description']);
        $status = mysqli_real_escape_string($conn, $_POST['status'] ?? 'active');
        $is_package = 1;
        $stock = 0.00; // Physical stock in products is set to 0.00, calculation is dynamic
        
        $image_path = '';
        if (isset($_FILES['image'])) {
            $uploaded_path = lb_save_uploaded_image($_FILES['image'], ROOT_PATH . 'assets/uploads/products/', $error);
            if ($uploaded_path !== null) {
                $image_path = mysqli_real_escape_string($conn, $uploaded_path);
            }
        }

        // Component products
        $components = $_POST['component_id'] ?? [];
        $quantities = $_POST['component_qty'] ?? [];

        if ($error !== '') {
            // Validasi gambar gagal: tidak menyimpan; tampilkan pesan error di form.
        } elseif (empty($components)) {
            $error = "Produk paket harus memiliki setidaknya satu produk komponen.";
        } else {
            $conn->begin_transaction();
            try {
                if (isset($_POST['add_package'])) {
                    // Kode otomatis: P + yymmdd + 3 digit urutan (maks. 10 karakter, unik)
                    $short_code = generate_short_code($conn, 'P');
                    $sql = "INSERT INTO products (category_id, short_code, name, slug, description, price, buy_price, stock, unit, image, is_package, status, weight) VALUES ($category_id, '$short_code', '$name', '$slug', '$description', $price, $buy_price, $stock, '$unit', '$image_path', $is_package, '$status', 1000)";
                    if (!$conn->query($sql)) {
                        throw new Exception("Gagal menambahkan produk paket: " . $conn->error);
                    }
                    $package_id = $conn->insert_id;
                    log_activity("ADD_PACKAGE", "Menambahkan produk paket baru: $name");
                } else {
                    $package_id = intval($_POST['id']);
                    $sql = "UPDATE products SET category_id=$category_id, name='$name', slug='$slug', description='$description', price=$price, buy_price=$buy_price, unit='$unit', status='$status'";
                    if ($image_path) {
                        $sql .= ", image='$image_path'";
                    }
                    $sql .= " WHERE id=$package_id AND is_package=1";
                    if (!$conn->query($sql)) {
                        throw new Exception("Gagal memperbarui produk paket: " . $conn->error);
                    }
                    // Delete old items mapping
                    $conn->query("DELETE FROM package_items WHERE package_id=$package_id");
                    log_activity("UPDATE_PACKAGE", "Memperbarui produk paket: $name (ID: $package_id)");
                }

                // Insert component products
                $stmt = $conn->prepare("INSERT INTO package_items (package_id, product_id, quantity) VALUES (?, ?, ?)");
                foreach ($components as $index => $prod_id) {
                    $prod_id = intval($prod_id);
                    $qty = floatval($quantities[$index]);
                    if ($prod_id <= 0 || $qty <= 0) continue;
                    $stmt->bind_param("iid", $package_id, $prod_id, $qty);
                    if (!$stmt->execute()) {
                        throw new Exception("Gagal menyimpan komponen paket: " . $stmt->error);
                    }
                }

                $conn->commit();
                $_SESSION['status_msg'] = isset($_POST['add_package']) ? "Produk paket berhasil ditambahkan." : "Produk paket berhasil diperbarui.";
                $_SESSION['status_type'] = "success";
                header("Location: packages.php");
                exit();
            } catch (Exception $e) {
                $conn->rollback();
                error_log('[packages] ' . $e->getMessage());
                $error = "Produk paket belum tersimpan. Tidak ada perubahan yang disimpan, coba lagi.";
            }
        }
    }
}

// Fetch Categories
$cat_res = $conn->query("SELECT * FROM categories ORDER BY name ASC");
$categories = [];
while ($c = mysqli_fetch_assoc($cat_res)) {
    $categories[] = $c;
}

// Fetch Component Standard Products
$prod_res = $conn->query("SELECT id, name, price, buy_price, unit, stock, short_code FROM products WHERE is_package = 0 AND status = 'active' ORDER BY name ASC");
$standard_products = [];
while ($p = mysqli_fetch_assoc($prod_res)) {
    $standard_products[] = $p;
}

// Pagination
$limit = 10;
$page = isset($_GET['page']) ? intval($_GET['page']) : 1;
if ($page < 1) $page = 1;
$offset = ($page - 1) * $limit;

// Filter Logic
$where_clauses = ["products.is_package = 1"];
if (isset($_GET['status']) && !empty($_GET['status'])) {
    $status_filter = mysqli_real_escape_string($conn, $_GET['status']);
    $where_clauses[] = "products.status = '$status_filter'";
}
if (isset($_GET['search']) && !empty($_GET['search'])) {
    $search_filter = mysqli_real_escape_string($conn, $_GET['search']);
    $where_clauses[] = "(products.name LIKE '%$search_filter%' OR products.description LIKE '%$search_filter%')";
}
$where = "WHERE " . implode(" AND ", $where_clauses);

// Count Total Packages
$count_query = "SELECT COUNT(*) as total FROM products $where";
$total_result = $conn->query($count_query);
$total_rows = $total_result->fetch_assoc()['total'];
$total_pages = ceil($total_rows / $limit);

// Fetch Packages Data
$q = "SELECT products.*, categories.name as category_name 
      FROM products 
      LEFT JOIN categories ON products.category_id = categories.id 
      $where 
      ORDER BY products.id DESC 
      LIMIT $limit OFFSET $offset";
$packages_res = $conn->query($q);
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Manajemen Produk Paket - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
    <script id="tailwind-config">
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#1d4ed8",
                        "background-light": "#f5f6f8",
                        "background-dark": "#101622",
                        "surface-light": "#ffffff",
                        "surface-dark": "#1e293b",
                    },
                    fontFamily: {
                        "display": ["Plus Jakarta Sans", "sans-serif"],
                        "mono": ["JetBrains Mono", "monospace"]
                    },
                    borderRadius: { "DEFAULT": "0.25rem", "lg": "0.5rem", "xl": "0.75rem", "2xl": "1rem", "full": "9999px" },
                },
            },
        }
    </script>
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
        <?php $page_title = "Produk Paket";
        include ROOT_PATH . "includes/admin/header.php"; ?>
        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8 scroll-smooth">
            <div class="max-w-full mx-auto flex flex-col gap-6">

                <!-- Alert Messages -->
                <?php if ($error !== ''): ?>
                    <div role="alert" class="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-800 dark:bg-red-950/40 dark:text-red-200">
                        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>




                <!-- Form View (Add/Edit) -->
                <?php if (isset($_GET['action']) && ($_GET['action'] == 'add' || $_GET['action'] == 'edit')):
                    $edit_row = null;
                    $edit_items = [];
                    if ($_GET['action'] == 'edit' && isset($_GET['id'])) {
                        $eid = intval($_GET['id']);
                        $edit_res = $conn->query("SELECT * FROM products WHERE id=$eid AND is_package=1");
                        if ($edit_res && $edit_res->num_rows > 0) {
                            $edit_row = $edit_res->fetch_assoc();
                            $edit_items = AppHelper::getPackageItems($conn, $eid);
                        }
                    }
                    ?>
                    <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 p-6">
                        <h2 class="text-xl font-bold text-slate-900 dark:text-white mb-6">
                            <?php echo isset($edit_row) ? 'Ubah Produk Paket' : 'Tambah Produk Paket Baru'; ?>
                        </h2>
                        <form method="POST" enctype="multipart/form-data" class="flex flex-col gap-6" onsubmit="return validateForm();">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                            <?php if (isset($edit_row)): ?>
                                <input type="hidden" name="id" value="<?php echo $edit_row['id']; ?>">
                                <input type="hidden" name="update_package" value="1">
                            <?php else: ?>
                                <input type="hidden" name="add_package" value="1">
                            <?php endif; ?>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Nama Paket</label>
                                    <input type="text" name="name" required value="<?php echo htmlspecialchars((string) ($form_data['name'] ?? ($edit_row['name'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Kategori</label>
                                    <select name="category_id" required
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                        <option value="">Pilih Kategori</option>
                                        <?php foreach ($categories as $cat): ?>
                                            <option value="<?php echo $cat['id']; ?>"
                                                <?php 
                                                if (isset($edit_row) && $edit_row['category_id'] == $cat['id']) {
                                                    echo 'selected';
                                                } elseif (!isset($edit_row) && $cat['slug'] == 'paket-promo') {
                                                    echo 'selected'; // Default select Paket Promo
                                                }
                                                ?>>
                                                <?php echo htmlspecialchars($cat['name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Harga Jual Paket (Rp)</label>
                                    <input type="text" name="price" id="price-input" required
                                        value="<?php echo isset($edit_row['price']) ? number_format($edit_row['price'], 0, ',', '.') : ''; ?>"
                                        class="currency-input w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary font-bold">
                                </div>
                                <div>
                                    <div class="flex justify-between items-center mb-2">
                                        <label class="block text-sm font-medium text-slate-700 dark:text-slate-300">Harga Beli / Modal Paket (Rp)</label>
                                        <button type="button" onclick="autoCalcModal()" class="text-xs text-primary hover:underline font-bold flex items-center gap-1">
                                            <span class="material-icons-round text-xs">calculate</span> Hitung Otomatis
                                        </button>
                                    </div>
                                    <input type="text" name="buy_price" id="buy-price-input" required
                                        value="<?php echo isset($edit_row['buy_price']) ? number_format($edit_row['buy_price'], 0, ',', '.') : ''; ?>"
                                        class="currency-input w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary font-bold">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Unit Jual</label>
                                    <select name="unit" required
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                        <option value="paket" <?php echo (isset($edit_row) && $edit_row['unit'] == 'paket') || !isset($edit_row) ? 'selected' : ''; ?>>paket</option>
                                        <option value="pcs" <?php echo (isset($edit_row) && $edit_row['unit'] == 'pcs') ? 'selected' : ''; ?>>pcs</option>
                                        <option value="box" <?php echo (isset($edit_row) && $edit_row['unit'] == 'box') ? 'selected' : ''; ?>>box</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Status Aktif</label>
                                    <select name="status" required
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                        <option value="active" <?php echo (isset($edit_row) && $edit_row['status'] == 'active') || !isset($edit_row) ? 'selected' : ''; ?>>Aktif (Muncul di Toko)</option>
                                        <option value="inactive" <?php echo (isset($edit_row) && $edit_row['status'] == 'inactive') ? 'selected' : ''; ?>>Tidak Aktif (Disembunyikan)</option>
                                    </select>
                                </div>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Deskripsi Paket</label>
                                <textarea name="description" rows="3"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary"><?php echo htmlspecialchars((string) ($form_data['description'] ?? ($edit_row['description'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>

                            <?php
                            $max_upload_bytes = lb_max_image_upload_bytes();
                            $max_upload_mb = lb_format_upload_mb($max_upload_bytes);
                            $existing_image = trim((string) ($edit_row['image'] ?? ''));
                            $existing_image_ext = strtolower(pathinfo($existing_image, PATHINFO_EXTENSION));
                            $existing_is_valid_image = $existing_image !== '' && in_array($existing_image_ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true);
                            $existing_image_url = $existing_is_valid_image ? '../' . ltrim($existing_image, '/') : '';
                            $existing_image_name = $existing_image !== '' ? basename($existing_image) : '';
                            ?>
                            <div id="package-uploader-root"
                                data-max-bytes="<?= (int) $max_upload_bytes ?>"
                                data-max-label="<?= htmlspecialchars($max_upload_mb, ENT_QUOTES, 'UTF-8') ?> MB"
                                data-existing-url="<?= htmlspecialchars($existing_image_url, ENT_QUOTES, 'UTF-8') ?>"
                                data-existing-name="<?= htmlspecialchars($existing_image_name, ENT_QUOTES, 'UTF-8') ?>"
                                data-existing-invalid="<?= ($existing_image !== '' && !$existing_is_valid_image) ? '1' : '0' ?>">
                                <div class="flex items-center justify-between gap-2 mb-2">
                                    <label for="package-image-input" class="block text-sm font-semibold text-slate-700 dark:text-slate-200">
                                        Gambar Paket
                                    </label>
                                    <span class="inline-flex items-center gap-1 rounded-full bg-primary/10 px-2.5 py-0.5 text-[11px] font-semibold text-primary">
                                        <span class="material-icons-round text-[13px]">verified_user</span>
                                        Khusus Gambar
                                    </span>
                                </div>

                                <input type="file" id="package-image-input" name="image"
                                    accept="image/jpeg,image/png,image/webp,image/gif,.jpg,.jpeg,.png,.webp,.gif"
                                    class="sr-only">

                                <!-- Premium Dropzone -->
                                <div id="package-upload-dropzone" role="button" tabindex="0"
                                    aria-label="Unggah gambar paket. Klik atau seret file gambar ke area ini."
                                    class="group relative rounded-2xl border-2 border-dashed border-slate-300 dark:border-slate-700 bg-gradient-to-br from-slate-50 via-white to-blue-50/40 dark:from-slate-800/80 dark:via-slate-900/60 dark:to-blue-950/20 p-5 md:p-6 transition-all duration-200 cursor-pointer hover:border-primary/70 hover:shadow-md hover:shadow-primary/5 focus:outline-none focus:ring-4 focus:ring-primary/15 focus:border-primary">

                                    <!-- Empty State -->
                                    <div id="package-upload-empty" class="<?= $existing_is_valid_image ? 'hidden' : 'flex' ?> flex-col sm:flex-row items-center gap-4 text-center sm:text-left">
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
                                    <div id="package-upload-preview" class="<?= $existing_is_valid_image ? 'flex' : 'hidden' ?> flex-col sm:flex-row items-center gap-4">
                                        <div class="relative shrink-0 h-28 w-28 sm:h-32 sm:w-32 rounded-xl overflow-hidden lb-checkerboard border border-slate-200 dark:border-slate-700 shadow-sm">
                                            <img id="package-upload-thumb"
                                                src="<?= htmlspecialchars($existing_image_url, ENT_QUOTES, 'UTF-8') ?>"
                                                alt="Preview gambar paket"
                                                class="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105">
                                            <div class="absolute inset-0 bg-slate-900/0 group-hover:bg-slate-900/25 transition-colors flex items-center justify-center">
                                                <span class="material-icons-round text-white opacity-0 group-hover:opacity-100 transition-opacity drop-shadow text-2xl">photo_camera</span>
                                            </div>
                                        </div>
                                        <div class="flex-1 min-w-0 w-full text-center sm:text-left">
                                            <div class="flex flex-wrap items-center justify-center sm:justify-start gap-2 mb-1.5">
                                                <span id="package-upload-badge"
                                                    class="inline-flex items-center gap-1 rounded-full bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700 dark:text-emerald-300">
                                                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                                    <span id="package-upload-badge-text">Gambar saat ini</span>
                                                </span>
                                            </div>
                                            <p id="package-upload-filename" class="text-sm font-semibold text-slate-800 dark:text-slate-100 truncate">
                                                <?= htmlspecialchars($existing_image_name, ENT_QUOTES, 'UTF-8') ?>
                                            </p>
                                            <p id="package-upload-meta" class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">
                                                Seret gambar baru ke area ini atau klik tombol di bawah untuk mengganti.
                                            </p>
                                            <div class="mt-3 flex flex-wrap items-center justify-center sm:justify-start gap-2">
                                                <button type="button" id="package-upload-change-btn"
                                                    class="inline-flex items-center gap-1.5 rounded-lg bg-primary/10 hover:bg-primary/20 text-primary px-3 py-1.5 text-xs font-semibold transition-colors">
                                                    <span class="material-icons-round text-[15px]">swap_horiz</span>
                                                    Ganti Gambar
                                                </button>
                                                <button type="button" id="package-upload-clear-btn"
                                                    class="hidden inline-flex items-center gap-1.5 rounded-lg bg-slate-100 hover:bg-red-50 hover:text-red-600 dark:bg-slate-800 dark:hover:bg-red-900/30 dark:hover:text-red-300 text-slate-600 dark:text-slate-300 px-3 py-1.5 text-xs font-semibold transition-colors">
                                                    <span class="material-icons-round text-[15px]">close</span>
                                                    <span id="package-upload-clear-label">Hapus Pilihan</span>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Inline Validation Error -->
                                <div id="package-upload-error" role="alert"
                                    class="hidden mt-2.5 flex items-start gap-2 rounded-xl border border-red-200 dark:border-red-800/70 bg-red-50 dark:bg-red-950/40 px-3.5 py-2.5 text-xs font-medium text-red-700 dark:text-red-300">
                                    <span class="material-icons-round text-base shrink-0 mt-0.5">error_outline</span>
                                    <span id="package-upload-error-text"></span>
                                </div>

                                <?php if ($existing_image !== '' && !$existing_is_valid_image): ?>
                                    <div id="package-upload-legacy-warn"
                                        class="mt-2.5 flex items-start gap-2 rounded-xl border border-amber-200 dark:border-amber-800/70 bg-amber-50 dark:bg-amber-950/40 px-3.5 py-2.5 text-xs font-medium text-amber-800 dark:text-amber-200">
                                        <span class="material-icons-round text-base shrink-0 mt-0.5">warning_amber</span>
                                        <span>
                                            File paket lama (<code class="font-mono font-semibold"><?= htmlspecialchars($existing_image_name, ENT_QUOTES, 'UTF-8') ?></code>) bukan format gambar yang didukung. Silakan unggah ulang gambar JPG, PNG, WEBP, atau GIF.
                                        </span>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <!-- Component Products Section -->
                            <div class="border-t border-slate-200 dark:border-slate-800 pt-6">
                                <div class="flex justify-between items-center mb-4">
                                    <h3 class="text-md font-bold text-slate-900 dark:text-white">Isi Komponen Paket</h3>
                                    <button type="button" onclick="addComponentRow()"
                                        class="px-4 py-2 bg-primary/10 text-primary hover:bg-primary hover:text-white rounded-lg text-xs font-bold transition-all flex items-center gap-1">
                                        <span class="material-icons-round text-sm">add</span> Tambah Komponen
                                    </button>
                                </div>

                                <div class="overflow-x-auto">
                                    <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                                        <thead class="bg-slate-50 dark:bg-slate-800/50 text-xs font-bold uppercase text-slate-500">
                                            <tr>
                                                <th class="px-4 py-3">Produk Komponen</th>
                                                <th class="px-4 py-3 w-40 text-center">Jumlah / Berat</th>
                                                <th class="px-4 py-3 w-20 text-center">Aksi</th>
                                            </tr>
                                        </thead>
                                        <tbody id="components-container" class="divide-y divide-slate-100 dark:divide-slate-800">
                                            <!-- Dynamic component rows go here -->
                                        </tbody>
                                    </table>
                                </div>
                                <div id="empty-components-warn" class="text-center py-6 text-sm text-slate-400 hidden">
                                    Belum ada komponen produk ditambahkan. Klik "Tambah Komponen".
                                </div>
                            </div>

                            <div class="flex gap-4 pt-4 border-t border-slate-100 dark:border-slate-800">
                                <button type="submit"
                                    class="bg-primary text-white px-6 py-2.5 rounded-lg hover:bg-blue-600 transition-colors font-medium">Simpan Paket</button>
                                <a href="<?php echo $filtered_redirect; ?>"
                                    class="bg-slate-100 text-slate-700 px-6 py-2.5 rounded-lg hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-300 transition-colors font-medium">Batal</a>
                            </div>
                        </form>
                    </div>

                <!-- Index View (List Packages) -->
                <?php else: ?>
                    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mt-2">
                        <div>
                            <h2 class="text-2xl font-bold tracking-tight text-slate-900 dark:text-white">Manajemen Produk Paket</h2>
                            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Kelola paket promo dan bundel produk toko Anda.</p>
                        </div>
                        <a href="?action=add<?php echo $query_string ? '&' . $query_string : ''; ?>"
                            class="flex items-center justify-center gap-2 rounded-lg bg-primary px-4 py-2.5 text-sm font-medium text-white transition-colors hover:bg-blue-600 shadow-sm shadow-blue-500/30">
                            <span class="material-icons-round text-sm">add</span>
                            <span>Tambah Produk Paket</span>
                        </a>
                    </div>

                    <!-- Filter Bar -->
                    <div class="bg-surface-light dark:bg-surface-dark p-4 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm">
                        <form action="" method="GET" class="flex flex-col md:flex-row gap-4">
                            <div class="flex-1 grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <!-- Search Input -->
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1 ml-1">Cari Paket</label>
                                    <input type="text" name="search" placeholder="Nama paket atau deskripsi..."
                                        value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-4 py-2 text-sm focus:ring-primary focus:border-primary">
                                </div>

                                <!-- Status Filter -->
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1 ml-1">Status Keaktifan</label>
                                    <select name="status" onchange="this.form.submit()"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-4 py-2 text-sm focus:ring-primary focus:border-primary text-slate-700 dark:text-slate-300">
                                        <option value="">Semua Status</option>
                                        <option value="active" <?php echo (isset($_GET['status']) && $_GET['status'] == 'active') ? 'selected' : ''; ?>>Aktif</option>
                                        <option value="inactive" <?php echo (isset($_GET['status']) && $_GET['status'] == 'inactive') ? 'selected' : ''; ?>>Tidak Aktif</option>
                                    </select>
                                </div>
                            </div>
                            <div class="flex items-end gap-2">
                                <button type="submit"
                                    class="bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 px-6 py-2 rounded-lg text-sm font-medium transition-colors">
                                    Filter
                                </button>
                                <?php if (!empty($filter_params)): ?>
                                    <a href="packages.php"
                                        class="bg-red-50 hover:bg-red-100 text-red-600 px-4 py-2 rounded-lg text-sm font-medium transition-colors">
                                        Reset
                                    </a>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>

                    <!-- Table List -->
                    <div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                                <thead class="bg-slate-50 dark:bg-slate-800/50 text-xs uppercase font-semibold text-slate-500">
                                    <tr>
                                        <th class="px-6 py-4 w-12 text-center">No</th>
                                        <th class="px-6 py-4">Nama Paket</th>
                                        <th class="px-6 py-4">Kategori</th>
                                        <th class="px-6 py-4">Isi Komponen Paket</th>
                                        <th class="px-6 py-4 text-right">Harga Jual</th>
                                        <th class="px-6 py-4 text-center">Stok (Dinamis)</th>
                                        <th class="px-6 py-4 text-center">Status</th>
                                        <th class="px-6 py-4 text-center w-28">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                    <?php 
                                    $no = $offset + 1;
                                    if ($packages_res && $packages_res->num_rows > 0):
                                        while ($row = $packages_res->fetch_assoc()):
                                            $dyn_stock = AppHelper::getPackageStock($conn, $row['id']);
                                            $items = AppHelper::getPackageItems($conn, $row['id']);
                                            ?>
                                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors">
                                                <td class="px-6 py-4 text-center font-medium"><?php echo $no++; ?></td>
                                                <td class="px-6 py-4">
                                                    <div class="flex items-center gap-3">
                                                        <div class="w-10 h-10 rounded-lg bg-slate-100 dark:bg-slate-700 shrink-0 overflow-hidden border border-slate-200 dark:border-slate-800">
                                                            <?php
                                                            $row_img = trim((string) ($row['image'] ?? ''));
                                                            $row_img_ext = strtolower(pathinfo($row_img, PATHINFO_EXTENSION));
                                                            if ($row_img !== '' && in_array($row_img_ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)):
                                                            ?>
                                                                <img class="w-full h-full object-cover" src="../<?php echo htmlspecialchars($row_img, ENT_QUOTES, 'UTF-8'); ?>" alt="">
                                                            <?php else: ?>
                                                                <span class="material-icons-round text-slate-400 text-lg w-full h-full flex items-center justify-center">image</span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div>
                                                            <div class="font-medium text-slate-900 dark:text-white"><?php echo htmlspecialchars($row['name']); ?></div>
                                                            <div class="text-xs text-slate-400"><?php echo htmlspecialchars($row['short_code']); ?></div>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td class="px-6 py-4"><?php echo htmlspecialchars($row['category_name']); ?></td>
                                                <td class="px-6 py-4">
                                                    <ul class="list-disc pl-4 space-y-0.5 text-xs text-slate-500 dark:text-slate-400">
                                                        <?php foreach ($items as $item): ?>
                                                            <li>
                                                                <strong><?php echo htmlspecialchars($item['name']); ?></strong>
                                                                (<?php echo floatval($item['quantity']) . ' ' . $item['unit']; ?>)
                                                            </li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                </td>
                                                <td class="px-6 py-4 text-right font-bold text-slate-900 dark:text-white">
                                                    Rp <?php echo number_format($row['price'], 0, ',', '.'); ?>
                                                    <div class="text-[10px] font-normal text-slate-400">Modal: Rp <?php echo number_format($row['buy_price'], 0, ',', '.'); ?></div>
                                                </td>
                                                <td class="px-6 py-4 text-center font-semibold">
                                                    <span class="<?php echo $dyn_stock > 0 ? 'text-green-600 dark:text-green-400' : 'text-red-500'; ?>">
                                                        <?php echo $dyn_stock; ?> <?php echo htmlspecialchars($row['unit']); ?>
                                                    </span>
                                                </td>
                                                <td class="px-6 py-4 text-center">
                                                    <span class="inline-flex px-2.5 py-1 rounded-full text-xs font-bold <?php echo $row['status'] == 'active' ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-800'; ?>">
                                                        <?php echo $row['status'] == 'active' ? 'Aktif' : 'Nonaktif'; ?>
                                                    </span>
                                                </td>
                                                <td class="px-6 py-4 text-center">
                                                    <div class="flex justify-center gap-2">
                                                        <a href="?action=edit&id=<?php echo $row['id']; ?><?php echo $query_string ? '&' . $query_string : ''; ?>"
                                                            class="p-1 text-slate-400 hover:text-primary transition-colors" title="Ubah">
                                                            <span class="material-icons-round text-lg">edit</span>
                                                        </a>
                                                        <form method="POST" class="inline" onsubmit="return confirmPackageDelete(event, this);">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                                            <input type="hidden" name="delete_id" value="<?php echo $row['id']; ?>">
                                                            <button type="submit" class="p-1 text-slate-400 hover:text-red-500 transition-colors" title="Hapus">
                                                                <span class="material-icons-round text-lg">delete</span>
                                                            </button>
                                                        </form>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="8" class="px-6 py-10 text-center text-slate-500 dark:text-slate-400">
                                                <span class="material-icons-round text-4xl text-slate-300 mb-2">inventory_2</span>
                                                <p>Belum ada produk paket terdaftar.</p>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Pagination Navigation -->
                        <?php if ($total_pages > 1): ?>
                            <div class="px-6 py-4 border-t border-slate-200 dark:border-slate-800 flex justify-between items-center">
                                <span class="text-xs text-slate-500">Halaman <?php echo $page; ?> dari <?php echo $total_pages; ?></span>
                                <div class="flex gap-1">
                                    <?php if ($page > 1): ?>
                                        <a href="?page=<?php echo $page-1; ?><?php echo $query_string ? '&' . $query_string : ''; ?>"
                                            class="p-2 border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 rounded text-slate-500 hover:bg-slate-50">&laquo;</a>
                                    <?php endif; ?>
                                    <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                        <a href="?page=<?php echo $i; ?><?php echo $query_string ? '&' . $query_string : ''; ?>"
                                            class="px-3 py-2 border rounded <?php echo $i == $page ? 'bg-primary text-white border-primary' : 'border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50'; ?>"><?php echo $i; ?></a>
                                    <?php endfor; ?>
                                    <?php if ($page < $total_pages): ?>
                                        <a href="?page=<?php echo $page+1; ?><?php echo $query_string ? '&' . $query_string : ''; ?>"
                                            class="p-2 border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 rounded text-slate-500 hover:bg-slate-50">&raquo;</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

            </div>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </div>
    </main>

    <!-- Component Row Template -->
    <template id="component-row-template">
        <tr class="component-row">
            <td class="px-4 py-3 align-middle">
                <select name="component_id[]" required onchange="calculateDefaultModal()"
                    class="component-select w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary text-sm">
                    <option value="" data-buy-price="0">-- Pilih Produk Komponen --</option>
                    <?php foreach ($standard_products as $sp): ?>
                        <option value="<?php echo $sp['id']; ?>" data-buy-price="<?php echo $sp['buy_price']; ?>" data-unit="<?php echo htmlspecialchars($sp['unit']); ?>">
                            <?php echo htmlspecialchars($sp['name']); ?> (Harga Modal: Rp <?php echo number_format($sp['buy_price'], 0, ',', '.'); ?>/<?php echo $sp['unit']; ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </td>
            <td class="px-4 py-3 align-middle text-center">
                <div class="inline-flex items-center gap-2">
                    <input type="number" name="component_qty[]" step="0.01" min="0.01" required value="1.00"
                        oninput="calculateDefaultModal()"
                        class="w-24 rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white text-sm text-center focus:ring-primary focus:border-primary">
                    <span class="component-unit text-xs text-slate-500 font-bold uppercase w-10">kg</span>
                </div>
            </td>
            <td class="px-4 py-3 align-middle text-center">
                <button type="button" onclick="removeComponentRow(this)"
                    class="text-slate-400 hover:text-red-500 transition-colors p-1">
                    <span class="material-icons-round">cancel</span>
                </button>
            </td>
        </tr>
    </template>

    <!-- JS Form & Component Select Helper -->
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            // Setup Currency Formatter for Inputs
            setupCurrencyInputs();

            // Load components if editing
            <?php if (isset($edit_row) && !empty($edit_items)): ?>
                <?php foreach ($edit_items as $ei): ?>
                    addComponentRow(<?php echo $ei['product_id']; ?>, <?php echo $ei['quantity']; ?>);
                <?php endforeach; ?>
            <?php else: ?>
                // Default add 1 empty row on new form
                if (document.getElementById('components-container')) {
                    addComponentRow();
                }
            <?php endif; ?>
            
            checkEmptyState();
        });

        function setupCurrencyInputs() {
            document.querySelectorAll('.currency-input').forEach(input => {
                input.addEventListener('input', function(e) {
                    let value = this.value.replace(/[^0-9]/g, '');
                    if (value) {
                        this.value = new Intl.NumberFormat('id-ID').format(value);
                    } else {
                        this.value = '';
                    }
                });
            });
        }

        function addComponentRow(selectedProductId = null, selectedQty = null) {
            const container = document.getElementById('components-container');
            const template = document.getElementById('component-row-template');
            if (!container || !template) return;

            const clone = template.content.cloneNode(true);
            const row = clone.querySelector('.component-row');
            
            container.appendChild(row);

            const select = row.querySelector('.component-select');
            const qtyInput = row.querySelector('input[name="component_qty[]"]');
            const unitLabel = row.querySelector('.component-unit');

            // Set select change event to update unit label
            select.addEventListener('change', function() {
                const selectedOption = this.options[this.selectedIndex];
                if (selectedOption) {
                    const unit = selectedOption.getAttribute('data-unit') || 'kg';
                    unitLabel.innerText = unit;
                } else {
                    unitLabel.innerText = 'kg';
                }
            });

            // Set initial selected values if editing
            if (selectedProductId) {
                select.value = selectedProductId;
                // trigger change event to populate unit label
                select.dispatchEvent(new Event('change'));
            }
            if (selectedQty) {
                qtyInput.value = selectedQty;
            }

            checkEmptyState();
            calculateDefaultModal();
        }

        function removeComponentRow(btn) {
            const row = btn.closest('.component-row');
            if (row) {
                row.remove();
            }
            checkEmptyState();
            calculateDefaultModal();
        }

        function checkEmptyState() {
            const container = document.getElementById('components-container');
            const warn = document.getElementById('empty-components-warn');
            if (!container || !warn) return;

            if (container.querySelectorAll('.component-row').length === 0) {
                warn.classList.remove('hidden');
            } else {
                warn.classList.add('hidden');
            }
        }

        function calculateDefaultModal() {
            const container = document.getElementById('components-container');
            if (!container) return 0;

            let totalModal = 0;
            container.querySelectorAll('.component-row').forEach(row => {
                const select = row.querySelector('.component-select');
                const qtyInput = row.querySelector('input[name="component_qty[]"]');
                
                const selectedOption = select.options[select.selectedIndex];
                if (selectedOption && selectedOption.value) {
                    const buyPrice = parseFloat(selectedOption.getAttribute('data-buy-price')) || 0;
                    const qty = parseFloat(qtyInput.value) || 0;
                    totalModal += buyPrice * qty;
                }
            });

            return totalModal;
        }

        function autoCalcModal() {
            const calculated = calculateDefaultModal();
            const modalInput = document.getElementById('buy-price-input');
            if (modalInput) {
                modalInput.value = new Intl.NumberFormat('id-ID').format(calculated);
            }
        }

        function validateForm() {
            const container = document.getElementById('components-container');
            if (!container) return true;

            const rows = container.querySelectorAll('.component-row');
            if (rows.length === 0) {
                Toast.warning('Tambahkan setidaknya satu produk komponen.', 'Komponen belum ada');
                return false;
            }

            // Ensure no duplicate products are selected
            const selectedProductIds = [];
            let isValid = true;

            rows.forEach(row => {
                const select = row.querySelector('.component-select');
                const val = select.value;
                if (!val) {
                    Toast.warning('Pilih produk komponen pada semua baris.', 'Komponen belum lengkap');
                    isValid = false;
                    return false;
                }
                if (selectedProductIds.includes(val)) {
                    Toast.warning('Satu produk hanya boleh dipilih sekali.', 'Komponen duplikat');
                    isValid = false;
                    return false;
                }
                selectedProductIds.push(val);
            });

            return isValid;
        }

        // Premium Image Uploader with Client-Side Validation & Thumbnail Preview
        (function () {
            const root = document.getElementById('package-uploader-root');
            if (!root) return;

            const input = document.getElementById('package-image-input');
            const dropzone = document.getElementById('package-upload-dropzone');
            const emptyState = document.getElementById('package-upload-empty');
            const previewState = document.getElementById('package-upload-preview');
            const thumb = document.getElementById('package-upload-thumb');
            const badge = document.getElementById('package-upload-badge');
            const badgeText = document.getElementById('package-upload-badge-text');
            const filenameEl = document.getElementById('package-upload-filename');
            const metaEl = document.getElementById('package-upload-meta');
            const changeBtn = document.getElementById('package-upload-change-btn');
            const clearBtn = document.getElementById('package-upload-clear-btn');
            const clearLabel = document.getElementById('package-upload-clear-label');
            const errorBox = document.getElementById('package-upload-error');
            const errorText = document.getElementById('package-upload-error-text');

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
                    badge.innerHTML = '<span class="h-1.5 w-1.5 rounded-full bg-primary"></span><span id="package-upload-badge-text">Siap diunggah</span>';
                } else {
                    badge.className = 'inline-flex items-center gap-1 rounded-full bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700 dark:text-emerald-300';
                    badge.innerHTML = '<span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span><span id="package-upload-badge-text">Gambar saat ini</span>';
                }
            }

            function restoreDefaultState() {
                revokeObjectUrl();
                if (input) input.value = '';
                if (existingUrl) {
                    thumb.src = existingUrl;
                    filenameEl.textContent = existingName || 'gambar-paket';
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

                if (typeof DataTransfer !== 'undefined') {
                    const dt = new DataTransfer();
                    dt.items.add(file);
                    input.files = dt.files;
                }
                showFilePreview(file);
            }

            dropzone.addEventListener('click', function (e) {
                if (e.target.closest('#package-upload-clear-btn') || e.target.closest('#package-upload-change-btn')) return;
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

            if (existingUrl && thumb.complete && thumb.naturalWidth > 0) {
                metaEl.textContent = 'Resolusi ' + thumb.naturalWidth + ' × ' + thumb.naturalHeight + ' px • Klik atau seret gambar baru untuk mengganti.';
            } else if (existingUrl) {
                thumb.addEventListener('load', function () {
                    if (currentObjectUrl) return;
                    if (thumb.naturalWidth > 0) {
                        metaEl.textContent = 'Resolusi ' + thumb.naturalWidth + ' × ' + thumb.naturalHeight + ' px • Klik atau seret gambar baru untuk mengganti.';
                    }
                }, { once: true });
            }

            window.addEventListener('beforeunload', revokeObjectUrl);
        })();

        // Hapus paket (form POST + CSRF): konfirmasi lewat confirmDialog, lalu kirim form.
        function confirmPackageDelete(ev, form) {
            ev.preventDefault();
            confirmDialog({
                title: 'Hapus produk paket ini?',
                message: 'Paket dihapus permanen. Tindakan ini tidak bisa dibatalkan.',
                confirmLabel: 'Hapus paket',
                tone: 'danger'
            }).then(function (ok) {
                if (ok) form.submit();
            });
            return false;
        }
</script>
</body>

</html>
