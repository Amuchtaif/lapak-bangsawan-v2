<?php require_once dirname(__DIR__) . '/config/init.php'; ?>
<!DOCTYPE html>
<?php
// Generate Order Token for Idempotency
$order_token = bin2hex(random_bytes(16));
?>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Checkout - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link href="https://fonts.googleapis.com" rel="preconnect" />
    <link crossorigin="" href="https://fonts.gstatic.com" rel="preconnect" />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap"
        rel="stylesheet" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0..1,0&display=swap" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <script>
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#1d4ed8",
                        "primary-dark": "#1e40af",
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
    <style>
        .custom-scrollbar::-webkit-scrollbar {
            width: 4px;
        }

        .custom-scrollbar::-webkit-scrollbar-track {
            background: transparent;
        }

        .custom-scrollbar::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 10px;
        }

        .dark .custom-scrollbar::-webkit-scrollbar-thumb {
            background: #475569;
        }

        @media (max-width: 768px) {
            .mobile-bottom-bar {
                box-shadow: 0 -8px 24px -12px rgba(15, 23, 42, 0.14);
            }
        }

        /* Pre-Order: banner jadwal kurir lokal lama hanya untuk keranjang tanpa ayam. */
        #shipping-rates-section[data-po="1"] .local-courier-banner {
            display: none;
        }

        #shipping-rates-section:not([data-po="1"]) .po-rate-note {
            display: none;
        }
    </style>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-900 dark:text-slate-100 font-display antialiased flex flex-col min-h-screen">

    <?php include ROOT_PATH . "includes/public_header.php"; ?>

    <main class="flex-grow w-full max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 pt-6 md:pt-10 pb-32 md:pb-16">
        <!-- Page Heading -->
        <div class="pb-2">
            <a href="cart"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-primary dark:text-slate-400 transition-colors mb-2">
                <i class="fa-solid fa-arrow-left text-xs" aria-hidden="true"></i>
                Kembali ke keranjang
            </a>
            <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900 dark:text-white">Checkout</h1>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10 pt-6">
            <!-- Form -->
            <form id="checkout-form" class="lg:col-span-8 flex flex-col gap-6 min-w-0">
                <!-- Step 1: Contact & Shipping -->
                <section
                    class="bg-white dark:bg-card-dark p-5 sm:p-7 rounded-xl border border-slate-200/80 dark:border-slate-800">
                    <!-- Idempotency Token -->
                    <input type="hidden" name="order_token" value="<?= htmlspecialchars($order_token, ENT_QUOTES, 'UTF-8') ?>">
                    <h2 class="text-base sm:text-lg font-semibold text-slate-900 dark:text-white mb-6 flex items-center gap-3">
                        <span
                            class="flex items-center justify-center size-7 rounded-lg bg-primary/10 text-primary text-xs font-bold tabular-nums">1</span>
                        Informasi Pengiriman
                    </h2>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div class="md:col-span-2">
                            <label for="checkout-name"
                                class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5">
                                Nama Lengkap
                            </label>
                            <input id="checkout-name" type="text" name="name" required autocomplete="name"
                                class="w-full rounded-lg border-slate-200 bg-slate-50/70 dark:bg-slate-800/80 dark:border-slate-700 text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors py-2.5">
                        </div>

                        <div>
                            <label for="checkout-email"
                                class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5">
                                Email <span class="text-slate-400 font-normal">(Opsional)</span>
                            </label>
                            <input id="checkout-email" type="email" name="email" autocomplete="email"
                                class="w-full rounded-lg border-slate-200 bg-slate-50/70 dark:bg-slate-800/80 dark:border-slate-700 text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors py-2.5">
                        </div>

                        <div>
                            <label for="checkout-phone"
                                class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5">
                                Nomor WhatsApp
                            </label>
                            <input id="checkout-phone" type="tel" name="phone" required placeholder="08123456789"
                                minlength="11" maxlength="15" oninput="this.value = this.value.replace(/[^0-9]/g, '')"
                                class="w-full rounded-lg border-slate-200 bg-slate-50/70 dark:bg-slate-800/80 dark:border-slate-700 text-sm tabular-nums focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors py-2.5">
                            <p class="text-xs text-slate-400 mt-1.5">Gunakan nomor WhatsApp aktif untuk konfirmasi pesanan.</p>
                        </div>

                        <div class="md:col-span-2">
                            <label for="checkout-address"
                                class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5">
                                Alamat Lengkap
                            </label>
                            <textarea id="checkout-address" name="address" required rows="2"
                                placeholder="Nama jalan, nomor rumah, RT/RW, patokan"
                                class="w-full rounded-lg border-slate-200 bg-slate-50/70 dark:bg-slate-800/80 dark:border-slate-700 text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors p-3"></textarea>
                        </div>

                        <div class="md:col-span-2 relative" id="area-search-container">
                            <div class="flex items-center justify-between gap-2 mb-1.5">
                                <label for="area-search-input"
                                    class="block text-sm font-medium text-slate-700 dark:text-slate-300">
                                    Kota / Kecamatan
                                </label>
                                <button type="button" id="btn-geolocation"
                                    class="inline-flex items-center gap-1.5 text-xs font-medium text-primary hover:text-primary-dark px-2 py-1 rounded-md hover:bg-primary/5 transition-colors">
                                    <i class="fa-solid fa-location-crosshairs text-[11px]" aria-hidden="true"></i>
                                    <span>Gunakan Lokasi Saya</span>
                                </button>
                            </div>
                            <input type="text" id="area-search-input" required autocomplete="off"
                                placeholder="Ketik minimal 3 karakter untuk mencari..."
                                class="w-full rounded-lg border-slate-200 bg-slate-50/70 dark:bg-slate-800/80 dark:border-slate-700 text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors py-2.5">

                            <input type="hidden" name="destination_area_id" id="destination-area-id">
                            <input type="hidden" name="destination_area_text" id="destination-area-text">
                            <input type="hidden" name="dest_lat" id="dest-lat">
                            <input type="hidden" name="dest_lng" id="dest-lng">

                            <!-- Search Results -->
                            <div id="area-results"
                                class="hidden absolute z-50 w-full mt-1.5 bg-white dark:bg-card-dark border border-slate-200 dark:border-slate-700 rounded-lg shadow-lg max-h-60 overflow-y-auto custom-scrollbar">
                            </div>
                        </div>

                        <div>
                            <label for="postal-code"
                                class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5">
                                Kode Pos
                            </label>
                            <input type="text" name="postal_code" id="postal-code" maxlength="5" pattern="\d{5}"
                                placeholder="45132" oninput="this.value = this.value.replace(/[^0-9]/g, '')"
                                class="w-full rounded-lg border-slate-200 bg-slate-50/70 dark:bg-slate-800/80 dark:border-slate-700 text-sm tabular-nums focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors py-2.5">
                        </div>
                    </div>

                    <!-- Shipping Rates Container -->
                    <div id="shipping-rates-section"
                        class="hidden space-y-3 pt-5 mt-5">
                        <div>
                            <p class="text-sm font-semibold text-slate-900 dark:text-white">Pilih Kurir Pengiriman</p>
                            <p class="po-rate-note text-xs text-slate-500 mt-0.5">Ongkir merupakan estimasi. Pengiriman dijadwalkan pada tanggal kirim.</p>
                        </div>
                        <div id="shipping-rates-list" class="grid grid-cols-1 gap-2.5">
                            <!-- Rates will be injected here -->
                        </div>
                    </div>

                    <div class="pt-5 mt-5">
                        <label for="checkout-notes"
                            class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1.5">
                            Catatan Pesanan <span class="text-slate-400 font-normal">(Opsional)</span>
                        </label>
                        <textarea id="checkout-notes" name="order_notes" rows="2"
                            placeholder="Contoh: Tolong dikirim sore hari atau potongan tertentu"
                            class="w-full rounded-lg border-slate-200 bg-slate-50/70 dark:bg-slate-800/80 dark:border-slate-700 text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors p-3"></textarea>
                    </div>
                </section>

                <!-- Step 2 (Conditional): Tanggal Kirim (Pre-Order) -->
                <section id="date-card" hidden
                    class="scroll-mt-24 bg-white dark:bg-card-dark p-5 sm:p-7 rounded-xl border border-slate-200/80 dark:border-slate-800 transition-colors">
                    <div class="flex items-center justify-between gap-3 mb-1.5">
                        <h2 class="text-base sm:text-lg font-semibold text-slate-900 dark:text-white flex items-center gap-3">
                            <span
                                class="flex items-center justify-center size-7 rounded-lg bg-primary/10 text-primary text-xs font-bold tabular-nums">2</span>
                            Tanggal Kirim
                        </h2>
                        <span
                            class="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-amber-50 dark:bg-amber-900/30 text-amber-800 dark:text-amber-200 border border-amber-200/80 dark:border-amber-700/50 px-2.5 py-0.5 text-[11px] font-medium">
                            <i class="fa-regular fa-calendar-check text-[10px]" aria-hidden="true"></i>
                            Pre-Order
                        </span>
                    </div>
                    <p class="text-sm text-slate-500 dark:text-slate-400 pl-10 mb-5">Pesanan ayam dikirim pada tanggal yang Anda pilih.</p>

                    <div id="date-cutoff-info"></div>

                    <div id="date-loading" class="hidden grid grid-cols-4 gap-2.5 mt-4" aria-hidden="true"></div>

                    <div id="date-fail"
                        class="hidden mt-4 rounded-lg border border-red-200 bg-red-50 dark:bg-red-900/20 dark:border-red-800/50 p-4 text-sm text-red-700 dark:text-red-300"
                        role="alert">
                        <p class="font-semibold">Tanggal kirim belum bisa dimuat.</p>
                        <p class="mt-0.5 text-xs">Periksa koneksi internet Anda, lalu coba lagi.</p>
                        <button type="button" id="date-retry"
                            class="mt-3 min-h-[38px] rounded-lg border border-red-300 bg-white dark:bg-card-dark px-4 text-xs font-semibold text-red-700 dark:text-red-300 hover:bg-red-50 transition-colors">
                            Coba lagi
                        </button>
                    </div>

                    <div id="date-empty"
                        class="hidden mt-4 rounded-lg border border-slate-200 bg-slate-50 dark:bg-slate-800/50 dark:border-slate-700 p-4 text-sm text-slate-600 dark:text-slate-300">
                        Belum ada tanggal kirim tersedia. Silakan hubungi kami lewat WhatsApp.
                    </div>

                    <fieldset id="date-fieldset" class="mt-4 min-w-0 border-0 p-0">
                        <legend class="sr-only">Pilih tanggal kirim</legend>
                        <div id="date-chips" class="grid grid-cols-4 gap-2.5"></div>
                    </fieldset>

                    <p id="date-confirm" aria-live="polite"
                        class="hidden mt-4 items-center gap-2 text-sm font-medium text-slate-800 dark:text-slate-100"></p>
                    <p id="date-error" role="alert"
                        class="hidden mt-3 items-center gap-1.5 text-sm font-medium text-red-600">
                        <i class="fa-solid fa-circle-exclamation text-sm" aria-hidden="true"></i>
                        <span id="date-error-text">Pilih tanggal kirim terlebih dahulu.</span>
                    </p>

                    <p id="date-mixed-note"
                        class="hidden mt-3 items-start gap-2 text-xs text-slate-500 dark:text-slate-400">
                        <i class="fa-solid fa-circle-info text-slate-400 mt-0.5" aria-hidden="true"></i>
                        <span>Pesanan Anda juga berisi produk non-ayam. Seluruh pesanan dikirim pada tanggal ini.</span>
                    </p>

                    <div id="po-note-cod"
                        class="hidden mt-4 items-start gap-2.5 rounded-lg border border-amber-200/80 bg-amber-50 dark:bg-amber-900/20 dark:border-amber-800/50 p-3 text-xs text-amber-900 dark:text-amber-200 leading-relaxed">
                        <i class="fa-solid fa-scale-balanced text-amber-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                        <div>
                            <p class="font-semibold">Harga ayam final mengikuti berat timbang</p>
                            <p class="mt-0.5">Ayam ditimbang saat disiapkan, jadi berat bisa sedikit berbeda dari pesanan. Anda membayar ke kurir sesuai hasil timbang.</p>
                        </div>
                    </div>
                    <div id="po-note-transfer"
                        class="hidden mt-4 items-start gap-2.5 rounded-lg border border-emerald-200/80 bg-emerald-50 dark:bg-emerald-900/20 dark:border-emerald-800/50 p-3 text-xs text-emerald-900 dark:text-emerald-200 leading-relaxed">
                        <i class="fa-solid fa-lock text-emerald-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                        <div>
                            <p class="font-semibold">Harga tetap sesuai pesanan</p>
                            <p class="mt-0.5">Bayar sesuai total tagihan. Selisih berat timbang tidak mengubah tagihan Anda.</p>
                        </div>
                    </div>
                </section>

                <!-- Payment Method -->
                <section
                    class="bg-white dark:bg-card-dark p-5 sm:p-7 rounded-xl border border-slate-200/80 dark:border-slate-800">
                    <h2 class="text-base sm:text-lg font-semibold text-slate-900 dark:text-white mb-5 flex items-center gap-3">
                        <span id="step-pay"
                            class="flex items-center justify-center size-7 rounded-lg bg-primary/10 text-primary text-xs font-bold tabular-nums">2</span>
                        Metode Pembayaran
                    </h2>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <label
                            class="cursor-pointer relative rounded-lg border border-slate-200 dark:border-slate-700 p-4 flex flex-col gap-1.5 hover:bg-slate-50 dark:hover:bg-slate-800/60 transition-colors has-[:checked]:border-primary has-[:checked]:bg-primary/[0.04] has-[:checked]:ring-1 has-[:checked]:ring-primary">
                            <div class="flex items-center gap-3">
                                <input type="radio" name="payment_method" value="transfer"
                                    class="text-primary focus:ring-primary size-4" checked
                                    onchange="togglePaymentInfo()">
                                <span class="text-sm font-semibold text-slate-900 dark:text-white">Transfer Bank</span>
                            </div>
                            <span class="text-xs text-slate-500 pl-7">Bayar melalui transfer BSI</span>
                        </label>
                        <label
                            class="cursor-pointer relative rounded-lg border border-slate-200 dark:border-slate-700 p-4 flex flex-col gap-1.5 hover:bg-slate-50 dark:hover:bg-slate-800/60 transition-colors has-[:checked]:border-primary has-[:checked]:bg-primary/[0.04] has-[:checked]:ring-1 has-[:checked]:ring-primary">
                            <div class="flex items-center gap-3">
                                <input type="radio" name="payment_method" value="cod"
                                    class="text-primary focus:ring-primary size-4" onchange="togglePaymentInfo()">
                                <span class="text-sm font-semibold text-slate-900 dark:text-white">COD</span>
                            </div>
                            <span class="text-xs text-slate-500 pl-7">Bayar di tempat saat barang sampai</span>
                        </label>
                    </div>
                </section>
            </form>

            <!-- Order Preview -->
            <aside class="lg:col-span-4 h-fit">
                <div
                    class="bg-white dark:bg-card-dark p-6 rounded-xl border border-slate-200/80 dark:border-slate-800 lg:sticky lg:top-24">
                    <h2 class="text-base font-semibold text-slate-900 dark:text-white mb-5 flex items-center gap-2">
                        <i class="fa-solid fa-bag-shopping text-primary text-sm" aria-hidden="true"></i>
                        Ringkasan Pesanan
                    </h2>

                    <div id="order-items" class="space-y-4 mb-6 max-h-[38vh] overflow-y-auto pr-1 custom-scrollbar">
                    </div>

                    <div class="pt-2 space-y-2.5 mb-6">
                        <div class="flex justify-between text-sm text-slate-600 dark:text-slate-400">
                            <span>Subtotal</span>
                            <span id="order-subtotal" class="font-medium text-slate-900 dark:text-white tabular-nums">Rp 0</span>
                        </div>
                        <div id="order-discounts" class="space-y-2"></div>
                        <div id="po-summary-row" class="hidden justify-between text-sm text-slate-600 dark:text-slate-400">
                            <span>Tanggal Kirim</span>
                            <span id="po-summary-date" class="font-medium text-slate-400">Belum dipilih</span>
                        </div>
                        <div class="flex justify-between text-sm text-slate-600 dark:text-slate-400">
                            <span>Biaya Pengiriman</span>
                            <span id="order-shipping" class="font-medium text-slate-900 dark:text-white tabular-nums">Rp 0</span>
                        </div>
                        <div class="pt-3 mt-1">
                            <div class="flex justify-between items-baseline">
                                <span id="total-label" class="text-sm font-semibold text-slate-900 dark:text-white">Total Tagihan</span>
                                <span id="order-total" class="font-bold text-xl text-slate-900 dark:text-white tabular-nums">Rp 0</span>
                            </div>
                            <p id="total-note" class="hidden text-[11px] text-amber-700 dark:text-amber-400 mt-1 text-right">
                                Final mengikuti berat timbang
                            </p>
                        </div>
                    </div>

                    <div class="hidden md:block">
                        <button form="checkout-form" type="submit" id="submit-btn"
                            class="w-full bg-primary hover:bg-primary-dark text-white text-sm font-semibold py-3 px-5 rounded-lg transition-colors flex justify-center items-center gap-2">
                            <span id="btn-text">Bayar Sekarang</span>
                            <i class="fa-solid fa-arrow-right text-xs" aria-hidden="true"></i>
                            <span id="btn-spinner"
                                class="hidden animate-spin rounded-full h-4 w-4 border-2 border-white border-t-transparent"></span>
                        </button>
                    </div>
                </div>
            </aside>
        </div>
    </main>

    <!-- Mobile Sticky Bottom Bar -->
    <div class="md:hidden fixed bottom-0 left-0 right-0 z-[60]">
        <div
            class="bg-white/95 dark:bg-card-dark/95 backdrop-blur border-t border-slate-200 dark:border-slate-800 px-4 py-3 flex items-center justify-between gap-4 mobile-bottom-bar">
            <div class="flex flex-col min-w-0">
                <span id="mobile-total-label" class="text-[11px] text-slate-500 font-medium">Total Tagihan</span>
                <span id="mobile-total" class="text-lg font-bold text-slate-900 dark:text-white tabular-nums">Rp 0</span>
                <span id="mobile-date-line" class="hidden text-[11px] text-slate-500 truncate"></span>
            </div>
            <button form="checkout-form" type="submit" id="mobile-submit-btn"
                class="flex-1 max-w-[200px] bg-primary hover:bg-primary-dark text-white text-sm font-semibold py-3 px-5 rounded-lg flex justify-center items-center gap-2 transition-colors">
                <span id="mobile-btn-text">Bayar</span>
                <span id="mobile-btn-spinner"
                    class="hidden animate-spin rounded-full h-4 w-4 border-2 border-white border-t-transparent"></span>
            </button>
        </div>
    </div>

    <script>
        const BASE_URL = '<?= BASE_URL ?>';
        const getImageUrl = (path) => {
            if (!path) return '';
            const s = String(path);
            if (s.startsWith('http://') || s.startsWith('https://') || s.startsWith('//')) return s;
            return BASE_URL + s.replace(/^\/+/, '');
        };

        function readCartSafe() {
            try {
                const parsed = JSON.parse(localStorage.getItem('cart'));
                return Array.isArray(parsed) ? parsed : [];
            } catch (e) {
                return [];
            }
        }

        // Load Cart and Elements
        const cart = readCartSafe();
        const itemsContainer = document.getElementById('order-items');
        const totalEl = document.getElementById('order-total');
        const subtotalEl = document.getElementById('order-subtotal');
        const discountsContainer = document.getElementById('order-discounts');

        if (cart.length === 0) {
            alert('Keranjang Anda kosong.');
            window.location.href = 'market';
        }

        let baseTotal = 0;
        let shippingCost = 0;
        let total = 0;

        // ===== Pre-Order ayam (PODO): state & helper =====
        let hasPreorder = false;
        let hasNonPreorder = false;
        const preorderIds = new Set();
        let deliveryDates = [];
        let selectedDate = '';
        let dateLoadFailed = false;
        let cutoffLabel = '17:00 WIB';

        const MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        const MONTHS_FULL = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        const DAYS_SHORT = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
        const DAYS_FULL = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

        function ymdParts(ymd) {
            const [y, m, d] = String(ymd).split('-').map(Number);
            return { y, m, d, dow: new Date(Date.UTC(y, m - 1, d)).getUTCDay() };
        }
        function dateText(ymd, style) {
            const p = ymdParts(ymd);
            if (style === 'full') return `${DAYS_FULL[p.dow]}, ${p.d} ${MONTHS_FULL[p.m - 1]} ${p.y}`;
            if (style === 'mid') return `${DAYS_FULL[p.dow]}, ${p.d} ${MONTHS_SHORT[p.m - 1]}`;
            return `${DAYS_SHORT[p.dow]}, ${p.d} ${MONTHS_SHORT[p.m - 1]}`;
        }
        function fmtKg(n) {
            const v = Math.round(parseFloat(n) * 1000) / 1000;
            return String(v).replace('.', ',');
        }
        const isCod = () => (document.querySelector('input[name="payment_method"]:checked') || {}).value === 'cod';

        function renderItems() {
            const cod = isCod();
            itemsContainer.innerHTML = cart.map(item => {
                const itemImg = getImageUrl(item.image);
                const isPo = hasPreorder && preorderIds.has(String(item.product_id));
                const weightText = (isPo && cod) ? '±' + fmtKg(item.weight) : item.weight;
                const poBadge = isPo
                    ? `<span class="ml-1.5 inline-flex items-center gap-1 rounded bg-amber-50 dark:bg-amber-900/30 text-amber-800 dark:text-amber-200 border border-amber-200/80 dark:border-amber-700/50 px-1.5 py-0.5 text-[10px] font-medium align-middle"><i class="fa-solid fa-scale-balanced text-[9px]" aria-hidden="true"></i>Ditimbang</span>`
                    : '';
                return `
                <div class="flex gap-3">
                    <div class="size-14 shrink-0 bg-slate-100 dark:bg-slate-800 rounded-lg border border-slate-200/80 dark:border-slate-700 overflow-hidden flex items-center justify-center">
                        ${itemImg
                            ? `<img src="${esc(itemImg)}" alt="${esc(item.name)}" class="w-full h-full object-cover">`
                            : '<i class="fa-regular fa-image text-slate-400 text-sm" aria-hidden="true"></i>'}
                    </div>
                    <div class="flex-1 min-w-0">
                        <h4 class="font-medium text-sm text-slate-900 dark:text-white line-clamp-2 leading-snug mb-1">${esc(item.name)}</h4>
                        <div class="flex justify-between items-baseline gap-2">
                            <p class="text-xs text-slate-500 tabular-nums">${esc(weightText)} <span class="lowercase">${esc(item.unit || 'kg')}</span>${poBadge}</p>
                            <span class="font-semibold text-sm text-slate-900 dark:text-white tabular-nums shrink-0">Rp ${new Intl.NumberFormat('id-ID').format(parseFloat(item.total_price) || 0)}</span>
                        </div>
                    </div>
                </div>
                `;
            }).join('');
        }

        cart.forEach(item => {
            const p = parseFloat(item.total_price) || 0;
            baseTotal += p;
            total += p;
        });
        renderItems();
        const formattedSubtotal = 'Rp ' + new Intl.NumberFormat('id-ID').format(total);
        if (subtotalEl) subtotalEl.innerText = formattedSubtotal;

        // Fetch dynamic totals for discounts
        fetch(BASE_URL + 'public/api_calculate_total.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ items: cart })
        })
            .then(res => res.json())
            .then(data => {
                if (data && data.has_preorder) {
                    (data.preorder_product_ids || []).forEach(id => preorderIds.add(String(id)));
                    hasNonPreorder = !!data.has_non_preorder;
                    enablePreorder(data.delivery || null);
                }
                if (data.total !== undefined) {
                    totalEl.innerText = data.total_formatted;
                    baseTotal = data.total;
                    updateTotalDisplay();

                    if (discountsContainer) {
                        let discountHtml = '';
                        if (data.total_discount > 0 && Array.isArray(data.discounts_detail)) {
                            data.discounts_detail.forEach(d => {
                                discountHtml += `
                                <div class="flex justify-between text-emerald-700 dark:text-emerald-400 font-medium text-sm tabular-nums">
                                    <span>${esc(d.label)}</span>
                                    <span>${esc(d.amount_formatted)}</span>
                                </div>
                                `;
                            });
                        }
                        discountsContainer.innerHTML = discountHtml;
                    }
                }
            })
            .catch(err => console.error('Calculate total error:', err));

        // ===== Pre-Order: kartu tanggal kirim =====
        const dateCard = document.getElementById('date-card');
        const dateChips = document.getElementById('date-chips');
        const dateFieldset = document.getElementById('date-fieldset');
        const dateCutoffInfo = document.getElementById('date-cutoff-info');
        const dateLoading = document.getElementById('date-loading');
        const dateFail = document.getElementById('date-fail');
        const dateEmpty = document.getElementById('date-empty');
        const dateConfirm = document.getElementById('date-confirm');
        const dateError = document.getElementById('date-error');

        function setFlex(el, on) {
            el.classList.toggle('hidden', !on);
            el.classList.toggle('flex', on);
        }

        function enablePreorder(block) {
            if (!hasPreorder) {
                hasPreorder = true;
                dateCard.hidden = false;
                document.getElementById('step-pay').textContent = '3';
                document.getElementById('shipping-rates-section').dataset.po = '1';
                setFlex(document.getElementById('po-summary-row'), true);
                setFlex(document.getElementById('date-mixed-note'), hasNonPreorder);
            }
            if (block) applyDelivery(block); else loadDates();
            renderItems();
            togglePaymentInfo();
            refreshDateSummary();
        }

        function showDateLoading() {
            dateLoading.innerHTML = Array.from({ length: 7 }, () => '<div class="animate-pulse bg-slate-100 dark:bg-slate-800 rounded-lg min-h-[82px]"></div>').join('');
            dateLoading.classList.remove('hidden');
            dateLoading.classList.add('grid');
            dateFail.classList.add('hidden');
            dateEmpty.classList.add('hidden');
            dateChips.innerHTML = '';
        }

        async function loadDates() {
            showDateLoading();
            try {
                const res = await fetch(BASE_URL + 'api/delivery_dates.php', { cache: 'no-store' });
                const data = await res.json();
                const block = data.delivery || (data.dates ? { cutoff_label: '17:00 WIB', cutoff_passed: false, dates: data.dates } : null);
                if (!data.success || !block) throw new Error('bad response');
                dateLoadFailed = false;
                applyDelivery(block);
                return true;
            } catch (err) {
                console.error('Delivery dates error:', err);
                dateLoadFailed = true;
                dateLoading.classList.add('hidden');
                dateLoading.classList.remove('grid');
                dateFail.classList.remove('hidden');
                return false;
            }
        }
        document.getElementById('date-retry').addEventListener('click', loadDates);

        function applyDelivery(block) {
            dateLoading.classList.add('hidden');
            dateLoading.classList.remove('grid');
            dateFail.classList.add('hidden');
            dateLoadFailed = false;

            let list = (block.dates || []).map(d => ({
                date: d.date,
                label: d.label || dateText(d.date),
                available: d.available !== false,
                reason: d.reason || ''
            }));
            if (block.cutoff_passed) list = list.filter(d => d.available);
            deliveryDates = list;

            if (selectedDate && !list.some(d => d.date === selectedDate && d.available)) {
                selectedDate = '';
            }

            cutoffLabel = block.cutoff_label || cutoffLabel;
            const cutoff = esc(cutoffLabel);
            const firstAvail = list.find(d => d.available);
            if (block.cutoff_passed) {
                dateCutoffInfo.innerHTML = `<div class="flex items-start gap-2.5 rounded-lg border border-amber-200/80 bg-amber-50 dark:bg-amber-900/20 dark:border-amber-800/50 p-3 text-xs text-amber-900 dark:text-amber-200 leading-relaxed"><i class="fa-regular fa-clock text-amber-600 mt-0.5 shrink-0" aria-hidden="true"></i><p>Sudah lewat <strong>pukul ${cutoff}</strong>. Pengiriman paling cepat <strong>${firstAvail ? esc(firstAvail.label === 'Lusa' ? 'lusa' : firstAvail.label) : '-'}</strong>${firstAvail ? ' (' + esc(dateText(firstAvail.date, 'mid')) + ')' : ''}.</p></div>`;
            } else {
                dateCutoffInfo.innerHTML = `<div class="flex items-start gap-2.5 rounded-lg border border-blue-200/80 bg-blue-50 dark:bg-blue-900/20 dark:border-blue-800/50 p-3 text-xs text-blue-900 dark:text-blue-200 leading-relaxed"><i class="fa-regular fa-clock text-primary mt-0.5 shrink-0" aria-hidden="true"></i><p>Pesan <strong>sebelum pukul ${cutoff}</strong> hari ini untuk pengiriman <strong>besok</strong>. Tanggal kirim bisa dipilih sampai ${parseInt(block.max_days, 10) || 7} hari ke depan.</p></div>`;
            }

            dateEmpty.classList.toggle('hidden', list.length > 0);
            dateFieldset.classList.toggle('hidden', list.length === 0);
            renderChips();
            refreshDateSummary();
        }

        function renderChips() {
            dateChips.innerHTML = deliveryDates.map(d => {
                const p = ymdParts(d.date);
                const tag = d.label === 'Besok'
                    ? '<span class="rounded-full bg-emerald-100 dark:bg-emerald-900/40 text-emerald-700 dark:text-emerald-300 px-1.5 text-[10px] font-medium">Besok</span>'
                    : (d.label === 'Lusa'
                        ? '<span class="rounded-full bg-sky-100 dark:bg-sky-900/40 text-sky-700 dark:text-sky-300 px-1.5 text-[10px] font-medium">Lusa</span>'
                        : '<span class="h-[15px]"></span>');
                const dis = d.available ? '' : 'disabled';
                const cls = d.available ? 'cursor-pointer hover:bg-slate-50 dark:hover:bg-slate-800' : 'opacity-50 cursor-not-allowed';
                return `
                <label title="${esc(d.available ? '' : d.reason)}"
                    class="group relative ${cls} rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-card-dark text-center py-2.5 px-1 min-h-[82px] flex flex-col items-center justify-center gap-0.5 transition-colors has-[:checked]:border-primary has-[:checked]:bg-primary/[0.04] has-[:checked]:ring-1 has-[:checked]:ring-primary has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary/40">
                    <input type="radio" name="delivery_date" form="checkout-form" value="${esc(d.date)}" class="sr-only" ${dis} ${selectedDate === d.date ? 'checked' : ''}>
                    <i class="fa-solid fa-circle-check absolute top-1.5 right-1.5 text-xs text-primary hidden group-has-[:checked]:block" aria-hidden="true"></i>
                    <span class="text-[11px] font-medium text-slate-500 group-has-[:checked]:text-primary">${DAYS_SHORT[p.dow]}</span>
                    <span class="text-lg font-bold leading-none text-slate-900 dark:text-white group-has-[:checked]:text-primary tabular-nums">${p.d}</span>
                    <span class="text-[11px] text-slate-500 group-has-[:checked]:text-primary">${MONTHS_SHORT[p.m - 1]}</span>
                    ${tag}
                </label>`;
            }).join('');
        }

        dateChips.addEventListener('change', (e) => {
            if (e.target && e.target.name === 'delivery_date') {
                selectedDate = e.target.value;
                clearDateError();
                refreshDateSummary();
            }
        });

        function refreshDateSummary() {
            const sumEl = document.getElementById('po-summary-date');
            const mobLine = document.getElementById('mobile-date-line');
            if (!hasPreorder) return;
            if (selectedDate) {
                sumEl.textContent = dateText(selectedDate);
                sumEl.classList.remove('text-slate-400');
                sumEl.classList.add('text-slate-900', 'dark:text-white');
                mobLine.textContent = 'Kirim ' + dateText(selectedDate);
                dateConfirm.innerHTML = `<i class="fa-solid fa-circle-check text-emerald-600 text-sm" aria-hidden="true"></i><span>Dikirim ${esc(dateText(selectedDate, 'full'))}</span>`;
                setFlex(dateConfirm, true);
            } else {
                sumEl.textContent = 'Belum dipilih';
                sumEl.classList.add('text-slate-400');
                sumEl.classList.remove('text-slate-900', 'dark:text-white');
                mobLine.textContent = 'Pilih tanggal kirim';
                setFlex(dateConfirm, false);
            }
            mobLine.classList.remove('hidden');
        }

        function showDateError(msg) {
            document.getElementById('date-error-text').textContent = msg || 'Pilih tanggal kirim terlebih dahulu.';
            setFlex(dateError, true);
            dateCard.classList.add('ring-2', 'ring-red-400', 'border-red-300');
            dateCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
            const first = dateChips.querySelector('input:not([disabled])');
            if (first) first.focus({ preventScroll: true });
        }
        function clearDateError() {
            setFlex(dateError, false);
            dateCard.classList.remove('ring-2', 'ring-red-400', 'border-red-300');
        }

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible' && hasPreorder) loadDates();
        });

        // Payment Toggle
        function togglePaymentInfo() {
            const method = (document.querySelector('input[name="payment_method"]:checked') || {}).value || 'transfer';
            const submitBtnText = document.getElementById('btn-text');
            const mobileBtnText = document.getElementById('mobile-btn-text');

            if (method === 'transfer') {
                if (submitBtnText) submitBtnText.innerText = 'Bayar Sekarang';
                if (mobileBtnText) mobileBtnText.innerText = 'Bayar';
            } else {
                if (submitBtnText) submitBtnText.innerText = 'Buat Pesanan (COD)';
                if (mobileBtnText) mobileBtnText.innerText = 'Pesan COD';
            }

            const estimate = hasPreorder && method === 'cod';
            setFlex(document.getElementById('po-note-cod'), hasPreorder && method === 'cod');
            setFlex(document.getElementById('po-note-transfer'), hasPreorder && method === 'transfer');
            document.getElementById('total-label').innerText = estimate ? 'Estimasi Total' : 'Total Tagihan';
            document.getElementById('mobile-total-label').innerText = estimate ? 'Estimasi Total' : 'Total Tagihan';
            document.getElementById('total-note').classList.toggle('hidden', !estimate);
            if (hasPreorder) renderItems();
        }
        togglePaymentInfo();

        // Handle Submit
        document.getElementById('checkout-form').addEventListener('submit', async (e) => {
            e.preventDefault();

            const phoneInput = document.querySelector('input[name="phone"]');
            const rawPhone = phoneInput.value.replace(/[^0-9]/g, '');
            const isIndonesianWA = /^(08|628|8)\d{7,12}$/.test(rawPhone);
            if (!isIndonesianWA) {
                Swal.fire({
                    title: 'Nomor WhatsApp Tidak Valid',
                    text: 'Harap masukkan nomor WhatsApp Indonesia yang valid (contoh: 08123456789) dengan panjang 9 hingga 14 angka.',
                    icon: 'warning',
                    confirmButtonColor: '#1d4ed8',
                    confirmButtonText: 'OK'
                });
                phoneInput.focus();
                return;
            }

            const areaId = document.getElementById('destination-area-id').value;
            const courier = document.querySelector('input[name="courier_option"]:checked');

            if (!areaId) {
                const lat = document.getElementById('dest-lat').value;
                const lng = document.getElementById('dest-lng').value;
                if (!lat || !lng) {
                    alert('Silakan pilih Kota/Kecamatan yang valid dari daftar pencarian atau gunakan lokasi saya.');
                    return;
                }
            }

            if (!courier) {
                alert('Silakan pilih kurir pengiriman.');
                return;
            }

            if (hasPreorder) {
                if (dateLoadFailed || deliveryDates.length === 0) {
                    const okLoad = await loadDates();
                    if (!okLoad) { showDateError('Pilih tanggal kirim terlebih dahulu.'); return; }
                }
                if (!selectedDate) {
                    showDateError('Pilih tanggal kirim terlebih dahulu.');
                    return;
                }
                const before = selectedDate;
                await loadDates();
                if (!selectedDate || selectedDate !== before) {
                    await dateExpiredNotice();
                    return;
                }
            }

            const submitBtn = document.getElementById('submit-btn');
            const btnText = document.getElementById('btn-text');
            const btnSpinner = document.getElementById('btn-spinner');

            const mobileSubmitBtn = document.getElementById('mobile-submit-btn');
            const mobileBtnText = document.getElementById('mobile-btn-text');
            const mobileBtnSpinner = document.getElementById('mobile-btn-spinner');

            [submitBtn, mobileSubmitBtn].forEach(btn => {
                if (btn) {
                    btn.disabled = true;
                    btn.classList.add('opacity-75', 'cursor-not-allowed');
                }
            });

            if (btnText) btnText.innerText = 'Memproses...';
            if (btnSpinner) btnSpinner.classList.remove('hidden');
            if (mobileBtnText) mobileBtnText.innerText = '...';
            if (mobileBtnSpinner) mobileBtnSpinner.classList.remove('hidden');

            const formData = new FormData(e.target);
            const data = {
                name: formData.get('name'),
                email: formData.get('email'),
                phone: formData.get('phone'),
                address: formData.get('address') + ' (' + formData.get('destination_area_text') + ') [Kode Pos: ' + formData.get('postal_code') + ']',
                destination_area_id: formData.get('destination_area_id'),
                courier_company: formData.get('courier_company'),
                courier_type: formData.get('courier_type'),
                courier_price: parseFloat(formData.get('courier_price')),
                order_notes: formData.get('order_notes'),
                payment_method: formData.get('payment_method'),
                order_token: formData.get('order_token'),
                items: cart,
                total: baseTotal + shippingCost,
                shipping_cost: shippingCost,
                dest_lat: document.getElementById('dest-lat').value,
                dest_lng: document.getElementById('dest-lng').value,
                delivery_date: hasPreorder ? selectedDate : undefined
            };

            try {
                const response = await fetch('<?= BASE_URL ?>public/save_order.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(data)
                });
                const result = await response.json();

                if (result.success) {
                    localStorage.removeItem('cart');

                    if (result.payment_method === 'cod') {
                        Swal.fire({
                            title: 'Pesanan COD Berhasil',
                            text: 'Admin akan segera memproses pesanan Anda.',
                            icon: 'success',
                            confirmButtonColor: '#1d4ed8',
                            confirmButtonText: 'OK'
                        }).then(() => {
                            window.location.href = BASE_URL + 'success?order_id=' + encodeURIComponent(result.order_id);
                        });
                    } else if (result.payment_method === 'transfer') {
                        Swal.fire({
                            title: 'Pesanan Dibuat',
                            text: 'Silakan lakukan pembayaran untuk menyelesaikan pesanan.',
                            icon: 'info',
                            confirmButtonColor: '#1d4ed8',
                            confirmButtonText: 'Bayar Sekarang'
                        }).then(() => {
                            window.location.href = result.redirect_url;
                        });
                    }
                } else {
                    resetSubmitButtons();
                    if (result.code && String(result.code).indexOf('delivery_date') === 0) {
                        if (!hasPreorder) enablePreorder(null);
                        selectedDate = '';
                        await dateExpiredNotice(result.message);
                    } else {
                        alert('Gagal: ' + result.message);
                    }
                }
            } catch (err) {
                console.error(err);
                alert('Terjadi kesalahan. Silakan coba lagi.');
                resetSubmitButtons();
            }
        });

        function resetSubmitButtons() {
            [document.getElementById('submit-btn'), document.getElementById('mobile-submit-btn')].forEach(btn => {
                if (btn) {
                    btn.disabled = false;
                    btn.classList.remove('opacity-75', 'cursor-not-allowed');
                }
            });
            const sp = document.getElementById('btn-spinner');
            const msp = document.getElementById('mobile-btn-spinner');
            if (sp) sp.classList.add('hidden');
            if (msp) msp.classList.add('hidden');
            togglePaymentInfo();
        }

        async function dateExpiredNotice() {
            await loadDates();
            selectedDate = '';
            renderChips();
            refreshDateSummary();
            await Swal.fire({
                title: 'Tanggal kirim tidak tersedia',
                text: 'Batas pesanan pukul ' + cutoffLabel + ' sudah lewat atau tanggal tidak valid. Silakan pilih tanggal kirim yang baru.',
                icon: 'warning',
                confirmButtonColor: '#1d4ed8',
                confirmButtonText: 'Pilih ulang'
            });
            showDateError('Pilih tanggal kirim terlebih dahulu.');
        }

        // --- Biteship Logic ---
        const areaSearchInput = document.getElementById('area-search-input');
        const areaResults = document.getElementById('area-results');
        let searchTimeout;

        areaSearchInput.addEventListener('input', () => {
            const query = areaSearchInput.value.trim();
            clearTimeout(searchTimeout);

            if (query.length < 3) {
                areaResults.classList.add('hidden');
                return;
            }

            searchTimeout = setTimeout(async () => {
                try {
                    const res = await fetch('<?= BASE_URL ?>public/api/search_area.php?q=' + encodeURIComponent(query));
                    const data = await res.json();

                    if (data.success && Array.isArray(data.areas) && data.areas.length > 0) {
                        areaResults.innerHTML = data.areas.map(area => {
                            const lat = area.latitude || '';
                            const lng = area.longitude || '';
                            return `
                                <button type="button"
                                    class="area-result-item w-full text-left px-4 py-3 hover:bg-primary/5 text-sm border-b border-slate-100 dark:border-slate-800 last:border-0 flex items-center gap-3 transition-colors"
                                    data-id="${esc(area.id)}"
                                    data-name="${esc(area.name)}"
                                    data-lat="${esc(lat)}"
                                    data-lng="${esc(lng)}">
                                    <span class="size-8 shrink-0 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center text-slate-400">
                                        <i class="fa-solid fa-location-dot text-xs" aria-hidden="true"></i>
                                    </span>
                                    <span class="font-medium text-slate-700 dark:text-slate-300 truncate">${esc(area.name)}</span>
                                </button>
                            `;
                        }).join('');
                        areaResults.classList.remove('hidden');
                    } else {
                        areaResults.innerHTML = '<div class="p-4 text-center text-slate-500 text-sm">Tidak ditemukan.</div>';
                        areaResults.classList.remove('hidden');
                    }
                } catch (err) {
                    console.error('Search error:', err);
                }
            }, 500);
        });

        areaResults.addEventListener('click', (e) => {
            const btn = e.target.closest('.area-result-item');
            if (!btn) return;
            window.selectArea(btn.dataset.id, btn.dataset.name, btn.dataset.lat, btn.dataset.lng);
        });

        const postalInput = document.getElementById('postal-code');
        postalInput.addEventListener('input', () => {
            const areaId = document.getElementById('destination-area-id').value;
            const lat = document.getElementById('dest-lat').value;
            const lng = document.getElementById('dest-lng').value;

            if (postalInput.value.length === 5 && (areaId || (lat && lng))) {
                window.checkRates(areaId, lat, lng);
            }
        });

        window.selectArea = async (id, name, lat, lng) => {
            document.getElementById('destination-area-id').value = id;
            document.getElementById('destination-area-text').value = name;
            areaSearchInput.value = name;
            areaResults.classList.add('hidden');

            let finalLat = (lat && lat !== 'null' && lat !== 'undefined' && lat !== '') ? lat : '';
            let finalLng = (lng && lng !== 'null' && lng !== 'undefined' && lng !== '') ? lng : '';

            if (!finalLat || !finalLng) {
                try {
                    const cleanName = String(name).replace(/\.\s*\d{5}$/, '').trim();
                    const res = await fetch(`https://nominatim.openstreetmap.org/search?q=${encodeURIComponent(cleanName)}&format=json&limit=1&countrycodes=id`);
                    const data = await res.json();
                    if (data && data.length > 0 && data[0].lat && data[0].lon) {
                        finalLat = data[0].lat;
                        finalLng = data[0].lon;
                    }
                } catch (err) {
                    console.warn('Frontend geocoding failed:', err);
                }
            }

            document.getElementById('dest-lat').value = finalLat;
            document.getElementById('dest-lng').value = finalLng;

            window.checkRates(id, finalLat, finalLng);
        };

        async function checkRates(areaId, lat, lng) {
            const postalCode = document.getElementById('postal-code').value;
            const ratesSection = document.getElementById('shipping-rates-section');
            const ratesList = document.getElementById('shipping-rates-list');
            const destLat = (lat && lat !== 'null' && lat !== 'undefined') ? lat : document.getElementById('dest-lat').value;
            const destLng = (lng && lng !== 'null' && lng !== 'undefined') ? lng : document.getElementById('dest-lng').value;

            ratesSection.classList.remove('hidden');
            ratesList.innerHTML = `
                <div class="col-span-full py-8 flex flex-col items-center justify-center text-slate-500">
                    <span class="animate-spin rounded-full h-6 w-6 border-2 border-primary border-t-transparent mb-2.5"></span>
                    <p class="text-sm">Mencari kurir tersedia...</p>
                </div>
            `;

            try {
                const res = await fetch('<?= BASE_URL ?>public/api/check_rates.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        area_id: areaId,
                        area_text: document.getElementById('destination-area-text').value,
                        postal_code: postalCode,
                        items: cart,
                        couriers: 'paxel,jne,jnt,sicepat,gojek,grab,anteraja,borzo,lalamove',
                        dest_lat: destLat,
                        dest_lng: destLng
                    })
                });
                const data = await res.json();

                let html = '';
                if (data.recommendation) {
                    const rec = data.recommendation;
                    const bgClass = rec.type === 'instant'
                        ? 'bg-blue-50 dark:bg-blue-900/20 border-blue-200/80 dark:border-blue-800/50'
                        : (rec.type === 'cold'
                            ? 'bg-cyan-50 dark:bg-cyan-900/20 border-cyan-200/80 dark:border-cyan-800/50'
                            : 'bg-indigo-50 dark:bg-indigo-900/20 border-indigo-200/80 dark:border-indigo-800/50');
                    const textClass = rec.type === 'instant'
                        ? 'text-blue-800 dark:text-blue-300'
                        : (rec.type === 'cold'
                            ? 'text-cyan-800 dark:text-cyan-300'
                            : 'text-indigo-800 dark:text-indigo-300');
                    const icon = rec.type === 'instant' ? 'fa-bolt' : (rec.type === 'cold' ? 'fa-snowflake' : 'fa-truck-fast');

                    html += `
                        <div class="${bgClass} border p-3.5 rounded-lg flex items-start gap-3 mb-1">
                            <i class="fa-solid ${icon} ${textClass} mt-0.5 shrink-0" aria-hidden="true"></i>
                            <div>
                                <h4 class="font-semibold text-sm ${textClass}">${esc(rec.title)}</h4>
                                <p class="text-xs ${textClass} opacity-90 leading-relaxed mt-0.5">${esc(rec.message)}</p>
                            </div>
                        </div>
                    `;
                }

                if (!data.success) {
                    html += `
                        <div class="bg-red-50 dark:bg-red-900/20 border border-red-200/80 dark:border-red-800/50 text-red-700 dark:text-red-300 p-3 rounded-lg text-sm">
                            ${esc(data.message || 'Gagal memuat ongkir.')}
                        </div>
                    `;
                    ratesList.innerHTML = html;
                    return;
                }

                if (data.warning_msg) {
                    html += `
                        <div class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200/80 dark:border-amber-800/50 p-3 rounded-lg flex items-start gap-2.5">
                            <i class="fa-solid fa-triangle-exclamation text-amber-500 text-xs mt-0.5 shrink-0" aria-hidden="true"></i>
                            <p class="text-xs text-amber-800 dark:text-amber-300 leading-relaxed">${esc(data.warning_msg)}</p>
                        </div>
                    `;
                }

                if (Array.isArray(data.pricing) && data.pricing.length > 0) {
                    const hasLocal = data.pricing.some(r => r.company === 'local');

                    if (hasLocal) {
                        html += `<p class="po-rate-note text-xs text-slate-600 dark:text-slate-400">Tanggal kirim mengikuti pilihan Anda di atas.</p>`;
                        html += `
                        <div class="local-courier-banner p-3.5 bg-primary/[0.04] border border-primary/15 rounded-lg flex items-start gap-3">
                            <i class="fa-solid fa-circle-info text-primary text-sm mt-0.5 shrink-0" aria-hidden="true"></i>
                            <div class="text-xs text-slate-600 dark:text-slate-300 leading-relaxed">
                                <p class="font-semibold text-slate-900 dark:text-white mb-0.5">Jadwal Pengiriman Kurir Lokal</p>
                                <p>Pesanan lewat jam <strong>17:00</strong> dikirim <strong>besok jam 09:00</strong>. Pesanan lewat jam <strong>09:00</strong> dikirim <strong>hari ini jam 17:00</strong>.</p>
                            </div>
                        </div>
                        `;
                    }

                    html += data.pricing.map(rate => {
                        const isInternal = rate.company === 'local';
                        const icon = isInternal ? 'fa-truck-fast' : 'fa-box';
                        const iconBg = isInternal ? 'bg-primary/10 text-primary' : 'bg-slate-100 dark:bg-slate-800 text-slate-500';
                        const priceNum = Number(rate.price) || 0;
                        const serviceCode = rate.type || rate.courier_service_code || rate.courier_service_name;

                        return `
                        <label class="cursor-pointer relative rounded-lg border border-slate-200 dark:border-slate-700 p-3.5 grid grid-cols-[auto_1fr_auto] items-center gap-3.5 hover:bg-slate-50 dark:hover:bg-slate-800/60 transition-colors has-[:checked]:border-primary has-[:checked]:bg-primary/[0.04] has-[:checked]:ring-1 has-[:checked]:ring-primary">
                            <div class="flex items-center justify-center size-9 rounded-lg ${iconBg}">
                                <i class="fa-solid ${icon} text-sm" aria-hidden="true"></i>
                            </div>
                            <div class="flex flex-col min-w-0">
                                <span class="font-semibold text-slate-900 dark:text-white uppercase text-xs sm:text-sm truncate">${esc(rate.company)} ${esc(rate.courier_service_name)}</span>
                                <span class="text-xs text-slate-500">${esc(rate.duration)}</span>
                            </div>
                            <div class="flex items-center gap-3">
                                <span class="font-semibold text-slate-900 dark:text-white text-sm whitespace-nowrap tabular-nums">
                                    ${priceNum === 0 ? '<span class="text-emerald-600 dark:text-emerald-400">Gratis</span>' : 'Rp ' + new Intl.NumberFormat('id-ID').format(priceNum)}
                                </span>
                                <input type="radio" name="courier_option"
                                    value="${esc(rate.company)}|${esc(rate.courier_service_name)}|${priceNum}"
                                    data-price="${priceNum}"
                                    class="text-primary focus:ring-primary size-4 border-slate-300">
                            </div>

                            <!-- Hidden inputs for legacy form processing -->
                            <input type="radio" name="courier_company" value="${esc(rate.company)}" class="hidden">
                            <input type="radio" name="courier_type" value="${esc(serviceCode)}" class="hidden">
                            <input type="radio" name="courier_price" value="${priceNum}" class="hidden">
                        </label>
                        `;
                    }).join('');

                    ratesList.innerHTML = html;
                } else {
                    ratesList.innerHTML = `
                        <div class="bg-red-50 dark:bg-red-900/20 border border-red-200/80 dark:border-red-800/50 p-4 rounded-lg text-red-700 dark:text-red-300 text-sm">
                            Maaf, tidak ada kurir tersedia untuk rute ini. Coba periksa kembali Kode Pos Anda.
                        </div>
                    `;
                }
            } catch (err) {
                console.error('Rates error:', err);
                ratesList.innerHTML = '<p class="text-sm text-red-600">Gagal memuat kurir. Silakan coba lagi.</p>';
            }
        }

        document.getElementById('shipping-rates-list').addEventListener('change', (e) => {
            if (e.target && e.target.name === 'courier_option') {
                updateTotal(e.target);
            }
        });

        function updateTotal(radioEl) {
            shippingCost = parseInt(radioEl.dataset.price, 10) || 0;

            document.querySelectorAll('input[name="courier_company"]').forEach(i => i.checked = false);
            document.querySelectorAll('input[name="courier_type"]').forEach(i => i.checked = false);
            document.querySelectorAll('input[name="courier_price"]').forEach(i => i.checked = false);

            const parentLabel = radioEl.closest('label');
            if (parentLabel) {
                const c = parentLabel.querySelector('input[name="courier_company"]');
                const t = parentLabel.querySelector('input[name="courier_type"]');
                const p = parentLabel.querySelector('input[name="courier_price"]');
                if (c) c.checked = true;
                if (t) t.checked = true;
                if (p) p.checked = true;
            }

            updateTotalDisplay();
        }

        function updateTotalDisplay() {
            const shippingEl = document.getElementById('order-shipping');
            const totalDisplay = document.getElementById('order-total');
            const mobileTotalDisplay = document.getElementById('mobile-total');
            const formatter = new Intl.NumberFormat('id-ID');

            if (shippingEl) {
                shippingEl.innerText = shippingCost === 0 ? 'Gratis' : 'Rp ' + formatter.format(shippingCost);
                shippingEl.classList.toggle('text-emerald-600', shippingCost === 0);
                shippingEl.classList.toggle('dark:text-emerald-400', shippingCost === 0);
            }

            const finalTotal = baseTotal + shippingCost;
            const formattedTotal = 'Rp ' + formatter.format(finalTotal);

            if (totalDisplay) totalDisplay.innerText = formattedTotal;
            if (mobileTotalDisplay) mobileTotalDisplay.innerText = formattedTotal;
        }

        updateTotalDisplay();

        // Geolocation Logic
        const btnGeo = document.getElementById('btn-geolocation');
        btnGeo.addEventListener('click', () => {
            if (!navigator.geolocation) {
                alert('Browser Anda tidak mendukung Geolocation.');
                return;
            }

            const originalContent = btnGeo.innerHTML;
            btnGeo.innerHTML = '<span class="animate-spin rounded-full h-3 w-3 border-2 border-primary border-t-transparent"></span><span>Mencari...</span>';
            btnGeo.disabled = true;

            navigator.geolocation.getCurrentPosition(
                (position) => {
                    const lat = position.coords.latitude;
                    const lng = position.coords.longitude;

                    document.getElementById('dest-lat').value = lat;
                    document.getElementById('dest-lng').value = lng;

                    areaSearchInput.value = 'Lokasi Saya (' + lat.toFixed(4) + ', ' + lng.toFixed(4) + ')';
                    document.getElementById('destination-area-text').value = 'Pinned Location';

                    window.checkRates('', lat, lng);

                    btnGeo.innerHTML = '<i class="fa-solid fa-check text-[11px]" aria-hidden="true"></i><span>Lokasi ditemukan</span>';
                    btnGeo.classList.remove('text-primary');
                    btnGeo.classList.add('text-emerald-600');
                    setTimeout(() => {
                        btnGeo.innerHTML = originalContent;
                        btnGeo.classList.add('text-primary');
                        btnGeo.classList.remove('text-emerald-600');
                        btnGeo.disabled = false;
                    }, 3000);
                },
                (error) => {
                    console.error(error);
                    alert('Gagal mengambil lokasi: ' + error.message);
                    btnGeo.innerHTML = originalContent;
                    btnGeo.disabled = false;
                }
            );
        });

        // Close search when clicking outside
        document.addEventListener('click', (e) => {
            if (!document.getElementById('area-search-container').contains(e.target)) {
                areaResults.classList.add('hidden');
            }
        });

        // --- Persistence Logic ---
        const PERSISTENCE_KEY = 'customer_biodata';

        function saveCustomerData() {
            const formData = new FormData(document.getElementById('checkout-form'));
            const dataToSave = {
                name: formData.get('name'),
                email: formData.get('email'),
                phone: formData.get('phone'),
                address: formData.get('address'),
                postal_code: formData.get('postal_code'),
                area_id: document.getElementById('destination-area-id').value,
                area_text: document.getElementById('destination-area-text').value,
                area_search: document.getElementById('area-search-input').value,
                lat: document.getElementById('dest-lat').value,
                lng: document.getElementById('dest-lng').value
            };
            localStorage.setItem(PERSISTENCE_KEY, JSON.stringify(dataToSave));
        }

        function loadCustomerData() {
            try {
                const saved = localStorage.getItem(PERSISTENCE_KEY);
                if (!saved) return;
                const data = JSON.parse(saved);

                const form = document.getElementById('checkout-form');
                if (data.name) form.querySelector('[name="name"]').value = data.name;
                if (data.email) form.querySelector('[name="email"]').value = data.email;
                if (data.phone) form.querySelector('[name="phone"]').value = data.phone;
                if (data.address) form.querySelector('[name="address"]').value = data.address;
                if (data.postal_code) form.querySelector('[name="postal_code"]').value = data.postal_code;

                if (data.area_id) document.getElementById('destination-area-id').value = data.area_id;
                if (data.area_text) document.getElementById('destination-area-text').value = data.area_text;
                if (data.area_search) document.getElementById('area-search-input').value = data.area_search;
                if (data.lat) document.getElementById('dest-lat').value = data.lat;
                if (data.lng) document.getElementById('dest-lng').value = data.lng;

                if (data.area_id || (data.lat && data.lng)) {
                    window.checkRates(data.area_id, data.lat, data.lng);
                }
            } catch (e) {
                console.error('Failed to load saved biodata:', e);
            }
        }

        ['name', 'email', 'phone', 'address', 'postal_code'].forEach(fieldName => {
            const el = document.querySelector(`[name="${fieldName}"]`);
            if (el) el.addEventListener('change', saveCustomerData);
        });

        document.getElementById('area-search-input').addEventListener('change', saveCustomerData);

        const originalSelectArea = window.selectArea;
        window.selectArea = async (id, name, lat, lng) => {
            await originalSelectArea(id, name, lat, lng);
            saveCustomerData();
        };

        const originalCheckRates = window.checkRates;
        window.checkRates = async (areaId, lat, lng) => {
            await originalCheckRates(areaId, lat, lng);
            saveCustomerData();
        };

        // Initialize
        loadCustomerData();
        togglePaymentInfo();
    </script>
</body>

</html>
