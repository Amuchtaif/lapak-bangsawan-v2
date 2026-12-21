<?php
require_once dirname(__DIR__) . "/config/init.php";

// Fetch Categories
$cat_query = "SELECT * FROM categories ORDER BY name ASC";
$categories_result = $conn->query($cat_query);
$categories = [];
if ($categories_result) {
    while ($row = mysqli_fetch_assoc($categories_result)) {
        $categories[] = $row;
    }
}

// Fetch Products
$where = "";
$resolved_cat_slug = "";
$has_category_filter = false;
if (isset($_GET['category']) && trim((string) $_GET['category']) !== '') {
    $has_category_filter = true;
    $cat_param = trim((string) $_GET['category']);

    $cat_mapping = [
        'Ayam' => 'daging-ayam',
        'ayam' => 'daging-ayam',
        'Daging Ayam' => 'daging-ayam',
        'daging-ayam' => 'daging-ayam',
        'Ikan' => 'ikan-segar',
        'ikan' => 'ikan-segar',
        'Ikan Segar' => 'ikan-segar',
        'ikan-segar' => 'ikan-segar',
        'Seafood' => 'seafood',
        'seafood' => 'seafood',
        'Makanan Laut' => 'seafood',
        'makanan-laut' => 'seafood',
        'Frozen Food' => 'frozen-food',
        'frozen-food' => 'frozen-food',
        'Makanan Beku' => 'frozen-food',
        'makanan-beku' => 'frozen-food',
    ];

    $resolved_cat_slug = $cat_mapping[$cat_param] ?? $cat_param;
    $cat_slug_escaped = mysqli_real_escape_string($conn, $resolved_cat_slug);
    $where = "WHERE categories.slug = '$cat_slug_escaped'";
}

// Search
$search_raw = isset($_GET['search']) ? trim((string) $_GET['search']) : '';
$has_search_filter = $search_raw !== '';
if ($has_search_filter) {
    $search = mysqli_real_escape_string($conn, $search_raw);
    $where .= ($where ? " AND " : " WHERE ") . "products.name LIKE '%$search%'";
}

// Sort
$sort = isset($_GET['sort']) ? trim((string) $_GET['sort']) : '';
$order = "ORDER BY products.is_package DESC, (products.stock > 0) DESC, products.id DESC";
switch ($sort) {
    case 'price_asc':
        $order = "ORDER BY products.is_package DESC, products.price ASC";
        break;
    case 'price_desc':
        $order = "ORDER BY products.is_package DESC, products.price DESC";
        break;
    case 'name_asc':
        $order = "ORDER BY products.is_package DESC, products.name ASC";
        break;
}

$where = $where ? "$where AND products.status = 'active'" : "WHERE products.status = 'active'";
$query = "SELECT products.*, categories.slug as category_slug, categories.name as category_name
          FROM products
          LEFT JOIN categories ON products.category_id = categories.id
          $where $order";
$products_res = $conn->query($query);
$product_rows = [];
if ($products_res) {
    while ($p = mysqli_fetch_assoc($products_res)) {
        $product_rows[] = $p;
    }
}

// Best Seller Query (only shown on unfiltered default view)
$best_seller_rows = [];
if (!$has_search_filter && !$has_category_filter && $sort === '') {
    $best_seller_query = "
        SELECT p.*, c.name as category_name, SUM(oi.weight) as total_sold
        FROM order_items oi
        JOIN orders o ON oi.order_id = o.id
        JOIN products p ON oi.product_name = p.name
        LEFT JOIN categories c ON p.category_id = c.id
        WHERE o.status IN ('completed', 'delivered') AND p.status = 'active'
        GROUP BY p.id
        ORDER BY total_sold DESC
        LIMIT 6";
    $best_sellers_res = $conn->query($best_seller_query);
    if ($best_sellers_res) {
        while ($bs = mysqli_fetch_assoc($best_sellers_res)) {
            $best_seller_rows[] = $bs;
        }
    }
}

/** Pilih ikon Font Awesome berdasarkan slug/nama kategori. */
$cat_fa_icon = static function (string $text): string {
    $n = strtolower($text);
    if (strpos($n, 'ayam') !== false || strpos($n, 'unggas') !== false || strpos($n, 'bebek') !== false) {
        return 'fa-solid fa-drumstick-bite';
    }
    if (strpos($n, 'ikan') !== false) {
        return 'fa-solid fa-fish';
    }
    if (strpos($n, 'seafood') !== false || strpos($n, 'udang') !== false || strpos($n, 'cumi') !== false) {
        return 'fa-solid fa-shrimp';
    }
    if (strpos($n, 'frozen') !== false || strpos($n, 'beku') !== false || strpos($n, 'olahan') !== false) {
        return 'fa-solid fa-snowflake';
    }
    if (strpos($n, 'sapi') !== false || strpos($n, 'kambing') !== false || strpos($n, 'daging') !== false) {
        return 'fa-solid fa-utensils';
    }
    if (strpos($n, 'paket') !== false || strpos($n, 'promo') !== false) {
        return 'fa-solid fa-box-open';
    }
    return 'fa-solid fa-tag';
};

$allowed_img_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

/** Renderer kartu produk tunggal (dipakai untuk Produk Terlaris & Semua Produk). */
$render_product_card = static function (array $product, bool $is_best_seller = false) use ($conn, $allowed_img_exts): void {
    if (!empty($product['is_package'])) {
        $product['stock'] = AppHelper::getPackageStock($conn, (int) $product['id']);
    }

    $id = (int) ($product['id'] ?? 0);
    $name = (string) ($product['name'] ?? '');
    $desc = (string) ($product['description'] ?? '');
    $category = (string) ($product['category_name'] ?? '');
    $price = (float) ($product['price'] ?? 0);
    $stock = (float) ($product['stock'] ?? 0);

    $isPcsCategory = in_array($category, ['Frozen Food', 'Produk Jadi'], true);
    $unit = (string) (($product['unit'] ?? '') ?: ($isPcsCategory ? 'pcs' : 'kg'));
    $isIntegerUnit = in_array($unit, ['pcs', 'box', 'porsi', 'paket'], true);
    $step = $isIntegerUnit ? 1 : 0.5;
    $initialQtyDisplay = $isIntegerUnit ? '1' : '1.0';
    $isPreorder = preorder_is_poultry_category($product['category_id'] ?? null);

    $raw_img = trim((string) ($product['image'] ?? ''));
    $img_ext = strtolower(pathinfo($raw_img, PATHINFO_EXTENSION));
    $is_url = $raw_img !== '' && filter_var($raw_img, FILTER_VALIDATE_URL);
    $img_valid = $raw_img !== '' && ($is_url || in_array($img_ext, $allowed_img_exts, true));
    $img_src = $img_valid ? ($is_url ? $raw_img : BASE_URL . ltrim($raw_img, '/')) : '';
    ?>
    <article
        class="group bg-white dark:bg-card-dark rounded-xl border <?= $is_best_seller ? 'border-amber-300/80 dark:border-amber-800/60' : 'border-slate-200 dark:border-slate-800' ?> hover:border-primary/40 transition-colors flex flex-col h-full overflow-hidden"
        data-id="<?= $id ?>"
        data-price="<?= htmlspecialchars((string) $price, ENT_QUOTES, 'UTF-8') ?>"
        data-name="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"
        data-image="<?= htmlspecialchars($img_src, ENT_QUOTES, 'UTF-8') ?>"
        data-category="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>"
        data-unit="<?= htmlspecialchars($unit, ENT_QUOTES, 'UTF-8') ?>"
        data-preorder="<?= $isPreorder ? '1' : '0' ?>"
        data-stock="<?= htmlspecialchars((string) $stock, ENT_QUOTES, 'UTF-8') ?>">

        <a href="<?= BASE_URL ?>product-detail?id=<?= $id ?>"
            class="relative aspect-[4/3] overflow-hidden bg-slate-100 dark:bg-slate-800 block">
            <?php if ($img_src !== ''): ?>
                <img src="<?= htmlspecialchars($img_src, ENT_QUOTES, 'UTF-8') ?>"
                    alt="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"
                    loading="lazy"
                    class="w-full h-full object-cover transition-transform duration-300 group-hover:scale-[1.04]" />
            <?php else: ?>
                <div class="w-full h-full flex items-center justify-center text-slate-400">
                    <span class="material-symbols-outlined text-3xl" aria-hidden="true">image</span>
                </div>
            <?php endif; ?>

            <?php if ($is_best_seller): ?>
                <span class="absolute top-2.5 right-2.5 bg-amber-500 text-white text-[11px] font-semibold px-2 py-0.5 rounded-md">
                    Terlaris
                </span>
            <?php elseif ($isPreorder): ?>
                <span class="absolute top-2.5 left-2.5 bg-amber-500 text-white text-[11px] font-semibold px-2 py-0.5 rounded-md">
                    Pre-Order
                </span>
            <?php elseif ($stock <= 0): ?>
                <span class="absolute top-2.5 left-2.5 bg-slate-800 text-white text-[11px] font-semibold px-2 py-0.5 rounded-md">
                    Stok habis
                </span>
            <?php elseif ($stock < 5): ?>
                <span class="absolute top-2.5 left-2.5 bg-red-600 text-white text-[11px] font-semibold px-2 py-0.5 rounded-md">
                    Stok menipis
                </span>
            <?php endif; ?>
        </a>

        <div class="p-3.5 sm:p-4 flex flex-col flex-1 gap-2">
            <div>
                <a href="<?= BASE_URL ?>product-detail?id=<?= $id ?>"
                    class="font-semibold text-sm sm:text-[15px] leading-snug text-slate-900 dark:text-white hover:text-primary dark:hover:text-blue-400 transition-colors line-clamp-1"
                    title="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>
                </a>
                <?php if ($desc !== ''): ?>
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400 line-clamp-2 leading-relaxed">
                        <?= htmlspecialchars($desc, ENT_QUOTES, 'UTF-8') ?>
                    </p>
                <?php endif; ?>
                <?php if ($is_best_seller && isset($product['total_sold'])): ?>
                    <p class="mt-1.5 text-[11px] text-amber-700 dark:text-amber-400 font-medium tabular-nums">
                        Terjual <?= htmlspecialchars(floatval($product['total_sold']) . ' ' . $unit, ENT_QUOTES, 'UTF-8') ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="mt-auto pt-3 border-t border-slate-100 dark:border-slate-800 space-y-2.5">
                <div class="flex items-baseline justify-between gap-2 text-xs">
                    <span class="text-slate-500 dark:text-slate-400">Harga</span>
                    <span class="font-medium text-slate-800 dark:text-slate-200 tabular-nums whitespace-nowrap">
                        Rp <?= number_format($price, 0, ',', '.') ?> / <?= htmlspecialchars($unit, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>

                <?php if ($isPreorder): ?>
                    <p class="text-[11px] text-amber-700 dark:text-amber-400">
                        Kirim sesuai jadwal (maks. H+<?= (int) PREORDER_MAX_DAYS ?>)
                    </p>
                <?php endif; ?>

                <!-- Weight / Qty Control -->
                <div class="bg-slate-50 dark:bg-slate-800/80 rounded-lg px-2.5 py-1.5 flex items-center justify-between gap-2">
                    <span class="text-[11px] font-medium text-slate-500 dark:text-slate-400"><?= $isPcsCategory ? 'Jumlah' : 'Berat' ?></span>
                    <div class="flex items-center gap-1.5">
                        <button type="button" onclick="updateWeight(this, -<?= $step ?>)"
                            aria-label="Kurangi jumlah <?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"
                            class="size-7 flex items-center justify-center rounded-md bg-white dark:bg-slate-700 border border-slate-200 dark:border-slate-600 text-slate-600 dark:text-slate-200 hover:border-primary hover:text-primary transition-colors">
                            <span class="material-symbols-outlined !text-[16px]" aria-hidden="true">remove</span>
                        </button>
                        <div class="text-xs font-semibold min-w-[3.25rem] text-center tabular-nums text-slate-900 dark:text-white">
                            <span class="weight-display"><?= $initialQtyDisplay ?></span>
                            <?= htmlspecialchars($unit, ENT_QUOTES, 'UTF-8') ?>
                        </div>
                        <button type="button" onclick="updateWeight(this, <?= $step ?>)"
                            aria-label="Tambah jumlah <?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"
                            class="size-7 flex items-center justify-center rounded-md bg-white dark:bg-slate-700 border border-slate-200 dark:border-slate-600 text-slate-600 dark:text-slate-200 hover:border-primary hover:text-primary transition-colors">
                            <span class="material-symbols-outlined !text-[16px]" aria-hidden="true">add</span>
                        </button>
                    </div>
                </div>

                <div class="flex items-center justify-between gap-2 pt-0.5">
                    <div class="min-w-0">
                        <span class="block text-[11px] text-slate-400 leading-none">Total</span>
                        <span class="text-sm sm:text-base font-bold text-slate-900 dark:text-white tabular-nums whitespace-nowrap">
                            Rp <span class="total-price-display"><?= number_format($price, 0, ',', '.') ?></span>
                        </span>
                    </div>
                    <?php if ($isPreorder): ?>
                        <button type="button" onclick="addToCart(this)"
                            class="h-9 px-3.5 rounded-lg bg-amber-500 hover:bg-amber-600 text-white text-xs sm:text-sm font-semibold transition-colors inline-flex items-center justify-center gap-1.5 shrink-0">
                            <span class="material-symbols-outlined !text-[16px]" aria-hidden="true">event_upcoming</span>
                            <span>Pre-Order</span>
                        </button>
                    <?php elseif ($stock > 0): ?>
                        <button type="button" onclick="addToCart(this)"
                            class="h-9 px-3.5 rounded-lg bg-primary hover:bg-blue-800 text-white text-xs sm:text-sm font-semibold transition-colors inline-flex items-center justify-center gap-1.5 shrink-0">
                            <span class="material-symbols-outlined !text-[16px]" aria-hidden="true">shopping_cart</span>
                            <span>Beli</span>
                        </button>
                    <?php else: ?>
                        <button type="button" disabled
                            class="h-9 px-3.5 rounded-lg bg-slate-200 dark:bg-slate-700 text-slate-500 cursor-not-allowed text-xs sm:text-sm font-semibold inline-flex items-center justify-center shrink-0">
                            Habis
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </article>
    <?php
};
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Katalog Produk - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link href="https://fonts.googleapis.com" rel="preconnect" />
    <link crossorigin="" href="https://fonts.gstatic.com" rel="preconnect" />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0..1,0&display=swap" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer" />
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <script>
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#1d4ed8",
                        "background-light": "#f7f8fa",
                        "background-dark": "#0b1120",
                        "card-dark": "#111827",
                    },
                    fontFamily: {
                        "display": ["Plus Jakarta Sans", "system-ui", "sans-serif"]
                    },
                },
            },
        }
    </script>
    <style>
        footer span { overflow-wrap: anywhere; }
        .material-symbols-outlined {
            font-variation-settings: 'FILL' 0, 'wght' 400, 'GRAD' 0, 'opsz' 24;
        }
    </style>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-900 dark:text-white font-display antialiased flex flex-col min-h-screen">

    <!-- Toast Notification -->
    <div id="toast" role="status" aria-live="polite"
        class="fixed right-4 sm:right-6 bottom-[calc(5.5rem+env(safe-area-inset-bottom,0px))] z-[100] max-w-[calc(100vw-2rem)] transition-[opacity,transform] duration-200 opacity-0 invisible translate-y-3">
        <div class="bg-slate-900 dark:bg-slate-800 text-white px-4 py-3 rounded-xl shadow-xl flex items-center gap-3 border border-white/10">
            <span class="material-symbols-outlined text-emerald-400 !text-[20px] shrink-0" aria-hidden="true">check_circle</span>
            <div class="min-w-0">
                <p class="font-semibold text-sm">Ditambahkan ke keranjang</p>
                <p class="text-xs text-slate-300">Cek keranjang untuk melanjutkan pesanan</p>
            </div>
            <a href="<?= BASE_URL ?>cart"
                class="shrink-0 bg-white/15 hover:bg-white/25 text-white text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors whitespace-nowrap">
                Lihat
            </a>
        </div>
    </div>

    <!-- Floating Cart Button -->
    <a id="cart-fab" href="<?= BASE_URL ?>cart" aria-label="Lihat keranjang"
        class="fixed right-4 sm:right-6 bottom-[calc(1.5rem+env(safe-area-inset-bottom,0px))] z-[90] size-12 rounded-full bg-primary text-white shadow-lg flex items-center justify-center transition-[opacity,transform] duration-200 hover:bg-blue-800 active:scale-95 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary/40 opacity-0 invisible translate-y-3 pointer-events-none">
        <span class="material-symbols-outlined !text-[22px]" aria-hidden="true">shopping_cart</span>
        <span id="cart-fab-count" aria-hidden="true"
            class="absolute -top-1 -right-1 min-w-[20px] h-[20px] px-1 rounded-full bg-white text-primary text-[11px] font-bold leading-none flex items-center justify-center ring-2 ring-primary tabular-nums">0</span>
    </a>

    <?php include ROOT_PATH . "includes/public_header.php"; ?>

    <main class="flex-grow w-full max-w-[1280px] mx-auto px-4 sm:px-6 lg:px-8 pt-6 md:pt-8 pb-14 gap-8 flex flex-col md:flex-row">
        <!-- Desktop Sidebar -->
        <aside class="hidden md:block md:w-56 lg:w-60 shrink-0 space-y-6">
            <div>
                <h2 class="text-xs font-semibold text-slate-500 dark:text-slate-400 px-3 mb-2">
                    Kategori produk
                </h2>
                <nav aria-label="Filter kategori" class="flex flex-col gap-1">
                    <a href="<?= BASE_URL ?>market<?= $sort !== '' ? '?sort=' . htmlspecialchars(urlencode($sort), ENT_QUOTES, 'UTF-8') : '' ?>"
                        <?= !$has_category_filter ? 'aria-current="true"' : '' ?>
                        class="flex items-center gap-2.5 h-10 px-3 rounded-lg text-sm font-medium transition-colors <?= !$has_category_filter ? 'bg-primary text-white font-semibold' : 'text-slate-700 dark:text-slate-300 hover:bg-slate-200/60 dark:hover:bg-slate-800' ?>">
                        <i class="fa-solid fa-border-all w-4 text-center text-xs shrink-0" aria-hidden="true"></i>
                        <span class="truncate">Semua produk</span>
                    </a>

                    <?php foreach ($categories as $cat):
                        $c_slug = (string) ($cat['slug'] ?? '');
                        $c_name = (string) ($cat['name'] ?? '');
                        $is_cat_active = ($has_category_filter && $resolved_cat_slug === $c_slug);
                        $c_url = '?category=' . urlencode($c_slug) . ($sort !== '' ? '&sort=' . urlencode($sort) : '');
                        ?>
                        <a href="<?= htmlspecialchars($c_url, ENT_QUOTES, 'UTF-8') ?>"
                            <?= $is_cat_active ? 'aria-current="true"' : '' ?>
                            class="flex items-center gap-2.5 h-10 px-3 rounded-lg text-sm font-medium transition-colors <?= $is_cat_active ? 'bg-primary text-white font-semibold' : 'text-slate-700 dark:text-slate-300 hover:bg-slate-200/60 dark:hover:bg-slate-800' ?>">
                            <i class="<?= htmlspecialchars($cat_fa_icon($c_name . ' ' . $c_slug), ENT_QUOTES, 'UTF-8') ?> w-4 text-center text-xs shrink-0" aria-hidden="true"></i>
                            <span class="truncate" title="<?= htmlspecialchars($c_name, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($c_name, ENT_QUOTES, 'UTF-8') ?></span>
                        </a>
                    <?php endforeach; ?>
                </nav>
            </div>

            <div class="rounded-xl bg-slate-900 dark:bg-slate-800 text-white p-4">
                <p class="text-xs font-medium text-slate-400">Info pengiriman</p>
                <p class="mt-1 text-sm font-semibold leading-snug">Gratis ongkir untuk wilayah Cirebon Kota</p>
                <a href="<?= BASE_URL ?>about"
                    class="mt-3 inline-block text-xs font-medium text-blue-300 hover:text-white underline underline-offset-4 transition-colors">
                    Pelajari selengkapnya
                </a>
            </div>
        </aside>

        <!-- Product Catalog Area -->
        <section class="flex-1 min-w-0 flex flex-col gap-6">
            <!-- Top Search & Sort Toolbar (visible on ALL screen sizes including desktop) -->
            <div class="flex flex-col sm:flex-row gap-3 items-stretch sm:items-center justify-between">
                <form action="<?= BASE_URL ?>market" method="GET" role="search" class="relative flex-1 max-w-md">
                    <?php if ($has_category_filter): ?>
                        <input type="hidden" name="category" value="<?= htmlspecialchars($resolved_cat_slug, ENT_QUOTES, 'UTF-8') ?>">
                    <?php endif; ?>
                    <?php if ($sort !== ''): ?>
                        <input type="hidden" name="sort" value="<?= htmlspecialchars($sort, ENT_QUOTES, 'UTF-8') ?>">
                    <?php endif; ?>
                    <span class="absolute left-3 top-1/2 -translate-y-1/2 material-symbols-outlined !text-[18px] text-slate-400 pointer-events-none" aria-hidden="true">search</span>
                    <input name="search" type="search"
                        aria-label="Cari produk"
                        value="<?= htmlspecialchars($search_raw, ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Cari produk"
                        class="w-full h-10 pl-9 pr-3 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm text-slate-900 dark:text-white placeholder:text-slate-400 focus:ring-2 focus:ring-primary/30 focus:border-primary" />
                </form>

                <div class="flex items-center gap-2.5">
                    <!-- Mobile Category Select -->
                    <select id="category-mobile" aria-label="Filter kategori"
                        onchange="window.location.href = updateQueryStringParameter('category', this.value)"
                        class="md:hidden flex-1 h-10 px-3 pr-8 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm font-medium text-slate-700 dark:text-slate-200 focus:ring-2 focus:ring-primary/30 focus:border-primary">
                        <option value="" <?= !$has_category_filter ? 'selected' : '' ?>>Semua kategori</option>
                        <?php foreach ($categories as $cat):
                            $c_slug = (string) ($cat['slug'] ?? '');
                            $c_name = (string) ($cat['name'] ?? '');
                            ?>
                            <option value="<?= htmlspecialchars($c_slug, ENT_QUOTES, 'UTF-8') ?>" <?= ($has_category_filter && $resolved_cat_slug === $c_slug) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c_name, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <!-- Sort Select -->
                    <select id="sort-select" aria-label="Urutkan produk"
                        onchange="window.location.href = updateQueryStringParameter('sort', this.value)"
                        class="h-10 px-3 pr-8 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm font-medium text-slate-700 dark:text-slate-200 focus:ring-2 focus:ring-primary/30 focus:border-primary">
                        <option value="" <?= $sort === '' ? 'selected' : '' ?>>Rekomendasi</option>
                        <option value="price_asc" <?= $sort === 'price_asc' ? 'selected' : '' ?>>Harga terendah</option>
                        <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Harga tertinggi</option>
                        <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Nama A–Z</option>
                    </select>
                </div>
            </div>

            <!-- Best Seller Section -->
            <?php if (!empty($best_seller_rows)): ?>
                <div>
                    <h2 class="text-base sm:text-lg font-bold text-slate-900 dark:text-white mb-4 flex items-center gap-2">
                        <i class="fa-solid fa-fire text-amber-500 text-sm" aria-hidden="true"></i>
                        <span>Produk terlaris</span>
                    </h2>
                    <div class="grid grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-5">
                        <?php foreach ($best_seller_rows as $bs_product):
                            $render_product_card($bs_product, true);
                        endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- All / Filtered Products -->
            <div>
                <div class="flex items-baseline justify-between gap-4 mb-4">
                    <h1 class="text-base sm:text-lg font-bold text-slate-900 dark:text-white">
                        <?php if ($has_search_filter): ?>
                            Hasil pencarian &ldquo;<?= htmlspecialchars($search_raw, ENT_QUOTES, 'UTF-8') ?>&rdquo;
                        <?php elseif ($has_category_filter):
                            $active_cat_title = $resolved_cat_slug;
                            foreach ($categories as $cat) {
                                if (($cat['slug'] ?? '') === $resolved_cat_slug) {
                                    $active_cat_title = (string) $cat['name'];
                                    break;
                                }
                            }
                            echo htmlspecialchars($active_cat_title, ENT_QUOTES, 'UTF-8');
                        else: ?>
                            Semua produk
                        <?php endif; ?>
                    </h1>
                    <span class="text-xs text-slate-500 dark:text-slate-400 tabular-nums whitespace-nowrap">
                        <?= count($product_rows) ?> produk
                    </span>
                </div>

                <?php if (!empty($product_rows)): ?>
                    <div class="grid grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-5">
                        <?php foreach ($product_rows as $product):
                            $render_product_card($product, false);
                        endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900/60 py-14 px-6 text-center">
                        <span class="material-symbols-outlined text-4xl text-slate-300 dark:text-slate-600 mb-3 block" aria-hidden="true">search_off</span>
                        <h3 class="text-base font-semibold text-slate-900 dark:text-white">Produk tidak ditemukan</h3>
                        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Coba kata kunci lain atau pilih kategori berbeda</p>
                        <?php if ($has_search_filter || $has_category_filter): ?>
                            <a href="<?= BASE_URL ?>market"
                                class="mt-4 inline-flex items-center justify-center h-9 px-4 rounded-lg bg-primary text-white text-sm font-medium hover:bg-blue-800 transition-colors">
                                Reset filter
                            </a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <script>
        function updateQueryStringParameter(key, value) {
            const url = new URL(window.location.href);
            if (value) {
                url.searchParams.set(key, value);
            } else {
                url.searchParams.delete(key);
            }
            if (url.searchParams.has('page')) {
                url.searchParams.set('page', '1');
            }
            return url.toString();
        }

        function updateWeight(btn, change) {
            const article = btn.closest('article');
            if (!article) return;
            const weightDisplay = article.querySelector('.weight-display');
            const totalPriceDisplay = article.querySelector('.total-price-display');
            const unitPrice = parseFloat(article.dataset.price) || 0;
            const unit = article.dataset.unit || 'kg';
            const isIntegerUnit = (unit === 'pcs' || unit === 'box' || unit === 'porsi' || unit === 'paket');
            const maxStock = parseFloat(article.dataset.stock) || 0;
            const isPreorder = article.dataset.preorder === '1';

            if (!isPreorder && maxStock <= 0) return;

            let currentWeight = parseFloat(weightDisplay.innerText) || (isIntegerUnit ? 1 : 0.5);
            let newWeight = currentWeight + change;

            if (!isPreorder && newWeight > maxStock) newWeight = maxStock;
            const min = isIntegerUnit ? 1 : 0.5;
            if (newWeight < min) newWeight = min;

            weightDisplay.innerText = isIntegerUnit ? String(Math.round(newWeight)) : newWeight.toFixed(1);
            totalPriceDisplay.innerText = new Intl.NumberFormat('id-ID').format(Math.round(unitPrice * newWeight));
        }

        function readCart() {
            try {
                const cart = JSON.parse(localStorage.getItem('cart'));
                return Array.isArray(cart) ? cart : [];
            } catch (e) {
                return [];
            }
        }

        function addToCart(btn) {
            const article = btn.closest('article');
            if (!article) return;
            const isPreorder = article.dataset.preorder === '1';
            const maxStock = parseFloat(article.dataset.stock) || 0;
            if (!isPreorder && maxStock <= 0) return;

            const id = article.dataset.id;
            const name = article.dataset.name;
            const image = article.dataset.image;
            const category = article.dataset.category;
            const unit = article.dataset.unit;
            const unitPrice = parseFloat(article.dataset.price) || 0;
            const weight = parseFloat(article.querySelector('.weight-display').innerText) || 1;
            const totalPrice = unitPrice * weight;

            const cart = readCart();
            cart.push({
                product_id: id,
                name: name,
                image: image,
                price: unitPrice,
                weight: weight,
                unit: unit,
                category: category,
                total_price: totalPrice,
                added_at: Date.now()
            });

            localStorage.setItem('cart', JSON.stringify(cart));
            updateCartBadge();
            updateCartFab();
            showToast();
        }

        function updateCartBadge() {
            const cart = readCart();
            const badge = document.getElementById('cart-badge-header');
            if (!badge) return;
            badge.classList.toggle('hidden', cart.length === 0);
        }

        let toastTimer = null;
        function showToast() {
            const toast = document.getElementById('toast');
            if (!toast) return;
            clearTimeout(toastTimer);
            toast.classList.remove('opacity-0', 'invisible', 'translate-y-3');
            toastTimer = setTimeout(() => {
                toast.classList.add('opacity-0', 'invisible', 'translate-y-3');
            }, 3000);
        }

        function updateCartFab() {
            const n = readCart().length;
            const fab = document.getElementById('cart-fab');
            if (!fab) return;
            const show = n > 0;
            const countEl = document.getElementById('cart-fab-count');
            if (countEl) countEl.textContent = n > 99 ? '99+' : String(n);
            fab.setAttribute('aria-label', show ? 'Lihat keranjang, ' + n + ' produk' : 'Lihat keranjang');
            fab.classList.toggle('opacity-0', !show);
            fab.classList.toggle('invisible', !show);
            fab.classList.toggle('translate-y-3', !show);
            fab.classList.toggle('pointer-events-none', !show);
            document.body.style.paddingBottom = show ? 'calc(5rem + env(safe-area-inset-bottom, 0px))' : '';
        }

        window.addEventListener('storage', updateCartFab);
        window.addEventListener('pageshow', updateCartFab);
        updateCartBadge();
        updateCartFab();
    </script>
    <?php include ROOT_PATH . "includes/public_footer.php"; ?>
</body>

</html>
