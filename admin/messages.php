<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";

// Delete
// Hapus hanya lewat POST + token CSRF; GET tidak melakukan apa pun.
if (isset($_GET['action']) && $_GET['action'] == 'delete') {
    $_SESSION['status_msg'] = "Aksi hapus harus lewat form (POST).";
    $_SESSION['status_type'] = "error";
    header("Location: " . "messages");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_id'])) {
    if (!csrf_valid(csrf_request_token())) {
        $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
        $_SESSION['status_type'] = "error";
        header("Location: " . "messages");
        exit();
    }
    $id = intval($_POST['delete_id']);
    if ($conn->query("DELETE FROM messages WHERE id=$id")) {
        $_SESSION['status_msg'] = "Pesan berhasil dihapus.";
        $_SESSION['status_type'] = "success";
    } else {
        $_SESSION['status_msg'] = "Gagal menghapus pesan.";
        $_SESSION['status_type'] = "error";
    }
    header("Location: messages");
    exit();
}

// Fetch Messages
// Pagination
$limit = isset($_GET['limit']) ? intval($_GET['limit']) : 10;
if (!in_array($limit, [5, 10, 20]))
    $limit = 10;

$page = isset($_GET['page']) ? intval($_GET['page']) : 1;
$start = ($page > 1) ? ($page * $limit) - $limit : 0;

$count_query = "SELECT COUNT(*) as total FROM messages";
$count_result = $conn->query($count_query);
$total_rows = $count_result->fetch_assoc()['total'];
$total_pages = ceil($total_rows / $limit);

// Fetch Messages
$result = $conn->query("SELECT * FROM messages ORDER BY created_at DESC LIMIT $start, $limit");
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Messages - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/admin.css?v=<?= @filemtime(ROOT_PATH . 'assets/css/admin.css') ?: 1 ?>">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php $page_title = "Pesan Masuk";
        include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8">
            <div class="max-w-full mx-auto flex flex-col gap-5">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div>
                        <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white">Pesan Masuk</h1>
                        <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">Kelola pesan dan saran dari pelanggan.</p>
                    </div>
                </div>

                <div class="lb-glass-card rounded-xl border overflow-hidden">
                    <div class="overflow-x-auto w-full">
                        <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                            <thead
                                class="bg-slate-50 dark:bg-slate-800/50 text-xs font-medium text-slate-500 dark:text-slate-400">
                                <tr>
                                    <th class="hidden sm:table-cell px-4 py-3 w-12">No</th>
                                    <th class="px-4 sm:px-5 py-3">Pengirim</th>
                                    <th class="px-4 sm:px-5 py-3">Pesan</th>
                                    <th class="hidden md:table-cell px-4 sm:px-5 py-3">Tanggal</th>
                                    <th class="px-4 sm:px-5 py-3 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                <?php if ($result->num_rows > 0): ?>
                                    <?php $no = $start + 1; ?>
                                    <?php while ($row = $result->fetch_assoc()): ?>
                                        <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors">
                                            <td class="hidden sm:table-cell px-4 py-3.5 text-slate-400 tabular-nums align-top">
                                                <?php echo $no++; ?>
                                            </td>
                                            <td class="px-4 sm:px-5 py-3.5 align-top whitespace-nowrap">
                                                <div class="font-medium text-slate-900 dark:text-white"><?php echo htmlspecialchars($row['name']); ?></div>
                                                <?php if (!empty($row['email'])): ?>
                                                    <a href="mailto:<?= htmlspecialchars($row['email'], ENT_QUOTES, 'UTF-8') ?>" class="text-xs text-primary hover:underline">
                                                        <?php echo htmlspecialchars($row['email']); ?>
                                                    </a>
                                                <?php endif; ?>
                                                <div class="md:hidden text-[11px] text-slate-400 tabular-nums mt-0.5">
                                                    <?php echo date('d M Y, H:i', strtotime($row['created_at'])); ?>
                                                </div>
                                            </td>
                                            <td class="px-4 sm:px-5 py-3.5 align-top max-w-lg">
                                                <p class="text-xs text-slate-700 dark:text-slate-300 leading-relaxed whitespace-pre-line">
                                                    <?php echo htmlspecialchars($row['message']); ?>
                                                </p>
                                            </td>
                                            <td class="hidden md:table-cell px-4 sm:px-5 py-3.5 align-top whitespace-nowrap text-xs text-slate-500 dark:text-slate-400 tabular-nums">
                                                <?php echo date('d M Y, H:i', strtotime($row['created_at'])); ?>
                                            </td>
                                            <td class="px-4 sm:px-5 py-3.5 align-top text-right whitespace-nowrap">
                                                <button type="button" onclick="confirmDeleteMessage(<?php echo (int) $row['id']; ?>)"
                                                    aria-label="Hapus pesan dari <?php echo htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                                    class="inline-flex items-center justify-center p-1.5 text-slate-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20 rounded-lg transition-colors"
                                                    title="Hapus Pesan">
                                                    <span class="material-icons-round text-lg block" aria-hidden="true">delete</span>
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="px-5 py-10 text-center text-slate-500 dark:text-slate-400">
                                            <div class="flex flex-col items-center gap-2">
                                                <span class="material-icons-round text-4xl text-slate-300 dark:text-slate-600" aria-hidden="true">inbox</span>
                                                <span class="text-sm">Belum ada pesan masuk</span>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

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
                    <div class="px-4 sm:px-5 py-3.5 border-t border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-800/50 flex flex-col sm:flex-row justify-between items-center gap-4">
                        <div class="flex items-center gap-2 text-xs text-slate-500">
                            <span>Tampilkan</span>
                            <select onchange="window.location.href='?limit='+this.value+'&amp;page=1'"
                                class="bg-white dark:bg-slate-800 border-slate-200 dark:border-slate-700 rounded-lg text-xs py-1.5 px-3 pr-7 focus:ring-primary focus:border-primary cursor-pointer">
                                <option value="5" <?php echo $limit == 5 ? 'selected' : ''; ?>>5</option>
                                <option value="10" <?php echo $limit == 10 ? 'selected' : ''; ?>>10</option>
                                <option value="20" <?php echo $limit == 20 ? 'selected' : ''; ?>>20</option>
                            </select>
                            <span class="text-slate-400">|</span>
                            <span class="tabular-nums">
                                <span class="font-semibold text-slate-700 dark:text-slate-300"><?= $total_rows > 0 ? $start + 1 : 0 ?>–<?= min($start + $limit, $total_rows) ?></span>
                                dari
                                <span class="font-semibold text-slate-700 dark:text-slate-300"><?= number_format($total_rows) ?></span>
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
            </div>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </div>
    </main>

    <!-- Delete Confirmation Form -->
    <form method="POST" id="delete-form" class="hidden">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
        <input type="hidden" name="delete_id" id="delete-id-input" value="">
    </form>
    <script>
        function confirmDeleteMessage(id) {
            document.getElementById('delete-id-input').value = id;
            confirmDialog({
                title: 'Hapus pesan ini?',
                message: 'Data dihapus permanen. Tindakan ini tidak bisa dibatalkan.',
                confirmLabel: 'Hapus pesan',
                tone: 'danger'
            }).then(function (ok) {
                if (ok) document.getElementById('delete-form').submit();
            });
        }
    </script>
</body>

</html>