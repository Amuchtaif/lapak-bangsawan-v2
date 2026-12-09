<?php
// Kode pendek otomatis untuk produk/paket: <prefix> + yymmdd + 3 digit urutan (maks. 10 karakter,
// kolom products.short_code varchar(10)). Urutan = nomor terbesar kode berawalan sama hari ini + 1.
// Kode yang sudah ada tidak diubah; kode yang bentrok dilewati.

function generate_short_code(mysqli $conn, string $prefix): string
{
    $base = $prefix . date('ymd');
    $like = $conn->real_escape_string($base) . '___';
    $max = 0;
    if ($res = $conn->query("SELECT short_code FROM products WHERE short_code LIKE '$like'")) {
        while ($r = $res->fetch_assoc()) {
            if (preg_match('/^' . preg_quote($base, '/') . '(\d{3})$/', $r['short_code'], $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
    }
    for ($seq = $max + 1; $seq <= 999; $seq++) {
        $code = $base . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        $esc = $conn->real_escape_string($code);
        $chk = $conn->query("SELECT 1 FROM products WHERE short_code = '$esc' LIMIT 1");
        if ($chk && $chk->num_rows === 0) {
            return $code;
        }
    }
    // Lebih dari 999 kode dalam sehari: pakai sufiks acak (tetap 10 karakter) dan cek bentrok.
    do {
        $code = $prefix . strtoupper(substr(bin2hex(random_bytes(5)), 0, 9));
        $esc = $conn->real_escape_string($code);
        $chk = $conn->query("SELECT 1 FROM products WHERE short_code = '$esc' LIMIT 1");
    } while ($chk && $chk->num_rows > 0);
    return $code;
}
