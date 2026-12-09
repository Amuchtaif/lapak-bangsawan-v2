<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require_once ROOT_PATH . "helpers/short_code.php";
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
        $_SESSION['status_msg'] = "Product deleted successfully.";
        $_SESSION['status_type'] = "success";
    } else {
        $_SESSION['status_msg'] = "Failed to delete product.";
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

// POST
$error = '';
$success = '';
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

        $short_code = mysqli_real_escape_string($conn, $_POST['short_code']);
        if (empty($short_code)) {
            // Kode otomatis kosong -> S + yymmdd + 3 digit urutan (maks. 10 karakter, unik)
            $short_code = generate_short_code($conn, 'S');
        }
        $image_path = '';
        if (isset($_FILES['image']) && $_FILES['image']['error'] == 0) {
            $target_dir = "../assets/uploads/products/";
            if (!file_exists($target_dir))
                @mkdir($target_dir, 0777, true);
            $new_name = time() . '_' . basename($_FILES["image"]["name"]);
            $target_file = $target_dir . $new_name;
            if (compress_image($_FILES["image"]["tmp_name"], $target_file, 80)) {
                $image_path = "assets/uploads/products/" . $new_name;
            }
        }

        if (isset($_POST['add_product'])) {
            $weight = intval($_POST['weight'] ?? 1000);
            if ($weight <= 0)
                $weight = 1000;

            $product_type = mysqli_real_escape_string($conn, $_POST['product_type'] ?? 'internal');
            $partner_id = ($product_type == 'consignment' && !empty($_POST['partner_id'])) ? intval($_POST['partner_id']) : 'NULL';

            $sql = "INSERT INTO products (category_id, partner_id, product_type, short_code, name, slug, description, price, buy_price, stock, unit, image, weight, status) VALUES ($category_id, $partner_id, '$product_type', '$short_code', '$name', '$slug', '$description', $price, $buy_price, $stock, '$unit', '$image_path', $weight, '$status')";
            if ($conn->query($sql)) {
                log_activity("ADD_PRODUCT", "Menambahkan produk baru: $name");
                $_SESSION['status_msg'] = "Product added successfully.";
                $_SESSION['status_type'] = "success";
                header("Location: $filtered_redirect");
                exit();
            } else {
                $error = "Error: " . $conn->error;
            }
        } elseif (isset($_POST['update_product'])) {
            $id = intval($_POST['id']);
            $weight = intval($_POST['weight'] ?? 1000);
            if ($weight <= 0)
                $weight = 1000;

            $product_type = mysqli_real_escape_string($conn, $_POST['product_type'] ?? 'internal');
            $partner_id = ($product_type == 'consignment' && !empty($_POST['partner_id'])) ? intval($_POST['partner_id']) : 'NULL';

            $sql = "UPDATE products SET category_id=$category_id, partner_id=$partner_id, product_type='$product_type', short_code='$short_code', name='$name', slug='$slug', description='$description', price=$price, buy_price=$buy_price, stock=$stock, unit='$unit', weight=$weight, status='$status'";
            if ($image_path)
                $sql .= ", image='$image_path'";
            $sql .= " WHERE id=$id";
            if ($conn->query($sql)) {
                log_activity("UPDATE_PRODUCT", "Memperbarui produk: $name (ID: $id)");
                $_SESSION['status_msg'] = "Product updated successfully.";
                $_SESSION['status_type'] = "success";
                header("Location: $filtered_redirect");
                exit();
            } else {
                $error = "Error: " . $conn->error;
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
<html class="light" lang="en">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Product Management - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap"
        rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link
        href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=swap"
        rel="stylesheet" />
    <script id="tailwind-config">
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#0d59f2",
                        "background-light": "#f5f6f8",
                        "background-dark": "#101622",
                        "surface-light": "#ffffff",
                        "surface-dark": "#1e293b",
                    },
                    fontFamily: {
                        "display": ["Inter", "sans-serif"]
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
    </style>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php $page_title = "Produk";
        include ROOT_PATH . "includes/admin/header.php"; ?>
        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8 scroll-smooth">
            <div class="max-w-full mx-auto flex flex-col gap-6">
                <!-- Page Content -->
                <!-- Notification Area -->
                <?php if (isset($_SESSION['status_msg'])): ?>
                    <div
                        class="bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-700 rounded-lg p-4 mb-6 flex items-start gap-3 shadow-sm auto-close-alert transition-opacity duration-500">
                        <span
                            class="material-icons-round <?php echo $_SESSION['status_type'] == 'success' ? 'text-green-500' : 'text-red-500'; ?>">
                            <?php echo $_SESSION['status_type'] == 'success' ? 'check_circle' : 'error'; ?>
                        </span>
                        <div>
                            <h3 class="font-medium text-slate-900 dark:text-white">
                                <?php echo $_SESSION['status_type'] == 'success' ? 'Berhasil' : 'Gagal'; ?>
                            </h3>
                            <p class="text-sm text-slate-500 dark:text-slate-400"><?php echo $_SESSION['status_msg']; ?></p>
                        </div>
                    </div>
                    <?php unset($_SESSION['status_msg']);
                    unset($_SESSION['status_type']); ?>
                <?php endif; ?>

                <?php if ($success): ?>
                    <div
                        class="bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-700 rounded-lg p-4 mb-6 flex items-start gap-3 shadow-sm auto-close-alert transition-opacity duration-500">
                        <span class="material-icons-round text-green-500">check_circle</span>
                        <div>
                            <h3 class="font-medium text-slate-900 dark:text-white">Berhasil</h3>
                            <p class="text-sm text-slate-500 dark:text-slate-400"><?php echo $success; ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($error): ?>
                    <div
                        class="bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-700 rounded-lg p-4 mb-6 flex items-start gap-3 shadow-sm auto-close-alert transition-opacity duration-500">
                        <span class="material-icons-round text-red-500">error</span>
                        <div>
                            <h3 class="font-medium text-slate-900 dark:text-white">Gagal</h3>
                            <p class="text-sm text-slate-500 dark:text-slate-400"><?php echo $error; ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (isset($_GET['action']) && ($_GET['action'] == 'add' || $_GET['action'] == 'edit')):
                    $edit_row = null;
                    if ($_GET['action'] == 'edit' && isset($_GET['id'])) {
                        $eid = intval($_GET['id']);
                        $edit_row = mysqli_fetch_assoc($conn->query("SELECT * FROM products WHERE id=$eid"));
                    }
                    ?>
                    <!-- Form View -->
                    <div
                        class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 p-6 max-w-full overflow-visible">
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
                                        value="<?php echo htmlspecialchars($edit_row['short_code'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Nama
                                        Produk</label>
                                    <input type="text" name="name" required value="<?php echo $edit_row['name'] ?? ''; ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                </div>
                                <div>
                                    <label
                                        class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Kategori</label>
                                    <div class="custom-select-wrapper relative">
                                        <select name="category_id" required class="hidden">
                                            <option value="">Pilih Kategori</option>
                                            <?php foreach ($categories as $cat): ?>
                                                <option value="<?php echo $cat['id']; ?>"
                                                    data-name="<?php echo htmlspecialchars($cat['name']); ?>" <?php echo (isset($edit_row) && $edit_row['category_id'] == $cat['id']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($cat['name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white px-4 py-2.5 text-sm focus:ring-primary focus:border-primary transition-all text-left">
                                            <span class="selected-label truncate">
                                                <?php
                                                $current_cat_name = 'Pilih Kategori';
                                                if (isset($edit_row)) {
                                                    foreach ($categories as $cat) {
                                                        if ($cat['id'] == $edit_row['category_id']) {
                                                            $current_cat_name = $cat['name'];
                                                            break;
                                                        }
                                                    }
                                                }
                                                echo htmlspecialchars($current_cat_name);
                                                ?>
                                            </span>
                                            <span
                                                class="material-icons-round text-slate-400 selected-icon transition-transform">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-xl opacity-0 translate-y-2 transition-all duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-4 py-2.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm"
                                                    data-value="">Pilih Kategori</div>
                                                <?php foreach ($categories as $cat): ?>
                                                    <div class="custom-option px-4 py-2.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?php echo (isset($edit_row) && $edit_row['category_id'] == $cat['id']) ? 'bg-primary/10 text-primary font-bold' : ''; ?>"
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
                                        <option value="internal" <?php echo (isset($edit_row) && ($edit_row['product_type'] ?? 'internal') == 'internal') ? 'selected' : ''; ?>>Internal (Milik Sendiri)</option>
                                        <option value="consignment" <?php echo (isset($edit_row) && ($edit_row['product_type'] ?? '') == 'consignment') ? 'selected' : ''; ?>>Mitra Laba (Konsinyasi)</option>
                                    </select>

                                    <div id="partner-select-container" class="<?php echo (isset($edit_row) && ($edit_row['product_type'] ?? '') == 'consignment') ? '' : 'hidden'; ?>">
                                        <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Pilih Mitra</label>
                                        <select name="partner_id" class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary mb-4 p-2.5">
                                            <option value="">-- Pilih Mitra --</option>
                                            <?php foreach ($partners as $p): ?>
                                                <option value="<?php echo $p['id']; ?>" <?php echo (isset($edit_row) && ($edit_row['partner_id'] ?? 0) == $p['id']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($p['name']); ?>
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
                                                    value="<?php echo isset($edit_row['buy_price']) ? number_format($edit_row['buy_price'], 0, ',', '.') : ''; ?>"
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
                                                    value="<?php echo isset($edit_row['price']) ? number_format($edit_row['price'], 0, ',', '.') : ''; ?>"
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
                                    <label
                                        class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Stok</label>
                                    <input type="number" step="0.5" name="stock" id="stock-input" required
                                        value="<?php echo $edit_row['stock'] ?? ''; ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                    <p id="stock-hint" class="text-xs text-slate-500 mt-1 hidden">For Frozen Food, stock
                                        must be an integer.</p>
                                </div>
                                <div>
                                    <label
                                        class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Unit</label>
                                    <div class="custom-select-wrapper relative">
                                        <select name="unit" required class="hidden">
                                            <option value="kg" <?php echo (isset($edit_row) && $edit_row['unit'] == 'kg') || !isset($edit_row) ? 'selected' : ''; ?>>kg</option>
                                            <option value="pcs" <?php echo (isset($edit_row) && $edit_row['unit'] == 'pcs') ? 'selected' : ''; ?>>pcs</option>
                                            <option value="box" <?php echo (isset($edit_row) && $edit_row['unit'] == 'box') ? 'selected' : ''; ?>>box</option>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white px-4 py-2.5 text-sm focus:ring-primary focus:border-primary transition-all text-left">
                                            <span class="selected-label truncate">
                                                <?php echo $edit_row['unit'] ?? 'kg'; ?>
                                            </span>
                                            <span
                                                class="material-icons-round text-slate-400 selected-icon transition-transform">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-xl opacity-0 translate-y-2 transition-all duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-4 py-2.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?php echo (!isset($edit_row) || $edit_row['unit'] == 'kg') ? 'bg-primary/10 text-primary font-bold' : ''; ?>"
                                                    data-value="kg">kg</div>
                                                <div class="custom-option px-4 py-2.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?php echo (isset($edit_row) && $edit_row['unit'] == 'pcs') ? 'bg-primary/10 text-primary font-bold' : ''; ?>"
                                                    data-value="pcs">pcs</div>
                                                <div class="custom-option px-4 py-2.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?php echo (isset($edit_row) && $edit_row['unit'] == 'box') ? 'bg-primary/10 text-primary font-bold' : ''; ?>"
                                                    data-value="box">box</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Berat
                                        Produk (Gram)</label>
                                    <input type="number" name="weight" required
                                        value="<?php echo $edit_row['weight'] ?? '1000'; ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                    <p class="text-xs text-slate-500 mt-1">Wajib diisi dalam satuan Gram. Contoh: 1kg = 1000
                                    </p>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Status Produk</label>
                                    <select name="status" class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary p-2.5">
                                        <option value="active" <?php echo (!isset($edit_row) || ($edit_row['status'] ?? 'active') == 'active') ? 'selected' : ''; ?>>Aktif (Tampil di Toko & Sistem)</option>
                                        <option value="inactive" <?php echo (isset($edit_row) && ($edit_row['status'] ?? '') == 'inactive') ? 'selected' : ''; ?>>Nonaktif (Sembunyikan dari Toko & Sistem)</option>
                                    </select>
                                    <p class="text-xs text-slate-500 mt-1">Produk nonaktif disembunyikan dari market, transaksi POS, dan input target.</p>
                                </div>
                            </div>

                            <div>
                                <label
                                    class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Deskripsi</label>
                                <textarea name="description" rows="4"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary"><?php echo $edit_row['description'] ?? ''; ?></textarea>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Gambar
                                    Produk</label>
                                <input type="file" name="image"
                                    class="block w-full text-sm text-slate-500 file:mr-4 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-sm file:font-semibold file:bg-primary/10 file:text-primary hover:file:bg-primary/20">
                                <?php if (isset($edit_row['image']) && $edit_row['image']): ?>
                                    <div class="mt-2 text-xs text-slate-500">Gambar Saat Ini:</div>
                                    <img src="../<?php echo $edit_row['image']; ?>"
                                        class="h-16 w-16 object-cover rounded mt-1 border border-slate-200">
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

                    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mt-2">
                        <div>
                            <h2 class="text-2xl font-bold tracking-tight text-slate-900 dark:text-white">Manajemen Produk
                            </h2>
                            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Kelola inventaris dan stok produk
                                Anda.</p>
                        </div>
                        <a href="?action=add<?php echo $query_string ? '&' . $query_string : ''; ?>"
                            class="flex items-center justify-center gap-2 rounded-lg bg-primary px-4 py-2.5 text-sm font-medium text-white transition-colors hover:bg-blue-600 shadow-sm shadow-blue-500/30">
                            <span class="material-icons-round text-sm">add</span>
                            <span>Tambah Produk</span>
                        </a>
                    </div>



                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div
                            class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm flex items-center gap-4">
                            <div class="p-3 bg-blue-50 dark:bg-blue-900/30 rounded-full text-primary">
                                <span class="material-icons-round text-2xl">inventory_2</span>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total Produk</p>
                                <h3 class="text-2xl font-bold text-slate-900 dark:text-white"><?php echo $stat_total; ?>
                                </h3>
                            </div>
                        </div>
                        <div
                            class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm flex items-center gap-4">
                            <div class="p-3 bg-emerald-50 dark:bg-emerald-900/30 rounded-full text-emerald-600 dark:text-emerald-400">
                                <span class="material-icons-round text-2xl">toggle_on</span>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Produk Aktif / Nonaktif</p>
                                <div class="flex items-baseline gap-2">
                                    <h3 id="stat-active-count" class="text-2xl font-bold text-emerald-600 dark:text-emerald-400"><?php echo $stat_active; ?></h3>
                                    <span class="text-xs text-slate-400 font-medium">/ <span id="stat-inactive-count"><?php echo $stat_inactive; ?></span> nonaktif</span>
                                </div>
                            </div>
                        </div>
                        <div
                            class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm flex items-center gap-4">
                            <div class="p-3 bg-orange-50 dark:bg-orange-900/30 rounded-full text-orange-500">
                                <span class="material-icons-round text-2xl">warning</span>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Stok Rendah</p>
                                <h3 class="text-2xl font-bold text-slate-900 dark:text-white"><?php echo $stat_low; ?></h3>
                            </div>
                        </div>
                        <div
                            class="bg-surface-light dark:bg-surface-dark p-5 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm flex items-center gap-4">
                            <div class="p-3 bg-red-50 dark:bg-red-900/30 rounded-full text-red-500">
                                <span class="material-icons-round text-2xl">remove_shopping_cart</span>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Stok Habis</p>
                                <h3 class="text-2xl font-bold text-slate-900 dark:text-white"><?php echo $stat_out; ?></h3>
                            </div>
                        </div>
                    </div>

                    <!-- Filter Bar -->
                    <div
                        class="bg-surface-light dark:bg-surface-dark p-4 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm">
                        <form action="" method="GET" class="flex flex-col md:flex-row gap-4">
                            <div class="flex-1 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                                <!-- Search Product -->
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1 ml-1">Cari Produk</label>
                                    <input type="text" name="search" placeholder="Nama atau deskripsi..."
                                        value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-4 py-2 text-sm focus:ring-primary focus:border-primary text-slate-900 dark:text-white">
                                </div>

                                <!-- Category Filter -->
                                <div>
                                    <label
                                        class="block text-[10px] font-bold text-slate-400 uppercase mb-1 ml-1">Kategori</label>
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
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-4 py-2 text-sm focus:ring-primary focus:border-primary transition-all text-left">
                                            <span class="selected-label">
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
                                                class="material-icons-round text-slate-400 selected-icon transition-transform">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-xl opacity-0 translate-y-2 transition-all duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-4 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm"
                                                    data-value="">Semua Kategori</div>
                                                <?php foreach ($categories as $cat): ?>
                                                    <div class="custom-option px-4 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?php echo (isset($_GET['category_id']) && $_GET['category_id'] == $cat['id']) ? 'bg-primary/10 text-primary font-bold' : ''; ?>"
                                                        data-value="<?php echo $cat['id']; ?>">
                                                        <?php echo htmlspecialchars($cat['name']); ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Stock Status Filter -->
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1 ml-1">Status
                                         Stok</label>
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
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-4 py-2 text-sm focus:ring-primary focus:border-primary transition-all text-left">
                                            <span class="selected-label">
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
                                                class="material-icons-round text-slate-400 selected-icon transition-transform">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-xl opacity-0 translate-y-2 transition-all duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-4 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $stock_st == '' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="">Semua Stok</div>
                                                <div class="custom-option px-4 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $stock_st == 'low_stock' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="low_stock">Stok Rendah (≤ 5)</div>
                                                <div class="custom-option px-4 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $stock_st == 'out_of_stock' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="out_of_stock">Stok Habis (0)</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Product Status Filter (Active / Inactive) -->
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1 ml-1">Status Produk</label>
                                    <div class="custom-select-wrapper relative"
                                        data-onchange="this.closest('form').submit()">
                                        <select name="status" class="hidden">
                                            <option value="">Semua Status</option>
                                            <option value="active" <?php echo (isset($_GET['status']) && $_GET['status'] == 'active') ? 'selected' : ''; ?>>Aktif Saja</option>
                                            <option value="inactive" <?php echo (isset($_GET['status']) && $_GET['status'] == 'inactive') ? 'selected' : ''; ?>>Nonaktif Saja</option>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-4 py-2 text-sm focus:ring-primary focus:border-primary transition-all text-left">
                                            <span class="selected-label">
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
                                                class="material-icons-round text-slate-400 selected-icon transition-transform">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-xl opacity-0 translate-y-2 transition-all duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-4 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $prod_st == '' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="">Semua Status</div>
                                                <div class="custom-option px-4 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $prod_st == 'active' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="active">Aktif Saja</div>
                                                <div class="custom-option px-4 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $prod_st == 'inactive' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="inactive">Nonaktif Saja</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Sort Order -->
                                <div>
                                    <label
                                        class="block text-[10px] font-bold text-slate-400 uppercase mb-1 ml-1">Urutan</label>
                                    <div class="custom-select-wrapper relative"
                                        data-onchange="this.closest('form').submit()">
                                        <select name="sort" class="hidden">
                                            <option value="">Terbaru (Default)</option>
                                            <option value="stock_desc" <?php echo (isset($_GET['sort']) && $_GET['sort'] == 'stock_desc') ? 'selected' : ''; ?>>Stok Tertinggi</option>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full flex items-center justify-between rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 px-4 py-2 text-sm focus:ring-primary focus:border-primary transition-all text-left">
                                            <span class="selected-label">
                                                <?php
                                                $sort = $_GET['sort'] ?? '';
                                                if ($sort == 'stock_desc')
                                                    echo 'Stok Tertinggi';
                                                else
                                                    echo 'Terbaru (Default)';
                                                ?>
                                            </span>
                                            <span
                                                class="material-icons-round text-slate-400 selected-icon transition-transform">expand_more</span>
                                        </button>
                                        <div
                                            class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-xl opacity-0 translate-y-2 transition-all duration-200 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                                <div class="custom-option px-4 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $sort == '' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="">Terbaru (Default)</div>
                                                <div class="custom-option px-4 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= $sort == 'stock_desc' ? 'bg-primary/10 text-primary font-bold' : '' ?>"
                                                    data-value="stock_desc">Stok Tertinggi</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="flex items-end gap-2 shrink-0">
                                <button type="submit"
                                    class="flex items-center justify-center gap-2 px-4 py-2 text-sm font-medium text-white bg-primary hover:bg-blue-600 rounded-lg transition-all shadow-sm">
                                    <span class="material-icons-round text-sm">search</span>
                                    <span>Cari</span>
                                </button>
                                <a href="products"
                                    class="flex items-center justify-center gap-2 px-4 py-2 text-sm font-medium text-slate-600 dark:text-slate-300 bg-slate-50 dark:bg-slate-800/50 hover:bg-slate-100 dark:hover:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg transition-all shadow-sm">
                                    <span class="material-icons-round text-sm">restart_alt</span>
                                    <span>Reset</span>
                                </a>
                            </div>
                        </form>
                    </div>

                    <!-- List View Container for AJAX -->
                    <div id="product-list-container" class="flex flex-col gap-6">
                        <?php if (isset($_GET['ajax'])):
                            ob_clean();
                        endif; ?>

                        <div
                            class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-visible">
                            <div class="overflow-x-auto rounded-t-xl">
                                <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                                    <thead
                                        class="bg-slate-50 dark:bg-slate-800/50 text-xs uppercase font-semibold text-slate-500">
                                        <tr>
                                            <th class="hidden sm:table-cell px-4 sm:px-6 py-3 sm:py-4">No</th>
                                            <th class="px-3 sm:px-6 py-3 sm:py-4">Gambar</th>
                                            <th class="hidden md:table-cell px-4 sm:px-6 py-3 sm:py-4">Short Code</th>
                                            <th class="px-3 sm:px-6 py-3 sm:py-4">Nama Produk</th>
                                            <th class="hidden sm:table-cell px-4 sm:px-6 py-3 sm:py-4">Kategori</th>
                                            <th class="px-3 sm:px-6 py-3 sm:py-4">Harga/Unit</th>
                                            <th class="px-3 sm:px-6 py-3 sm:py-4">Stok</th>
                                            <th class="px-3 sm:px-6 py-3 sm:py-4 text-center">Status</th>
                                            <th class="px-3 sm:px-6 py-3 sm:py-4 text-right">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                        <?php
                                        $no = $offset + 1;
                                        while ($row = mysqli_fetch_assoc($result)):
                                            ?>
                                            <tr id="product-row-<?php echo $row['id']; ?>" class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-all group <?php echo $row['status'] === 'inactive' ? 'opacity-65 hover:opacity-100 bg-slate-50/50 dark:bg-slate-900/30' : ''; ?>">
                                                <td class="hidden sm:table-cell px-4 sm:px-6 py-3.5 sm:py-4"><?php echo $no++; ?></td>
                                                <td class="px-3 sm:px-6 py-3.5 sm:py-4">
                                                    <div
                                                        class="h-10 w-10 flex-shrink-0 overflow-hidden rounded-lg bg-slate-100 flex items-center justify-center dark:bg-slate-800">
                                                        <?php if ($row['image']): ?>
                                                            <img src="../<?php echo $row['image']; ?>"
                                                                class="h-full w-full object-cover">
                                                        <?php else: ?>
                                                            <span class="material-icons-round text-slate-400">image</span>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                                <td class="hidden md:table-cell px-4 sm:px-6 py-3.5 sm:py-4 font-mono text-xs text-primary font-bold">
                                                    <?php echo htmlspecialchars($row['short_code'] ?? '-'); ?>
                                                </td>
                                                <td class="px-3 sm:px-6 py-3.5 sm:py-4 font-medium text-slate-900 dark:text-white">
                                                    <?php echo htmlspecialchars($row['name']); ?>
                                                    <div class="mt-1 flex flex-wrap items-center gap-1">
                                                        <span class="sm:hidden inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-400">
                                                            <?php echo htmlspecialchars($row['category_name']); ?>
                                                        </span>
                                                        <?php if (($row['product_type'] ?? 'internal') == 'consignment'): ?>
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-medium bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-500">
                                                                Mitra Laba
                                                            </span>
                                                        <?php else: ?>
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-medium bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-400">
                                                                Internal
                                                            </span>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                                <td class="hidden sm:table-cell px-4 sm:px-6 py-3.5 sm:py-4"><?php echo htmlspecialchars($row['category_name']); ?>
                                                </td>
                                                <td class="px-3 sm:px-6 py-3.5 sm:py-4">
                                                    <div class="text-xs font-bold text-slate-900 dark:text-white">Rp
                                                        <?php echo number_format($row['price'], 0, ',', '.'); ?> /
                                                        <?php echo $row['unit']; ?>
                                                    </div>
                                                    <div class="text-[10px] text-slate-400 italic">Modal: Rp
                                                        <?php echo number_format($row['buy_price'], 0, ',', '.'); ?>
                                                    </div>
                                                </td>
                                                <td class="px-3 sm:px-6 py-3.5 sm:py-4 <?php
                                                if ($row['stock'] == 0) {
                                                    echo 'text-red-600 font-bold dark:text-red-400';
                                                } elseif ($row['stock'] <= 5) {
                                                    echo 'text-amber-500 font-bold dark:text-amber-400';
                                                }
                                                ?>">
                                                    <?php
                                                    echo $row['stock'] . ' ' . $row['unit'];
                                                    ?>
                                                </td>
                                                <td class="px-3 sm:px-6 py-3.5 sm:py-4 text-center">
                                                    <div class="inline-flex items-center justify-center gap-2">
                                                        <button type="button"
                                                            onclick="toggleProductStatus(<?php echo $row['id']; ?>, this)"
                                                            data-id="<?php echo $row['id']; ?>"
                                                            data-name="<?php echo htmlspecialchars($row['name'], ENT_QUOTES); ?>"
                                                            data-status="<?php echo $row['status']; ?>"
                                                            class="status-toggle-btn relative inline-flex h-6 w-11 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none focus:ring-2 focus:ring-primary focus:ring-offset-2 <?php echo $row['status'] === 'active' ? 'bg-emerald-500' : 'bg-slate-300 dark:bg-slate-600'; ?>"
                                                            role="switch"
                                                            aria-checked="<?php echo $row['status'] === 'active' ? 'true' : 'false'; ?>"
                                                            title="Klik untuk <?php echo $row['status'] === 'active' ? 'nonaktifkan' : 'aktifkan'; ?> produk">
                                                            <span class="sr-only">Toggle Status</span>
                                                            <span aria-hidden="true"
                                                                class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out <?php echo $row['status'] === 'active' ? 'translate-x-5' : 'translate-x-0'; ?>">
                                                            </span>
                                                        </button>
                                                        <span class="status-label text-xs font-semibold <?php echo $row['status'] === 'active' ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400 dark:text-slate-500'; ?>">
                                                            <?php echo $row['status'] === 'active' ? 'Aktif' : 'Nonaktif'; ?>
                                                        </span>
                                                    </div>
                                                </td>
                                                <td class="px-3 sm:px-6 py-3.5 sm:py-4 text-right">
                                                    <div class="flex items-center justify-end gap-2">
                                                        <a href="?action=edit&id=<?php echo $row['id'] . ($query_string ? '&' . $query_string : ''); ?>"
                                                            class="text-slate-400 hover:text-primary transition-colors p-1 rounded-md hover:bg-slate-100 dark:hover:bg-slate-800">
                                                            <span class="material-icons-round text-xl">edit</span>
                                                        </a>
                                                        <form method="POST" id="delete-form-<?= $row['id'] ?>" class="hidden">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                                            <input type="hidden" name="delete_id" value="<?= $row['id'] ?>">
                                                        </form>
                                                        <a href="#" onclick="confirmDeletePost(<?php echo $row['id']; ?>); return false;"
                                                            class="text-slate-400 hover:text-red-600 transition-colors p-1 rounded-md hover:bg-red-50 dark:hover:bg-red-900/20">
                                                            <span class="material-icons-round text-xl">delete</span>
                                                        </a>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endwhile; ?>
                                        <?php if (mysqli_num_rows($result) == 0): ?>
                                            <tr>
                                                <td colspan="9" class="px-6 py-4 text-center">Tidak ada produk ditemukan.</td>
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
                                class="px-6 py-4 border-t border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-800/50 flex flex-col sm:flex-row justify-between items-center gap-4">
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
                                            <span class="inline-flex items-center justify-center w-8 h-8 text-xs text-slate-400 select-none">•••</span>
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
                <div id="deactivate-panel" class="relative transform rounded-2xl bg-white dark:bg-slate-850 text-left shadow-2xl border border-slate-200 dark:border-slate-700/80 transition-all duration-300 ease-out opacity-0 scale-95 translate-y-3 sm:translate-y-0 max-w-md w-full p-6 overflow-hidden my-auto">
                    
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

                    showProductToast(data.message || 'Status produk berhasil diperbarui', 'success');
                } else {
                    showProductToast(data.message || 'Gagal mengubah status', 'error');
                }
            } catch (err) {
                console.error('Error toggling status:', err);
                showProductToast('Gagal mengubah status produk. Silakan coba lagi.', 'error');
            } finally {
                buttonElement.dataset.loading = '0';
                buttonElement.style.opacity = '1';
                buttonElement.style.cursor = 'pointer';
            }
        }

        // Floating Toast Notification
        function showProductToast(message, type = 'success') {
            let container = document.getElementById('product-toast-container');
            if (!container) {
                container = document.createElement('div');
                container.id = 'product-toast-container';
                container.className = 'fixed bottom-4 left-4 right-4 sm:left-auto sm:right-5 z-[9999] flex flex-col gap-2 pointer-events-none items-center sm:items-end';
                document.body.appendChild(container);
            }

            const toast = document.createElement('div');
            const isSuccess = type === 'success';
            toast.className = `pointer-events-auto flex items-center gap-3 px-4 py-3 rounded-xl shadow-lg border text-sm font-medium transition-all duration-300 transform translate-y-4 opacity-0 ${
                isSuccess 
                ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-900 border-slate-800 dark:border-slate-200' 
                : 'bg-red-600 text-white border-red-700'
            }`;
            
            const icon = document.createElement('span');
            icon.className = 'material-icons-round text-base ' + (isSuccess ? 'text-emerald-400 dark:text-emerald-600' : 'text-white');
            icon.textContent = isSuccess ? 'check_circle' : 'error';
            
            const text = document.createElement('span');
            text.textContent = message;

            toast.appendChild(icon);
            toast.appendChild(text);
            container.appendChild(toast);

            // Animate in
            requestAnimationFrame(() => {
                toast.classList.remove('translate-y-4', 'opacity-0');
            });

            // Remove after 3s
            setTimeout(() => {
                toast.classList.add('translate-y-4', 'opacity-0');
                setTimeout(() => toast.remove(), 300);
            }, 3000);
        }
    </script>
<script>
    // Hapus lewat POST (form tersembunyi + token CSRF); modal konfirmasi bersama tetap dipakai.
    function confirmDeletePost(id) {
        confirmDelete('#');
        document.getElementById('confirmDeleteBtn').onclick = function (e) {
            e.preventDefault();
            document.getElementById('delete-form-' + id).submit();
        };
    }
</script>
</body>
</html>