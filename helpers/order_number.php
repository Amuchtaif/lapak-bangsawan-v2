<?php
// helpers/order_number.php — nomor pesanan per tahun LB-YYYY-NNNNN (LAPAK-TB, TB-2).
// Atomik lewat tabel order_sequences (dibuat migrasi ORACLE). Panggil di DALAM transaksi yang sama
// dengan INSERT orders: bila transaksi di-rollback, nomor ikut batal (tidak ada lompatan nomor).
// CATATAN: jangan jalankan down() migrasi order_sequences di produksi; bila tabel hilang/di-restore,
// baris tahun baru di-seed dari nomor LB-YYYY-NNNNN tertinggi yang sudah ada (L-01).

if (!function_exists('next_order_number')) {
    /**
     * @param string|null $datetime Tanggal pesanan ('Y-m-d' / 'Y-m-d H:i:s'); null = sekarang. Menentukan tahun urutan.
     * @return string Contoh: LB-2027-00001
     */
    function next_order_number(mysqli $conn, ?string $datetime = null): string
    {
        $year = (int) date('Y');
        if ($datetime !== null && preg_match('/^(\d{4})-\d{2}-\d{2}/', trim($datetime), $m)) {
            $year = (int) $m[1];
        }

        // Seed: nomor tertinggi yang sudah dipakai untuk tahun ini (0 bila belum ada). Dipakai saat baris tahun
        // dibuat, dan juga bila baris tertinggal dari data (GREATEST) — mis. setelah restore. Kenaikan tetap
        // atomik karena baris order_sequences terkunci oleh INSERT ... ON DUPLICATE KEY UPDATE.
        $like = sprintf('LB-%04d-%%', $year);
        $stmt = $conn->prepare(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(order_number, 9) AS UNSIGNED)), 0) AS mx
               FROM orders
              WHERE order_number LIKE ? AND order_number REGEXP '^LB-[0-9]{4}-[0-9]+$'"
        );
        $stmt->bind_param('s', $like);
        $stmt->execute();
        $seed = (int) $stmt->get_result()->fetch_assoc()['mx'];
        $stmt->close();

        $first = $seed + 1;
        $stmt = $conn->prepare(
            'INSERT INTO order_sequences (year, last_no) VALUES (?, LAST_INSERT_ID(?))
             ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(GREATEST(last_no, ?) + 1)'
        );
        $stmt->bind_param('iii', $year, $first, $seed);
        $stmt->execute();
        $stmt->close();

        $no = (int) $conn->query('SELECT LAST_INSERT_ID() AS n')->fetch_assoc()['n'];
        if ($no < 1) {
            throw new RuntimeException('Gagal membuat nomor pesanan.');
        }
        return sprintf('LB-%04d-%05d', $year, $no);
    }
}
