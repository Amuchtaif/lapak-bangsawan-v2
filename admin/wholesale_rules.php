<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require(ROOT_PATH . "includes/admin/notification_logic.php");

$action = $_GET['action'] ?? 'list';

// CSRF: semua POST wajib token valid (tanpa memproses data bila tidak).
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !csrf_valid(csrf_request_token())) {
    $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
    $_SESSION['status_type'] = "error";
    header("Location: wholesale_rules");
    exit();
}

// Hapus dan toggle hanya lewat POST (sebelumnya GET: delete_id / toggle_id).
if (isset($_GET['delete_id']) || isset($_GET['toggle_id'])) {
    $_SESSION['status_msg'] = "Aksi hapus/ubah status harus lewat form (POST).";
    $_SESSION['status_type'] = "error";
    header("Location: wholesale_rules");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_id'])) {
    $id = intval($_POST['delete_id']);
    if ($conn->query("DELETE FROM wholesale_rules WHERE id=$id")) {
        $_SESSION['status_msg'] = "Aturan grosir berhasil dihapus.";
        $_SESSION['status_type'] = "success";
    }
    header("Location: wholesale_rules");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['toggle_id'])) {
    $id = intval($_POST['toggle_id']);
    $conn->query("UPDATE wholesale_rules SET is_active = 1 - is_active WHERE id=$id");
    header("Location: wholesale_rules");
    exit();
}

// Handle Form POST
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_rule'])) {
    $category_name = trim((string) ($_POST['category_name'] ?? ''));
    $min_weight = floatval($_POST['min_weight_kg']);
    $discount = floatval(str_replace(['Rp', '.', ' '], '', $_POST['discount_per_kg']));
    $is_active = isset($_POST['is_active']) ? 1 : 0;

    if (isset($_POST['id']) && !empty($_POST['id'])) {
        $id = intval($_POST['id']);
        $stmt = $conn->prepare("UPDATE wholesale_rules SET category_name=?, min_weight_kg=?, discount_per_kg=? WHERE id=?");
        $stmt->bind_param("sddi", $category_name, $min_weight, $discount, $id);
    } else {
        $stmt = $conn->prepare("INSERT INTO wholesale_rules (category_name, min_weight_kg, discount_per_kg, is_active) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("sddi", $category_name, $min_weight, $discount, $is_active);
    }

    if ($stmt->execute()) {
        $_SESSION['status_msg'] = "Aturan grosir berhasil disimpan.";
        $_SESSION['status_type'] = "success";
    } else {
        error_log('[wholesale_rules] ' . $conn->error);
        $_SESSION['status_msg'] = "Aturan grosir belum tersimpan. Periksa isian lalu coba lagi.";
        $_SESSION['status_type'] = "error";
    }
    header("Location: wholesale_rules");
    exit();
}

// Fetch Categories from Products (as requested)
$cat_res = $conn->query("SELECT DISTINCT c.name FROM products p JOIN categories c ON p.category_id = c.id WHERE p.status = 'active' ORDER BY c.name ASC");
$available_categories = [];
while ($row = $cat_res->fetch_assoc()) {
    $available_categories[] = $row['name'];
}

// Fetch Rules
$rules_res = $conn->query("SELECT * FROM wholesale_rules ORDER BY category_name ASC, min_weight_kg DESC");

// Edit rule logic
$edit_rule = null;
if (isset($_GET['edit_id'])) {
    $eid = intval($_GET['edit_id']);
    $edit_res = $conn->query("SELECT * FROM wholesale_rules WHERE id=$eid");
    $edit_rule = $edit_res->fetch_assoc();
}
?>

<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Manajemen Grosir - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/admin.css?v=<?= @filemtime(ROOT_PATH . 'assets/css/admin.css') ?: 1 ?>">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
    <style>
        ::-webkit-scrollbar {
            width: 5px;
            height: 5px;
        }

        ::-webkit-scrollbar-track {
            background: transparent;
        }

        ::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 10px;
        }

        .dark ::-webkit-scrollbar-thumb {
            background: #475569;
        }

        .toggle-checkbox:checked+.toggle-label {
            background-color: #10b981;
        }

        .toggle-checkbox:checked+.toggle-label .toggle-dot {
            transform: translateX(100%);
        }
    </style>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>

    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php $page_title = "Aturan Grosir";
        include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8">
            <div class="max-w-full mx-auto w-full flex flex-col gap-5">

                <!-- Header Section -->
                <div>
                    <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white">Aturan Grosir Dinamis</h1>
                    <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">Kelola diskon berbasis volume untuk tiap kategori produk.</p>
                </div>

                <!-- Input Card -->
                <div class="lb-glass-card relative z-20 rounded-xl border overflow-visible p-5">
                    <div class="flex items-center justify-between gap-3 mb-4">
                        <h2 class="text-sm font-semibold text-slate-900 dark:text-white">
                            <?= $edit_rule ? 'Edit Aturan Grosir' : 'Tambah Aturan Baru' ?>
                        </h2>
                        <?php if ($edit_rule): ?>
                            <a href="wholesale_rules" class="text-xs font-medium text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-white">Batal edit</a>
                        <?php endif; ?>
                    </div>

                    <form action="" method="POST" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-4 items-end">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <input type="hidden" name="save_rule" value="1">
                        <?php if ($edit_rule): ?>
                            <input type="hidden" name="id" value="<?= (int) $edit_rule['id'] ?>">
                        <?php endif; ?>

                        <div class="lg:col-span-4 min-w-0">
                            <label class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Kategori Produk</label>
                            <div class="custom-select-wrapper relative">
                                <input type="hidden" name="category_name" value="<?= $edit_rule ? htmlspecialchars($edit_rule['category_name'], ENT_QUOTES, 'UTF-8') : '' ?>" required>
                                <button type="button" class="custom-select-trigger w-full flex items-center justify-between gap-2 bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-primary/40 transition-colors text-left text-slate-900 dark:text-white">
                                    <span class="selected-label truncate"><?= $edit_rule ? htmlspecialchars($edit_rule['category_name'], ENT_QUOTES, 'UTF-8') : 'Pilih Kategori' ?></span>
                                    <span class="material-icons-round text-slate-400 selected-icon transition-transform shrink-0">expand_more</span>
                                </button>
                                <div class="custom-select-options hidden absolute z-[110] w-full mt-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-xl opacity-0 translate-y-2 transition-all duration-200 overflow-hidden">
                                    <div class="max-h-60 overflow-y-auto p-2 dropdown-options-scroll">
                                        <?php foreach ($available_categories as $cat): ?>
                                            <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-sm <?= ($edit_rule && $edit_rule['category_name'] == $cat) ? 'bg-primary/10 text-primary font-semibold' : '' ?>" data-value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="lg:col-span-3">
                            <label for="min_weight_kg" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Minimal Order</label>
                            <div class="relative">
                                <input id="min_weight_kg" type="number" step="0.01" min="0" name="min_weight_kg"
                                    value="<?= $edit_rule ? htmlspecialchars((string) $edit_rule['min_weight_kg'], ENT_QUOTES, 'UTF-8') : '5.00' ?>"
                                    placeholder="Contoh: 10" required
                                    class="w-full pr-10 bg-slate-50 dark:bg-slate-800/60 border-slate-200 dark:border-slate-700 rounded-lg px-3 py-2 text-sm font-medium text-slate-900 dark:text-white tabular-nums focus:ring-primary focus:border-primary">
                                <span class="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-medium text-slate-400 pointer-events-none">kg</span>
                            </div>
                        </div>

                        <div class="lg:col-span-3">
                            <label for="discount-input" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Potongan Harga (Rp/unit)</label>
                            <div class="relative flex items-center">
                                <span class="absolute left-3 text-xs font-medium text-slate-400 pointer-events-none">Rp</span>
                                <input type="text" id="discount-input" name="discount_per_kg"
                                    value="<?= $edit_rule ? number_format($edit_rule['discount_per_kg'], 0, ',', '.') : '' ?>"
                                    placeholder="500" required
                                    class="currency-input w-full pl-9 bg-slate-50 dark:bg-slate-800/60 border-slate-200 dark:border-slate-700 rounded-lg px-3 py-2 text-sm font-medium text-slate-900 dark:text-white tabular-nums focus:ring-primary focus:border-primary">
                            </div>
                        </div>

                        <div class="lg:col-span-2">
                            <button type="submit"
                                class="w-full inline-flex items-center justify-center gap-1.5 bg-primary hover:bg-blue-700 text-white rounded-lg py-2 px-4 text-sm font-medium transition-colors">
                                <span class="material-icons-round text-base" aria-hidden="true">save</span>
                                <span><?= $edit_rule ? 'Update' : 'Simpan' ?></span>
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Table List -->
                <div class="lb-glass-card rounded-xl border overflow-hidden flex flex-col">
                    <div class="px-4 sm:px-5 py-3.5 border-b border-slate-200 dark:border-slate-800 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Daftar Aturan</h2>
                        <div class="relative w-full sm:w-64">
                            <span class="absolute left-3 top-1/2 -translate-y-1/2 material-icons-round text-slate-400 text-lg pointer-events-none" aria-hidden="true">search</span>
                            <input id="rule-search" type="text" placeholder="Cari kategori..."
                                aria-label="Filter aturan grosir"
                                class="w-full pl-9 pr-3 py-1.5 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-xs text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table id="rules-table" class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                            <thead class="bg-slate-50 dark:bg-slate-800/50 text-xs font-medium text-slate-500 dark:text-slate-400">
                                <tr>
                                    <th class="px-4 sm:px-5 py-3">Kategori</th>
                                    <th class="px-4 sm:px-5 py-3 text-right">Min. Order</th>
                                    <th class="px-4 sm:px-5 py-3 text-right">Potongan</th>
                                    <th class="px-4 sm:px-5 py-3 text-center">Status</th>
                                    <th class="px-4 sm:px-5 py-3 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                <?php if ($rules_res->num_rows > 0): ?>
                                    <?php while ($row = $rules_res->fetch_assoc()): ?>
                                        <tr data-category="<?= htmlspecialchars(strtolower($row['category_name']), ENT_QUOTES, 'UTF-8') ?>" class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors">
                                            <td class="px-4 sm:px-5 py-3.5 font-medium text-slate-900 dark:text-white">
                                                <?= htmlspecialchars($row['category_name'], ENT_QUOTES, 'UTF-8') ?>
                                            </td>
                                            <td class="px-4 sm:px-5 py-3.5 text-right tabular-nums whitespace-nowrap text-slate-600 dark:text-slate-300">
                                                <?= number_format($row['min_weight_kg'], 1) ?> kg
                                            </td>
                                            <td class="px-4 sm:px-5 py-3.5 text-right font-semibold text-primary tabular-nums whitespace-nowrap">
                                                Rp <?= number_format($row['discount_per_kg'], 0, ',', '.') ?>
                                            </td>
                                            <td class="px-4 sm:px-5 py-3.5 text-center whitespace-nowrap">
                                                <div class="inline-flex items-center justify-center gap-2">
                                                    <form method="POST" id="toggle-form-<?= (int) $row['id'] ?>" class="hidden">
                                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                                        <input type="hidden" name="toggle_id" value="<?= (int) $row['id'] ?>">
                                                    </form>
                                                    <label class="relative inline-flex items-center cursor-pointer">
                                                        <input type="checkbox"
                                                            aria-label="Aktifkan aturan <?= htmlspecialchars($row['category_name'], ENT_QUOTES, 'UTF-8') ?>"
                                                            onchange="document.getElementById('toggle-form-<?= (int) $row['id'] ?>').submit()"
                                                            class="sr-only toggle-checkbox" <?= $row['is_active'] ? 'checked' : '' ?>>
                                                        <div class="w-11 h-6 bg-slate-200 dark:bg-slate-700 rounded-full transition-colors toggle-label">
                                                            <div class="w-5 h-5 bg-white rounded-full absolute left-0.5 top-0.5 shadow-sm transition-transform toggle-dot"></div>
                                                        </div>
                                                    </label>
                                                    <span class="hidden md:inline text-xs font-medium w-14 text-left <?= $row['is_active'] ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400' ?>">
                                                        <?= $row['is_active'] ? 'Aktif' : 'Nonaktif' ?>
                                                    </span>
                                                </div>
                                            </td>
                                            <td class="px-4 sm:px-5 py-3.5 text-right whitespace-nowrap">
                                                <div class="inline-flex items-center justify-end gap-1">
                                                    <a href="?edit_id=<?= (int) $row['id'] ?>"
                                                        aria-label="Edit aturan <?= htmlspecialchars($row['category_name'], ENT_QUOTES, 'UTF-8') ?>"
                                                        title="Edit aturan"
                                                        class="p-1.5 text-slate-400 hover:text-primary transition-colors hover:bg-slate-100 dark:hover:bg-slate-800 rounded-lg">
                                                        <span class="material-icons-round text-lg block" aria-hidden="true">edit</span>
                                                    </a>
                                                    <form method="POST" id="delete-form-<?= (int) $row['id'] ?>" class="hidden">
                                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                                        <input type="hidden" name="delete_id" value="<?= (int) $row['id'] ?>">
                                                    </form>
                                                    <button type="button" onclick="confirmDeleteRule(<?= (int) $row['id'] ?>)"
                                                        aria-label="Hapus aturan <?= htmlspecialchars($row['category_name'], ENT_QUOTES, 'UTF-8') ?>"
                                                        title="Hapus aturan"
                                                        class="p-1.5 text-slate-400 hover:text-red-600 transition-colors hover:bg-red-50 dark:hover:bg-red-900/20 rounded-lg">
                                                        <span class="material-icons-round text-lg block" aria-hidden="true">delete</span>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="px-5 py-10 text-center">
                                            <div class="flex flex-col items-center gap-2 text-slate-400">
                                                <span class="material-icons-round text-4xl opacity-40" aria-hidden="true">rule</span>
                                                <p class="text-sm">Belum ada aturan grosir terdaftar.</p>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
            </div>
        </div>
    </main>

    <script>
        document.getElementById('rule-search')?.addEventListener('input', function () {
            const q = this.value.trim().toLowerCase();
            document.querySelectorAll('#rules-table tbody tr[data-category]').forEach(function (tr) {
                tr.style.display = tr.dataset.category.includes(q) ? '' : 'none';
            });
        });

        // Hapus lewat POST (form tersembunyi + token CSRF); konfirmasi lewat confirmDialog (assets/admin/toast.js).
        function confirmDeleteRule(id) {
            confirmDialog({
                title: 'Hapus aturan grosir ini?',
                message: 'Data dihapus permanen. Tindakan ini tidak bisa dibatalkan.',
                confirmLabel: 'Hapus aturan grosir',
                tone: 'danger'
            }).then(function (ok) {
                if (ok) document.getElementById('delete-form-' + id).submit();
            });
        }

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

        const discountInput = document.getElementById('discount-input');
        if (discountInput) {
            const update = () => {
                let raw = discountInput.value.replace(/[^0-9]/g, '');
                if (raw) {
                    let cursorSource = discountInput.selectionStart;
                    let oldLen = discountInput.value.length;
                    discountInput.value = formatRupiah(raw);
                    let newLen = discountInput.value.length;
                    discountInput.setSelectionRange(cursorSource + (newLen - oldLen), cursorSource + (newLen - oldLen));
                }
            };
            discountInput.addEventListener('input', update);
            if (discountInput.value) update();
        }

    </script>
</body>

</html>