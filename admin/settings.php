<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";

$userId = $_SESSION['user_id'];
$success_msg = '';
$error_msg = '';

// Fetch current user data
$query = "SELECT * FROM users WHERE id = $userId";
$user = $conn->query($query)->fetch_assoc();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && !csrf_valid(csrf_request_token())) {
    // CSRF: tolak tanpa memproses data.
    $error_msg = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
} elseif ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $full_name = mysqli_real_escape_string($conn, $_POST['full_name']);
    $username = mysqli_real_escape_string($conn, $_POST['username']);

    // Update Profile Info
    $sql = "UPDATE users SET full_name='$full_name', username='$username' WHERE id=$userId";

    // Password Change Logic
    if (!empty($_POST['new_password'])) {
        $new_password = $_POST['new_password'];
        $confirm_password = $_POST['confirm_password'];

        if ($new_password === $confirm_password) {
            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
            $sql = "UPDATE users SET full_name='$full_name', username='$username', password='$hashed_password' WHERE id=$userId";
        } else {
            $error_msg = "Password baru dan konfirmasi tidak cocok.";
        }
    }

    if (empty($error_msg)) {
        if ($conn->query($sql)) {
            // Save Price Reminder Settings (Section 11.4)
            if (isset($_POST['price_reminder_start_time'])) {
                $st_time = mysqli_real_escape_string($conn, $_POST['price_reminder_start_time']);
                $conn->query("INSERT INTO site_settings (setting_key, setting_value) VALUES ('price_reminder_start_time', '$st_time') ON DUPLICATE KEY UPDATE setting_value = '$st_time'");
            }
            if (isset($_POST['price_reminder_warning_time'])) {
                $warn_time = mysqli_real_escape_string($conn, $_POST['price_reminder_warning_time']);
                $conn->query("INSERT INTO site_settings (setting_key, setting_value) VALUES ('price_reminder_warning_time', '$warn_time') ON DUPLICATE KEY UPDATE setting_value = '$warn_time'");
            }
            if (isset($_POST['price_reminder_urgent_time'])) {
                $urg_time = mysqli_real_escape_string($conn, $_POST['price_reminder_urgent_time']);
                $conn->query("INSERT INTO site_settings (setting_key, setting_value) VALUES ('price_reminder_urgent_time', '$urg_time') ON DUPLICATE KEY UPDATE setting_value = '$urg_time'");
            }

            $success_msg = "Pengaturan berhasil disimpan.";
            // Refresh user data
            $user['full_name'] = $full_name;
            $user['username'] = $username;
            // Update session if username changed
            $_SESSION['username'] = $username;
        } else {
            $error_msg = "Gagal menyimpan perubahan: " . $conn->error;
        }
    }
}
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Pengaturan - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap"
        rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <script>
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#0d59f2",
                        "surface-light": "#ffffff",
                        "surface-dark": "#1e293b",
                        "background-light": "#f5f6f8",
                        "background-dark": "#101622",
                    },
                    fontFamily: { "display": ["Inter", "sans-serif"] },
                },
            },
        }
    </script>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display antialiased flex h-screen overflow-hidden">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>

    <main class="flex-1 flex flex-col h-full relative overflow-hidden">
        <?php $page_title = "Pengaturan";
        include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 overflow-auto p-6">
            <div class="w-full max-w-full mx-auto">
                <?php if ($success_msg): ?>
                    <div
                        class="bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-700 rounded-lg p-4 mb-6 flex items-start gap-3 shadow-sm auto-close-alert transition-opacity duration-500">
                        <span class="material-icons-round text-green-500">check_circle</span>
                        <div>
                            <h3 class="font-medium text-slate-900 dark:text-white">Berhasil</h3>
                            <p class="text-sm text-slate-500 dark:text-slate-400"><?php echo $success_msg; ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($error_msg): ?>
                    <div
                        class="bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-700 rounded-lg p-4 mb-6 flex items-start gap-3 shadow-sm auto-close-alert transition-opacity duration-500">
                        <span class="material-icons-round text-red-500">error</span>
                        <div>
                            <h3 class="font-medium text-slate-900 dark:text-white">Gagal</h3>
                            <p class="text-sm text-slate-500 dark:text-slate-400"><?php echo $error_msg; ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <div
                    class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm p-6 md:p-8">
                    <h2 class="text-lg font-bold text-slate-900 dark:text-white mb-6">Profil Admin</h2>

                    <form action="" method="POST" class="space-y-6">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div>
                                <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Nama
                                    Lengkap</label>
                                <input type="text" name="full_name"
                                    value="<?php echo htmlspecialchars($user['full_name'] ?? ''); ?>"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                            </div>
                            <div>
                                <label
                                    class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Username</label>
                                <input type="text" name="username"
                                    value="<?php echo htmlspecialchars($user['username']); ?>"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                            </div>
                        </div>

                        <div class="pt-6 border-t border-slate-200 dark:border-slate-800">
                            <h3 class="text-base font-bold text-slate-900 dark:text-white mb-4">Ganti Password</h3>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <label
                                        class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Password
                                        Baru</label>
                                    <input type="password" name="new_password" placeholder="Kosongkan jika tidak diubah"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                                </div>
                                <div>
                                    <label
                                        class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Konfirmasi
                                        Password</label>
                                    <input type="password" name="confirm_password" placeholder="Ulangi password baru"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                                </div>
                            </div>
                        </div>

                        <!-- SECTION 11.4: PENGATURAN PENGINGAT UPDATE HARGA -->
                        <div class="pt-6 border-t border-slate-200 dark:border-slate-800">
                            <div class="flex items-center gap-2 mb-1">
                                <span class="material-icons-round text-primary text-xl">schedule</span>
                                <h3 class="text-base font-bold text-slate-900 dark:text-white">Pengaturan Pengingat Update Harga</h3>
                            </div>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mb-5">Atur jadwal dan ambang batas waktu status reminder update harga harian pada dashboard admin.</p>
                            
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                                        Jam Mulai Reminder
                                    </label>
                                    <input type="time" name="price_reminder_start_time" 
                                        value="<?php echo htmlspecialchars(get_setting('price_reminder_start_time', '06:00')); ?>" 
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                                    <span class="text-[11px] text-slate-400 mt-1.5 block">Mulai muncul status <em>Perlu Update</em> (default: 06:00)</span>
                                </div>

                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                                        Jam Status Peringatan
                                    </label>
                                    <input type="time" name="price_reminder_warning_time" 
                                        value="<?php echo htmlspecialchars(get_setting('price_reminder_warning_time', '08:00')); ?>" 
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                                    <span class="text-[11px] text-amber-500 mt-1.5 block">Status berubah menjadi <em>Peringatan</em> (default: 08:00)</span>
                                </div>

                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                                        Jam Status Mendesak
                                    </label>
                                    <input type="time" name="price_reminder_urgent_time" 
                                        value="<?php echo htmlspecialchars(get_setting('price_reminder_urgent_time', '10:00')); ?>" 
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                                    <span class="text-[11px] text-red-500 mt-1.5 block">Status berubah menjadi <em>Mendesak</em> (default: 10:00)</span>
                                </div>
                            </div>
                        </div>

                        <div class="flex justify-end pt-4">
                            <button type="submit"
                                class="bg-primary hover:bg-blue-700 text-white font-bold py-2.5 px-6 rounded-lg transition-colors shadow-lg shadow-blue-500/20">
                                Simpan Perubahan
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </div>
    </main>
</body>

</html>