<?php
require("../auth_session.php");
require_once dirname(dirname(__DIR__)) . "/config/init.php";
require(ROOT_PATH . "includes/admin/notification_logic.php");

$error = '';
$success = '';

// CSRF: tolak POST tanpa token yang valid (tanpa memproses data).
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !csrf_valid(csrf_request_token())) {
    $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
    $_SESSION['status_type'] = "error";
    header("Location: adjust");
    exit();
}

$reason_labels = [
    'Restock'   => ['label' => 'Stok Masuk',   'group' => 'in',     'icon' => 'fa-box-open',          'class' => 'bg-emerald-50 text-emerald-700 border border-emerald-200/70 dark:bg-emerald-900/25 dark:text-emerald-300 dark:border-emerald-800/50'],
    'Initial'   => ['label' => 'Stok Awal',    'group' => 'in',     'icon' => 'fa-flag',              'class' => 'bg-slate-100 text-slate-700 border border-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:border-slate-700'],
    'Return'    => ['label' => 'Retur',        'group' => 'in',     'icon' => 'fa-rotate-left',       'class' => 'bg-sky-50 text-sky-700 border border-sky-200/70 dark:bg-sky-900/25 dark:text-sky-300 dark:border-sky-800/50'],
    'Opname'    => ['label' => 'Opname',       'group' => 'opname', 'icon' => 'fa-clipboard-check',   'class' => 'bg-blue-50 text-blue-700 border border-blue-200/70 dark:bg-blue-900/25 dark:text-blue-300 dark:border-blue-800/50'],
    'Shrinkage' => ['label' => 'Susut Air',    'group' => 'out',    'icon' => 'fa-droplet-slash',     'class' => 'bg-amber-50 text-amber-700 border border-amber-200/70 dark:bg-amber-900/25 dark:text-amber-300 dark:border-amber-800/50'],
    'Spoilage'  => ['label' => 'Mati / Busuk', 'group' => 'out',    'icon' => 'fa-triangle-exclamation', 'class' => 'bg-red-50 text-red-700 border border-red-200/70 dark:bg-red-900/25 dark:text-red-300 dark:border-red-800/50'],
];
$allowed_form_reasons = ['Restock', 'Return', 'Opname', 'Shrinkage', 'Spoilage'];

// Helper format angka rapi (tanpa nol berlebih di belakang koma)
function lb_fmt_qty($n): string
{
    $s = number_format((float) $n, 2, ',', '.');
    return rtrim(rtrim($s, '0'), ',');
}

// Handle Post Adjustment
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['adjust_stock'])) {
    $product_id = intval($_POST['product_id']);
    $qty_raw = floatval(str_replace(',', '.', (string) ($_POST['qty_adjusted'] ?? 0)));
    $reason = trim((string) ($_POST['reason'] ?? ''));
    $notes = trim((string) ($_POST['notes'] ?? ''));
    if (mb_strlen($notes) > 255) {
        $notes = mb_substr($notes, 0, 255);
    }
    $admin_id = intval($_SESSION['user_id']);

    if ($product_id > 0 && $qty_raw != 0 && in_array($reason, $allowed_form_reasons, true)) {
        // Normalisasi arah tanda sesuai tipe mutasi agar tidak salah tambah/kurang
        if (in_array($reason, ['Restock', 'Return'], true)) {
            $qty_adjusted = abs($qty_raw);
        } elseif (in_array($reason, ['Shrinkage', 'Spoilage'], true)) {
            $qty_adjusted = -abs($qty_raw);
        } else {
            $qty_adjusted = $qty_raw;
        }

        $conn->begin_transaction();
        try {
            $notes_param = $notes !== '' ? $notes : null;
            $stmt = $conn->prepare("INSERT INTO stock_adjustments (product_id, qty_adjusted, reason, notes, admin_id) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("idssi", $product_id, $qty_adjusted, $reason, $notes_param, $admin_id);
            $stmt->execute();

            $stmt = $conn->prepare("UPDATE products SET stock = stock + ? WHERE id = ?");
            $stmt->bind_param("di", $qty_adjusted, $product_id);
            $stmt->execute();

            $conn->commit();
            $sign = $qty_adjusted > 0 ? '+' : '';
            $reason_text = $reason_labels[$reason]['label'] ?? $reason;
            if (function_exists('log_activity')) {
                log_activity("STOCK_ADJUST", "$reason_text produk ID $product_id: {$sign}{$qty_adjusted}" . ($notes !== '' ? " ($notes)" : ''));
            }
            $_SESSION['status_msg'] = "Mutasi stok ($reason_text: {$sign}" . lb_fmt_qty($qty_adjusted) . ") berhasil dicatat.";
            $_SESSION['status_type'] = "success";
            header("Location: adjust?product_id=" . $product_id);
            exit();
        } catch (Exception $e) {
            $conn->rollback();
            error_log('[adjust] ' . $e->getMessage());
            $error = "Penyesuaian stok belum tersimpan. Tidak ada perubahan yang disimpan, coba lagi.";
        }
    } else {
        $error = "Data tidak valid. Pastikan produk, jumlah (tidak 0), dan jenis mutasi sudah dipilih.";
    }
}

// Fetch adjustments history
$q = "SELECT sa.*, p.name as product_name, p.unit, u.full_name as admin_name 
      FROM stock_adjustments sa 
      JOIN products p ON sa.product_id = p.id 
      LEFT JOIN users u ON sa.admin_id = u.id 
      ORDER BY sa.date DESC LIMIT 100";
$adjustments_res = $conn->query($q);
$adjustments = [];
$stat_in = 0.0;
$stat_out = 0.0;
$stat_in_count = 0;
$stat_out_count = 0;
if ($adjustments_res) {
    while ($row = $adjustments_res->fetch_assoc()) {
        $adjustments[] = $row;
        $qty = (float) $row['qty_adjusted'];
        if ($qty > 0) {
            $stat_in += $qty;
            $stat_in_count++;
        } elseif ($qty < 0) {
            $stat_out += abs($qty);
            $stat_out_count++;
        }
    }
}

// Fetch products for dropdown
$products_res = $conn->query("SELECT id, name, stock, unit FROM products WHERE is_package = 0 AND status = 'active' ORDER BY name ASC");
$products = [];
$products_map = [];
$preselect_id = isset($_GET['product_id']) ? intval($_GET['product_id']) : 0;
$preselect_label = 'Pilih Produk';
$preselect_product = null;
if ($products_res) {
    while ($p = $products_res->fetch_assoc()) {
        $pid = (int) $p['id'];
        $products[] = $p;
        $products_map[$pid] = [
            'id' => $pid,
            'name' => $p['name'],
            'stock' => (float) $p['stock'],
            'unit' => $p['unit'] ?: 'kg',
        ];
        if ($pid === $preselect_id) {
            $preselect_label = $p['name'];
            $preselect_product = $products_map[$pid];
        }
    }
}
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Mutasi &amp; Penyesuaian Stok - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />
    <script id="tailwind-config">
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#1d4ed8",
                        "background-light": "#f7f8fa",
                        "background-dark": "#0b1120",
                        "surface-light": "#ffffff",
                        "surface-dark": "#111827",
                    },
                    fontFamily: {
                        "display": ["Plus Jakarta Sans", "system-ui", "sans-serif"],
                        "mono": ["JetBrains Mono", "monospace"],
                    },
                },
            },
        }
    </script>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-700 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php $page_title = "Mutasi & Penyesuaian Stok";
        include ROOT_PATH . "includes/admin/header.php"; ?>
        <div class="flex-1 lg:overflow-y-auto p-4 md:p-6 scroll-smooth">
            <div class="max-w-full mx-auto flex flex-col gap-5">

                <!-- Top Context Row -->
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-3 min-w-0">
                        <a href="../products"
                            class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-700 text-xs font-medium text-slate-600 dark:text-slate-300 hover:text-primary hover:border-primary/40 transition-colors">
                            <i class="fa-solid fa-arrow-left text-[11px]" aria-hidden="true"></i>
                            Daftar Produk
                        </a>
                        <a href="../report_stock"
                            class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg text-xs font-medium text-slate-500 dark:text-slate-400 hover:text-primary transition-colors">
                            <i class="fa-solid fa-chart-column text-[11px]" aria-hidden="true"></i>
                            Laporan Stok
                        </a>
                    </div>
                    <?php if ($preselect_product): ?>
                        <span class="inline-flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400">
                            Fokus produk:
                            <strong class="text-slate-900 dark:text-white font-semibold"><?= htmlspecialchars($preselect_product['name']) ?></strong>
                            <a href="adjust" class="text-primary hover:underline ml-1">Reset</a>
                        </span>
                    <?php endif; ?>
                </div>

                <?php if ($error !== ''): ?>
                    <div role="alert"
                        class="flex items-center gap-2.5 rounded-xl border border-red-200 bg-red-50 dark:bg-red-900/20 dark:border-red-800/50 px-4 py-3 text-xs font-medium text-red-700 dark:text-red-300">
                        <i class="fa-solid fa-circle-exclamation shrink-0" aria-hidden="true"></i>
                        <span><?= htmlspecialchars($error) ?></span>
                    </div>
                <?php endif; ?>

                <!-- Summary KPI Strip (with Font Awesome watermark icons + hover pulse) -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                        <i class="fa-solid fa-arrows-rotate lb-kpi-bg-icon text-blue-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total Mutasi Tercatat</p>
                            <h3 class="text-2xl font-bold text-slate-900 dark:text-white mt-1.5 tabular-nums whitespace-nowrap">
                                <?= count($adjustments) ?>
                                <span class="text-xs font-medium text-slate-400">transaksi</span>
                            </h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">100 riwayat terbaru</p>
                        </div>
                    </div>

                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                        <i class="fa-solid fa-arrow-trend-up lb-kpi-bg-icon text-emerald-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total Stok Masuk</p>
                            <h3 class="text-2xl font-bold text-emerald-600 dark:text-emerald-400 mt-1.5 tabular-nums whitespace-nowrap">
                                +<?= lb_fmt_qty($stat_in) ?>
                                <span class="text-xs font-medium text-slate-400">unit</span>
                            </h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 tabular-nums"><?= $stat_in_count ?> kali penambahan</p>
                        </div>
                    </div>

                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                        <i class="fa-solid fa-arrow-trend-down lb-kpi-bg-icon text-rose-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total Keluar / Susut</p>
                            <h3 class="text-2xl font-bold text-rose-600 dark:text-rose-400 mt-1.5 tabular-nums whitespace-nowrap">
                                -<?= lb_fmt_qty($stat_out) ?>
                                <span class="text-xs font-medium text-slate-400">unit</span>
                            </h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 tabular-nums"><?= $stat_out_count ?> kali pengurangan</p>
                        </div>
                    </div>
                </div>

                <!-- Main Grid -->
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

                    <!-- Left: Adjustment Form -->
                    <div class="lg:col-span-4">
                        <section class="lb-glass-card rounded-xl border border-slate-200/80 dark:border-slate-800 p-5">
                            <div class="mb-5">
                                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Catat Mutasi Stok</h2>
                                <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">Perubahan stok dihitung atomik dan langsung tercatat di laporan.</p>
                            </div>

                            <form method="POST" class="flex flex-col gap-4" id="adjust-form">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="adjust_stock" value="1">

                                <!-- Produk Selector -->
                                <div>
                                    <label for="product-select"
                                        class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Produk</label>
                                    <div class="custom-select-wrapper relative" id="product-select-wrapper">
                                        <select name="product_id" id="product-select" required class="hidden">
                                            <option value="">Pilih Produk</option>
                                            <?php foreach ($products as $p): ?>
                                                <option value="<?= (int) $p['id'] ?>" <?= ((int) $p['id'] === $preselect_id) ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($p['name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full h-9 flex items-center justify-between rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 text-slate-900 dark:text-white px-3 text-xs font-medium focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors text-left">
                                            <span class="selected-label truncate"><?= htmlspecialchars($preselect_label) ?></span>
                                            <i class="fa-solid fa-chevron-down text-[10px] text-slate-400 selected-icon transition-transform shrink-0 ml-2" aria-hidden="true"></i>
                                        </button>
                                        <div
                                            class="custom-select-options lb-glass-dropdown hidden absolute z-[110] w-full mt-1.5 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg opacity-0 translate-y-1 transition-all duration-150 overflow-hidden">
                                            <div class="p-2 border-b border-slate-100 dark:border-slate-700">
                                                <div class="relative">
                                                    <i class="fa-solid fa-magnifying-glass absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-400 text-[11px]" aria-hidden="true"></i>
                                                    <input type="text" placeholder="Cari produk..."
                                                        class="custom-select-search w-full h-8 pl-8 pr-3 text-xs bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:ring-1 focus:ring-primary/30 focus:border-primary text-slate-700 dark:text-white"
                                                        onclick="event.stopPropagation()">
                                                </div>
                                            </div>
                                            <div class="max-h-56 overflow-y-auto p-1.5 dropdown-options-scroll">
                                                <?php foreach ($products as $p):
                                                    $is_sel = ((int) $p['id'] === $preselect_id);
                                                    ?>
                                                    <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-xs flex items-center justify-between gap-2 <?= $is_sel ? 'bg-primary/10 text-primary font-semibold' : '' ?>"
                                                        data-value="<?= (int) $p['id'] ?>">
                                                        <span class="truncate"><?= htmlspecialchars($p['name']) ?></span>
                                                        <span class="text-[11px] font-mono text-slate-400 shrink-0 tabular-nums"><?= lb_fmt_qty($p['stock']) ?> <?= htmlspecialchars($p['unit']) ?></span>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Live Stock Preview -->
                                    <div id="stock-preview"
                                        class="mt-2.5 rounded-lg bg-slate-50 dark:bg-slate-800/60 border border-slate-200/70 dark:border-slate-700/70 px-3 py-2.5 flex items-center justify-between gap-2 <?= $preselect_product ? '' : 'hidden' ?>">
                                        <div class="text-[11px] text-slate-500 dark:text-slate-400">
                                            Stok saat ini
                                            <div class="text-sm font-semibold text-slate-900 dark:text-white tabular-nums mt-0.5" id="preview-current">
                                                <?= $preselect_product ? lb_fmt_qty($preselect_product['stock']) . ' ' . htmlspecialchars($preselect_product['unit']) : '-' ?>
                                            </div>
                                        </div>
                                        <i class="fa-solid fa-arrow-right text-[10px] text-slate-300 dark:text-slate-600" aria-hidden="true"></i>
                                        <div class="text-[11px] text-slate-500 dark:text-slate-400 text-right">
                                            Estimasi akhir
                                            <div class="text-sm font-bold text-primary tabular-nums mt-0.5" id="preview-after">
                                                <?= $preselect_product ? lb_fmt_qty($preselect_product['stock']) . ' ' . htmlspecialchars($preselect_product['unit']) : '-' ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Jenis Mutasi (Segmented Radio Cards) -->
                                <div>
                                    <span class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Jenis Mutasi</span>
                                    <div class="grid grid-cols-2 gap-2" id="reason-group">
                                        <label class="cursor-pointer rounded-lg border border-slate-200 dark:border-slate-700 px-2.5 py-2 flex items-center gap-2 text-xs font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800/70 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/70 has-[:checked]:text-emerald-700 dark:has-[:checked]:bg-emerald-900/25 dark:has-[:checked]:text-emerald-300">
                                            <input type="radio" name="reason" value="Restock" class="sr-only" checked>
                                            <i class="fa-solid fa-box-open text-[11px] text-emerald-600 dark:text-emerald-400 w-3.5 text-center" aria-hidden="true"></i>
                                            <span class="truncate">Stok Masuk</span>
                                        </label>
                                        <label class="cursor-pointer rounded-lg border border-slate-200 dark:border-slate-700 px-2.5 py-2 flex items-center gap-2 text-xs font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800/70 transition-colors has-[:checked]:border-sky-500 has-[:checked]:bg-sky-50/70 has-[:checked]:text-sky-700 dark:has-[:checked]:bg-sky-900/25 dark:has-[:checked]:text-sky-300">
                                            <input type="radio" name="reason" value="Return" class="sr-only">
                                            <i class="fa-solid fa-rotate-left text-[11px] text-sky-600 dark:text-sky-400 w-3.5 text-center" aria-hidden="true"></i>
                                            <span class="truncate">Retur</span>
                                        </label>
                                        <label class="cursor-pointer rounded-lg border border-slate-200 dark:border-slate-700 px-2.5 py-2 flex items-center gap-2 text-xs font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800/70 transition-colors has-[:checked]:border-amber-500 has-[:checked]:bg-amber-50/70 has-[:checked]:text-amber-700 dark:has-[:checked]:bg-amber-900/25 dark:has-[:checked]:text-amber-300">
                                            <input type="radio" name="reason" value="Shrinkage" class="sr-only">
                                            <i class="fa-solid fa-droplet-slash text-[11px] text-amber-600 dark:text-amber-400 w-3.5 text-center" aria-hidden="true"></i>
                                            <span class="truncate">Susut Air</span>
                                        </label>
                                        <label class="cursor-pointer rounded-lg border border-slate-200 dark:border-slate-700 px-2.5 py-2 flex items-center gap-2 text-xs font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800/70 transition-colors has-[:checked]:border-red-500 has-[:checked]:bg-red-50/70 has-[:checked]:text-red-700 dark:has-[:checked]:bg-red-900/25 dark:has-[:checked]:text-red-300">
                                            <input type="radio" name="reason" value="Spoilage" class="sr-only">
                                            <i class="fa-solid fa-triangle-exclamation text-[11px] text-red-600 dark:text-red-400 w-3.5 text-center" aria-hidden="true"></i>
                                            <span class="truncate">Mati / Busuk</span>
                                        </label>
                                        <label class="col-span-2 cursor-pointer rounded-lg border border-slate-200 dark:border-slate-700 px-2.5 py-2 flex items-center gap-2 text-xs font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800/70 transition-colors has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50/70 has-[:checked]:text-blue-700 dark:has-[:checked]:bg-blue-900/25 dark:has-[:checked]:text-blue-300">
                                            <input type="radio" name="reason" value="Opname" class="sr-only">
                                            <i class="fa-solid fa-clipboard-check text-[11px] text-blue-600 dark:text-blue-400 w-3.5 text-center" aria-hidden="true"></i>
                                            <span>Opname (Selisih Hitung +/-)</span>
                                        </label>
                                    </div>
                                </div>

                                <!-- Jumlah -->
                                <div>
                                    <div class="flex items-center justify-between mb-1.5">
                                        <label for="qty-input"
                                            class="block text-xs font-medium text-slate-700 dark:text-slate-300">Jumlah</label>
                                        <div class="flex items-center gap-1" id="quick-qty-btns">
                                            <?php foreach ([1, 5, 10, 25] as $step): ?>
                                                <button type="button" data-step="<?= $step ?>"
                                                    class="quick-qty-btn px-1.5 py-0.5 rounded text-[10px] font-mono font-medium bg-slate-100 hover:bg-primary/10 hover:text-primary dark:bg-slate-800 dark:hover:bg-primary/20 text-slate-600 dark:text-slate-300 transition-colors">
                                                    +<?= $step ?>
                                                </button>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                    <div class="relative flex items-center">
                                        <span id="qty-sign-badge"
                                            class="absolute left-3 text-xs font-mono font-semibold text-emerald-600 select-none">+</span>
                                        <input type="number" step="0.1" name="qty_adjusted" id="qty-input" required
                                            placeholder="0"
                                            class="w-full h-9 pl-7 pr-12 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 text-sm font-mono font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary tabular-nums">
                                        <span id="qty-unit-badge"
                                            class="absolute right-3 text-[11px] font-medium text-slate-400 select-none">
                                            <?= $preselect_product ? htmlspecialchars($preselect_product['unit']) : 'unit' ?>
                                        </span>
                                    </div>
                                    <p id="qty-hint" class="text-[11px] text-slate-500 dark:text-slate-400 mt-1.5">
                                        Otomatis menambah stok saat disimpan.
                                    </p>
                                </div>

                                <!-- Catatan -->
                                <div>
                                    <label for="adjust-notes"
                                        class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Catatan <span class="text-slate-400 font-normal">(Opsional)</span></label>
                                    <input id="adjust-notes" type="text" name="notes" maxlength="255"
                                        placeholder="Contoh: Nota supplier #123 / opname sore"
                                        class="w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 text-xs text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary px-3">
                                </div>

                                <button type="submit"
                                    class="w-full h-9 bg-primary text-white px-4 rounded-lg hover:bg-blue-700 transition-colors text-xs font-semibold flex items-center justify-center gap-2 mt-1">
                                    <i class="fa-solid fa-check text-[11px]" aria-hidden="true"></i>
                                    Simpan Mutasi Stok
                                </button>
                            </form>
                        </section>
                    </div>

                    <!-- Right: History Table -->
                    <div class="lg:col-span-8 min-w-0">
                        <section class="lb-glass-card rounded-xl border border-slate-200/80 dark:border-slate-800 overflow-hidden">
                            <div class="px-5 py-4 border-b border-slate-200/80 dark:border-slate-800 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div>
                                    <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Riwayat Mutasi Stok</h2>
                                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">Menampilkan hingga 100 aktivitas terbaru.</p>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    <!-- Filter Pills -->
                                    <div class="inline-flex rounded-lg bg-slate-100 dark:bg-slate-800 p-0.5 text-[11px] font-medium" id="history-filters">
                                        <button type="button" data-filter="all"
                                            class="filter-pill px-2.5 py-1 rounded-md bg-white dark:bg-slate-700 text-slate-900 dark:text-white shadow-sm transition-colors">Semua</button>
                                        <button type="button" data-filter="in"
                                            class="filter-pill px-2.5 py-1 rounded-md text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white transition-colors">Masuk</button>
                                        <button type="button" data-filter="out"
                                            class="filter-pill px-2.5 py-1 rounded-md text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white transition-colors">Keluar</button>
                                        <button type="button" data-filter="opname"
                                            class="filter-pill px-2.5 py-1 rounded-md text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white transition-colors">Opname</button>
                                    </div>

                                    <!-- Quick Search -->
                                    <div class="relative">
                                        <i class="fa-solid fa-magnifying-glass absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-400 text-[10px]" aria-hidden="true"></i>
                                        <input type="text" id="history-search" placeholder="Cari riwayat..."
                                            class="h-8 w-40 sm:w-44 pl-7 pr-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-xs text-slate-700 dark:text-slate-200 focus:ring-1 focus:ring-primary/30 focus:border-primary">
                                    </div>
                                </div>
                            </div>

                            <div class="overflow-x-auto">
                                <table class="w-full text-left text-xs text-slate-600 dark:text-slate-400" id="history-table">
                                    <thead class="bg-slate-50/80 dark:bg-slate-800/50 text-[11px] font-semibold text-slate-500 dark:text-slate-400 border-b border-slate-200/80 dark:border-slate-800">
                                        <tr>
                                            <th class="px-5 py-3">Tanggal</th>
                                            <th class="px-4 py-3">Produk</th>
                                            <th class="px-4 py-3 text-right">Jumlah</th>
                                            <th class="px-4 py-3">Jenis</th>
                                            <th class="px-4 py-3">Catatan</th>
                                            <th class="px-5 py-3">Admin</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800/80">
                                        <?php foreach ($adjustments as $row):
                                            $r_meta = $reason_labels[$row['reason']] ?? ['label' => $row['reason'], 'group' => 'opname', 'icon' => 'fa-circle-dot', 'class' => 'bg-slate-100 text-slate-700'];
                                            $qty = (float) $row['qty_adjusted'];
                                            $search_blob = strtolower($row['product_name'] . ' ' . ($row['notes'] ?? '') . ' ' . ($row['admin_name'] ?? '') . ' ' . $r_meta['label']);
                                            ?>
                                            <tr class="history-row hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors"
                                                data-group="<?= htmlspecialchars($r_meta['group']) ?>"
                                                data-search="<?= htmlspecialchars($search_blob, ENT_QUOTES, 'UTF-8') ?>">
                                                <td class="px-5 py-3 whitespace-nowrap font-mono text-[11px] text-slate-500 tabular-nums">
                                                    <?= date('d/m/Y H:i', strtotime($row['date'])) ?>
                                                </td>
                                                <td class="px-4 py-3">
                                                    <a href="adjust?product_id=<?= (int) $row['product_id'] ?>"
                                                        class="font-medium text-slate-900 dark:text-white hover:text-primary transition-colors">
                                                        <?= htmlspecialchars($row['product_name']) ?>
                                                    </a>
                                                </td>
                                                <td class="px-4 py-3 text-right whitespace-nowrap font-mono font-semibold tabular-nums <?= $qty < 0 ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400' ?>">
                                                    <?= ($qty > 0 ? '+' : '') . lb_fmt_qty($qty) ?>
                                                    <span class="font-normal text-slate-400 text-[11px]"><?= htmlspecialchars($row['unit']) ?></span>
                                                </td>
                                                <td class="px-4 py-3 whitespace-nowrap">
                                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md text-[11px] font-medium <?= $r_meta['class'] ?>">
                                                        <i class="fa-solid <?= $r_meta['icon'] ?> text-[9px]" aria-hidden="true"></i>
                                                        <?= htmlspecialchars($r_meta['label']) ?>
                                                    </span>
                                                </td>
                                                <td class="px-4 py-3 text-slate-500 dark:text-slate-400 max-w-[200px] truncate"
                                                    title="<?= htmlspecialchars((string) ($row['notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                                    <?= $row['notes'] ? htmlspecialchars($row['notes']) : '<span class="text-slate-300 dark:text-slate-600">—</span>' ?>
                                                </td>
                                                <td class="px-5 py-3 whitespace-nowrap text-slate-500 dark:text-slate-400">
                                                    <?= htmlspecialchars($row['admin_name'] ?: '—') ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <tr id="history-empty-row" class="<?= empty($adjustments) ? '' : 'hidden' ?>">
                                            <td colspan="6" class="px-5 py-12 text-center text-slate-400 dark:text-slate-500">
                                                <i class="fa-regular fa-clipboard text-2xl mb-2 block opacity-50" aria-hidden="true"></i>
                                                <span class="text-xs">Belum ada riwayat mutasi stok yang cocok.</span>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    </div>
                </div>

                <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
            </div>
        </div>
    </main>

    <script>
        (function () {
            const PRODUCTS = <?= json_encode($products_map, JSON_UNESCAPED_UNICODE) ?>;
            const productSelect = document.getElementById('product-select');
            const qtyInput = document.getElementById('qty-input');
            const signBadge = document.getElementById('qty-sign-badge');
            const unitBadge = document.getElementById('qty-unit-badge');
            const qtyHint = document.getElementById('qty-hint');
            const previewBox = document.getElementById('stock-preview');
            const previewCurrent = document.getElementById('preview-current');
            const previewAfter = document.getElementById('preview-after');

            const fmtQty = (n) => {
                const rounded = Math.round(n * 100) / 100;
                return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(rounded);
            };

            function getSelectedReason() {
                const checked = document.querySelector('input[name="reason"]:checked');
                return checked ? checked.value : 'Restock';
            }

            function updateReasonUI() {
                const reason = getSelectedReason();
                if (reason === 'Restock' || reason === 'Return') {
                    signBadge.textContent = '+';
                    signBadge.className = 'absolute left-3 text-xs font-mono font-semibold text-emerald-600 select-none';
                    qtyHint.textContent = 'Otomatis menambah stok saat disimpan.';
                } else if (reason === 'Shrinkage' || reason === 'Spoilage') {
                    signBadge.textContent = '−';
                    signBadge.className = 'absolute left-3 text-xs font-mono font-semibold text-rose-600 select-none';
                    qtyHint.textContent = 'Otomatis mengurangi stok saat disimpan.';
                } else {
                    signBadge.textContent = '±';
                    signBadge.className = 'absolute left-3 text-xs font-mono font-semibold text-blue-600 select-none';
                    qtyHint.textContent = 'Gunakan tanda minus (-) untuk mengurangi atau angka biasa untuk menambah.';
                }
                updatePreview();
            }

            function updatePreview() {
                const pid = parseInt(productSelect.value, 10);
                const prod = PRODUCTS[pid];
                if (!prod) {
                    previewBox.classList.add('hidden');
                    unitBadge.textContent = 'unit';
                    return;
                }

                previewBox.classList.remove('hidden');
                unitBadge.textContent = prod.unit;
                previewCurrent.textContent = fmtQty(prod.stock) + ' ' + prod.unit;

                const raw = parseFloat(qtyInput.value) || 0;
                const reason = getSelectedReason();
                let delta = raw;
                if (reason === 'Restock' || reason === 'Return') delta = Math.abs(raw);
                else if (reason === 'Shrinkage' || reason === 'Spoilage') delta = -Math.abs(raw);

                const after = prod.stock + delta;
                previewAfter.textContent = fmtQty(after) + ' ' + prod.unit;
                previewAfter.className = 'text-sm font-bold tabular-nums mt-0.5 ' + (
                    after < 0 ? 'text-rose-600' : (delta > 0 ? 'text-emerald-600' : (delta < 0 ? 'text-amber-600' : 'text-primary'))
                );
            }

            // Reason radio change
            document.querySelectorAll('input[name="reason"]').forEach(r => {
                r.addEventListener('change', updateReasonUI);
            });

            // Qty input & quick increment pills
            qtyInput.addEventListener('input', updatePreview);
            document.querySelectorAll('.quick-qty-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    const step = parseFloat(btn.dataset.step) || 1;
                    const current = Math.abs(parseFloat(qtyInput.value) || 0);
                    qtyInput.value = current + step;
                    updatePreview();
                });
            });

            // Sync custom select option clicks with preview
            const wrapper = document.getElementById('product-select-wrapper');
            if (wrapper) {
                wrapper.querySelectorAll('.custom-option').forEach(opt => {
                    opt.addEventListener('click', () => {
                        setTimeout(updatePreview, 30);
                    });
                });
            }
            productSelect.addEventListener('change', updatePreview);

            // Custom select search
            document.querySelectorAll('.custom-select-search').forEach(search => {
                search.addEventListener('input', function () {
                    const term = this.value.toLowerCase();
                    const opts = this.closest('.custom-select-wrapper').querySelectorAll('.custom-option');
                    opts.forEach(opt => {
                        opt.classList.toggle('hidden', !opt.innerText.toLowerCase().includes(term));
                    });
                });
                const w = search.closest('.custom-select-wrapper');
                const trigger = w.querySelector('.custom-select-trigger');
                if (trigger) {
                    trigger.addEventListener('click', () => {
                        setTimeout(() => {
                            if (!w.querySelector('.custom-select-options').classList.contains('hidden')) {
                                search.focus();
                            }
                        }, 100);
                    });
                }
            });

            // History filter pills & search
            let activeFilter = 'all';
            const searchInput = document.getElementById('history-search');
            const rows = Array.from(document.querySelectorAll('.history-row'));
            const emptyRow = document.getElementById('history-empty-row');

            function filterHistory() {
                const q = (searchInput.value || '').trim().toLowerCase();
                let visible = 0;
                rows.forEach(row => {
                    const matchGroup = (activeFilter === 'all') || (row.dataset.group === activeFilter);
                    const matchSearch = !q || (row.dataset.search || '').includes(q);
                    const show = matchGroup && matchSearch;
                    row.classList.toggle('hidden', !show);
                    if (show) visible++;
                });
                if (emptyRow) emptyRow.classList.toggle('hidden', visible > 0);
            }

            document.querySelectorAll('.filter-pill').forEach(pill => {
                pill.addEventListener('click', () => {
                    activeFilter = pill.dataset.filter;
                    document.querySelectorAll('.filter-pill').forEach(p => {
                        const active = p === pill;
                        p.className = active
                            ? 'filter-pill px-2.5 py-1 rounded-md bg-white dark:bg-slate-700 text-slate-900 dark:text-white shadow-sm transition-colors'
                            : 'filter-pill px-2.5 py-1 rounded-md text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white transition-colors';
                    });
                    filterHistory();
                });
            });
            searchInput.addEventListener('input', filterHistory);

            updateReasonUI();
        })();
    </script>
</body>

</html>
