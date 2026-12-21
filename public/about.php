<?php
require_once dirname(__DIR__) . "/config/init.php";

$team_members = [
    ['name' => 'Shohib', 'role' => 'Owner', 'icon' => 'fa-solid fa-user-tie'],
    ['name' => 'Andi M.', 'role' => 'Web Developer', 'icon' => 'fa-solid fa-code'],
    ['name' => 'Gunawan', 'role' => 'Marketing', 'icon' => 'fa-solid fa-bullhorn'],
    ['name' => 'Yogan', 'role' => 'Produksi', 'icon' => 'fa-solid fa-boxes-packing'],
    ['name' => 'Atar', 'role' => 'Delivery', 'icon' => 'fa-solid fa-truck-fast'],
];
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Tentang Kami - Lapak Bangsawan</title>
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

<body class="bg-background-light dark:bg-background-dark text-slate-800 dark:text-slate-100 font-display antialiased flex flex-col min-h-screen">

    <?php include ROOT_PATH . "includes/public_header.php"; ?>

    <main class="flex-grow w-full">
        <!-- 1. Story Opening: Asymmetric 7/5 Split -->
        <section class="w-full max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8 pt-10 md:pt-16 pb-14 md:pb-20">
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-14 items-center">
                <div class="lg:col-span-7 flex flex-col gap-5">
                    <h1 class="text-3xl sm:text-4xl font-bold tracking-tight text-slate-900 dark:text-white leading-[1.15]">
                        Membawa kesegaran ke meja makan Anda
                    </h1>
                    <p class="text-[15px] text-slate-600 dark:text-slate-300 leading-relaxed max-w-[56ch]">
                        Lapak Bangsawan berdiri di Cirebon dengan satu misi sederhana: menyediakan protein hewani yang segar, higienis, dan terjangkau untuk kebutuhan dapur rumah maupun usaha kuliner.
                    </p>
                    <div class="grid grid-cols-2 sm:flex sm:items-center gap-8 pt-3 border-t border-slate-200 dark:border-slate-800 max-w-md">
                        <div>
                            <p class="text-2xl font-bold text-slate-900 dark:text-white tabular-nums">100%</p>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">Halal &amp; higienis</p>
                        </div>
                        <div>
                            <p class="text-2xl font-bold text-slate-900 dark:text-white tabular-nums">24 jam</p>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">Jaminan kesegaran</p>
                        </div>
                    </div>
                </div>

                <div class="lg:col-span-5">
                    <div class="rounded-2xl bg-white dark:bg-slate-900 border border-slate-200/80 dark:border-slate-800 p-8 sm:p-10 flex items-center justify-center aspect-[4/3]">
                        <img src="<?= BASE_URL ?>assets/images/logo-laba.webp" alt="Logo Lapak Bangsawan"
                            class="w-full h-full object-contain max-h-64">
                    </div>
                </div>
            </div>
        </section>

        <!-- 2. Values: Open 3-column editorial strip (no heavy card trio boxes) -->
        <section class="w-full bg-white dark:bg-slate-900/60 py-14 md:py-16 border-y border-slate-200/70 dark:border-slate-800">
            <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-8 md:gap-10">
                    <div class="flex flex-col gap-2.5">
                        <span class="size-10 rounded-lg bg-primary/10 text-primary dark:text-blue-400 flex items-center justify-center shrink-0">
                            <i class="fa-solid fa-shield-halved text-base" aria-hidden="true"></i>
                        </span>
                        <h2 class="text-base font-semibold text-slate-900 dark:text-white mt-1">Kualitas terjamin</h2>
                        <p class="text-sm text-slate-600 dark:text-slate-400 leading-relaxed max-w-[38ch]">
                            Setiap produk diseleksi dan dikemas bersih sebelum dikirim agar kesegaran dan kualitas tetap terjaga.
                        </p>
                    </div>
                    <div class="flex flex-col gap-2.5">
                        <span class="size-10 rounded-lg bg-primary/10 text-primary dark:text-blue-400 flex items-center justify-center shrink-0">
                            <i class="fa-solid fa-truck-fast text-base" aria-hidden="true"></i>
                        </span>
                        <h2 class="text-base font-semibold text-slate-900 dark:text-white mt-1">Pengiriman cepat</h2>
                        <p class="text-sm text-slate-600 dark:text-slate-400 leading-relaxed max-w-[38ch]">
                            Layanan antar terjadwal membantu pesanan tiba di alamat Anda dalam kondisi segar dan tepat waktu.
                        </p>
                    </div>
                    <div class="flex flex-col gap-2.5">
                        <span class="size-10 rounded-lg bg-primary/10 text-primary dark:text-blue-400 flex items-center justify-center shrink-0">
                            <i class="fa-solid fa-tags text-base" aria-hidden="true"></i>
                        </span>
                        <h2 class="text-base font-semibold text-slate-900 dark:text-white mt-1">Harga bersaing</h2>
                        <p class="text-sm text-slate-600 dark:text-slate-400 leading-relaxed max-w-[38ch]">
                            Pasokan langsung dari peternak dan nelayan membuat harga tetap jujur untuk rumah tangga maupun mitra usaha.
                        </p>
                    </div>
                </div>
            </div>
        </section>

        <!-- 3. Team Section: Asymmetric Left Intro / Right Clean Hairline Roster (no rainbow gradients) -->
        <section class="w-full max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8 py-14 md:py-20">
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-start">
                <div class="lg:col-span-4">
                    <h2 class="text-xl md:text-2xl font-bold tracking-tight text-slate-900 dark:text-white">
                        Tim Lapak Bangsawan
                    </h2>
                    <p class="mt-2.5 text-sm text-slate-600 dark:text-slate-400 leading-relaxed">
                        Orang-orang di balik produksi harian, pemesanan online, dan pengiriman ke pelanggan.
                    </p>
                </div>

                <ul class="lg:col-span-8 divide-y divide-slate-200 dark:divide-slate-800 border-t lg:border-t-0 border-slate-200 dark:border-slate-800">
                    <?php foreach ($team_members as $member): ?>
                        <li class="py-4 first:lg:pt-0 flex items-center justify-between gap-4">
                            <div class="flex items-center gap-3.5 min-w-0">
                                <span class="size-10 rounded-full bg-slate-200/70 dark:bg-slate-800 text-slate-600 dark:text-slate-300 flex items-center justify-center shrink-0">
                                    <i class="<?= htmlspecialchars($member['icon'], ENT_QUOTES, 'UTF-8') ?> text-sm" aria-hidden="true"></i>
                                </span>
                                <span class="text-sm font-semibold text-slate-900 dark:text-white truncate">
                                    <?= htmlspecialchars($member['name'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>
                            <span class="text-xs font-medium text-slate-500 dark:text-slate-400 whitespace-nowrap shrink-0">
                                <?= htmlspecialchars($member['role'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </section>

        <!-- 4. Contact Section: Quiet 2-column surface -->
        <section id="contact" class="w-full bg-white dark:bg-slate-900/60 py-14 md:py-20 border-t border-slate-200/70 dark:border-slate-800">
            <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-12 items-start">
                    <div class="lg:col-span-5 space-y-6">
                        <div>
                            <h2 class="text-xl md:text-2xl font-bold tracking-tight text-slate-900 dark:text-white">
                                Hubungi kami
                            </h2>
                            <p class="mt-2 text-sm text-slate-600 dark:text-slate-400 leading-relaxed">
                                Ada pertanyaan soal stok, harga grosir, atau pesanan Anda? Kirim pesan lewat formulir atau kontak langsung di bawah.
                            </p>
                        </div>

                        <dl class="space-y-4 text-sm">
                            <div class="flex items-start gap-3">
                                <i class="fa-solid fa-location-dot text-primary dark:text-blue-400 w-4 text-center mt-1 shrink-0" aria-hidden="true"></i>
                                <div>
                                    <dt class="font-semibold text-slate-900 dark:text-white">Alamat</dt>
                                    <dd class="text-slate-600 dark:text-slate-400 mt-0.5 leading-relaxed">
                                        Jl. Wanagati, Karyamulya, Kesambi<br>Kota Cirebon, Jawa Barat
                                    </dd>
                                </div>
                            </div>
                            <div class="flex items-start gap-3">
                                <i class="fa-solid fa-envelope text-primary dark:text-blue-400 w-4 text-center mt-1 shrink-0" aria-hidden="true"></i>
                                <div class="min-w-0">
                                    <dt class="font-semibold text-slate-900 dark:text-white">Email</dt>
                                    <dd class="text-slate-600 dark:text-slate-400 mt-0.5 break-all">
                                        <a href="mailto:lapakbangsawan@gmail.com" class="hover:text-primary transition-colors">lapakbangsawan@gmail.com</a>
                                    </dd>
                                </div>
                            </div>
                            <div class="flex items-start gap-3">
                                <i class="fa-brands fa-whatsapp text-primary dark:text-blue-400 w-4 text-center mt-1 shrink-0" aria-hidden="true"></i>
                                <div>
                                    <dt class="font-semibold text-slate-900 dark:text-white">Telepon / WhatsApp</dt>
                                    <dd class="text-slate-600 dark:text-slate-400 mt-0.5 tabular-nums">
                                        +6285 9110 022099
                                    </dd>
                                </div>
                            </div>
                        </dl>
                    </div>

                    <form action="save_message.php" method="POST"
                        class="lg:col-span-7 bg-background-light dark:bg-slate-800/60 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 sm:p-8 space-y-4">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label for="contact-name" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Nama lengkap</label>
                                <input id="contact-name" type="text" name="name" required
                                    class="w-full h-10 rounded-lg border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/30 focus:border-primary"
                                    placeholder="Nama Anda">
                            </div>
                            <div>
                                <label for="contact-email" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Email</label>
                                <input id="contact-email" type="email" name="email" required
                                    class="w-full h-10 rounded-lg border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/30 focus:border-primary"
                                    placeholder="nama@email.com">
                            </div>
                        </div>
                        <div>
                            <label for="contact-message" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Pesan</label>
                            <textarea id="contact-message" rows="4" name="message" required
                                class="w-full rounded-lg border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/30 focus:border-primary"
                                placeholder="Tulis pesan Anda"></textarea>
                        </div>
                        <button type="submit" name="submit_message"
                            class="inline-flex items-center justify-center h-10 px-6 bg-primary hover:bg-blue-800 text-white text-sm font-semibold rounded-lg transition-colors">
                            Kirim pesan
                        </button>
                    </form>
                </div>
            </div>
        </section>
    </main>

    <?php include ROOT_PATH . "includes/public_footer.php"; ?>
</body>

</html>
