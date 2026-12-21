<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require(ROOT_PATH . "includes/admin/notification_logic.php");

// Handle Delete
// Hapus hanya lewat POST + token CSRF; GET tidak melakukan apa pun.
if (isset($_GET['action']) && $_GET['action'] == 'delete') {
    $_SESSION['status_msg'] = "Aksi hapus harus lewat form (POST).";
    $_SESSION['status_type'] = "error";
    header("Location: " . "categories");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_id'])) {
    if (!csrf_valid(csrf_request_token())) {
        $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
        $_SESSION['status_type'] = "error";
        header("Location: " . "categories");
        exit();
    }
    $id = intval($_POST['delete_id']);
    if ($conn->query("DELETE FROM categories WHERE id=$id")) {
        log_activity("DELETE_CATEGORY", "Menghapus kategori ID #$id");
        $_SESSION['status_msg'] = "Kategori dihapus.";
        $_SESSION['status_type'] = "success";
    } else {
        $_SESSION['status_msg'] = "Kategori belum dapat dihapus. Coba lagi.";
        $_SESSION['status_type'] = "error";
    }
    header("Location: categories");
    exit();
}

// CSRF: tolak POST tanpa token yang valid (tanpa memproses data).
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !csrf_valid(csrf_request_token())) {
    $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
    $_SESSION['status_type'] = "error";
    header("Location: categories");
    exit();
}

// Handle Add/Edit Post
$error = '';
$success = '';
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (isset($_POST['add_category']) || isset($_POST['update_category'])) {
        $name = trim((string) ($_POST['name'] ?? ''));
        $slug = strtolower(str_replace(' ', '-', $name));

        if (isset($_POST['add_category'])) {
            $stmt = $conn->prepare("INSERT INTO categories (name, slug) VALUES (?, ?)");
            $stmt->bind_param("ss", $name, $slug);
            if ($stmt->execute()) {
                $stmt->close();
                log_activity("ADD_CATEGORY", "Menambahkan kategori baru: $name");
                $_SESSION['status_msg'] = "Kategori ditambahkan.";
                $_SESSION['status_type'] = "success";
                header("Location: categories");
                exit();
            } else {
                error_log('[categories] ' . $stmt->error);
                $stmt->close();
                $error = "Kategori belum tersimpan. Periksa isian lalu coba lagi.";
            }
        } elseif (isset($_POST['update_category'])) {
            $id = intval($_POST['id']);
            $stmt = $conn->prepare("UPDATE categories SET name = ?, slug = ? WHERE id = ?");
            $stmt->bind_param("ssi", $name, $slug, $id);
            if ($stmt->execute()) {
                $stmt->close();
                log_activity("UPDATE_CATEGORY", "Memperbarui kategori: $name (ID: $id)");
                $_SESSION['status_msg'] = "Kategori diperbarui.";
                $_SESSION['status_type'] = "success";
                header("Location: categories");
                exit();
            } else {
                error_log('[categories] ' . $stmt->error);
                $stmt->close();
                $error = "Kategori belum tersimpan. Periksa isian lalu coba lagi.";
            }
        }
    }
}

// Fetch Categories
// Fetch Categories with Pagination
$limit = isset($_GET['limit']) ? intval($_GET['limit']) : 10;
if (!in_array($limit, [5, 10, 20]))
    $limit = 10;

$page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
$start = ($page > 1) ? ($page * $limit) - $limit : 0;

// Get total records
$total_result = $conn->query("SELECT COUNT(*) as count FROM categories");
$total_row = $total_result->fetch_assoc();
$total_categories = $total_row['count'];
$total_pages = ceil($total_categories / $limit);

$result = $conn->query("SELECT * FROM categories ORDER BY id DESC LIMIT $start, $limit");
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Category Management - Lapak Bangsawan</title>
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
    </style>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php $page_title = "Kategori";
        include ROOT_PATH . "includes/admin/header.php"; ?>
        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8">
            <div class="max-w-full mx-auto flex flex-col gap-5 w-full">
                <!-- Page Content -->
                <!-- Notification Area -->






                <?php if (isset($_GET['action']) && ($_GET['action'] == 'add' || $_GET['action'] == 'edit')):
                    $edit_row = null;
                    if ($_GET['action'] == 'edit' && isset($_GET['id'])) {
                        $eid = intval($_GET['id']);
                        $edit_row = mysqli_fetch_assoc($conn->query("SELECT * FROM categories WHERE id=$eid"));
                    }
                    ?>
                    <!-- Form View -->
                    <div
                        class="lb-glass-card rounded-xl border p-5 md:p-6 max-w-2xl">
                        <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white mb-5">
                            <?php echo isset($edit_row) ? 'Ubah Kategori' : 'Tambah Kategori Baru'; ?>
                        </h1>
                        <form method="POST" enctype="multipart/form-data" class="flex flex-col gap-5">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                            <?php if (isset($edit_row)): ?>
                                <input type="hidden" name="id" value="<?php echo $edit_row['id']; ?>">
                                <input type="hidden" name="update_category" value="1">
                            <?php else: ?>
                                <input type="hidden" name="add_category" value="1">
                            <?php endif; ?>

                            <div>
                                <label for="cat-name" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Nama Kategori</label>
                                <input id="cat-name" type="text" name="name" required value="<?php echo htmlspecialchars((string) ($edit_row['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/60 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary">
                            </div>

                            <div class="flex gap-2.5 pt-2">
                                <button type="submit"
                                    class="bg-primary text-white px-4 py-2 rounded-lg hover:bg-blue-700 transition-colors text-sm font-medium">Simpan Kategori</button>
                                <a href="categories"
                                    class="bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 px-4 py-2 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors text-sm font-medium">Batal</a>
                            </div>
                        </form>
                    </div>

                <?php else: ?>
                    <!-- List View -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div>
                            <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white">Manajemen Kategori</h1>
                            <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">Buat, ubah, dan atur kategori produk Anda.</p>
                        </div>
                        <a href="?action=add"
                            class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-primary px-3.5 py-2 text-sm font-medium text-white transition-colors hover:bg-blue-700 shrink-0">
                            <span class="material-icons-round text-base" aria-hidden="true">add</span>
                            <span>Tambah Kategori</span>
                        </a>
                    </div>
                    <div class="lb-glass-card rounded-xl border overflow-hidden">
                        <div class="overflow-x-auto">
                            <table
                                class="min-w-full divide-y divide-slate-200 dark:divide-slate-800 text-left text-sm text-slate-500 dark:text-slate-400">
                                <thead
                                    class="bg-slate-50 dark:bg-slate-800/50 text-xs font-medium text-slate-500 dark:text-slate-400">
                                    <tr>
                                        <th class="px-4 sm:px-5 py-3">Nama</th>
                                        <th class="px-4 sm:px-5 py-3">Slug</th>
                                        <th class="px-4 sm:px-5 py-3 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                    <?php while ($row = mysqli_fetch_assoc($result)): ?>
                                        <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors">
                                            <td class="whitespace-nowrap px-4 sm:px-5 py-3.5 font-medium text-slate-900 dark:text-white">
                                                <?php echo htmlspecialchars($row['name']); ?>
                                            </td>
                                            <td class="whitespace-nowrap px-4 sm:px-5 py-3.5 font-mono text-xs text-slate-500 dark:text-slate-400">
                                                <?php echo htmlspecialchars($row['slug']); ?>
                                            </td>
                                            <td class="whitespace-nowrap px-4 sm:px-5 py-3.5 text-right">
                                                <div class="inline-flex items-center justify-end gap-1">
                                                    <a href="?action=edit&id=<?php echo (int) $row['id']; ?>"
                                                        aria-label="Edit kategori <?php echo htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        title="Edit kategori"
                                                        class="text-slate-400 hover:text-primary transition-colors p-1.5 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800">
                                                        <span class="material-icons-round text-lg block" aria-hidden="true">edit</span>
                                                    </a>
                                                    <form method="POST" id="delete-form-<?= (int) $row['id'] ?>" class="hidden">
                                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                                        <input type="hidden" name="delete_id" value="<?= (int) $row['id'] ?>">
                                                    </form>
                                                    <button type="button" onclick="confirmDeletePost(<?php echo (int) $row['id']; ?>);"
                                                        aria-label="Hapus kategori <?php echo htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        title="Hapus kategori"
                                                        class="text-slate-400 hover:text-red-600 transition-colors p-1.5 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20">
                                                        <span class="material-icons-round text-lg block" aria-hidden="true">delete</span>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                    <?php if (mysqli_num_rows($result) == 0): ?>
                                        <tr>
                                            <td colspan="3" class="px-5 py-10 text-center text-sm text-slate-500 dark:text-slate-400">Tidak ada kategori ditemukan.</td>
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
                            $base_url = "?limit=$limit";
                        ?>
                        <div
                            class="px-4 sm:px-5 py-3.5 border-t border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-800/50 flex flex-col sm:flex-row justify-between items-center gap-4">
                            <div class="flex items-center gap-2 text-xs text-slate-500">
                                <span>Tampilkan</span>
                                <select onchange="window.location.href='<?= $base_url ?>&page=1'.replace('limit=<?= $limit ?>','limit='+this.value)"
                                    class="bg-white dark:bg-slate-800 border-slate-200 dark:border-slate-700 rounded-lg text-xs py-1.5 px-3 pr-7 focus:ring-primary focus:border-primary cursor-pointer">
                                    <option value="5" <?= $limit == 5 ? 'selected' : '' ?>>5</option>
                                    <option value="10" <?= $limit == 10 ? 'selected' : '' ?>>10</option>
                                    <option value="20" <?= $limit == 20 ? 'selected' : '' ?>>20</option>
                                </select>
                                <span class="text-slate-400">|</span>
                                <span class="tabular-nums">
                                    <span class="font-semibold text-slate-700 dark:text-slate-300"><?= $total_categories > 0 ? $start + 1 : 0 ?>–<?= min($start + $limit, $total_categories) ?></span>
                                    dari
                                    <span class="font-semibold text-slate-700 dark:text-slate-300"><?= number_format($total_categories) ?></span>
                                </span>
                            </div>

                            <nav class="flex items-center gap-1" aria-label="Pagination">
                                <?php if ($page > 1): ?>
                                    <a href="<?= $base_url ?>&page=<?= $page - 1 ?>"
                                        class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700 hover:text-primary transition-colors"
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
                                        <span class="inline-flex items-center justify-center size-8 rounded-lg text-xs font-semibold bg-primary text-white tabular-nums"><?= $pg ?></span>
                                    <?php else: ?>
                                        <a href="<?= $base_url ?>&page=<?= $pg ?>"
                                            class="inline-flex items-center justify-center size-8 rounded-lg text-xs font-medium border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:bg-primary/5 hover:text-primary hover:border-primary/30 transition-colors tabular-nums"><?= $pg ?></a>
                                    <?php endif; ?>
                                <?php endforeach; ?>

                                <?php if ($page < $total_pages): ?>
                                    <a href="<?= $base_url ?>&page=<?= $page + 1 ?>"
                                        class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700 hover:text-primary transition-colors"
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
                <?php endif; ?>
            </div>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </div>
    </main>
<script>
    // Hapus lewat POST (form tersembunyi + token CSRF); konfirmasi lewat confirmDialog (assets/admin/toast.js).
    function confirmDeletePost(id) {
        confirmDialog({
            title: 'Hapus kategori ini?',
            message: 'Data dihapus permanen. Tindakan ini tidak bisa dibatalkan.',
            confirmLabel: 'Hapus kategori',
            tone: 'danger'
        }).then(function (ok) {
            if (ok) document.getElementById('delete-form-' + id).submit();
        });
    }
</script>
</body>

</html>