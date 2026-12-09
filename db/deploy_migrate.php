<?php
/**
 * Runner migrasi untuk deploy (CLI saja). Hosting mematikan exec/passthru/proc_open,
 * jadi Phinx dipanggil langsung lewat API PHP; backup DB (mysqldump) dilakukan oleh shell.
 *
 *   php db/deploy_migrate.php --status               status migrasi Phinx (read-only)
 *   php db/deploy_migrate.php --check-baseline       exit 0 bila tabel phinxlog ada, 3 bila belum
 *   php db/deploy_migrate.php --write-cnf            tulis file opsi mysqldump (0600) ke ~/deploy-backups,
 *                                                    cetak "<path> <nama_db>"; shell wajib menghapusnya
 *   php db/deploy_migrate.php --migrate              phinx migrate -e production (berhenti bila baseline belum ada)
 *   php db/deploy_migrate.php --baseline VERSION     tandai migrasi s/d VERSION sebagai selesai tanpa DDL (--fake)
 */

use Phinx\Console\PhinxApplication;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$mode = $args[0] ?? '--status';
$modes = ['--status', '--check-baseline', '--write-cnf', '--migrate', '--baseline'];
if (!in_array($mode, $modes, true)) {
    fwrite(STDERR, "Mode tidak dikenal: $mode\n");
    exit(2);
}

// config/database.php milik server: menyediakan $host, $user, $pass, $db_name (dan membuka $conn).
ob_start();
require $root . '/config/database.php';
ob_end_clean();
foreach (['host', 'user', 'pass', 'db_name'] as $v) {
    if (!isset($$v)) {
        fwrite(STDERR, "config/database.php tidak mendefinisikan \$$v\n");
        exit(2);
    }
}

function hasPhinxLog(string $host, string $user, string $pass, string $db): bool
{
    $c = @new mysqli($host, $user, $pass, $db);
    if ($c->connect_error) {
        fwrite(STDERR, "Koneksi DB gagal\n");
        exit(2);
    }
    $r = $c->query("SHOW TABLES LIKE 'phinxlog'");
    $ok = $r && $r->num_rows > 0;
    $c->close();
    return $ok;
}

function phinx(string $root, array $input): int
{
    require_once $root . '/vendor/autoload.php';
    $app = new PhinxApplication();
    $app->setAutoExit(false);
    $input = array_merge($input, [
        '--configuration' => $root . '/phinx.php',
        '--environment' => 'production',
        '--no-interaction' => true,
    ]);
    return $app->run(new ArrayInput($input), new ConsoleOutput());
}

switch ($mode) {
    case '--status':
        exit(phinx($root, ['command' => 'status']) === 0 ? 0 : 0); // status non-0 bila ada migrasi down; bukan error

    case '--check-baseline':
        exit(hasPhinxLog($host, $user, $pass, $db_name) ? 0 : 3);

    case '--write-cnf':
        $home = getenv('HOME') ?: dirname($root);
        $dir = $home . '/deploy-backups';
        umask(077);
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            fwrite(STDERR, "Tidak bisa membuat $dir\n");
            exit(2);
        }
        $cnf = $dir . '/.dump-' . bin2hex(random_bytes(6)) . '.cnf';
        $q = static fn(string $s): string => '"' . addcslashes($s, "\"\\") . '"';
        file_put_contents($cnf, "[client]\nhost=" . $q($host) . "\nuser=" . $q($user) . "\npassword=" . $q($pass) . "\n");
        chmod($cnf, 0600);
        if (!preg_match('/^[A-Za-z0-9_]+$/', $db_name)) {
            @unlink($cnf);
            fwrite(STDERR, "Nama database tidak aman untuk shell\n");
            exit(2);
        }
        echo $cnf . ' ' . $db_name . "\n";
        exit(0);

    case '--migrate':
        if (!hasPhinxLog($host, $user, $pass, $db_name)) {
            fwrite(STDERR, "Baseline belum ada (tabel phinxlog tidak ditemukan). Migrasi dibatalkan tanpa DDL.\n");
            exit(3);
        }
        exit(phinx($root, ['command' => 'migrate']));

    case '--baseline':
        // Wajib dengan target (versi terakhir yang skemanya SUDAH ada), agar migrasi baru tidak ikut di-fake.
        $target = $args[1] ?? '';
        if (!preg_match('/^\d{14}$/', $target)) {
            fwrite(STDERR, "Pakai: php db/deploy_migrate.php --baseline YYYYMMDDHHMMSS (versi terakhir yang skemanya sudah ada)\n");
            exit(2);
        }
        exit(phinx($root, ['command' => 'migrate', '--fake' => true, '--target' => $target]));
}
