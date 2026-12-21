<?php require_once dirname(__DIR__) . '/config/init.php';
require_once ROOT_PATH . 'helpers/preorder.php';
// Id produk Pre-Order (kategori ayam) untuk info di keranjang
$po_ids = [];
$po_q = $conn->query("SELECT id FROM products WHERE category_id IN (" . implode(',', array_map('intval', PREORDER_CATEGORY_IDS)) . ")");
while ($po_q && ($po_r = $po_q->fetch_assoc())) { $po_ids[] = (string) $po_r['id']; }
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Keranjang Belanja - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link href="https://fonts.googleapis.com" rel="preconnect" />
    <link crossorigin="" href="https://fonts.gstatic.com" rel="preconnect" />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap"
        rel="stylesheet" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0..1,0&display=swap" rel="stylesheet" />
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <script>
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#1d4ed8",
                        "background-light": "#f7f8fa",
                        "background-dark": "#0b1120",
                        "card-dark": "#111827",
                    },
                    fontFamily: {
                        "display": ["Plus Jakarta Sans", "system-ui", "sans-serif"]
                    },
                },
            },
        }
    </script>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-900 dark:text-slate-100 font-display antialiased flex flex-col min-h-screen">

    <?php include ROOT_PATH . "includes/public_header.php"; ?>

    <main class="flex-grow w-full max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 pt-6 md:pt-10 pb-16">
        <!-- Page Heading -->
        <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4 pb-2">
            <div>
                <a href="<?= BASE_URL ?>market"
                    class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-primary dark:text-slate-400 transition-colors mb-2">
                    <i class="fa-solid fa-arrow-left text-xs" aria-hidden="true"></i>
                    Lanjut belanja
                </a>
                <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900 dark:text-white">Keranjang Belanja</h1>
            </div>
            <p id="cart-count-label" class="text-sm text-slate-500 dark:text-slate-400 tabular-nums"></p>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 pt-6" id="cart-container">
            <!-- Cart Items -->
            <div class="lg:col-span-8 min-w-0">
                <div id="cart-items-wrapper"
                    class="bg-white dark:bg-card-dark rounded-xl border border-slate-200/80 dark:border-slate-800 overflow-hidden">
                    <div id="cart-items" class="space-y-2">
                        <!-- Items will be injected here -->
                    </div>
                </div>

                <!-- Empty State -->
                <div id="empty-cart-message"
                    class="hidden flex flex-col items-center justify-center py-20 px-6 bg-white dark:bg-card-dark rounded-xl border border-dashed border-slate-300 dark:border-slate-700 text-center">
                    <div class="size-14 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center text-slate-400 dark:text-slate-500 mb-5">
                        <i class="fa-solid fa-cart-shopping text-xl" aria-hidden="true"></i>
                    </div>
                    <h2 class="text-lg font-semibold text-slate-900 dark:text-white mb-2">Keranjang Anda masih kosong</h2>
                    <p class="text-sm text-slate-500 dark:text-slate-400 max-w-sm leading-relaxed mb-7">
                        Belum ada produk yang ditambahkan. Pilih daging segar atau paket pilihan di katalog kami.
                    </p>
                    <a href="<?= BASE_URL ?>market"
                        class="inline-flex items-center gap-2 bg-primary hover:bg-blue-700 text-white text-sm font-semibold py-2.5 px-6 rounded-lg transition-colors">
                        <i class="fa-solid fa-store text-xs" aria-hidden="true"></i>
                        Lihat Katalog
                    </a>
                </div>
            </div>

            <!-- Summary -->
            <aside id="summary-column" class="lg:col-span-4">
                <div class="bg-white dark:bg-card-dark rounded-xl border border-slate-200/80 dark:border-slate-800 p-6 lg:sticky lg:top-24">
                    <div id="po-cart-note"
                        class="hidden items-start gap-2.5 text-xs text-amber-900 dark:text-amber-200 bg-amber-50 dark:bg-amber-900/20 border border-amber-200/80 dark:border-amber-800/50 rounded-lg p-3 mb-5 leading-relaxed">
                        <i class="fa-regular fa-calendar-check text-amber-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                        <span>Pesanan ayam termasuk Pre-Order. Tanggal kirim dapat dipilih di halaman checkout.</span>
                    </div>

                    <h2 class="text-base font-semibold text-slate-900 dark:text-white mb-4">Ringkasan Pesanan</h2>

                    <div class="space-y-3 mb-6">
                        <div class="flex justify-between text-sm">
                            <span class="text-slate-500 dark:text-slate-400">Subtotal</span>
                            <span class="font-medium text-slate-900 dark:text-white tabular-nums" id="summary-subtotal">Rp 0</span>
                        </div>
                        <div id="summary-discounts" class="space-y-2"></div>
                        <div class="flex justify-between text-sm">
                            <span class="text-slate-500 dark:text-slate-400">Ongkos kirim</span>
                            <span class="text-slate-500 dark:text-slate-400" id="summary-shipping">Dihitung saat checkout</span>
                        </div>
                        <div class="pt-3 flex justify-between items-baseline">
                            <span class="text-sm font-semibold text-slate-900 dark:text-white">Estimasi Total</span>
                            <span class="text-xl font-bold text-slate-900 dark:text-white tabular-nums" id="summary-total">Rp 0</span>
                        </div>
                    </div>

                    <a href="checkout" id="checkout-btn"
                        class="flex items-center justify-center gap-2 w-full bg-primary hover:bg-blue-700 text-white text-sm font-semibold py-3 px-4 rounded-lg transition-colors">
                        Lanjut ke Checkout
                        <i class="fa-solid fa-arrow-right text-xs" aria-hidden="true"></i>
                    </a>
                    <p class="mt-3 text-center text-xs text-slate-400 dark:text-slate-500">
                        Tersedia pembayaran transfer bank &amp; COD
                    </p>
                </div>
            </aside>
        </div>
    </main>

    <?php include ROOT_PATH . "includes/public_footer.php"; ?>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            renderCart();
        });

        function escapeHtml(str) {
            return String(str ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        function readCartSafe() {
            try {
                const parsed = JSON.parse(localStorage.getItem('cart'));
                return Array.isArray(parsed) ? parsed : [];
            } catch (e) {
                return [];
            }
        }

        function renderCart() {
            const cartItemsContainer = document.getElementById('cart-items');
            const itemsWrapper = document.getElementById('cart-items-wrapper');
            const emptyMessage = document.getElementById('empty-cart-message');
            const subtotalEl = document.getElementById('summary-subtotal');
            const totalEl = document.getElementById('summary-total');
            const discountsEl = document.getElementById('summary-discounts');
            const summaryCol = document.getElementById('summary-column');
            const countLabel = document.getElementById('cart-count-label');
            const itemsCol = itemsWrapper.parentElement;

            const cart = readCartSafe();

            if (countLabel) {
                countLabel.textContent = cart.length > 0 ? `${cart.length} item` : '';
            }

            if (cart.length === 0) {
                cartItemsContainer.innerHTML = '';
                itemsWrapper.classList.add('hidden');
                emptyMessage.classList.remove('hidden');
                if (summaryCol) summaryCol.classList.add('hidden');
                if (itemsCol) {
                    itemsCol.classList.remove('lg:col-span-8');
                    itemsCol.classList.add('lg:col-span-12');
                }
                return;
            } else {
                itemsWrapper.classList.remove('hidden');
                emptyMessage.classList.add('hidden');
                if (summaryCol) summaryCol.classList.remove('hidden');
                if (itemsCol) {
                    itemsCol.classList.remove('lg:col-span-12');
                    itemsCol.classList.add('lg:col-span-8');
                }
            }

            const PO_IDS = <?= json_encode($po_ids) ?>;
            const poNote = document.getElementById('po-cart-note');
            if (poNote) {
                const hasPo = cart.some(i => PO_IDS.includes(String(i.product_id)));
                poNote.classList.toggle('hidden', !hasPo);
                poNote.classList.toggle('flex', hasPo);
            }

            const BASE_URL = '<?= BASE_URL ?>';
            const getImageUrl = (path) => {
                if (!path) return '';
                const s = String(path);
                if (s.startsWith('http://') || s.startsWith('https://') || s.startsWith('//')) return s;
                return BASE_URL + s.replace(/^\/+/, '');
            };

            let html = '';
            let subtotal = 0;

            cart.forEach((item, index) => {
                const itemTotal = parseFloat(item.total_price) || 0;
                const itemPrice = parseFloat(item.price) || 0;
                subtotal += itemTotal;

                const unit = String(item.unit || 'kg');
                const weightLabel = (['pcs', 'box', 'porsi', 'paket'].includes(unit)) ? 'Jumlah' : 'Berat';
                const itemImg = getImageUrl(item.image);
                const itemName = String(item.name || 'Produk');
                const productHref = item.product_id ? (BASE_URL + 'product-detail?id=' + encodeURIComponent(item.product_id)) : '#';
                const isPoItem = PO_IDS.includes(String(item.product_id));

                html += `
                <article class="p-4 sm:p-5 flex gap-4 sm:gap-5 items-start">
                    <a href="${escapeHtml(productHref)}" class="size-20 sm:size-24 flex-shrink-0 overflow-hidden rounded-lg bg-slate-100 dark:bg-slate-800 border border-slate-200/80 dark:border-slate-700">
                        ${itemImg
                            ? `<img src="${escapeHtml(itemImg)}" alt="${escapeHtml(itemName)}" loading="lazy" class="h-full w-full object-cover object-center">`
                            : '<div class="flex h-full items-center justify-center text-slate-400"><i class="fa-regular fa-image text-lg" aria-hidden="true"></i></div>'}
                    </a>
                    <div class="flex flex-1 min-w-0 flex-col">
                        <div class="flex flex-col sm:flex-row sm:justify-between sm:items-start gap-1 sm:gap-4">
                            <div class="min-w-0">
                                <h3 class="text-sm sm:text-base font-semibold text-slate-900 dark:text-white leading-snug" title="${escapeHtml(itemName)}">
                                    <a href="${escapeHtml(productHref)}" class="hover:text-primary transition-colors">${escapeHtml(itemName)}</a>
                                </h3>
                                ${isPoItem ? '<span class="inline-flex items-center gap-1 mt-1 text-[11px] font-medium text-amber-700 dark:text-amber-400"><i class="fa-regular fa-clock text-[10px]" aria-hidden="true"></i> Pre-Order</span>' : ''}
                            </div>
                            <p class="text-sm sm:text-base font-semibold text-slate-900 dark:text-white whitespace-nowrap shrink-0 tabular-nums">Rp ${new Intl.NumberFormat('id-ID').format(itemTotal)}</p>
                        </div>

                        <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs sm:text-sm text-slate-500 dark:text-slate-400 tabular-nums">
                            <span>${weightLabel}: ${escapeHtml(item.weight)} ${escapeHtml(unit)}</span>
                            <span class="text-slate-300 dark:text-slate-600" aria-hidden="true">&bull;</span>
                            <span>Rp ${new Intl.NumberFormat('id-ID').format(itemPrice)} / ${escapeHtml(unit)}</span>
                        </div>

                        <div class="mt-3">
                            <button type="button" onclick="removeItem(${index})"
                                class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-red-600 dark:text-slate-400 dark:hover:text-red-400 transition-colors">
                                <i class="fa-regular fa-trash-can text-[11px]" aria-hidden="true"></i>
                                Hapus
                            </button>
                        </div>
                    </div>
                </article>
                `;
            });

            cartItemsContainer.innerHTML = html;

            subtotalEl.innerText = 'Rp ' + new Intl.NumberFormat('id-ID').format(subtotal);
            totalEl.innerText = 'Rp ' + new Intl.NumberFormat('id-ID').format(subtotal);
            if (discountsEl) discountsEl.innerHTML = '';

            fetch(BASE_URL + 'public/api_calculate_total.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ items: cart })
            })
                .then(res => res.json())
                .then(data => {
                    if (data.total !== undefined) {
                        totalEl.innerText = data.total_formatted;

                        if (discountsEl) {
                            let discountHtml = '';
                            if (data.total_discount > 0 && Array.isArray(data.discounts_detail)) {
                                data.discounts_detail.forEach(d => {
                                    discountHtml += `
                                    <div class="flex justify-between text-sm text-emerald-700 dark:text-emerald-400 font-medium tabular-nums">
                                        <span>${escapeHtml(d.label)}</span>
                                        <span>${escapeHtml(d.amount_formatted)}</span>
                                    </div>
                                `;
                                });
                            }
                            discountsEl.innerHTML = discountHtml;
                        }
                    }
                })
                .catch(err => console.error('Gagal menghitung total:', err));
        }

        function removeItem(index) {
            const cart = readCartSafe();
            cart.splice(index, 1);
            localStorage.setItem('cart', JSON.stringify(cart));
            window.dispatchEvent(new Event('storage'));
            renderCart();
        }
    </script>
</body>

</html>
