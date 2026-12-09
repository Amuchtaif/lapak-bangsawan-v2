<?php
/**
 * Runner migrasi untuk deploy (CLI saja).
 *
 *   php db/deploy_migrate.php --status          status migrasi Phinx (read-only)
 *   php db/deploy_migrate.php --backup          backup DB (mysqldump) lalu phinx migrate
 *   php db/deploy_migrate.php --baseline        tandai migrasi yang skemanya SUDAH ada sebagai selesai
 *                                               (phinx migrate --fake), tanpa DDL. Jalankan sekali, manual.
 *
 * Fail-safe: bila tabel phinxlog belum ada (baseline belum dibuat), --backup berhenti dengan kode 3
 * tanpa menjalankan DDL apa pun.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$mode = $args[0] ?? '--status';
if (!in_array($mode, ['--status', '--backup', '--baseline'], true)) {
    fwrite(STDERR, "Mode tidak dikenal: $mode\n");
    exit(2);
}

// config/database.php milik server: menyediakan $host, $user, $pass, $db_name (dan membuka $conn).
require $root . '/config/database.php';
foreach (['host', 'user', 'pass', 'db_name'] as $v) {
    if (!isset($$v)) {
        fwrite(STDERR, "config/database.php tidak mendefinisikan \$$v\n");
        exit(2);
    }
}

$php = escapeshellarg(PHP_BINARY ?: 'php');
$phinx = $php . ' ' . escapeshellarg($root . '/vendor/bin/phinx');
$cfg = ' -c ' . escapeshellarg($root . '/phinx.php') . ' -e production';

function run(string $cmd): int
{
    passthru($cmd, $code);
    return (int) $code;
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

if ($mode === '--status') {
    exit(run($phinx . ' status' . $cfg . ' --no-interaction'));
}

if ($mode === '--baseline') {
    // --fake: catat migrasi sebagai selesai tanpa menjalankan up(). Hanya untuk skema yang sudah ada.
    // Wajib dengan target (versi terakhir yang skemanya SUDAH ada), agar migrasi baru tidak ikut di-fake.
    $target = $args[1] ?? '';
    if (!preg_match('/^\d{14}$/', $target)) {
        fwrite(STDERR, "Pakai: php db/deploy_migrate.php --baseline YYYYMMDDHHMMSS (versi terakhir yang skemanya sudah ada)\n");
        exit(2);
    }
    exit(run($phinx . ' migrate' . $cfg . ' --fake -t ' . $target . ' --no-interaction'));
}

// --backup
if (!hasPhinxLog($host, $user, $pass, $db_name)) {
    fwrite(STDERR, "Baseline belum ada (tabel phinxlog tidak ditemukan). Migrasi dibatalkan tanpa DDL.\n");
    exit(3);
}

$home = getenv('HOME') ?: dirname($root);
$dir = $home . '/deploy-backups';
umask(077);
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    fwrite(STDERR, "Tidak bisa membuat $dir\n");
    exit(2);
}

// Kredensial lewat file opsi sementara (bukan argumen command line yang terlihat di ps).
$cnf = tempnam($dir, 'my');
chmod($cnf, 0600);
file_put_contents($cnf, "[client]\nhost=\"" . addcslashes($host, "\"\\") . "\"\nuser=\"" . addcslashes($user, "\"\\") . "\"\npassword=\"" . addcslashes($pass, "\"\\") . "\"\n");
$file = $dir . '/db-' . gmdate('Ymd-His') . '.sql.gz';
$dump = 'mysqldump --defaults-extra-file=' . escapeshellarg($cnf)
    . ' --single-transaction --routines --no-tablespaces ' . escapeshellarg($db_name)
    . ' | gzip > ' . escapeshellarg($file) . '; exit ${PIPESTATUS[0]}';
$code = run('bash -c ' . escapeshellarg('set -o pipefail; ' . $dump));
@unlink($cnf);
if ($code !== 0 || !is_file($file) || filesize($file) < 100) {
    @unlink($file);
    fwrite(STDERR, "Backup database gagal; migrasi dibatalkan.\n");
    exit(4);
}
chmod($file, 0600);
echo "Backup DB: ~/deploy-backups/" . basename($file) . "\n";

// Simpan 5 backup DB terakhir.
$all = glob($dir . '/db-*.sql.gz') ?: [];
rsort($all);
foreach (array_slice($all, 5) as $old) {
    @unlink($old);
}

exit(run($phinx . ' migrate' . $cfg . ' --no-interaction'));
