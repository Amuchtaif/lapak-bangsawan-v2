<?php require_once dirname(__DIR__) . '/config/init.php';
require_once ROOT_PATH . 'helpers/preorder.php';
// Id produk Pre-Order (kategori ayam) untuk info di keranjang
$po_ids = [];
$po_q = $conn->query("SELECT id FROM products WHERE category_id IN (" . implode(',', array_map('intval', PREORDER_CATEGORY_IDS)) . ")");
while ($po_q && ($po_r = $po_q->fetch_assoc())) { $po_ids[] = (string) $po_r['id']; }
?>
<!DOCTYPE html>
<html class="light" lang="en">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Your Cart - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link href="https://fonts.googleapis.com" rel="preconnect" />
    <link crossorigin="" href="https://fonts.gstatic.com" rel="preconnect" />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&amp;display=swap"
        rel="stylesheet" />
    <link
        href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=swap"
        rel="stylesheet" />
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <script>
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#0d59f2",
                        "background-light": "#f5f6f8",
                        "background-dark": "#101622",
                        "card-dark": "#1e2736",
                    },
                    fontFamily: {
                        "display": ["Inter", "sans-serif"]
                    },
                    borderRadius: {
                        "DEFAULT": "0.25rem",
                        "lg": "0.5rem",
                        "xl": "0.75rem",
                        "full": "9999px"
                    },
                },
            },
        }
    </script>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-900 dark:text-white font-display antialiased flex flex-col min-h-screen">

    <?php include ROOT_PATH . "includes/public_header.php"; ?>

    <main class="flex-grow w-full max-w-[1400px] mx-auto px-4 md:px-8 pt-12 md:pt-20 pb-12">
        <h3 class="text-2xl md:text-3xl font-black text-slate-900 dark:text-white mb-8">Keranjang Belanja</h3>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8" id="cart-container">
            <!-- Cart Items -->
            <div class="lg:col-span-2 flex flex-col gap-4">
                <div
                    class="bg-white dark:bg-card-dark rounded-xl shadow-sm border border-slate-200 dark:border-slate-800 overflow-hidden">
                    <div id="cart-items" class="divide-y divide-slate-200 dark:divide-slate-700">
                        <!-- Items will be injected here -->
                    </div>
                </div>

                <div id="empty-cart-message"
                    class="hidden flex flex-col items-center justify-center py-16 px-4 bg-white dark:bg-card-dark rounded-3xl border border-slate-200 dark:border-slate-800 text-center">
                    <div
                        class="size-32 bg-slate-50 dark:bg-slate-800 rounded-full flex items-center justify-center mb-6 relative">
                        <span
                            class="material-symbols-outlined text-6xl text-slate-300 dark:text-slate-600">shopping_cart</span>
                        <div
                            class="absolute top-2 right-2 bg-red-500 rounded-full p-2 border-4 border-white dark:border-card-dark">
                            <span class="material-symbols-outlined text-white text-sm font-bold">close</span>
                        </div>
                    </div>
                    <h3 class="text-2xl font-black text-slate-900 dark:text-white mb-2">Keranjang Anda Kosong</h3>
                    <p class="text-slate-500 dark:text-slate-400 max-w-xs mx-auto mb-8 leading-relaxed">
                        Sepertinya Anda belum menambahkan produk apapun. Yuk mulai belanja kebutuhan Anda sekarang!
                    </p>
                    <a href="<?= BASE_URL ?>market"
                        class="group bg-primary hover:bg-blue-700 text-white font-bold py-3 px-8 rounded-xl shadow-lg shadow-blue-500/30 transition-all flex items-center gap-2 hover:-translate-y-1">
                        <span class="material-symbols-outlined group-hover:animate-bounce">storefront</span>
                        Mulai Belanja
                    </a>
                </div>
            </div>

            <!-- Summary -->
            <div class="lg:col-span-1">
                <div
                    class="bg-white dark:bg-card-dark rounded-xl shadow-sm border border-slate-200 dark:border-slate-800 p-6 sticky top-24">
                    <p id="po-cart-note" class="hidden text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg p-3 mb-4">Pesanan ayam adalah Pre-Order. Tanggal kirim dipilih di langkah berikutnya.</p>
                    <h2 class="text-lg font-bold text-slate-900 dark:text-white mb-4">Ringkasan Pesanan</h2>

                    <div class="space-y-3 mb-6">
                        <div class="flex justify-between text-sm">
                            <span class="text-slate-500 dark:text-slate-400">Subtotal</span>
                            <span class="font-medium text-slate-900 dark:text-white" id="summary-subtotal">Rp 0</span>
                        </div>
                        <div class="flex justify-between text-sm">
                            <span class="text-slate-500 dark:text-slate-400">Estimasi Pengiriman</span>
                            <span class="font-medium text-slate-900 dark:text-white" id="summary-shipping">Akan
                                dihitung</span>
                        </div>
                        <div
                            class="border-t border-slate-200 dark:border-slate-700 pt-3 flex justify-between items-end">
                            <span class="font-bold text-slate-900 dark:text-white">Total</span>
                            <span class="text-xl font-black text-primary" id="summary-total">Rp 0</span>
                        </div>
                    </div>

                    <a href="checkout" id="checkout-btn"
                        class="block w-full bg-primary hover:bg-blue-700 text-white text-center font-bold py-3 px-4 rounded-lg shadow-sm shadow-blue-500/20 active:scale-95 transition-all">
                        Lanjut ke Pembayaran
                    </a>
                </div>
            </div>
        </div>
    </main>

    <?php include ROOT_PATH . "includes/public_footer.php"; ?>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            renderCart();
        });

        function renderCart() {
            const cartItemsContainer = document.getElementById('cart-items');
            const emptyMessage = document.getElementById('empty-cart-message');
            const cartContainer = document.getElementById('cart-container'); // To potentially hide summary if empty? Actually nice to show empty state.
            const subtotalEl = document.getElementById('summary-subtotal');
            const totalEl = document.getElementById('summary-total');

            let cart = JSON.parse(localStorage.getItem('cart')) || [];

            if (cart.length === 0) {
                cartItemsContainer.innerHTML = '';
                emptyMessage.classList.remove('hidden');
                document.querySelector('.lg\\:col-span-1').style.display = 'none'; // Hide summary
                return;
            } else {
                emptyMessage.classList.add('hidden');
                document.querySelector('.lg\\:col-span-1').style.display = 'block';
            }

            const PO_IDS = <?= json_encode($po_ids) ?>;
            document.getElementById('po-cart-note').classList.toggle('hidden', !cart.some(i => PO_IDS.includes(String(i.product_id))));

            const BASE_URL = '<?= BASE_URL ?>';
            const getImageUrl = (path) => {
                if (!path) return '';
                if (path.startsWith('http') || path.startsWith('//')) return path;
                // If path starts with assets/, it needs BASE_URL
                return BASE_URL + path;
            };

            let html = '';
            let total = 0;

            cart.forEach((item, index) => {
                total += item.total_price;

                // Determine units from item data
                let unit = item.unit || 'kg';
                let weightLabel = (['pcs', 'box', 'porsi', 'paket'].includes(unit)) ? 'Qty' : 'Berat';
                let priceUnit = '/ ' + unit;

                const itemImg = getImageUrl(item.image);

                html += `
                <div class="p-4 sm:p-6 flex gap-4 sm:gap-6 items-start sm:items-center">
                    <div class="h-20 w-20 sm:h-24 sm:w-24 flex-shrink-0 overflow-hidden rounded-lg bg-slate-100 border border-slate-200 dark:border-slate-700">
                        ${itemImg ? `<img src="${itemImg}" alt="${item.name}" class="h-full w-full object-cover object-center">` : '<div class="flex h-full items-center justify-center text-slate-400"><span class="material-symbols-outlined">image_not_supported</span></div>'}
                    </div>
                    <div class="flex flex-1 flex-col">
                        <div class="flex justify-between">
                            <h3 class="text-base font-bold text-slate-900 dark:text-white"><a href="#">${item.name}</a></h3>
                            <p class="text-base font-bold text-slate-900 dark:text-white">Rp ${new Intl.NumberFormat('id-ID').format(item.total_price)}</p>
                        </div>
                        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">${weightLabel}: ${item.weight} ${unit}</p>
                        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Harga Satuan: Rp ${new Intl.NumberFormat('id-ID').format(item.price)} ${priceUnit}</p>
                        
                        <div class="flex items-center justify-between mt-4">
                            <button onclick="removeItem(${index})" class="text-sm font-medium text-red-600 hover:text-red-500 flex items-center gap-1">
                                <span class="material-symbols-outlined text-base">delete</span> Hapus
                            </button>
                        </div>
                    </div>
                </div>
                `;
            });

            cartItemsContainer.innerHTML = html;

            let subtotal = 0;
            cart.forEach(item => subtotal += item.total_price);
            subtotalEl.innerText = 'Rp ' + new Intl.NumberFormat('id-ID').format(subtotal);
            // Update total with subtotal as placeholder
            totalEl.innerText = 'Rp ' + new Intl.NumberFormat('id-ID').format(subtotal);

            // Fetch dynamic totals from API
            fetch(BASE_URL + 'public/api_calculate_total.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ items: cart })
            })
                .then(res => res.json())
                .then(data => {
                    if (data.total !== undefined) {
                        totalEl.innerText = data.total_formatted;

                        // Show discounts if any
                        let discountHtml = '';
                        if (data.total_discount > 0) {
                            data.discounts_detail.forEach(d => {
                                discountHtml += `
                                <div class="flex justify-between text-sm text-green-600 font-bold">
                                    <span>${d.label}</span>
                                    <span>${d.amount_formatted}</span>
                                </div>
                            `;
                            });
                        }

                        // Inject discount before total
                        const summaryContainer = subtotalEl.parentElement.parentElement;
                        // Remove old discounts if any
                        summaryContainer.querySelectorAll('.text-green-600').forEach(el => el.remove());
                        // Insert new ones
                        subtotalEl.parentElement.insertAdjacentHTML('afterend', discountHtml);
                    }
                });
        }

        function removeItem(index) {
            let cart = JSON.parse(localStorage.getItem('cart')) || [];
            cart.splice(index, 1);
            localStorage.setItem('cart', JSON.stringify(cart));
            renderCart();
            // Also update badge in header if we had one here, or dispatch event
        }
    </script>
</body>

</html>