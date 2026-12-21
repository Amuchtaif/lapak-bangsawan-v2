<?php
require_once dirname(__DIR__) . "/config/init.php";

$order_number = trim((string) ($_POST['order_number'] ?? ($_GET['order_number'] ?? '')));
$phone = trim((string) ($_POST['phone'] ?? ($_GET['phone'] ?? '')));
$error = '';
$order = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' || ($order_number !== '' && $phone !== '')) {
    if ($order_number === '' || $phone === '') {
        $error = "Silakan masukkan nomor order dan nomor HP.";
    } else {
        $stmt = $conn->prepare("SELECT * FROM orders WHERE order_number = ? AND customer_phone = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("ss", $order_number, $phone);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res && $res->num_rows > 0) {
                $order = $res->fetch_assoc();
            } else {
                $error = "Nomor order atau nomor HP tidak ditemukan atau tidak cocok.";
            }
            $stmt->close();
        } else {
            $error = "Tidak dapat memeriksa pesanan saat ini. Coba lagi.";
        }
    }
}

$status_labels = [
    'pending' => 'Menunggu konfirmasi',
    'confirmed' => 'Dikonfirmasi',
    'ready_to_ship' => 'Siap kirim',
    'shipped' => 'Sedang dikirim',
    'delivered' => 'Terkirim',
    'completed' => 'Selesai',
    'cancelled' => 'Dibatalkan',
];
$order_status_key = $order ? (string) ($order['status'] ?? '') : '';
$order_status_label = $order ? ($status_labels[$order_status_key] ?? ucfirst($order_status_key)) : '';
$is_external_courier = $order
    && !empty($order['tracking_id'])
    && !empty($order['courier_company'])
    && !in_array(strtolower((string) $order['courier_company']), ['local', 'internal', 'pickup'], true);
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Lacak Pesanan - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link href="https://fonts.googleapis.com" rel="preconnect" />
    <link crossorigin="" href="https://fonts.gstatic.com" rel="preconnect" />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0..1,0&display=swap" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer" />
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
                    },
                    fontFamily: { "display": ["Plus Jakarta Sans", "system-ui", "sans-serif"] },
                },
            },
        }
    </script>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-800 dark:text-slate-100 font-display min-h-screen flex flex-col antialiased">

    <?php include ROOT_PATH . "includes/public_header.php"; ?>

    <main class="flex-grow w-full max-w-[1120px] mx-auto px-4 sm:px-6 lg:px-8 pt-10 md:pt-14 pb-16">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-start">

            <!-- Left Column: Calm Search Form -->
            <div class="lg:col-span-5 space-y-5">
                <div>
                    <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900 dark:text-white">
                        Lacak pesanan
                    </h1>
                    <p class="mt-2 text-sm text-slate-600 dark:text-slate-400 leading-relaxed">
                        Masukkan nomor order dan nomor HP yang dipakai saat checkout untuk melihat status pengiriman.
                    </p>
                </div>

                <form method="POST" class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 sm:p-6 space-y-4">
                    <div>
                        <label for="track-order-number" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Nomor order</label>
                        <input id="track-order-number" type="text" name="order_number" required
                            placeholder="LB-2026-00001"
                            value="<?= htmlspecialchars($order_number, ENT_QUOTES, 'UTF-8') ?>"
                            class="w-full h-10 px-3 rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-sm font-mono font-medium uppercase text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/30 focus:border-primary">
                    </div>

                    <div>
                        <label for="track-phone" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Nomor HP</label>
                        <input id="track-phone" type="tel" name="phone" required
                            placeholder="0812xxxxxxxx"
                            value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>"
                            class="w-full h-10 px-3 rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 text-sm text-slate-900 dark:text-white tabular-nums focus:ring-2 focus:ring-primary/30 focus:border-primary">
                    </div>

                    <button type="submit"
                        class="w-full h-10 bg-primary hover:bg-blue-800 text-white text-sm font-semibold rounded-lg transition-colors inline-flex justify-center items-center gap-2">
                        <i class="fa-solid fa-magnifying-glass text-xs" aria-hidden="true"></i>
                        <span>Cari status pesanan</span>
                    </button>

                    <?php if ($error !== ''): ?>
                        <div role="alert" class="p-3 bg-red-50 dark:bg-red-950/30 border border-red-200 dark:border-red-900/60 rounded-lg text-xs font-medium text-red-700 dark:text-red-300">
                            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    <?php endif; ?>
                </form>
            </div>

            <!-- Right Column: Result Timeline or Helpful Empty State -->
            <div class="lg:col-span-7">
                <?php if ($order): ?>
                    <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                        <div class="p-6 border-b border-slate-200 dark:border-slate-800 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div>
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Status saat ini</p>
                                <h2 class="mt-0.5 text-xl font-bold text-slate-900 dark:text-white">
                                    <?= htmlspecialchars($order_status_label, ENT_QUOTES, 'UTF-8') ?>
                                </h2>
                            </div>
                            <span class="inline-flex items-center px-3 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-xs font-mono font-semibold text-slate-700 dark:text-slate-200 w-fit">
                                #<?= htmlspecialchars((string) $order['order_number'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>

                        <div class="p-6">
                            <h3 class="text-xs font-semibold text-slate-500 dark:text-slate-400 mb-5">Riwayat pesanan</h3>

                            <div class="relative pl-5 border-l border-slate-200 dark:border-slate-700 space-y-6" id="tracking-timeline">
                                <?php if ($is_external_courier): ?>
                                    <div id="loading-tracking" class="relative">
                                        <div class="absolute -left-[25px] top-1.5 rounded-full bg-slate-300 dark:bg-slate-600 ring-4 ring-white dark:ring-slate-900 w-2.5 h-2.5 animate-pulse"></div>
                                        <div class="space-y-2">
                                            <span class="block h-3.5 w-32 bg-slate-100 dark:bg-slate-800 rounded animate-pulse"></span>
                                            <span class="block h-3 w-48 bg-slate-100 dark:bg-slate-800 rounded animate-pulse"></span>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <div class="relative">
                                        <div class="absolute -left-[25px] top-1.5 rounded-full bg-blue-500 ring-4 ring-white dark:ring-slate-900 w-2.5 h-2.5"></div>
                                        <div>
                                            <p class="text-sm font-semibold text-slate-900 dark:text-white">Kurir toko</p>
                                            <p class="text-sm text-slate-600 dark:text-slate-400 mt-1">
                                                Pengiriman ditangani langsung oleh tim Lapak Bangsawan.
                                            </p>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <div class="relative">
                                    <div class="absolute -left-[25px] top-1.5 rounded-full bg-primary ring-4 ring-white dark:ring-slate-900 w-2.5 h-2.5"></div>
                                    <div>
                                        <p class="text-sm font-semibold text-slate-900 dark:text-white">
                                            <?= htmlspecialchars($order_status_label, ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                        <p class="text-xs text-slate-400 mt-0.5 tabular-nums">
                                            <?= date('d M Y, H:i', strtotime((string) $order['created_at'])) ?> · Waktu pemesanan
                                        </p>
                                        <p class="text-sm text-slate-600 dark:text-slate-400 mt-1">
                                            Status terakhir yang tercatat pada sistem kami.
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if ($is_external_courier): ?>
                        <script>
                            document.addEventListener('DOMContentLoaded', function () {
                                const orderNo = <?= json_encode((string) $order['order_number'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                                const phoneNo = <?= json_encode((string) $order['customer_phone'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

                                const formData = new FormData();
                                formData.append('order_number', orderNo);
                                formData.append('phone_number', phoneNo);

                                const escHtml = (v) => String(v ?? '')
                                    .replace(/&/g, '&amp;')
                                    .replace(/</g, '&lt;')
                                    .replace(/>/g, '&gt;')
                                    .replace(/"/g, '&quot;')
                                    .replace(/'/g, '&#39;');

                                fetch('<?= BASE_URL ?>api/track_order.php', { method: 'POST', body: formData })
                                    .then(res => res.json())
                                    .then(data => {
                                        const timeline = document.getElementById('tracking-timeline');
                                        const loader = document.getElementById('loading-tracking');
                                        if (loader) loader.remove();
                                        if (!timeline || !data.success || !data.data || !Array.isArray(data.data.history)) return;

                                        data.data.history.slice().reverse().forEach(item => {
                                            const date = new Date(item.updated_at);
                                            const formattedDate = Number.isNaN(date.getTime())
                                                ? ''
                                                : date.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });

                                            const html = `
                                                <div class="relative">
                                                    <div class="absolute -left-[25px] top-1.5 rounded-full bg-emerald-500 ring-4 ring-white dark:ring-slate-900 w-2.5 h-2.5"></div>
                                                    <div>
                                                        <p class="text-sm font-semibold text-emerald-700 dark:text-emerald-400">${escHtml(item.status)}</p>
                                                        ${formattedDate ? `<p class="text-xs text-slate-400 mt-0.5 tabular-nums">${escHtml(formattedDate)}</p>` : ''}
                                                        <p class="text-sm text-slate-600 dark:text-slate-400 mt-1">${escHtml(item.note || 'Posisi paket diperbarui.')}</p>
                                                    </div>
                                                </div>
                                            `;
                                            timeline.insertAdjacentHTML('afterbegin', html);
                                        });
                                    })
                                    .catch(() => {
                                        const loader = document.getElementById('loading-tracking');
                                        if (loader) loader.remove();
                                    });
                            });
                        </script>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="rounded-2xl border border-dashed border-slate-300 dark:border-slate-700 p-8 sm:p-10 text-slate-600 dark:text-slate-400 space-y-4">
                        <span class="size-11 rounded-xl bg-primary/10 text-primary dark:text-blue-400 flex items-center justify-center">
                            <i class="fa-solid fa-truck-fast text-base" aria-hidden="true"></i>
                        </span>
                        <div>
                            <h2 class="text-base font-semibold text-slate-900 dark:text-white">Di mana menemukan nomor order?</h2>
                            <p class="mt-1.5 text-sm leading-relaxed">
                                Nomor order tercantum di halaman konfirmasi setelah checkout serta di pesan WhatsApp dari Lapak Bangsawan (format <code class="font-mono text-xs text-slate-800 dark:text-slate-200">LB-2026-00001</code>).
                            </p>
                        </div>
                        <p class="text-xs text-slate-500 dark:text-slate-400 pt-2 border-t border-slate-200/80 dark:border-slate-800">
                            Butuh bantuan? Hubungi tim kami melalui <a href="<?= BASE_URL ?>about#contact" class="text-primary dark:text-blue-400 font-medium hover:underline">halaman kontak</a>.
                        </p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </main>

    <?php include ROOT_PATH . "includes/public_footer.php"; ?>
</body>

</html>
