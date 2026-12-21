<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require_once ROOT_PATH . "helpers/ShippingHelper.php";

$success_msg = '';
$error_msg = '';

// Fetch current setting
$settings = ShippingHelper::getLocalShippingSettings($conn);

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_settings']) && !csrf_valid(csrf_request_token())) {
    // CSRF: tolak tanpa memproses data.
    $error_msg = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
} elseif ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_settings'])) {
    $max_distance = filter_var($_POST['max_distance_local'], FILTER_VALIDATE_FLOAT);
    $price_per_km = filter_var($_POST['price_per_km_local'], FILTER_VALIDATE_FLOAT);
    $free_distance = filter_var($_POST['free_distance_local'], FILTER_VALIDATE_FLOAT);

    if ($max_distance === false || $price_per_km === false || $free_distance === false) {
        $error_msg = "Batas jarak dan tarif harus berupa angka.";
    } else {
        // Use Prepared Statement for security
        $stmt = $conn->prepare("UPDATE settings_pengiriman SET max_distance_local = ?, price_per_km_local = ?, free_distance_local = ? WHERE id = 1");
        if (!$stmt) {
             error_log('[shipping_settings] ' . $conn->error);
             $error_msg = "Pengaturan pengiriman belum tersimpan. Coba lagi.";
        } else {
            $stmt->bind_param("ddd", $max_distance, $price_per_km, $free_distance);
            if ($stmt->execute()) {
                $success_msg = "Pengaturan pengiriman berhasil diperbarui.";
                // Update local variable for display
                $settings['max_distance_local'] = $max_distance;
                $settings['price_per_km_local'] = $price_per_km;
                $settings['free_distance_local'] = $free_distance;
            } else {
                error_log('[shipping_settings] ' . $stmt->error);
                $error_msg = "Pengaturan pengiriman belum tersimpan. Coba lagi.";
            }
            $stmt->close();
        }
    }
}
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Pengaturan Pengiriman - Lapak Bangsawan</title>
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
        <?php $page_title = "Pengaturan Kurir";
        include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8">
            <div class="w-full max-w-4xl flex flex-col gap-5">
                <div>
                    <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white">Pengaturan Kurir Lokal</h1>
                    <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">Atur batas jarak layanan, jarak gratis ongkir, dan tarif per kilometer.</p>
                </div>

                <div class="lb-glass-card rounded-xl border p-5 md:p-6">
                    <form action="" method="POST" class="space-y-5">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                            <div>
                                <label for="max_distance_local" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">
                                    Batas Jarak Maksimal
                                </label>
                                <div class="relative">
                                    <input id="max_distance_local" type="number" step="0.1" min="0" name="max_distance_local"
                                        value="<?php echo htmlspecialchars((string) $settings['max_distance_local']); ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/60 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary pr-12 tabular-nums">
                                    <span class="absolute inset-y-0 right-0 flex items-center pr-3 pointer-events-none text-slate-400 text-xs font-medium">KM</span>
                                </div>
                                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">Kurir lokal muncul jika jarak pembeli di bawah angka ini.</p>
                            </div>

                            <div>
                                <label for="free_distance_local" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">
                                    Gratis Ongkir Di Bawah
                                </label>
                                <div class="relative">
                                    <input id="free_distance_local" type="number" step="0.1" min="0" name="free_distance_local"
                                        value="<?php echo htmlspecialchars((string) ($settings['free_distance_local'] ?? 1.0)); ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/60 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary pr-12 tabular-nums">
                                    <span class="absolute inset-y-0 right-0 flex items-center pr-3 pointer-events-none text-slate-400 text-xs font-medium">KM</span>
                                </div>
                                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">Contoh: isi 1 untuk gratis jika jarak &lt; 1 KM.</p>
                            </div>

                            <div>
                                <label for="price_per_km_local" class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">
                                    Tarif per Kilometer
                                </label>
                                <div class="relative">
                                    <span class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none text-slate-400 text-xs font-medium">Rp</span>
                                    <input id="price_per_km_local" type="number" min="0" name="price_per_km_local"
                                        value="<?php echo htmlspecialchars((string) $settings['price_per_km_local']); ?>"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800/60 dark:border-slate-700 text-slate-900 dark:text-white focus:ring-primary focus:border-primary pl-9 tabular-nums">
                                </div>
                                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">Dihitung otomatis per kelipatan 500 m.</p>
                            </div>
                        </div>

                        <div class="rounded-xl bg-blue-50/70 dark:bg-blue-950/25 border border-blue-200/70 dark:border-blue-900/50 p-4 grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <p class="text-xs font-medium text-blue-700 dark:text-blue-300">Simulasi Gratis</p>
                                <p class="mt-1 text-sm text-slate-700 dark:text-slate-200 tabular-nums">
                                    Jarak <span id="sim-free-dist" class="font-semibold"><?php echo max(0, (float) ($settings['free_distance_local'] ?? 1.0) - 0.1); ?> KM</span>
                                    &rarr; <span class="font-semibold text-emerald-600 dark:text-emerald-400">GRATIS</span>
                                </p>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-blue-700 dark:text-blue-300">Simulasi Berbayar (2,5 KM)</p>
                                <p class="mt-1 text-sm text-slate-700 dark:text-slate-200 tabular-nums">
                                    Ongkir: <span id="sim-paid-cost" class="font-semibold text-slate-900 dark:text-white">Rp <?php
                                        $sim_dist = 2.5;
                                        $sim_price = (float) $settings['price_per_km_local'];
                                        $sim_half = $sim_price / 2;
                                        $sim_steps = floor($sim_dist / 0.5);
                                        echo number_format(max($sim_price, $sim_steps * $sim_half), 0, ',', '.');
                                    ?></span>
                                </p>
                            </div>
                        </div>

                        <div class="flex justify-end pt-1">
                            <button type="submit" name="save_settings"
                                class="inline-flex items-center justify-center gap-1.5 bg-primary hover:bg-blue-700 text-white font-medium py-2 px-4 rounded-lg text-sm transition-colors">
                                <span class="material-icons-round text-base" aria-hidden="true">save</span>
                                <span>Simpan Pengaturan</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </div>
    </main>
    <script>
        (function () {
            const freeEl = document.getElementById('free_distance_local');
            const priceEl = document.getElementById('price_per_km_local');
            const simFree = document.getElementById('sim-free-dist');
            const simPaid = document.getElementById('sim-paid-cost');
            function updateSim() {
                const freeDist = Math.max(0, (parseFloat(freeEl.value) || 0) - 0.1);
                const price = Math.max(0, parseFloat(priceEl.value) || 0);
                const paid = Math.max(price, Math.floor(2.5 / 0.5) * (price / 2));
                if (simFree) simFree.textContent = freeDist.toFixed(1).replace(/\.0$/, '') + ' KM';
                if (simPaid) simPaid.textContent = 'Rp ' + Math.round(paid).toLocaleString('id-ID');
            }
            if (freeEl && priceEl) {
                freeEl.addEventListener('input', updateSim);
                priceEl.addEventListener('input', updateSim);
            }
        })();
    </script>
</body>

</html>
