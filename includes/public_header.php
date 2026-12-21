<?php
// includes/public_header.php
$current_page = basename($_SERVER['PHP_SELF'], ".php");
$lb_glass_css = @filemtime(ROOT_PATH . 'assets/css/liquid-glass.css') ?: 1;
$nav_items = [
    'home' => ['label' => 'Beranda', 'icon' => 'home', 'url' => 'home'],
    'market' => ['label' => 'Belanja', 'icon' => 'shopping_basket', 'url' => 'market'],
    'about' => ['label' => 'Tentang Kami', 'icon' => 'info', 'url' => 'about'],
    'track' => ['label' => 'Lacak Pesanan', 'icon' => 'local_shipping', 'url' => 'track'],
];
?>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/scrollbars.css?v=2">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/liquid-glass.css?v=<?= $lb_glass_css ?>">
<header class="lb-glass sticky top-0 z-[90]">
    <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex items-center justify-between h-16 md:h-[72px] gap-4">
            <!-- Logo -->
            <a href="<?= BASE_URL ?>home" class="flex items-center gap-2.5 shrink-0 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 rounded-lg">
                <div class="size-9 shrink-0">
                    <img src="<?= BASE_URL ?>assets/images/logo-laba-sm.webp" alt="Logo Lapak Bangsawan" class="w-full h-full object-contain">
                </div>
                <div class="flex flex-col leading-none">
                    <span class="text-sm font-bold tracking-tight text-slate-900 dark:text-white">Lapak</span>
                    <span class="text-[11px] font-semibold text-blue-700 dark:text-blue-300 tracking-wide mt-0.5">Bangsawan</span>
                </div>
            </a>

            <!-- Desktop Navigation -->
            <nav aria-label="Navigasi utama" class="hidden md:flex items-center gap-1">
                <?php foreach ($nav_items as $key => $item):
                    $is_active = ($current_page === $key || ($current_page === 'index' && $key === 'home'));
                    ?>
                    <a href="<?= BASE_URL . $item['url'] ?>"
                        <?= $is_active ? 'aria-current="page"' : '' ?>
                        class="px-3.5 py-2 rounded-lg text-sm font-medium transition-colors whitespace-nowrap <?= $is_active ? 'bg-primary/10 text-blue-800 dark:text-blue-300 font-semibold' : 'text-slate-700 dark:text-slate-300 hover:bg-slate-900/5 dark:hover:bg-white/10 hover:text-slate-900 dark:hover:text-white' ?>">
                        <?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <!-- Right Actions -->
            <div class="flex items-center gap-1.5 shrink-0">
                <a href="<?= BASE_URL ?>cart"
                    aria-label="Keranjang belanja"
                    class="relative inline-flex items-center justify-center size-10 rounded-lg text-slate-700 dark:text-slate-300 hover:bg-slate-900/5 dark:hover:bg-white/10 hover:text-blue-800 dark:hover:text-blue-300 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40">
                    <span class="material-symbols-outlined !text-[24px]" aria-hidden="true">shopping_cart</span>
                    <span id="cart-badge-header"
                        class="absolute top-2 right-2 size-2 bg-red-500 rounded-full ring-2 ring-white dark:ring-[#111318] hidden" aria-hidden="true"></span>
                </a>

                <button id="mobile-menu-btn" type="button"
                    aria-label="Buka menu navigasi"
                    aria-controls="mobile-menu"
                    aria-expanded="false"
                    class="md:hidden inline-flex items-center justify-center size-10 rounded-lg text-slate-700 dark:text-slate-300 hover:bg-slate-900/5 dark:hover:bg-white/10 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40">
                    <span class="material-symbols-outlined !text-[26px]" aria-hidden="true">menu</span>
                </button>
            </div>
        </div>
    </div>
</header>

<!-- Mobile Menu Components -->
<div id="mobile-menu-overlay"
    class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm z-[1000] hidden opacity-0 transition-opacity duration-200 md:hidden">
</div>

<div id="mobile-menu" role="dialog" aria-modal="true" aria-label="Menu navigasi"
    class="fixed inset-y-0 right-0 z-[1001] w-[min(280px,85vw)] bg-white dark:bg-[#111827] border-l border-slate-200 dark:border-slate-800 shadow-2xl transform translate-x-full transition-transform duration-200 ease-out flex flex-col md:hidden">
    <div class="h-16 px-5 border-b border-slate-200/80 dark:border-slate-800 flex items-center justify-between shrink-0">
        <span class="font-semibold text-sm text-slate-900 dark:text-white">Menu</span>
        <button id="close-menu-btn" type="button"
            aria-label="Tutup menu navigasi"
            class="size-9 flex items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800 hover:text-slate-900 dark:hover:text-white transition-colors">
            <span class="material-symbols-outlined !text-[22px]" aria-hidden="true">close</span>
        </button>
    </div>
    <nav aria-label="Navigasi mobile" class="p-3 flex flex-col gap-1 overflow-y-auto">
        <?php foreach ($nav_items as $key => $item):
            $is_active = ($current_page === $key || ($current_page === 'index' && $key === 'home'));
            ?>
            <a href="<?= BASE_URL . $item['url'] ?>"
                <?= $is_active ? 'aria-current="page"' : '' ?>
                class="flex items-center gap-3 px-3.5 py-2.5 rounded-lg text-sm font-medium transition-colors <?= $is_active ? 'bg-primary/10 text-blue-800 dark:text-blue-300 font-semibold' : 'text-slate-700 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800' ?>">
                <span class="material-symbols-outlined !text-[20px] shrink-0" aria-hidden="true"><?= $item['icon'] ?></span>
                <span><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
</div>

<script>
    (function () {
        const initMenu = () => {
            const btn = document.getElementById('mobile-menu-btn');
            const closeBtn = document.getElementById('close-menu-btn');
            const menu = document.getElementById('mobile-menu');
            const overlay = document.getElementById('mobile-menu-overlay');

            if (!btn || !menu || !overlay) return;

            const setMenuOpen = (open) => {
                btn.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (open) {
                    menu.classList.remove('translate-x-full');
                    overlay.classList.remove('hidden');
                    document.body.style.overflow = 'hidden';
                    requestAnimationFrame(() => {
                        overlay.classList.remove('opacity-0');
                        overlay.classList.add('opacity-100');
                    });
                } else {
                    menu.classList.add('translate-x-full');
                    overlay.classList.remove('opacity-100');
                    overlay.classList.add('opacity-0');
                    document.body.style.overflow = '';
                    setTimeout(() => {
                        overlay.classList.add('hidden');
                    }, 200);
                }
            };

            btn.addEventListener('click', (e) => {
                e.preventDefault();
                setMenuOpen(menu.classList.contains('translate-x-full'));
            });
            if (closeBtn) closeBtn.addEventListener('click', () => setMenuOpen(false));
            overlay.addEventListener('click', () => setMenuOpen(false));
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && !menu.classList.contains('translate-x-full')) {
                    setMenuOpen(false);
                    btn.focus();
                }
            });
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initMenu);
        } else {
            initMenu();
        }

        const updateBadge = () => {
            let cart = [];
            try {
                const parsed = JSON.parse(localStorage.getItem('cart'));
                if (Array.isArray(parsed)) cart = parsed;
            } catch (e) { cart = []; }
            const badge = document.getElementById('cart-badge-header');
            if (badge) {
                if (cart.length > 0) badge.classList.remove('hidden');
                else badge.classList.add('hidden');
            }
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', updateBadge);
        } else {
            updateBadge();
        }
        window.addEventListener('storage', updateBadge);
    })();
</script>
