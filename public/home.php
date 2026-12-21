<?php
require_once dirname(__DIR__) . '/config/init.php';

$hero_title_raw = (string) get_setting('hero_title', 'Ayam, ikan, dan seafood segar dikirim hari ini');
$hero_title = strip_tags($hero_title_raw, '<br>');
$hero_desc = (string) get_setting('hero_description', 'Dipilih dari sumber tepercaya dan dikemas bersih untuk dapur rumah maupun usaha kuliner di Cirebon.');
$hero_img_raw = trim((string) get_setting('hero_image', 'assets/images/hero.jpg'));
$hero_img_url = ($hero_img_raw !== '' && strpos($hero_img_raw, 'http') === 0)
    ? $hero_img_raw
    : BASE_URL . ltrim($hero_img_raw !== '' ? $hero_img_raw : 'assets/images/hero.jpg', '/');

$flow_steps = [
    ['icon' => 'fa-solid fa-cart-shopping', 'title' => 'Pilih produk', 'desc' => 'Tentukan potongan dan berat sesuai kebutuhan'],
    ['icon' => 'fa-solid fa-address-card', 'title' => 'Isi data kirim', 'desc' => 'Nama, nomor WhatsApp, dan alamat lengkap'],
    ['icon' => 'fa-solid fa-credit-card', 'title' => 'Selesaikan bayar', 'desc' => 'Transfer bank atau bayar di tempat (COD)'],
    ['icon' => 'fa-solid fa-box-open', 'title' => 'Disiapkan segar', 'desc' => 'Tim menimbang dan mengemas pesanan Anda'],
    ['icon' => 'fa-solid fa-truck-fast', 'title' => 'Antar ke alamat', 'desc' => 'Dikirim sesuai jadwal pilihan Anda'],
];

/** Pilih ikon Font Awesome berdasarkan nama kategori. */
$cat_fa_icon = static function (string $name): string {
    $n = strtolower($name);
    if (strpos($n, 'ayam') !== false || strpos($n, 'unggas') !== false || strpos($n, 'bebek') !== false) {
        return 'fa-solid fa-drumstick-bite';
    }
    if (strpos($n, 'ikan') !== false) {
        return 'fa-solid fa-fish';
    }
    if (strpos($n, 'seafood') !== false || strpos($n, 'udang') !== false || strpos($n, 'cumi') !== false || strpos($n, 'kepiting') !== false || strpos($n, 'kerang') !== false) {
        return 'fa-solid fa-shrimp';
    }
    if (strpos($n, 'frozen') !== false || strpos($n, 'beku') !== false || strpos($n, 'olahan') !== false || strpos($n, 'nugget') !== false || strpos($n, 'sosis') !== false) {
        return 'fa-solid fa-snowflake';
    }
    if (strpos($n, 'sapi') !== false || strpos($n, 'kambing') !== false || strpos($n, 'daging') !== false) {
        return 'fa-solid fa-utensils';
    }
    if (strpos($n, 'paket') !== false || strpos($n, 'promo') !== false || strpos($n, 'bundle') !== false) {
        return 'fa-solid fa-box-open';
    }
    if (strpos($n, 'telur') !== false) {
        return 'fa-solid fa-egg';
    }
    if (strpos($n, 'bumbu') !== false || strpos($n, 'rempah') !== false || strpos($n, 'sayur') !== false) {
        return 'fa-solid fa-leaf';
    }
    return 'fa-solid fa-tag';
};

$popular_products = [];
for ($i = 1; $i <= 4; $i++) {
    $img_raw = trim((string) get_setting("prod_{$i}_img", ""));
    $popular_products[] = [
        'name' => (string) get_setting("prod_{$i}_name", "Produk $i"),
        'desc' => (string) get_setting("prod_{$i}_desc", "Deskripsi $i"),
        'img' => $img_raw !== '' ? (strpos($img_raw, 'http') === 0 ? $img_raw : BASE_URL . ltrim($img_raw, '/')) : '',
    ];
}

$testimonials = [
    [
        'name' => 'Bpk Atar',
        'location' => 'Ciperna, Cirebon',
        'text' => 'Komplit, ada ayam potong, ikan segar, seafood, dan frozen food. Amanah dan tepercaya.',
    ],
    [
        'name' => 'Ibu Uun',
        'location' => 'Cirebon',
        'text' => 'Eggrollnya enak, isi 10 dan langsung habis dimakan di rumah.',
    ],
    [
        'name' => 'Ibu Yanti',
        'location' => 'Kesambi, Cirebon',
        'text' => 'Cekernya bagus, bersih, dan ukurannya besar. Sangat memuaskan.',
    ],
    [
        'name' => 'Naufal',
        'location' => 'Kedawung, Cirebon',
        'text' => 'Pelayanan ramah, amanah, dan kualitas produk selalu terjaga.',
    ],
];
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Lapak Bangsawan - Protein Hewani Segar Cirebon</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <link href="https://fonts.googleapis.com" rel="preconnect" />
    <link crossorigin="" href="https://fonts.gstatic.com" rel="preconnect" />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0..1,0&display=swap" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer" />
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <script id="tailwind-config">
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#1d4ed8",
                        "background-light": "#f7f8fa",
                        "background-dark": "#0b1120",
                    },
                    fontFamily: {
                        "display": ["Plus Jakarta Sans", "system-ui", "sans-serif"],
                        "body": ["Plus Jakarta Sans", "system-ui", "sans-serif"],
                    },
                },
            },
        }
    </script>
    <style>
        html {
            font-size: 16px;
        }
        .material-symbols-outlined {
            font-variation-settings: 'FILL' 0, 'wght' 400, 'GRAD' 0, 'opsz' 24;
        }
        .star-filled {
            font-variation-settings: 'FILL' 1, 'wght' 400, 'GRAD' 0, 'opsz' 20;
        }
        .lb-hero-title {
            font-size: clamp(1.875rem, 3.4vw, 2.875rem);
            line-height: 1.14;
            letter-spacing: -0.025em;
        }
    </style>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-800 dark:text-slate-100 font-display overflow-x-hidden antialiased">
    <div class="relative flex min-h-screen w-full flex-col">
        <?php include ROOT_PATH . "includes/public_header.php"; ?>

        <main class="flex-1 w-full">

            <!-- 1. Hero Opening: Asymmetric 5/7 split -->
            <section class="w-full max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8 pt-10 md:pt-14 pb-12 md:pb-16">
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-center">
                    <div class="lg:col-span-5 flex flex-col gap-5">
                        <h1 class="lb-hero-title font-bold text-slate-900 dark:text-white">
                            <?= $hero_title ?>
                        </h1>
                        <p class="text-[15px] leading-relaxed text-slate-600 dark:text-slate-300 max-w-[42ch]">
                            <?= htmlspecialchars($hero_desc, ENT_QUOTES, 'UTF-8') ?>
                        </p>
                        <div class="flex flex-wrap items-center gap-3 pt-1">
                            <a href="<?= BASE_URL ?>market"
                                class="inline-flex items-center justify-center h-10 px-5 rounded-lg bg-primary hover:bg-blue-800 transition-colors text-white text-sm font-semibold whitespace-nowrap">
                                Mulai belanja
                            </a>
                            <a href="<?= BASE_URL ?>track"
                                class="inline-flex items-center justify-center h-10 px-4 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors text-slate-700 dark:text-slate-200 text-sm font-medium whitespace-nowrap">
                                Lacak pesanan
                            </a>
                        </div>
                    </div>

                    <div class="lg:col-span-7">
                        <div class="aspect-[16/10] rounded-2xl overflow-hidden bg-slate-200 dark:bg-slate-800">
                            <img src="<?= htmlspecialchars($hero_img_url, ENT_QUOTES, 'UTF-8') ?>"
                                alt="Pilihan ayam, ikan, dan seafood segar Lapak Bangsawan"
                                fetchpriority="high"
                                class="w-full h-full object-cover">
                        </div>
                    </div>
                </div>
            </section>

            <!-- 2. Kategori Kami: Compact Horizontal Pill Strip (icon Font Awesome only) -->
            <section class="w-full bg-white dark:bg-slate-900/60 py-6 border-y border-slate-200/70 dark:border-slate-800">
                <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8 flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <h2 class="text-sm font-semibold text-slate-900 dark:text-white whitespace-nowrap shrink-0">
                        <?= htmlspecialchars((string) get_setting('cat_title', 'Kategori kami'), ENT_QUOTES, 'UTF-8') ?>
                    </h2>
                    <div class="flex flex-wrap items-center gap-2.5 md:justify-end">
                        <?php for ($i = 1; $i <= 4; $i++):
                            $name = (string) get_setting("cat_{$i}_name", "Kategori $i");
                            $icon_cls = $cat_fa_icon($name);
                            ?>
                            <a href="<?= BASE_URL ?>market?category=<?= htmlspecialchars(urlencode($name), ENT_QUOTES, 'UTF-8') ?>"
                                class="group inline-flex items-center gap-2 h-10 px-4 rounded-full bg-background-light dark:bg-slate-800 border border-slate-200 dark:border-slate-700 hover:bg-primary hover:border-primary hover:text-white text-slate-800 dark:text-slate-100 text-sm font-medium transition-colors whitespace-nowrap">
                                <i class="<?= htmlspecialchars($icon_cls, ENT_QUOTES, 'UTF-8') ?> text-primary dark:text-blue-400 group-hover:text-white text-sm transition-colors" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></span>
                            </a>
                        <?php endfor; ?>
                    </div>
                </div>
            </section>

            <!-- 3. Produk Populer: Asymmetric Magazine Showcase (1 Featured + 3 Horizontal Rows) -->
            <section class="w-full max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8 py-14 md:py-20">
                <div class="flex items-baseline justify-between gap-4 mb-8">
                    <h2 class="text-xl md:text-2xl font-bold tracking-tight text-slate-900 dark:text-white">
                        <?= htmlspecialchars((string) get_setting('prod_title', 'Produk populer'), ENT_QUOTES, 'UTF-8') ?>
                    </h2>
                    <a href="<?= BASE_URL ?>market"
                        class="text-sm font-medium text-primary dark:text-blue-400 hover:underline whitespace-nowrap">
                        Buka katalog
                    </a>
                </div>

                <?php
                $featured_prod = $popular_products[0];
                $side_prods = array_slice($popular_products, 1);
                ?>
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 lg:gap-8 items-stretch">
                    <!-- Featured Product #1 -->
                    <a href="<?= BASE_URL ?>market?search=<?= htmlspecialchars(urlencode($featured_prod['name']), ENT_QUOTES, 'UTF-8') ?>"
                        class="group lg:col-span-6 flex flex-col rounded-2xl overflow-hidden bg-white dark:bg-slate-900/70 border border-slate-200/80 dark:border-slate-800 hover:border-primary/50 transition-colors">
                        <div class="w-full aspect-[4/3] overflow-hidden bg-slate-100 dark:bg-slate-800">
                            <?php if ($featured_prod['img'] !== ''): ?>
                                <img src="<?= htmlspecialchars($featured_prod['img'], ENT_QUOTES, 'UTF-8') ?>"
                                    alt="<?= htmlspecialchars($featured_prod['name'], ENT_QUOTES, 'UTF-8') ?>"
                                    loading="lazy"
                                    class="w-full h-full object-cover transition-transform duration-300 group-hover:scale-[1.03]">
                            <?php else: ?>
                                <span class="material-symbols-outlined text-slate-400 text-4xl w-full h-full flex items-center justify-center" aria-hidden="true">image</span>
                            <?php endif; ?>
                        </div>
                        <div class="p-5 sm:p-6 flex flex-col gap-1.5 flex-1">
                            <h3 class="text-lg font-bold text-slate-900 dark:text-white group-hover:text-primary dark:group-hover:text-blue-400 transition-colors line-clamp-1"
                                title="<?= htmlspecialchars($featured_prod['name'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($featured_prod['name'], ENT_QUOTES, 'UTF-8') ?>
                            </h3>
                            <p class="text-sm text-slate-600 dark:text-slate-400 leading-relaxed line-clamp-2">
                                <?= htmlspecialchars($featured_prod['desc'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    </a>

                    <!-- Secondary Products #2 - #4 (Horizontal List Rows) -->
                    <div class="lg:col-span-6 flex flex-col divide-y divide-slate-200/80 dark:divide-slate-800 border-y border-slate-200/80 dark:border-slate-800">
                        <?php foreach ($side_prods as $prod): ?>
                            <a href="<?= BASE_URL ?>market?search=<?= htmlspecialchars(urlencode($prod['name']), ENT_QUOTES, 'UTF-8') ?>"
                                class="group flex-1 flex items-center gap-4 sm:gap-5 py-4 first:pt-4 last:pb-4 lg:py-0 lg:px-2 hover:bg-white/70 dark:hover:bg-slate-900/40 transition-colors">
                                <div class="size-24 sm:size-28 rounded-xl overflow-hidden bg-slate-100 dark:bg-slate-800 shrink-0">
                                    <?php if ($prod['img'] !== ''): ?>
                                        <img src="<?= htmlspecialchars($prod['img'], ENT_QUOTES, 'UTF-8') ?>"
                                            alt="<?= htmlspecialchars($prod['name'], ENT_QUOTES, 'UTF-8') ?>"
                                            loading="lazy"
                                            class="w-full h-full object-cover transition-transform duration-300 group-hover:scale-[1.04]">
                                    <?php else: ?>
                                        <span class="material-symbols-outlined text-slate-400 text-2xl w-full h-full flex items-center justify-center" aria-hidden="true">image</span>
                                    <?php endif; ?>
                                </div>
                                <div class="min-w-0 flex-1 flex flex-col gap-1">
                                    <h3 class="text-base font-semibold text-slate-900 dark:text-white group-hover:text-primary dark:group-hover:text-blue-400 transition-colors line-clamp-1"
                                        title="<?= htmlspecialchars($prod['name'], ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($prod['name'], ENT_QUOTES, 'UTF-8') ?>
                                    </h3>
                                    <p class="text-sm text-slate-600 dark:text-slate-400 leading-relaxed line-clamp-2">
                                        <?= htmlspecialchars($prod['desc'], ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </section>

            <!-- 4. Alur Pemesanan: Connected Horizontal Stepper (vertical rail on mobile) -->
            <section class="w-full bg-white dark:bg-slate-900/60 py-14 md:py-20">
                <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
                    <div class="text-center max-w-lg mx-auto mb-12">
                        <h2 class="text-xl md:text-2xl font-bold tracking-tight text-slate-900 dark:text-white">
                            Alur pemesanan
                        </h2>
                        <p class="mt-2 text-sm text-slate-600 dark:text-slate-400">
                            Lima langkah singkat dari pilih bahan sampai diantar ke rumah.
                        </p>
                    </div>

                    <ol class="relative grid grid-cols-1 md:grid-cols-5 gap-7 md:gap-4">
                        <div class="hidden md:block absolute top-6 left-[10%] right-[10%] h-px bg-slate-200 dark:bg-slate-700" aria-hidden="true"></div>
                        <div class="md:hidden absolute left-6 top-6 bottom-6 w-px bg-slate-200 dark:bg-slate-700" aria-hidden="true"></div>
                        <?php foreach ($flow_steps as $idx => $step): ?>
                            <li class="relative z-10 flex md:flex-col items-start md:items-center gap-4 md:gap-3 md:text-center">
                                <span class="size-12 rounded-2xl bg-primary text-white flex items-center justify-center shrink-0 ring-4 ring-white dark:ring-slate-900">
                                    <i class="<?= htmlspecialchars($step['icon'], ENT_QUOTES, 'UTF-8') ?> text-base" aria-hidden="true"></i>
                                </span>
                                <div class="min-w-0">
                                    <span class="block text-xs font-medium text-primary dark:text-blue-400 tabular-nums">
                                        <?= $idx + 1 ?>. <?= htmlspecialchars($step['title'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <p class="mt-1 text-[13px] text-slate-600 dark:text-slate-400 leading-relaxed max-w-[22ch] md:mx-auto">
                                        <?= htmlspecialchars($step['desc'], ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                </div>
            </section>

            <!-- 5. Keunggulan: Asymmetric Left Heading / Right Hairline Rows -->
            <section class="w-full max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8 py-14 md:py-20">
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-start">
                    <div class="lg:col-span-4">
                        <h2 class="text-xl md:text-2xl font-bold tracking-tight text-slate-900 dark:text-white leading-snug">
                            <?= htmlspecialchars((string) get_setting('feature_title', 'Mengapa belanja di Lapak Bangsawan'), ENT_QUOTES, 'UTF-8') ?>
                        </h2>
                        <p class="mt-3 text-sm text-slate-600 dark:text-slate-400 leading-relaxed">
                            <?= htmlspecialchars((string) get_setting('feature_desc', 'Kebersihan bahan dan kecepatan kirim dijaga setiap hari.'), ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    </div>

                    <div class="lg:col-span-8 divide-y divide-slate-200 dark:divide-slate-800 border-t lg:border-t-0 border-slate-200 dark:border-slate-800">
                        <?php for ($i = 1; $i <= 3; $i++):
                            $title = (string) get_setting("feature_{$i}_title", "Fitur $i");
                            $desc = (string) get_setting("feature_{$i}_desc", "Deskripsi fitur $i");
                            $icon = (string) get_setting("feature_{$i}_icon", "check_circle");
                            ?>
                            <div class="py-5 first:lg:pt-0 last:pb-0 flex items-start gap-4">
                                <span class="size-10 rounded-lg bg-primary/10 text-primary dark:text-blue-400 flex items-center justify-center shrink-0 mt-0.5">
                                    <span class="material-symbols-outlined !text-[20px]" aria-hidden="true"><?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?></span>
                                </span>
                                <div class="min-w-0">
                                    <h3 class="text-base font-semibold text-slate-900 dark:text-white">
                                        <?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?>
                                    </h3>
                                    <p class="mt-1 text-sm text-slate-600 dark:text-slate-400 leading-relaxed max-w-[54ch]">
                                        <?= htmlspecialchars($desc, ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                </div>
                            </div>
                        <?php endfor; ?>
                    </div>
                </div>
            </section>

            <!-- 6. Kata Pelanggan: Featured Large Pull-Quote + 3 Stacked Quotes -->
            <section class="w-full bg-white dark:bg-slate-900/60 py-14 md:py-20">
                <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
                    <h2 class="text-xl md:text-2xl font-bold tracking-tight text-slate-900 dark:text-white mb-8">
                        Kata pelanggan
                    </h2>

                    <?php
                    $lead_quote = $testimonials[0];
                    $other_quotes = array_slice($testimonials, 1);
                    ?>
                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 lg:gap-10 items-stretch">
                        <article class="lg:col-span-5 rounded-2xl bg-background-light dark:bg-slate-800/70 p-7 sm:p-8 flex flex-col justify-between gap-6">
                            <div>
                                <div class="flex gap-0.5 text-amber-400 mb-4" aria-label="Rating 5 dari 5 bintang">
                                    <?php for ($s = 0; $s < 5; $s++): ?>
                                        <span class="material-symbols-outlined star-filled !text-[18px]" aria-hidden="true">star</span>
                                    <?php endfor; ?>
                                </div>
                                <p class="text-lg sm:text-xl font-medium text-slate-900 dark:text-white leading-relaxed">
                                    &ldquo;<?= htmlspecialchars($lead_quote['text'], ENT_QUOTES, 'UTF-8') ?>&rdquo;
                                </p>
                            </div>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-slate-900 dark:text-white truncate">
                                    <?= htmlspecialchars($lead_quote['name'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p class="text-xs text-slate-500 dark:text-slate-400 truncate">
                                    <?= htmlspecialchars($lead_quote['location'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            </div>
                        </article>

                        <div class="lg:col-span-7 divide-y divide-slate-200 dark:divide-slate-800 flex flex-col justify-center">
                            <?php foreach ($other_quotes as $t): ?>
                                <article class="py-5 first:lg:pt-0 last:pb-0 flex flex-col sm:flex-row sm:items-center justify-between gap-3 sm:gap-6">
                                    <div class="min-w-0 flex-1">
                                        <div class="flex gap-0.5 text-amber-400 mb-1.5" aria-label="Rating 5 dari 5 bintang">
                                            <?php for ($s = 0; $s < 5; $s++): ?>
                                                <span class="material-symbols-outlined star-filled !text-[15px]" aria-hidden="true">star</span>
                                            <?php endfor; ?>
                                        </div>
                                        <p class="text-sm text-slate-700 dark:text-slate-300 leading-relaxed">
                                            &ldquo;<?= htmlspecialchars($t['text'], ENT_QUOTES, 'UTF-8') ?>&rdquo;
                                        </p>
                                    </div>
                                    <div class="sm:text-right shrink-0">
                                        <p class="text-sm font-semibold text-slate-900 dark:text-white">
                                            <?= htmlspecialchars($t['name'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                        <p class="text-xs text-slate-500 dark:text-slate-400">
                                            <?= htmlspecialchars($t['location'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </section>

            <!-- 7. Closing CTA: Full-bleed dark contrast band -->
            <section class="w-full bg-slate-900 dark:bg-slate-950 text-white py-14 md:py-16">
                <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8 flex flex-col md:flex-row md:items-center justify-between gap-6">
                    <div class="max-w-lg">
                        <h2 class="text-xl md:text-2xl font-bold tracking-tight leading-snug">
                            Siap belanja bahan segar hari ini?
                        </h2>
                        <p class="mt-2 text-sm text-slate-300 leading-relaxed">
                            Pilih produk dari katalog dan atur jadwal kirim sesuai waktu yang Anda mau.
                        </p>
                    </div>
                    <a href="<?= BASE_URL ?>market"
                        class="inline-flex items-center justify-center h-10 px-6 rounded-lg bg-white text-slate-900 font-semibold text-sm hover:bg-slate-100 transition-colors whitespace-nowrap shrink-0">
                        Belanja sekarang
                    </a>
                </div>
            </section>

        </main>

        <?php include ROOT_PATH . "includes/public_footer.php"; ?>
    </div>
</body>

</html>
