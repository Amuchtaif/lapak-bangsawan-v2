<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";

// Pagination
$limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 25;
if (!in_array($limit, [10, 25, 50, 100])) {
    $limit = 25;
}
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;
$start = ($page - 1) * $limit;

// Filter Search (prepared statement)
$search = isset($_GET['search']) ? trim((string) $_GET['search']) : '';
if ($search !== '') {
    $like = '%' . $search . '%';
    $stmt_cnt = $conn->prepare("SELECT COUNT(id) as total FROM activity_logs WHERE admin_name LIKE ? OR action LIKE ? OR details LIKE ?");
    $stmt_cnt->bind_param("sss", $like, $like, $like);
    $stmt_cnt->execute();
    $total_rows = (int) ($stmt_cnt->get_result()->fetch_assoc()['total'] ?? 0);
    $stmt_cnt->close();

    $stmt_logs = $conn->prepare("SELECT * FROM activity_logs WHERE admin_name LIKE ? OR action LIKE ? OR details LIKE ? ORDER BY created_at DESC LIMIT ?, ?");
    $stmt_logs->bind_param("sssii", $like, $like, $like, $start, $limit);
    $stmt_logs->execute();
    $result = $stmt_logs->get_result();
} else {
    $total_res = $conn->query("SELECT COUNT(id) as total FROM activity_logs");
    $total_rows = (int) ($total_res->fetch_assoc()['total'] ?? 0);
    $stmt_logs = $conn->prepare("SELECT * FROM activity_logs ORDER BY created_at DESC LIMIT ?, ?");
    $stmt_logs->bind_param("ii", $start, $limit);
    $stmt_logs->execute();
    $result = $stmt_logs->get_result();
}
$total_pages = ceil($total_rows / $limit);
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Log Aktivitas Admin - Lapak Bangsawan</title>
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
        <?php $page_title = "Log Aktivitas Admin";
        include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8">
            <div class="max-w-full mx-auto flex flex-col gap-5">

                <!-- Header & Search -->
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div>
                        <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white">Log Aktivitas</h1>
                        <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">Riwayat semua tindakan admin di sistem.</p>
                    </div>
                    <form action="" method="GET" class="flex items-center gap-2 w-full sm:w-auto">
                        <div class="relative flex-1 sm:w-72">
                            <span class="absolute left-3 top-1/2 -translate-y-1/2 material-icons-round text-slate-400 text-lg pointer-events-none" aria-hidden="true">search</span>
                            <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Cari admin, aksi, atau detail..."
                                aria-label="Cari log aktivitas"
                                class="w-full pl-9 pr-3 py-2 text-sm bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg focus:ring-2 focus:ring-primary/40 focus:border-primary text-slate-700 dark:text-white">
                        </div>
                        <button type="submit"
                            class="inline-flex items-center justify-center px-3.5 py-2 text-sm font-medium text-white bg-primary hover:bg-blue-700 rounded-lg transition-colors shrink-0">
                            Cari
                        </button>
                        <?php if ($search !== ''): ?>
                            <a href="activity_logs"
                                class="inline-flex items-center justify-center px-3 py-2 text-sm font-medium text-slate-600 dark:text-slate-300 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-700 rounded-lg transition-colors shrink-0">
                                Reset
                            </a>
                        <?php endif; ?>
                    </form>
                </div>

                <!-- Table Container -->
                <div class="lb-glass-card rounded-xl border overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                            <thead class="bg-slate-50 dark:bg-slate-800/50 text-xs font-medium text-slate-500 dark:text-slate-400">
                                <tr>
                                    <th class="px-4 sm:px-5 py-3">Waktu</th>
                                    <th class="px-4 sm:px-5 py-3">Admin</th>
                                    <th class="px-4 sm:px-5 py-3">Aksi</th>
                                    <th class="px-4 sm:px-5 py-3">Detail</th>
                                    <th class="hidden md:table-cell px-4 sm:px-5 py-3 text-right">IP Address</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                <?php if (!$result || $result->num_rows == 0): ?>
                                    <tr>
                                        <td colspan="5" class="px-5 py-10 text-center text-slate-500 dark:text-slate-400">
                                            <span class="material-icons-round text-4xl text-slate-300 dark:text-slate-600 mb-2 block" aria-hidden="true">history</span>
                                            <p class="text-sm">Belum ada log aktivitas yang tercatat.</p>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php while ($row = $result->fetch_assoc()): ?>
                                        <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors">
                                            <td class="px-4 sm:px-5 py-3 whitespace-nowrap text-xs text-slate-600 dark:text-slate-300 tabular-nums align-top">
                                                <?= date('d M Y, H:i', strtotime($row['created_at'])) ?>
                                            </td>
                                            <td class="px-4 sm:px-5 py-3 align-top whitespace-nowrap">
                                                <div class="flex items-center gap-2">
                                                    <div class="size-7 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center shrink-0">
                                                        <span class="material-icons-round text-slate-400 text-sm" aria-hidden="true">person</span>
                                                    </div>
                                                    <span class="font-medium text-slate-900 dark:text-white"><?= htmlspecialchars($row['admin_name']) ?></span>
                                                </div>
                                            </td>
                                            <td class="px-4 sm:px-5 py-3 align-top whitespace-nowrap">
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-semibold <?php
                                                    $action = strtoupper($row['action']);
                                                    if(strpos($action, 'LOGIN') !== false) echo 'bg-blue-50 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300';
                                                    elseif(strpos($action, 'CREATE') !== false || strpos($action, 'TAMBAH') !== false) echo 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300';
                                                    elseif(strpos($action, 'UPDATE') !== false || strpos($action, 'EDIT') !== false) echo 'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300';
                                                    elseif(strpos($action, 'DELETE') !== false || strpos($action, 'HAPUS') !== false) echo 'bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-300';
                                                    else echo 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300';
                                                ?>">
                                                    <?= htmlspecialchars($row['action']) ?>
                                                </span>
                                            </td>
                                            <td class="px-4 sm:px-5 py-3 align-top max-w-md">
                                                <p class="text-xs text-slate-700 dark:text-slate-300 break-words"><?= htmlspecialchars($row['details']) ?></p>
                                            </td>
                                            <td class="hidden md:table-cell px-4 sm:px-5 py-3 text-right font-mono text-[11px] text-slate-400 tabular-nums align-top whitespace-nowrap">
                                                <?= htmlspecialchars((string) $row['ip_address'], ENT_QUOTES, 'UTF-8') ?>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination Controls -->
                    <?php if ($total_pages > 0): ?>
                        <?php
                        $pages_to_show = [];
                        $adjacents = 1;
                        if ($total_pages <= 7) {
                            for ($i = 1; $i <= $total_pages; $i++) $pages_to_show[] = $i;
                        } else {
                            $pages_to_show[] = 1;
                            $range_start = max(2, $page - $adjacents);
                            $range_end = min($total_pages - 1, $page + $adjacents);
                            if ($range_start > 2) $pages_to_show[] = '...';
                            for ($i = $range_start; $i <= $range_end; $i++) $pages_to_show[] = $i;
                            if ($range_end < $total_pages - 1) $pages_to_show[] = '...';
                            $pages_to_show[] = $total_pages;
                        }
                        $base_url = "?search=" . urlencode($search) . "&limit=$limit";
                        ?>
                        <div class="px-4 sm:px-5 py-3.5 border-t border-slate-200 dark:border-slate-800 flex flex-col sm:flex-row justify-between items-center gap-4 bg-slate-50 dark:bg-slate-800/50">
                            <div class="flex items-center gap-2 text-xs text-slate-500">
                                <span>Tampilkan</span>
                                <select onchange="window.location.href='<?= $base_url ?>&page=1'.replace('limit=<?= $limit ?>','limit='+this.value)"
                                    class="bg-white dark:bg-slate-800 border-slate-200 dark:border-slate-700 rounded-lg text-xs py-1.5 px-3 pr-7 focus:ring-primary focus:border-primary cursor-pointer text-slate-700 dark:text-slate-300">
                                    <option value="10" <?= $limit == 10 ? 'selected' : '' ?>>10</option>
                                    <option value="25" <?= $limit == 25 ? 'selected' : '' ?>>25</option>
                                    <option value="50" <?= $limit == 50 ? 'selected' : '' ?>>50</option>
                                    <option value="100" <?= $limit == 100 ? 'selected' : '' ?>>100</option>
                                </select>
                                <span class="text-slate-400">|</span>
                                <span class="text-slate-500 tabular-nums">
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

                <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
            </div>
        </div>
    </main>
</body>

</html>
