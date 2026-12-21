<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";

// Set Week (Default to Today's ISO-8601 Week: YYYY-Www)
$raw_week = isset($_GET['week']) ? trim((string) $_GET['week']) : '';
if (preg_match('/^(\d{4})-W(0[1-9]|[1-4]\d|5[0-3])$/', $raw_week, $m)) {
    $year = (int) $m[1];
    $week = (int) $m[2];
    $week_param = $raw_week;
} else {
    $year = (int) date('o');
    $week = (int) date('W');
    $week_param = sprintf('%04d-W%02d', $year, $week);
}

// Parse Week to get Monday and Sunday
$dto = new DateTime();
$dto->setISODate($year, $week, 1);
$monday_date = $dto->format('Y-m-d');
$dto->modify('+6 days');
$sunday_date = $dto->format('Y-m-d');
$selected_date = $monday_date;

// Handle Form Submission
$success_msg = "";
$error_msg = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['targets']) && !csrf_valid(csrf_request_token())) {
    $error_msg = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['targets']) && is_array($_POST['targets'])) {
    $target_date = trim((string) ($_POST['target_date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $target_date)) {
        $target_date = $monday_date;
    }

    $targets = $_POST['targets'];
    $stmt = $conn->prepare("INSERT INTO weekly_sales_targets (product_id, start_date, target_qty_kg) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE target_qty_kg = VALUES(target_qty_kg)");

    $updated_count = 0;
    if ($stmt) {
        foreach ($targets as $p_id => $qty) {
            $pid = (int) $p_id;
            if ($pid <= 0 || !is_numeric($qty)) {
                continue;
            }
            $qty_f = (float) $qty;
            if (!is_finite($qty_f) || $qty_f < 0) {
                continue;
            }
            $stmt->bind_param("isd", $pid, $target_date, $qty_f);
            if ($stmt->execute()) {
                $updated_count++;
            }
        }
        $stmt->close();
    }

    if ($updated_count > 0) {
        $success_msg = "Berhasil menyimpan target mingguan untuk {$updated_count} produk.";
    } else {
        $error_msg = "Tidak ada data yang disimpan atau terjadi kesalahan.";
    }
}

// Fetch Products & Existing Targets (prepared statement)
$stmt_list = $conn->prepare("
    SELECT 
        p.id as product_id,
        p.name as product_name,
        p.image as product_image,
        p.price as product_price,
        p.stock as current_stock,
        c.name as category_name,
        wst.target_qty_kg as existing_target
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    LEFT JOIN weekly_sales_targets wst ON p.id = wst.product_id AND wst.start_date = ?
    WHERE p.status = 'active'
    ORDER BY p.stock DESC, p.name ASC
");
$rows = [];
$stat_products = 0;
$stat_total_target = 0.0;
$stat_est_revenue = 0.0;
if ($stmt_list) {
    $stmt_list->bind_param("s", $selected_date);
    $stmt_list->execute();
    $res = $stmt_list->get_result();
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
        $stat_products++;
        $qty_init = $r['existing_target'] !== null ? (float) $r['existing_target'] : 0.0;
        $stat_total_target += $qty_init;
        $stat_est_revenue += $qty_init * (float) $r['product_price'];
    }
    $stmt_list->close();
}
$allowed_img_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Input Target Mingguan - Admin Lapak Bangsawan</title>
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
                },
            },
        }
    </script>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">

    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>

    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php $page_title = "Input Target Mingguan"; include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 lg:overflow-y-auto scroll-smooth relative">
            <div class="w-full p-4 md:p-8 pb-24">

                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-5">
                    <div>
                        <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white">Target Mingguan</h1>
                        <p class="text-sm text-slate-500 dark:text-slate-400 mt-0.5 tabular-nums">
                            Periode <?= date('d M Y', strtotime($monday_date)) ?> – <?= date('d M Y', strtotime($sunday_date)) ?>
                        </p>
                    </div>
                    <a href="report_stock?week=<?= htmlspecialchars(urlencode($week_param), ENT_QUOTES, 'UTF-8') ?>"
                        class="inline-flex items-center justify-center gap-1.5 px-3.5 py-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-sm font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700/70 transition-colors shrink-0">
                        <span class="material-icons-round text-base text-slate-500" aria-hidden="true">history</span>
                        <span>Lihat Laporan</span>
                    </a>
                </div>

                <!-- Summary KPI Cards -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-5">
                    <div class="lb-kpi-card lb-glass-card rounded-xl border p-5">
                        <i class="fa-solid fa-boxes-stacked lb-kpi-bg-icon text-primary" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Produk aktif</p>
                            <p class="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums">
                                <?= number_format($stat_products, 0, ',', '.') ?>
                            </p>
                            <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">Masuk daftar target</p>
                        </div>
                    </div>

                    <div class="lb-kpi-card lb-glass-card rounded-xl border p-5">
                        <i class="fa-solid fa-bullseye lb-kpi-bg-icon text-amber-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Total target</p>
                            <p class="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums whitespace-nowrap">
                                <span id="summary-total-target"><?= number_format($stat_total_target, 1, ',', '.') ?></span> kg
                            </p>
                            <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">Akumulasi semua produk</p>
                        </div>
                    </div>

                    <div class="lb-kpi-card lb-glass-card rounded-xl border p-5">
                        <i class="fa-solid fa-wallet lb-kpi-bg-icon text-emerald-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Estimasi pendapatan</p>
                            <p class="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums whitespace-nowrap">
                                Rp <span id="summary-total-revenue"><?= number_format($stat_est_revenue, 0, ',', '.') ?></span>
                            </p>
                            <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">Berdasarkan harga jual saat ini</p>
                        </div>
                    </div>
                </div>

                <!-- Filter & Actions Bar -->
                <div class="lb-glass-card p-4 rounded-xl border mb-5">
                    <form id="dateForm" action="" method="GET" class="flex flex-col md:flex-row gap-3 items-stretch md:items-end justify-between">
                        <div class="w-full md:w-auto">
                            <label for="week-picker" class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1.5">Pilih minggu</label>
                            <div class="relative">
                                <span class="absolute left-3 top-1/2 -translate-y-1/2 material-icons-round text-slate-400 text-base pointer-events-none" aria-hidden="true">date_range</span>
                                <input id="week-picker" type="week" name="week"
                                    value="<?= htmlspecialchars($week_param, ENT_QUOTES, 'UTF-8') ?>"
                                    class="pl-9 pr-3 py-2 w-full md:w-56 text-sm bg-white/80 dark:bg-slate-800/80 border border-slate-200 dark:border-slate-700 rounded-lg focus:ring-2 focus:ring-primary/40 focus:border-primary text-slate-700 dark:text-white tabular-nums"
                                    onchange="document.getElementById('dateForm').submit()">
                            </div>
                        </div>
                        <div class="flex gap-2 w-full md:w-auto">
                            <button type="button" onclick="openModal()"
                                class="flex-1 md:flex-none inline-flex items-center justify-center gap-1.5 px-3.5 py-2 bg-primary hover:bg-blue-700 text-white rounded-lg text-sm font-medium transition-colors">
                                <span class="material-icons-round text-base" aria-hidden="true">bolt</span>
                                <span>Samakan Stok Aktual</span>
                            </button>
                            <button type="button" onclick="resetInput()"
                                class="flex-1 md:flex-none inline-flex items-center justify-center gap-1.5 px-3.5 py-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-700/70 text-slate-700 dark:text-slate-200 rounded-lg text-sm font-medium transition-colors">
                                <span class="material-icons-round text-base" aria-hidden="true">refresh</span>
                                <span>Reset</span>
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Bulk Input Form -->
                <form action="" method="POST" id="bulkForm">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="target_date" value="<?= htmlspecialchars($selected_date, ENT_QUOTES, 'UTF-8') ?>">

                    <div class="lb-glass-card rounded-xl border overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                                <thead class="bg-slate-50/80 dark:bg-slate-800/50 text-xs font-medium text-slate-500 dark:text-slate-400 border-b border-slate-200/80 dark:border-slate-700/70">
                                    <tr>
                                        <th class="px-4 sm:px-5 py-3 w-12">No</th>
                                        <th class="px-4 sm:px-5 py-3">Produk</th>
                                        <th class="px-4 sm:px-5 py-3 whitespace-nowrap">Stok gudang</th>
                                        <th class="px-4 sm:px-5 py-3 w-48 whitespace-nowrap">Target mingguan (kg)</th>
                                        <th class="px-4 sm:px-5 py-3 text-right whitespace-nowrap">Estimasi pendapatan</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-200/70 dark:divide-slate-800">
                                    <?php if (!empty($rows)): ?>
                                        <?php $no = 1; ?>
                                        <?php foreach ($rows as $row):
                                            $default_val = $row['existing_target'] !== null ? (float) $row['existing_target'] : 0;
                                            $prod_img = trim((string) ($row['product_image'] ?? ''));
                                            $prod_img_ext = strtolower(pathinfo($prod_img, PATHINFO_EXTENSION));
                                            $prod_img_ok = $prod_img !== '' && in_array($prod_img_ext, $allowed_img_exts, true);
                                            $prod_name = (string) ($row['product_name'] ?? '');
                                            $prod_cat = (string) ($row['category_name'] ?? '-');
                                            $stock_val = (float) ($row['current_stock'] ?? 0);
                                            ?>
                                            <tr class="hover:bg-slate-50/70 dark:hover:bg-slate-800/40 transition-colors">
                                                <td class="px-4 sm:px-5 py-3 text-slate-400 tabular-nums">
                                                    <?= $no++ ?>
                                                </td>
                                                <td class="px-4 sm:px-5 py-3 max-w-[280px]">
                                                    <div class="flex items-center gap-3 min-w-0">
                                                        <div class="size-10 rounded-lg bg-slate-100 dark:bg-slate-800 shrink-0 overflow-hidden border border-slate-200/70 dark:border-slate-700/70">
                                                            <?php if ($prod_img_ok): ?>
                                                                <img class="w-full h-full object-cover"
                                                                    src="../<?= htmlspecialchars($prod_img, ENT_QUOTES, 'UTF-8') ?>"
                                                                    alt="">
                                                            <?php else: ?>
                                                                <span class="material-icons-round text-slate-400 text-lg w-full h-full flex items-center justify-center" aria-hidden="true">image</span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="min-w-0">
                                                            <div class="font-medium text-slate-900 dark:text-white truncate"
                                                                title="<?= htmlspecialchars($prod_name, ENT_QUOTES, 'UTF-8') ?>">
                                                                <?= htmlspecialchars($prod_name, ENT_QUOTES, 'UTF-8') ?>
                                                            </div>
                                                            <div class="text-xs text-slate-500 dark:text-slate-400 truncate"><?= htmlspecialchars($prod_cat, ENT_QUOTES, 'UTF-8') ?></div>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td class="px-4 sm:px-5 py-3 whitespace-nowrap">
                                                    <div class="font-medium text-slate-900 dark:text-white tabular-nums stock-val"
                                                        data-stock="<?= htmlspecialchars((string) $stock_val, ENT_QUOTES, 'UTF-8') ?>">
                                                        <?= number_format($stock_val, 1, ',', '.') ?> kg
                                                    </div>
                                                    <?php if ($stock_val <= 0): ?>
                                                        <span class="text-[11px] font-medium text-red-600 dark:text-red-400">Stok habis</span>
                                                    <?php elseif ($stock_val < 3): ?>
                                                        <span class="text-[11px] font-medium text-amber-600 dark:text-amber-400">Stok menipis</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="px-4 sm:px-5 py-3">
                                                    <input type="number" step="0.5" min="0"
                                                        name="targets[<?= (int) $row['product_id'] ?>]"
                                                        value="<?= htmlspecialchars((string) $default_val, ENT_QUOTES, 'UTF-8') ?>"
                                                        data-price="<?= htmlspecialchars((string) (float) $row['product_price'], ENT_QUOTES, 'UTF-8') ?>"
                                                        aria-label="Target mingguan <?= htmlspecialchars($prod_name, ENT_QUOTES, 'UTF-8') ?>"
                                                        oninput="calcRevenue(this); updateSummaryTotals();"
                                                        class="target-input w-full px-3 py-2 text-sm font-medium text-slate-900 dark:text-white bg-white/85 dark:bg-slate-900/70 border border-slate-200 dark:border-slate-700 rounded-lg focus:ring-2 focus:ring-primary/30 focus:border-primary tabular-nums transition-colors">
                                                </td>
                                                <td class="px-4 sm:px-5 py-3 text-right whitespace-nowrap font-medium text-slate-700 dark:text-slate-200 tabular-nums">
                                                    Rp <span class="revenue-display">0</span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="5" class="px-5 py-10 text-center text-sm text-slate-500 dark:text-slate-400">Tidak ada produk aktif ditemukan</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Sticky Save Button -->
                    <div class="fixed bottom-5 right-5 z-30">
                        <button type="submit"
                            class="inline-flex items-center gap-2 bg-primary hover:bg-blue-700 text-white px-4 py-2.5 rounded-lg shadow-lg transition-colors font-medium text-sm">
                            <span class="material-icons-round text-base" aria-hidden="true">save</span>
                            <span>Simpan Target Mingguan</span>
                        </button>
                    </div>
                </form>

                <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
            </div>
        </div>
    </main>

    <!-- Confirmation Modal -->
    <div id="confirmModal" class="hidden fixed inset-0 z-[200] overflow-y-auto" aria-labelledby="modal-title" role="dialog" aria-modal="true">
        <div class="flex items-center justify-center min-h-screen p-4 text-center">
            <div class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm transition-opacity" aria-hidden="true" onclick="closeModal()"></div>

            <div class="lb-glass-modal relative inline-block align-middle rounded-2xl text-left w-full max-w-md max-h-[90vh] overflow-y-auto">
                <div class="p-5">
                    <div class="flex items-start gap-3.5">
                        <div class="shrink-0 flex items-center justify-center h-10 w-10 rounded-xl bg-blue-50 dark:bg-blue-900/30 text-primary">
                            <span class="material-icons-round text-xl" aria-hidden="true">bolt</span>
                        </div>
                        <div class="min-w-0">
                            <h3 class="text-base font-semibold text-slate-900 dark:text-white" id="modal-title">
                                Samakan target dengan stok aktual
                            </h3>
                            <p class="mt-1.5 text-sm text-slate-500 dark:text-slate-400">
                                Kolom target mingguan akan diisi otomatis mengikuti stok gudang saat ini. Nilai sebelumnya pada form akan tertimpa.
                            </p>
                        </div>
                    </div>
                </div>
                <div class="bg-slate-50/70 dark:bg-slate-800/40 px-5 py-3 flex flex-col-reverse sm:flex-row sm:justify-end gap-2 border-t border-slate-200/70 dark:border-slate-700/70">
                    <button type="button" onclick="closeModal()"
                        class="inline-flex justify-center rounded-lg border border-slate-200 dark:border-slate-600 px-3.5 py-2 bg-white dark:bg-slate-800 text-sm font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors">
                        Batal
                    </button>
                    <button type="button" onclick="confirmAutoFill()"
                        class="inline-flex justify-center rounded-lg px-3.5 py-2 bg-primary text-sm font-medium text-white hover:bg-blue-700 transition-colors">
                        Ya, samakan semua
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('.target-input').forEach(input => {
                calcRevenue(input);
            });
            updateSummaryTotals();
        });

        function calcRevenue(input) {
            const qty = Math.max(0, parseFloat(input.value) || 0);
            const price = parseFloat(input.dataset.price) || 0;
            const revenue = qty * price;
            const row = input.closest('tr');
            const display = row ? row.querySelector('.revenue-display') : null;
            if (display) {
                display.textContent = new Intl.NumberFormat('id-ID').format(Math.round(revenue));
            }
        }

        function updateSummaryTotals() {
            let totalTarget = 0;
            let totalRevenue = 0;
            document.querySelectorAll('.target-input').forEach(input => {
                const qty = Math.max(0, parseFloat(input.value) || 0);
                const price = parseFloat(input.dataset.price) || 0;
                totalTarget += qty;
                totalRevenue += qty * price;
            });
            const tEl = document.getElementById('summary-total-target');
            const rEl = document.getElementById('summary-total-revenue');
            if (tEl) {
                tEl.textContent = new Intl.NumberFormat('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(totalTarget);
            }
            if (rEl) {
                rEl.textContent = new Intl.NumberFormat('id-ID').format(Math.round(totalRevenue));
            }
        }

        function openModal() {
            document.getElementById('confirmModal').classList.remove('hidden');
        }

        function closeModal() {
            document.getElementById('confirmModal').classList.add('hidden');
        }

        document.addEventListener('keydown', (e) => {
            const modal = document.getElementById('confirmModal');
            if (e.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
                closeModal();
            }
        });

        function confirmAutoFill() {
            document.querySelectorAll('tbody tr').forEach(row => {
                const stockEl = row.querySelector('.stock-val');
                const input = row.querySelector('.target-input');
                if (!stockEl || !input) return;
                input.value = Math.max(0, parseFloat(stockEl.dataset.stock) || 0);
                calcRevenue(input);
            });
            updateSummaryTotals();
            closeModal();
        }

        function resetInput() {
            confirmDialog({
                title: 'Reset semua input ke 0?',
                message: 'Angka yang sudah diisi di halaman ini akan dikosongkan. Data tersimpan tidak berubah.',
                confirmLabel: 'Reset input',
                tone: 'primary'
            }).then(function (ok) {
                if (!ok) return;
                document.querySelectorAll('.target-input').forEach(input => {
                    input.value = 0;
                    calcRevenue(input);
                });
                updateSummaryTotals();
            });
        }
    </script>
</body>

</html>
