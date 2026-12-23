<?php
$current_page = basename($_SERVER['PHP_SELF']);
$current_path = (string) ($_SERVER['PHP_SELF'] ?? '');
$username = (string) ($_SESSION['username'] ?? 'Admin User');
$current_year = (int) (function_exists('period_get') ? period_get()['year'] : date('Y'));

$sidebar_user_name = $username;
if (isset($conn) && isset($_SESSION['user_id'])) {
    $uid = (int) $_SESSION['user_id'];
    if ($uid > 0) {
        $cached_u = $_SESSION['_lb_sidebar_user'] ?? null;
        if (is_array($cached_u) && ($cached_u['uid'] ?? 0) === $uid && (time() - ($cached_u['ts'] ?? 0)) < 300) {
            $sidebar_user_name = (string) $cached_u['name'];
        } else {
            $u_stmt = $conn->prepare("SELECT full_name FROM users WHERE id = ? LIMIT 1");
            if ($u_stmt) {
                $u_stmt->bind_param('i', $uid);
                $u_stmt->execute();
                $u_row = $u_stmt->get_result()->fetch_assoc();
                $u_stmt->close();
                if ($u_row && trim((string) $u_row['full_name']) !== '') {
                    $sidebar_user_name = (string) $u_row['full_name'];
                }
                $_SESSION['_lb_sidebar_user'] = ['uid' => $uid, 'name' => $sidebar_user_name, 'ts' => time()];
            }
        }
    }
}

$sidebar_sections = [
    [
        'label' => null,
        'items' => [
            ['href' => BASE_URL . 'admin/dashboard', 'icon' => 'dashboard', 'label' => 'Dashboard', 'active' => $current_page === 'dashboard.php'],
        ],
    ],
    [
        'label' => 'Inventaris',
        'items' => [
            ['href' => BASE_URL . 'admin/products', 'icon' => 'inventory_2', 'label' => 'Produk', 'active' => $current_page === 'products.php'],
            ['href' => BASE_URL . 'admin/orders', 'icon' => 'shopping_bag', 'label' => 'Pesanan', 'active' => in_array($current_page, ['orders.php', 'manual_transaction.php'], true)],
            ['href' => BASE_URL . 'admin/preorders', 'icon' => 'event_available', 'label' => 'Pre-Order & DO', 'active' => in_array($current_page, ['preorders.php', 'delivery_orders.php'], true)],
            ['href' => BASE_URL . 'admin/daily-price-update', 'icon' => 'price_change', 'label' => 'Update Harga Harian', 'active' => in_array($current_page, ['daily-price-update.php', 'daily_price_update.php'], true)],
            ['href' => BASE_URL . 'admin/packages', 'icon' => 'redeem', 'label' => 'Produk Paket', 'active' => $current_page === 'packages.php'],
            ['href' => BASE_URL . 'admin/categories', 'icon' => 'category', 'label' => 'Kategori', 'active' => $current_page === 'categories.php'],
            ['href' => BASE_URL . 'admin/partners', 'icon' => 'handshake', 'label' => 'Mitra Laba', 'active' => $current_page === 'partners.php'],
            ['href' => BASE_URL . 'admin/form_input_target', 'icon' => 'edit_calendar', 'label' => 'Input Target', 'active' => $current_page === 'form_input_target.php'],
            ['href' => BASE_URL . 'admin/inventory/adjust', 'icon' => 'rule', 'label' => 'Penyesuaian Stok', 'active' => strpos($current_path, 'inventory/adjust.php') !== false],
            ['href' => BASE_URL . 'admin/expenses', 'icon' => 'payments', 'label' => 'Biaya Operasional', 'active' => $current_page === 'expenses.php'],
            ['href' => BASE_URL . 'admin/pos', 'icon' => 'point_of_sale', 'label' => 'Kasir (POS)', 'active' => $current_page === 'pos.php'],
            ['href' => BASE_URL . 'admin/customers', 'icon' => 'people', 'label' => 'Pelanggan', 'active' => $current_page === 'customers.php'],
        ],
    ],
    [
        'label' => 'Laporan',
        'items' => [
            ['href' => BASE_URL . 'admin/report_stock', 'icon' => 'analytics', 'label' => 'Laporan Stok', 'active' => $current_page === 'report_stock.php'],
            ['href' => BASE_URL . 'admin/reports/profit_loss', 'icon' => 'monetization_on', 'label' => 'Laporan Laba Rugi', 'active' => strpos($current_path, 'reports/profit_loss.php') !== false],
            ['href' => BASE_URL . 'admin/reports/consignment_report', 'icon' => 'assignment_ind', 'label' => 'Laporan Mitra Laba', 'active' => strpos($current_path, 'reports/consignment_report.php') !== false],
            ['href' => BASE_URL . 'admin/daily_report', 'icon' => 'today', 'label' => 'Laporan Harian', 'active' => $current_page === 'daily_report.php'],
            ['href' => BASE_URL . 'admin/price-history', 'icon' => 'history_toggle_off', 'label' => 'Riwayat Harga', 'active' => in_array($current_page, ['price-history.php', 'price_history.php'], true)],
            ['href' => BASE_URL . 'admin/reports/annual?year=' . $current_year, 'icon' => 'summarize', 'label' => 'Laporan Tahunan', 'active' => strpos($current_path, 'reports/annual.php') !== false || strpos($current_path, 'reports/annual_export.php') !== false],
        ],
    ],
    [
        'label' => 'Manajemen',
        'items' => [
            ['href' => BASE_URL . 'admin/wholesale_rules', 'icon' => 'sell', 'label' => 'Aturan Grosir', 'active' => $current_page === 'wholesale_rules.php'],
            ['href' => BASE_URL . 'admin/messages', 'icon' => 'mail', 'label' => 'Pesan Masuk', 'active' => $current_page === 'messages.php'],
            ['href' => BASE_URL . 'admin/settings', 'icon' => 'settings', 'label' => 'Pengaturan', 'active' => $current_page === 'settings.php'],
            ['href' => BASE_URL . 'admin/shipping_settings', 'icon' => 'local_shipping', 'label' => 'Pengaturan Kurir', 'active' => $current_page === 'shipping_settings.php'],
            ['href' => BASE_URL . 'admin/landingpage', 'icon' => 'web', 'label' => 'Kelola Landing Page', 'active' => strpos($current_path, 'landingpage') !== false],
            ['href' => BASE_URL . 'admin/activity_logs', 'icon' => 'history', 'label' => 'Log Aktivitas', 'active' => $current_page === 'activity_logs.php'],
        ],
    ],
];
?>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/scrollbars.css?v=2">
<aside id="admin-sidebar"
    class="fixed inset-y-0 left-0 z-[120] w-64 shrink-0 bg-surface-light dark:bg-surface-dark border-r border-slate-200 dark:border-slate-800 flex flex-col h-full transform -translate-x-full lg:translate-x-0 lg:static lg:flex transition-transform duration-300 ease-in-out">
    <a href="<?= BASE_URL ?>admin/dashboard" class="h-16 shrink-0 flex items-center px-5 border-b border-slate-200/70 dark:border-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40">
        <div class="flex items-center gap-2.5 font-semibold tracking-tight text-lg text-slate-900 dark:text-white whitespace-nowrap">
            <div class="w-8 h-8 flex items-center justify-center shrink-0">
                <img src="<?= BASE_URL ?>assets/images/logo-laba-sm.webp" alt="Logo Lapak Bangsawan" class="w-full h-full object-contain">
            </div>
            <span>Lapak<span class="text-primary">Bangsawan</span></span>
        </div>
    </a>
    <style>
        #admin-sidebar-nav::-webkit-scrollbar {
            display: none;
        }

        #admin-sidebar-nav {
            -ms-overflow-style: none;
            scrollbar-width: none;
        }

        .sidebar-active-item {
            position: relative;
            background-color: rgb(13 89 242 / 0.08);
            color: #0d59f2;
            font-weight: 600;
        }

        .sidebar-active-item::before {
            content: "";
            position: absolute;
            left: -12px;
            top: 6px;
            bottom: 6px;
            width: 3px;
            border-radius: 0 3px 3px 0;
            background-color: #0d59f2;
        }

        .dark .sidebar-active-item {
            background-color: rgb(59 130 246 / 0.16);
            color: #60a5fa;
        }

        .dark .sidebar-active-item::before {
            background-color: #60a5fa;
        }
    </style>
    <nav id="admin-sidebar-nav" aria-label="Navigasi admin" class="flex-1 overflow-y-auto py-4 px-3 space-y-0.5">
        <?php foreach ($sidebar_sections as $section): ?>
            <?php if ($section['label'] !== null): ?>
                <div class="pt-5 pb-1.5 px-3 text-xs font-medium text-slate-400 dark:text-slate-500">
                    <?= htmlspecialchars($section['label'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>
            <?php foreach ($section['items'] as $item):
                $is_active = !empty($item['active']);
                $link_cls = $is_active
                    ? 'sidebar-active-item'
                    : 'text-slate-600 dark:text-slate-400 hover:bg-slate-100/80 dark:hover:bg-slate-800/70 hover:text-slate-900 dark:hover:text-white';
                ?>
                <a href="<?= htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8') ?>"
                    <?= $is_active ? 'aria-current="page"' : '' ?>
                    title="<?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>"
                    class="flex items-center gap-2.5 h-9 px-3 rounded-lg text-sm transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 <?= $link_cls ?>">
                    <span class="material-icons-round text-[19px] w-5 text-center shrink-0 <?= $is_active ? '' : 'text-slate-400 dark:text-slate-500' ?>" aria-hidden="true"><?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="min-w-0 truncate"><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>
    <div class="shrink-0 p-3 border-t border-slate-200 dark:border-slate-800">
        <div class="flex items-center gap-2.5 p-2 rounded-lg">
            <div class="w-9 h-9 rounded-full bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 flex items-center justify-center text-slate-500 dark:text-slate-400 shrink-0">
                <span class="material-icons-round text-xl" aria-hidden="true">person</span>
            </div>
            <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-slate-900 dark:text-white truncate"
                    title="<?= htmlspecialchars($sidebar_user_name, ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($sidebar_user_name, ENT_QUOTES, 'UTF-8') ?>
                </p>
                <p class="text-xs text-slate-500 dark:text-slate-400 truncate">Manajer Toko</p>
            </div>
            <a href="<?= BASE_URL ?>admin/logout"
                aria-label="Keluar"
                title="Keluar"
                class="shrink-0 p-1.5 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 dark:hover:text-red-400 dark:hover:bg-red-950/30 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500/40">
                <span class="material-icons-round text-lg block" aria-hidden="true">logout</span>
            </a>
        </div>
    </div>
</aside>

<script>
    window.addEventListener('DOMContentLoaded', () => {
        const activeSidebarItem = document.querySelector('.sidebar-active-item');
        const sidebarNav = document.getElementById('admin-sidebar-nav');
        if (!activeSidebarItem || !sidebarNav) return;

        const navRect = sidebarNav.getBoundingClientRect();
        const activeRect = activeSidebarItem.getBoundingClientRect();
        const isOutOfView = activeRect.top < navRect.top + 16 || activeRect.bottom > navRect.bottom - 16;

        if (isOutOfView) {
            const scrollPos = sidebarNav.scrollTop + (activeRect.top - navRect.top) - (navRect.height / 2) + (activeRect.height / 2);
            sidebarNav.scrollTo({ top: scrollPos, behavior: 'smooth' });
        }
    });
</script>
