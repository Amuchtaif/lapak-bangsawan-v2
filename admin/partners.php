<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";

// Constants
$base_url = "partners.php";

// Notification Setup
if (isset($_GET['ajax'])) {
    ob_start();
}

// --- Logic ---

// Handle Delete
// Hapus hanya lewat POST + token CSRF; GET tidak melakukan apa pun.
if (isset($_GET['action']) && $_GET['action'] == 'delete') {
    $_SESSION['status_msg'] = "Aksi hapus harus lewat form (POST).";
    $_SESSION['status_type'] = "error";
    header("Location: " . $base_url);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_id'])) {
    if (!csrf_valid(csrf_request_token())) {
        $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
        $_SESSION['status_type'] = "error";
        header("Location: " . $base_url);
        exit();
    }
    $id = intval($_POST['delete_id']);
    // Check for dependencies (products)
    $check = $conn->query("SELECT counting_products FROM (SELECT COUNT(*) as counting_products FROM products WHERE partner_id=$id) as tmp");
    $count = $check->fetch_assoc()['counting_products'];
    
    if ($count > 0) {
        $_SESSION['status_msg'] = "Gagal menghapus mitra. Masih ada $count produk yang terhubung.";
        $_SESSION['status_type'] = "error";
    } else {
        if ($conn->query("DELETE FROM partners WHERE id=$id")) {
            $_SESSION['status_msg'] = "Mitra berhasil dihapus.";
            $_SESSION['status_type'] = "success";
        } else {
            error_log('[partners] ' . $conn->error);
            $_SESSION['status_msg'] = "Mitra belum dapat dihapus. Coba lagi.";
            $_SESSION['status_type'] = "error";
        }
    }
    header("Location: $base_url");
    exit();
}

// CSRF: tolak POST tanpa token yang valid (tanpa memproses data).
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !csrf_valid(csrf_request_token())) {
    $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
    $_SESSION['status_type'] = "error";
    header("Location: $base_url");
    exit();
}

// Handle POST (Add/Edit)
$edit_row = null;
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $name = trim((string) ($_POST['name'] ?? ''));
    $contact = trim((string) ($_POST['contact'] ?? ''));
    $address = trim((string) ($_POST['address'] ?? ''));
    $status = (($_POST['status'] ?? 'active') === 'inactive') ? 'inactive' : 'active';

    if (isset($_POST['add_partner'])) {
        $stmt = $conn->prepare("INSERT INTO partners (name, contact, address, status) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("ssss", $name, $contact, $address, $status);
        if ($stmt->execute()) {
            $stmt->close();
            $_SESSION['status_msg'] = "Mitra baru berhasil ditambahkan.";
            $_SESSION['status_type'] = "success";
            header("Location: $base_url");
            exit();
        } else {
            error_log('[partners] ' . $stmt->error);
            $stmt->close();
            $error = "Mitra belum tersimpan. Periksa isian lalu coba lagi.";
        }
    } elseif (isset($_POST['update_partner'])) {
        $id = intval($_POST['id']);
        $stmt = $conn->prepare("UPDATE partners SET name = ?, contact = ?, address = ?, status = ? WHERE id = ?");
        $stmt->bind_param("ssssi", $name, $contact, $address, $status, $id);
        if ($stmt->execute()) {
            $stmt->close();
            $_SESSION['status_msg'] = "Data mitra berhasil diperbarui.";
            $_SESSION['status_type'] = "success";
            header("Location: $base_url");
            exit();
        } else {
            error_log('[partners] ' . $stmt->error);
            $stmt->close();
            $error = "Mitra belum tersimpan. Periksa isian lalu coba lagi.";
        }
    }
}

// Fetch Data for Edit
if (isset($_GET['action']) && $_GET['action'] == 'edit' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    $edit_row = $conn->query("SELECT * FROM partners WHERE id=$id")->fetch_assoc();
}

// Fetch All Partners with Stats
// Calculates Debt: Sum of (Products Sold * Buy Price) for this partner
// Note: This relies on matching product names if ID linkage in order_items is missing, 
// OR robustly linking products. Since schema varies, we'll try a join.
$sql_partners = "
    SELECT p.*, 
    (SELECT COUNT(*) FROM products WHERE partner_id = p.id) as product_count,
    (
        SELECT COALESCE(SUM(oi.subtotal), 0) -- This is gross sales, not profit/debt directly without cost
        FROM order_items oi
        JOIN orders o ON oi.order_id = o.id
        JOIN products prod ON oi.product_id = prod.id
        WHERE prod.partner_id = p.id AND prod.product_type = 'consignment' AND " . financial_final_status_sql('o') . "
    ) as total_sales_revenue,
    (
        SELECT COALESCE(SUM(" . financial_partner_cost_expression('oi') . "), 0)
        FROM order_items oi
        JOIN orders o ON oi.order_id = o.id
        JOIN products prod ON oi.product_id = prod.id
        WHERE prod.partner_id = p.id AND prod.product_type = 'consignment' AND " . financial_final_status_sql('o') . "
    ) as total_debt_calculated,
    (
        SELECT COUNT(*) FROM order_items oi JOIN orders o ON oi.order_id = o.id JOIN products prod ON oi.product_id = prod.id
        WHERE prod.partner_id = p.id AND prod.product_type = 'consignment' AND " . financial_final_status_sql('o') . "
          AND (oi.buy_price IS NULL OR oi.buy_price=0) AND COALESCE(prod.buy_price,0)>0
    ) as estimated_cost_items,
    (
        SELECT COUNT(*) FROM order_items oi JOIN orders o ON oi.order_id = o.id JOIN products prod ON oi.product_id = prod.id
        WHERE prod.partner_id = p.id AND prod.product_type = 'consignment' AND " . financial_final_status_sql('o') . "
          AND (oi.buy_price IS NULL OR oi.buy_price=0) AND COALESCE(prod.buy_price,0)<=0
    ) as no_cost_items
    FROM partners p
    ORDER BY p.id DESC
";
$result = $conn->query($sql_partners);

?>
<!DOCTYPE html>
<html class="light" lang="id">
<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Manajemen Mitra - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/admin.css?v=<?= @filemtime(ROOT_PATH . 'assets/css/admin.css') ?: 1 ?>">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php $page_title = "Mitra Laba"; include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8">
            <div class="max-w-full mx-auto flex flex-col gap-5">

                <!-- Form Section -->
                <?php if (isset($_GET['action']) && ($_GET['action'] == 'add' || $_GET['action'] == 'edit')): ?>
                    <div class="lb-glass-card rounded-xl border p-5 md:p-6 max-w-3xl">
                        <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white mb-5">
                            <?php echo isset($edit_row) ? 'Edit Data Mitra' : 'Tambah Mitra Baru'; ?>
                        </h1>
                        <form method="POST" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                            <?php if (isset($edit_row)): ?>
                                <input type="hidden" name="id" value="<?php echo (int) $edit_row['id']; ?>">
                                <input type="hidden" name="update_partner" value="1">
                            <?php else: ?>
                                <input type="hidden" name="add_partner" value="1">
                            <?php endif; ?>

                            <div>
                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Nama Mitra</label>
                                <input type="text" name="name" required value="<?php echo htmlspecialchars((string) ($edit_row['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/60 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                            </div>

                            <div>
                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Kontak / HP</label>
                                <input type="text" name="contact" value="<?php echo htmlspecialchars((string) ($edit_row['contact'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/60 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                            </div>

                            <div class="md:col-span-2">
                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Alamat Lengkap</label>
                                <textarea name="address" rows="3"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/60 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary"><?php echo htmlspecialchars((string) ($edit_row['address'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>

                            <div>
                                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Status</label>
                                <select name="status" class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/60 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                                    <option value="active" <?php echo (isset($edit_row) && $edit_row['status'] == 'active') ? 'selected' : ''; ?>>Aktif</option>
                                    <option value="inactive" <?php echo (isset($edit_row) && $edit_row['status'] == 'inactive') ? 'selected' : ''; ?>>Nonaktif</option>
                                </select>
                            </div>

                            <div class="md:col-span-2 flex gap-2.5 pt-2">
                                <button type="submit" class="bg-primary text-white px-4 py-2 rounded-lg hover:bg-blue-700 transition-colors text-sm font-medium">
                                    Simpan Data
                                </button>
                                <a href="<?php echo $base_url; ?>" class="bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 px-4 py-2 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors text-sm font-medium">
                                    Batal
                                </a>
                            </div>
                        </form>
                    </div>
                <?php else: ?>

                    <!-- Header Actions -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div>
                            <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white">Daftar Mitra Konsinyasi</h1>
                            <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">Kelola data pemilik produk titipan.</p>
                        </div>
                        <a href="?action=add" class="inline-flex items-center justify-center gap-1.5 bg-primary text-white px-3.5 py-2 rounded-lg hover:bg-blue-700 transition-colors text-sm font-medium shrink-0">
                            <span class="material-icons-round text-base" aria-hidden="true">add</span>
                            <span>Tambah Mitra</span>
                        </a>
                    </div>

                    <!-- Table -->
                    <div class="lb-glass-card rounded-xl border overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                                <thead class="bg-slate-50 dark:bg-slate-800/50 text-xs font-medium text-slate-500 dark:text-slate-400">
                                    <tr>
                                        <th class="hidden sm:table-cell px-4 py-3 w-12">No</th>
                                        <th class="px-4 sm:px-5 py-3">Nama Mitra</th>
                                        <th class="hidden md:table-cell px-4 sm:px-5 py-3">Kontak &amp; Alamat</th>
                                        <th class="px-4 sm:px-5 py-3 text-center">Produk</th>
                                        <th class="px-4 sm:px-5 py-3 text-right">Total Hutang (Est)</th>
                                        <th class="px-4 sm:px-5 py-3 text-center">Status</th>
                                        <th class="px-4 sm:px-5 py-3 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                    <?php if ($result && $result->num_rows > 0): ?>
                                        <?php $no = 1; while($row = $result->fetch_assoc()): ?>
                                            <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors">
                                                <td class="hidden sm:table-cell px-4 py-3.5 text-slate-400 tabular-nums">
                                                    <?php echo $no++; ?>
                                                </td>
                                                <td class="px-4 sm:px-5 py-3.5 font-medium text-slate-900 dark:text-white">
                                                    <?php echo htmlspecialchars($row['name']); ?>
                                                    <div class="md:hidden text-[11px] text-slate-400 mt-0.5"><?php echo htmlspecialchars($row['contact']); ?></div>
                                                </td>
                                                <td class="hidden md:table-cell px-4 sm:px-5 py-3.5">
                                                    <div class="flex flex-col">
                                                        <span class="text-slate-900 dark:text-white font-medium"><?php echo htmlspecialchars($row['contact']); ?></span>
                                                        <span class="text-xs text-slate-500 truncate max-w-[200px]" title="<?php echo htmlspecialchars($row['address']); ?>"><?php echo htmlspecialchars($row['address']); ?></span>
                                                    </div>
                                                </td>
                                                <td class="px-4 sm:px-5 py-3.5 text-center whitespace-nowrap">
                                                    <span class="inline-flex items-center justify-center px-2 py-0.5 rounded-md text-xs font-medium bg-blue-50 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300 tabular-nums">
                                                        <?php echo (int) $row['product_count']; ?> item
                                                    </span>
                                                </td>
                                                <td class="px-4 sm:px-5 py-3.5 text-right font-mono text-xs font-semibold text-slate-900 dark:text-white tabular-nums whitespace-nowrap">
                                                    Rp <?php echo number_format($row['total_debt_calculated'], 0, ',', '.'); ?>
                                                    <?php if ((int) $row['estimated_cost_items'] > 0): ?><small class="block font-sans font-normal text-amber-600 dark:text-amber-400"><?= (int) $row['estimated_cost_items'] ?> item perkiraan modal.</small><?php endif; ?>
                                                    <?php if ((int) $row['no_cost_items'] > 0): ?><small class="block font-sans font-normal text-amber-600 dark:text-amber-400"><?= (int) $row['no_cost_items'] ?> item tanpa modal (Rp 0).</small><?php endif; ?>
                                                </td>
                                                <td class="px-4 sm:px-5 py-3.5 text-center whitespace-nowrap">
                                                    <?php if($row['status'] == 'active'): ?>
                                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-xs font-medium bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300">
                                                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> Aktif
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-xs font-medium bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                                                            <span class="w-1.5 h-1.5 rounded-full bg-slate-400"></span> Nonaktif
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="px-4 sm:px-5 py-3.5 text-right whitespace-nowrap">
                                                    <div class="inline-flex items-center justify-end gap-1">
                                                        <a href="?action=edit&id=<?php echo (int) $row['id']; ?>"
                                                            aria-label="Edit mitra <?php echo htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                                            title="Edit mitra"
                                                            class="p-1.5 text-slate-400 hover:text-primary hover:bg-slate-100 dark:hover:bg-slate-800 rounded-lg transition-colors">
                                                            <span class="material-icons-round text-lg block" aria-hidden="true">edit</span>
                                                        </a>
                                                        <form method="POST" id="delete-form-<?= (int) $row['id'] ?>" class="hidden">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                                            <input type="hidden" name="delete_id" value="<?= (int) $row['id'] ?>">
                                                        </form>
                                                        <button type="button" onclick="confirmDeletePost(<?php echo (int) $row['id']; ?>);"
                                                            aria-label="Hapus mitra <?php echo htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                                            title="Hapus mitra"
                                                            class="p-1.5 text-slate-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20 rounded-lg transition-colors">
                                                            <span class="material-icons-round text-lg block" aria-hidden="true">delete</span>
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="7" class="px-5 py-10 text-center text-sm text-slate-500 dark:text-slate-400">Belum ada data mitra.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>

            </div>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </div>
    </main>
<script>
    // Hapus lewat POST (form tersembunyi + token CSRF); konfirmasi lewat confirmDialog (assets/admin/toast.js).
    function confirmDeletePost(id) {
        confirmDialog({
            title: 'Hapus mitra ini?',
            message: 'Data dihapus permanen. Tindakan ini tidak bisa dibatalkan.',
            confirmLabel: 'Hapus mitra',
            tone: 'danger'
        }).then(function (ok) {
            if (ok) document.getElementById('delete-form-' + id).submit();
        });
    }
</script>
</body>
</html>
