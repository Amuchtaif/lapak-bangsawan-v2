<?php
require_once __DIR__ . "/notification_logic.php";
$header_period = isset($header_period_override) && is_array($header_period_override)
    ? $header_period_override
    : (function_exists('period_get') ? period_get() : ['year' => (int) date('Y'), 'month' => (int) date('n')]);
$header_years = (function_exists('period_years') && isset($conn)) ? period_years($conn) : [(int) date('Y')];
// Tutup Buku (LAPAK-CB): tandai bila tahun terpilih sudah ditutup.
$header_year_closed = (function_exists('fiscal_year_is_closed') && isset($conn) && $conn instanceof mysqli)
    ? fiscal_year_is_closed($conn, (int) $header_period['year'])
    : false;
$header_months = [
    0 => 'Semua Bulan',
    1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
    5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
    9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'
];

// ---- Jembatan toast (TASK-009): kumpulkan flash dari session, variabel lokal $success/$error, dan ?success=/?error= ----
$lb_toasts = [];
$lb_add_toast = static function ($type, $message, $title = '') use (&$lb_toasts) {
    $message = trim((string) $message);
    if ($message === '') {
        return;
    }
    $type = in_array($type, ['success', 'error', 'warning', 'info'], true) ? $type : 'info';
    $lb_toasts[] = ['type' => $type, 'title' => (string) $title, 'message' => function_exists('mb_substr') ? mb_substr($message, 0, 600) : substr($message, 0, 600)];
};
if (!empty($_SESSION['status_msg'])) {
    $lb_t = $_SESSION['status_type'] ?? 'success';
    $lb_add_toast($lb_t === 'danger' ? 'error' : $lb_t, $_SESSION['status_msg'], $_SESSION['status_title'] ?? '');
}
unset($_SESSION['status_msg'], $_SESSION['status_type'], $_SESSION['status_title']);
foreach (['success', 'success_msg'] as $lb_v) {
    if (isset($$lb_v) && is_string($$lb_v)) {
        $lb_add_toast('success', $$lb_v);
        // Aksi opsional pada toast sukses: halaman mengisi $toast_success_action = ['label' => ..., 'href' => ..., 'target' => '_blank'].
        if (isset($toast_success_action) && is_array($toast_success_action) && trim((string) $$lb_v) !== '') {
            if (!empty($toast_success_action['href'])) {
                $lb_toasts[count($lb_toasts) - 1]['action'] = [
                    'label' => (string) ($toast_success_action['label'] ?? 'Buka'),
                    'href' => (string) $toast_success_action['href'],
                    'target' => (string) ($toast_success_action['target'] ?? '_self'),
                ];
            } elseif (!empty($toast_success_action['call']) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $toast_success_action['call'])) {
                // Panggil fungsi global halaman (nama divalidasi), mis. openBroadcastModal('batch', 12).
                $lb_toasts[count($lb_toasts) - 1]['action'] = [
                    'label' => (string) ($toast_success_action['label'] ?? 'Buka'),
                    'call' => (string) $toast_success_action['call'],
                    'args' => array_values((array) ($toast_success_action['args'] ?? [])),
                ];
            }
        }
    }
}
// Halaman yang menampilkan galat sebagai keadaan inline (bukan hasil aksi) mengisi $lb_inline_error = true.
foreach (['error', 'error_msg'] as $lb_v) {
    if (empty($lb_inline_error) && isset($$lb_v) && is_string($$lb_v)) {
        $lb_add_toast('error', $$lb_v);
    }
}
if (isset($_GET['success']) && is_string($_GET['success'])) {
    $lb_add_toast('success', $_GET['success']);
}
if (isset($_GET['error']) && is_string($_GET['error'])) {
    $lb_add_toast('error', $_GET['error']);
}
$lb_toast_css = @filemtime(dirname(__DIR__, 2) . '/assets/admin/toast.css') ?: 1;
$lb_toast_js = @filemtime(dirname(__DIR__, 2) . '/assets/admin/toast.js') ?: 1;
$lb_glass_css = @filemtime(dirname(__DIR__, 2) . '/assets/css/liquid-glass.css') ?: 1;
?>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/admin/toast.css?v=<?= $lb_toast_css ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/liquid-glass.css?v=<?= $lb_glass_css ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
<div id="lb-toast-polite" role="status" aria-live="polite" aria-atomic="true" class="lb-sr-only"></div>
<div id="lb-toast-assertive" role="alert" aria-live="assertive" aria-atomic="true" class="lb-sr-only"></div>
<script type="application/json" id="lb-toast-initial"><?= json_encode($lb_toasts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?></script>
<script src="<?= BASE_URL ?>assets/admin/toast.js?v=<?= $lb_toast_js ?>"></script>
<header
    class="lb-glass lb-glass-admin h-16 flex items-center justify-between px-3 sm:px-6 z-[100] sticky top-0 gap-2">
    <div class="flex items-center gap-2 lg:hidden shrink-0">
        <button id="sidebar-toggle" type="button"
            aria-label="Buka menu navigasi" aria-controls="admin-sidebar" aria-expanded="false"
            class="p-2 -ml-1 sm:-ml-2 rounded-lg text-slate-700 dark:text-slate-300 hover:bg-slate-100/80 dark:hover:bg-slate-800/70 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40">
            <span class="material-icons-round block" aria-hidden="true">menu</span>
        </button>
    </div>
    <?php $header_page_title = isset($page_title) ? (string) $page_title : 'Dashboard'; ?>
    <nav aria-label="Breadcrumb" class="hidden lg:flex items-center text-sm text-slate-600 dark:text-slate-300 min-w-0">
        <span class="material-icons-round text-lg mr-2 text-slate-500 dark:text-slate-400 shrink-0" aria-hidden="true">home</span>
        <span class="mx-1.5 text-slate-400" aria-hidden="true">/</span>
        <span class="font-medium text-slate-900 dark:text-white truncate"
            title="<?= htmlspecialchars($header_page_title, ENT_QUOTES, 'UTF-8') ?>">
            <?= htmlspecialchars($header_page_title, ENT_QUOTES, 'UTF-8') ?>
        </span>
    </nav>
    <div class="flex items-center gap-2 sm:gap-3 ml-auto min-w-0">
        <!-- Global Period Selector -->
        <form method="GET" class="lb-glass-control flex items-center gap-1.5 px-2 py-1 rounded-lg border" aria-label="Pemilih Periode">
            <?php
            foreach ($_GET as $gk => $gv) {
                if (in_array($gk, ['year', 'month', 'page', 'error', 'success', 'outside_unfinished'], true) || is_array($gv)) {
                    continue;
                }
                echo '<input type="hidden" name="' . htmlspecialchars((string) $gk, ENT_QUOTES, 'UTF-8') . '" value="' . htmlspecialchars((string) $gv, ENT_QUOTES, 'UTF-8') . '">';
            }
            ?>
            <span class="material-icons-round text-slate-500 dark:text-slate-400 text-base hidden sm:inline-block">calendar_month</span>
            <select name="year" onchange="this.form.submit()" aria-label="Pilih Tahun"
                class="bg-transparent border-0 py-1 pl-1 pr-6 text-xs sm:text-sm font-semibold text-slate-700 dark:text-slate-200 focus:ring-0 cursor-pointer">
                <?php foreach ($header_years as $hy): ?>
                    <option value="<?= (int) $hy ?>" <?= (int) $header_period['year'] === (int) $hy ? 'selected' : '' ?>><?= (int) $hy ?></option>
                <?php endforeach; ?>
            </select>
            <span class="text-slate-600 dark:text-slate-400 text-xs" aria-hidden="true">/</span>
            <select name="month" onchange="this.form.submit()" aria-label="Pilih Bulan"
                class="bg-transparent border-0 py-1 pl-1 pr-6 text-xs sm:text-sm font-medium text-slate-700 dark:text-slate-200 focus:ring-0 cursor-pointer max-w-[110px] sm:max-w-none">
                <?php foreach ($header_months as $hm_val => $hm_label): ?>
                    <option value="<?= (int) $hm_val ?>" <?= (int) $header_period['month'] === (int) $hm_val ? 'selected' : '' ?>><?= htmlspecialchars($hm_label) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($header_year_closed): ?>
                <span class="inline-flex items-center gap-0.5 ml-0.5 px-1.5 py-0.5 rounded text-[10px] sm:text-[11px] font-semibold whitespace-nowrap bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-300 border border-amber-300/60"
                    title="Buku <?= (int) $header_period['year'] ?> sudah ditutup: pesanan &amp; biaya hanya bisa dilihat">
                    <span class="material-icons-round text-[12px]">lock</span>
                    <span class="hidden sm:inline">Buku ditutup</span>
                    <span class="sm:hidden">Ditutup</span>
                </span>
            <?php endif; ?>
        </form>

        <!-- Search Bar -->
        <div class="hidden md:flex relative group shrink-0">
            <span
                class="absolute left-3 top-1/2 -translate-y-1/2 material-icons-round text-slate-500 dark:text-slate-400 text-lg group-focus-within:text-primary transition-colors pointer-events-none" aria-hidden="true">search</span>
            <form action="products" method="GET" role="search">
                <input
                    aria-label="Cari produk"
                    class="lb-glass-control pl-10 pr-4 py-2 w-44 lg:w-64 border rounded-lg text-sm text-slate-900 dark:text-white placeholder-slate-400 focus:ring-2 focus:ring-primary/50 transition-colors"
                    placeholder="Cari produk" type="text" name="search"
                    value="<?php echo isset($_GET['search']) ? htmlspecialchars((string) $_GET['search'], ENT_QUOTES, 'UTF-8') : ''; ?>" />
            </form>
        </div>

        <!-- Notification Dropdown -->
        <div id="notification-container" class="relative shrink-0">
            <?php
            $total_notif = (isset($empty_stock_count) ? (int) $empty_stock_count : 0)
                + (isset($low_stock_count) ? (int) $low_stock_count : 0)
                + (isset($unread_msg_count) ? (int) $unread_msg_count : 0)
                + (!empty($price_notif_needed) ? 1 : 0);
            $notif_btn_label = $total_notif > 0 ? "Notifikasi ({$total_notif} belum dibaca)" : 'Notifikasi';
            ?>
            <button id="notification-toggle" type="button" onclick="toggleNotifications()"
                aria-label="<?= htmlspecialchars($notif_btn_label, ENT_QUOTES, 'UTF-8') ?>"
                aria-haspopup="true" aria-expanded="false" aria-controls="notification-popup"
                class="relative p-2 rounded-lg text-slate-700 dark:text-slate-300 hover:bg-slate-100/80 dark:hover:bg-slate-800/70 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40">
                <span class="material-icons-round block" aria-hidden="true">notifications</span>
                <?php if ($total_notif > 0): ?>
                    <span
                        class="absolute top-2 right-2 w-2 h-2 rounded-full bg-red-500 ring-2 ring-white dark:ring-slate-900" aria-hidden="true"></span>
                <?php endif; ?>
            </button>

            <!-- Popup Content -->
            <div id="notification-popup"
                class="lb-glass-dropdown hidden absolute right-0 mt-2 w-[min(20rem,calc(100vw-1.5rem))] rounded-xl z-50 overflow-hidden transform transition-[opacity,transform] duration-200 ease-out origin-top-right opacity-0 scale-95">
                <div
                    class="px-4 py-3 border-b border-slate-100 dark:border-slate-800 flex justify-between items-center bg-slate-50/70 dark:bg-slate-800/40">
                    <h3 class="font-semibold text-sm text-slate-900 dark:text-white">Notifikasi</h3>
                    <?php if ($total_notif > 0): ?>
                        <span
                            class="text-[11px] font-medium px-2 py-0.5 rounded-md bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-300 tabular-nums">
                            <?= $total_notif ?> baru
                        </span>
                    <?php endif; ?>
                </div>

                <div class="max-h-[300px] overflow-y-auto">
                    <?php if ($total_notif > 0):
                        $allowed_notif_img_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
                        ?>

                        <!-- Daily Price Reminder Section -->
                        <?php if (!empty($price_notif_needed)): ?>
                            <div class="px-4 py-2 text-xs font-medium text-blue-700 dark:text-blue-300 bg-blue-50/60 dark:bg-blue-900/15">
                                Update harga harian
                            </div>
                            <a href="<?= BASE_URL ?>admin/daily-price-update" class="block px-4 py-3 hover:bg-slate-50 dark:hover:bg-slate-800/60 transition-colors border-b border-slate-100 dark:border-slate-800/50">
                                <div class="flex gap-3 items-center">
                                    <div class="size-8 rounded-lg bg-blue-100 dark:bg-blue-900/50 text-blue-600 dark:text-blue-300 flex items-center justify-center shrink-0">
                                        <span class="material-icons-round text-lg" aria-hidden="true">price_change</span>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm font-medium text-slate-900 dark:text-white truncate">Harga belum diperbarui</p>
                                        <p class="text-xs text-slate-500 dark:text-slate-400">Perbarui harga pasar hari ini</p>
                                    </div>
                                </div>
                            </a>
                        <?php endif; ?>

                        <!-- Empty Stock Section -->
                        <?php if (isset($empty_stock_count) && $empty_stock_count > 0): ?>
                            <div
                                class="px-4 py-2 text-xs font-medium text-red-700 dark:text-red-300 bg-red-50/60 dark:bg-red-900/15">
                                Stok habis
                            </div>
                            <?php while ($item = mysqli_fetch_assoc($empty_stock_items_result)):
                                $n_img = trim((string) ($item['image'] ?? ''));
                                $n_ext = strtolower(pathinfo($n_img, PATHINFO_EXTENSION));
                                $n_img_ok = $n_img !== '' && in_array($n_ext, $allowed_notif_img_exts, true);
                                ?>
                                <a href="products?search=<?= urlencode((string) $item['name']) ?>"
                                    class="block px-4 py-3 hover:bg-slate-50 dark:hover:bg-slate-800/60 transition-colors border-b border-slate-100 dark:border-slate-800/50 last:border-0">
                                    <div class="flex gap-3 items-center">
                                        <div class="size-10 rounded-lg bg-slate-100 dark:bg-slate-800 shrink-0 overflow-hidden">
                                            <?php if ($n_img_ok): ?>
                                                <img src="../<?= htmlspecialchars($n_img, ENT_QUOTES, 'UTF-8') ?>" alt=""
                                                    class="w-full h-full object-cover">
                                            <?php else: ?>
                                                <span
                                                    class="material-icons-round text-slate-400 text-lg flex items-center justify-center w-full h-full" aria-hidden="true">image</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="flex-1 min-w-0">
                                            <p class="text-sm font-medium text-slate-900 dark:text-white truncate"
                                                title="<?= htmlspecialchars((string) $item['name'], ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars((string) $item['name'], ENT_QUOTES, 'UTF-8') ?>
                                            </p>
                                            <p class="text-xs text-red-600 dark:text-red-400 font-medium mt-0.5">Stok habis</p>
                                        </div>
                                    </div>
                                </a>
                            <?php endwhile; ?>
                        <?php endif; ?>

                        <!-- Low Stock Section -->
                        <?php if (isset($low_stock_count) && $low_stock_count > 0): ?>
                            <div
                                class="px-4 py-2 text-xs font-medium text-amber-700 dark:text-amber-300 bg-amber-50/60 dark:bg-amber-900/15 <?= !empty($empty_stock_count) ? 'border-t border-slate-100 dark:border-slate-800' : '' ?>">
                                Stok menipis
                            </div>
                            <?php while ($item = mysqli_fetch_assoc($low_stock_items_result)):
                                $n_img = trim((string) ($item['image'] ?? ''));
                                $n_ext = strtolower(pathinfo($n_img, PATHINFO_EXTENSION));
                                $n_img_ok = $n_img !== '' && in_array($n_ext, $allowed_notif_img_exts, true);
                                ?>
                                <a href="products?search=<?= urlencode((string) $item['name']) ?>"
                                    class="block px-4 py-3 hover:bg-slate-50 dark:hover:bg-slate-800/60 transition-colors border-b border-slate-100 dark:border-slate-800/50 last:border-0">
                                    <div class="flex gap-3 items-center">
                                        <div class="size-10 rounded-lg bg-slate-100 dark:bg-slate-800 shrink-0 overflow-hidden">
                                            <?php if ($n_img_ok): ?>
                                                <img src="../<?= htmlspecialchars($n_img, ENT_QUOTES, 'UTF-8') ?>" alt=""
                                                    class="w-full h-full object-cover">
                                            <?php else: ?>
                                                <span
                                                    class="material-icons-round text-slate-400 text-lg w-full h-full flex items-center justify-center" aria-hidden="true">image</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="flex-1 min-w-0">
                                            <p class="text-sm font-medium text-slate-900 dark:text-white truncate"
                                                title="<?= htmlspecialchars((string) $item['name'], ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars((string) $item['name'], ENT_QUOTES, 'UTF-8') ?>
                                            </p>
                                            <p class="text-xs text-amber-600 dark:text-amber-400 font-medium mt-0.5 tabular-nums">
                                                Sisa stok: <?= htmlspecialchars((string) $item['stock'], ENT_QUOTES, 'UTF-8') ?>
                                            </p>
                                        </div>
                                    </div>
                                </a>
                            <?php endwhile; ?>
                        <?php endif; ?>

                        <!-- Unread Messages Section -->
                        <?php if (isset($unread_msg_count) && $unread_msg_count > 0): ?>
                            <div
                                class="px-4 py-2 text-xs font-medium text-slate-600 dark:text-slate-300 bg-slate-50 dark:bg-slate-800/40 border-t border-slate-100 dark:border-slate-800">
                                Pesan baru
                            </div>
                            <?php while ($msg = mysqli_fetch_assoc($unread_messages_result)): ?>
                                <a href="messages"
                                    class="block px-4 py-3 hover:bg-slate-50 dark:hover:bg-slate-800/60 transition-colors border-b border-slate-100 dark:border-slate-800/50 last:border-0">
                                    <div class="flex flex-col gap-1">
                                        <div class="flex justify-between items-center gap-2">
                                            <p class="text-sm font-medium text-slate-900 dark:text-white truncate min-w-0"
                                                title="<?= htmlspecialchars((string) $msg['name'], ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars((string) $msg['name'], ENT_QUOTES, 'UTF-8') ?>
                                            </p>
                                            <span class="text-[11px] text-slate-400 whitespace-nowrap shrink-0 tabular-nums">
                                                <?= date('d M, H:i', strtotime($msg['created_at'])) ?>
                                            </span>
                                        </div>
                                        <p class="text-xs text-slate-500 dark:text-slate-400 line-clamp-1">
                                            <?= htmlspecialchars((string) $msg['message'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                    </div>
                                </a>
                            <?php endwhile; ?>
                        <?php endif; ?>

                    <?php else: ?>
                        <div class="p-8 text-center text-slate-500 dark:text-slate-400">
                            <span class="material-icons-round text-4xl text-slate-300 dark:text-slate-600 mb-2 block" aria-hidden="true">notifications_off</span>
                            <p class="text-sm">Tidak ada notifikasi baru</p>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($total_notif > 0): ?>
                    <div
                        class="p-2 border-t border-slate-100 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-800/40 grid grid-cols-2 divide-x divide-slate-200 dark:divide-slate-700">
                        <a href="products?stock_status=low_stock"
                            class="block w-full text-center py-2 text-xs font-medium text-primary hover:text-blue-700 transition-colors">
                            Cek stok
                        </a>
                        <a href="messages"
                            class="block w-full text-center py-2 text-xs font-medium text-primary hover:text-blue-700 transition-colors">
                            Lihat pesan
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</header>
<script>
    function setNotificationsOpen(open) {
        const popup = document.getElementById('notification-popup');
        const toggle = document.getElementById('notification-toggle');
        if (!popup) return;
        if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');

        if (open) {
            popup.classList.remove('hidden');
            requestAnimationFrame(() => {
                popup.classList.remove('opacity-0', 'scale-95');
                popup.classList.add('opacity-100', 'scale-100');
            });
        } else {
            popup.classList.remove('opacity-100', 'scale-100');
            popup.classList.add('opacity-0', 'scale-95');
            setTimeout(() => {
                popup.classList.add('hidden');
            }, 200);
        }
    }

    function toggleNotifications() {
        const popup = document.getElementById('notification-popup');
        if (!popup) return;
        setNotificationsOpen(popup.classList.contains('hidden'));
    }

    document.addEventListener('click', function (event) {
        const container = document.getElementById('notification-container');
        const popup = document.getElementById('notification-popup');
        if (!container || !popup) return;

        if (!container.contains(event.target) && !popup.classList.contains('hidden')) {
            setNotificationsOpen(false);
        }
    });

    document.addEventListener('keydown', function (event) {
        const popup = document.getElementById('notification-popup');
        if (event.key === 'Escape' && popup && !popup.classList.contains('hidden')) {
            setNotificationsOpen(false);
            const toggle = document.getElementById('notification-toggle');
            if (toggle) toggle.focus();
        }
    });
</script>