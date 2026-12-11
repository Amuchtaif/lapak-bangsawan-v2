<?php
// helpers/preorder.php — Pre-Order ayam: konstanta, tanggal kirim tersedia + validasi, deteksi item ayam (PODO-02).
// Kontrak: Shared/LAPAK_PO_DO_PLAN.md dan Shared/LAPAK_PO_DO_API.md. Zona waktu WIB (Asia/Jakarta, di-set config/init.php).

if (!defined('PREORDER_CATEGORY_IDS')) {
    define('PREORDER_CATEGORY_IDS', [1]);   // categories.id "Daging Ayam"
}
if (!defined('PREORDER_CUTOFF_HOUR')) {
    define('PREORDER_CUTOFF_HOUR', 17);     // order sebelum jam ini (WIB) → kirim paling cepat besok
}
if (!defined('PREORDER_MAX_DAYS')) {
    define('PREORDER_MAX_DAYS', 7);         // tanggal kirim maksimal hari ini + 7
}

if (!class_exists('PreorderDateException')) {
    /** Tanggal kirim ditolak; membawa kode galat untuk UI (delivery_date_required|invalid|out_of_range). */
    class PreorderDateException extends Exception
    {
        public string $errorCode;

        public function __construct(string $message, string $errorCode)
        {
            parent::__construct($message);
            $this->errorCode = $errorCode;
        }
    }
}

if (!function_exists('preorder_now')) {
    function preorder_now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    }

    /** Tanggal kirim paling awal (Y-m-d): besok bila sekarang < cut-off, lusa bila >= cut-off. */
    function preorder_earliest_date(?DateTimeImmutable $now = null): string
    {
        $now = $now ?? preorder_now();
        $days = ((int) $now->format('G')) >= PREORDER_CUTOFF_HOUR ? 2 : 1;
        return $now->setTime(0, 0)->modify("+$days day")->format('Y-m-d');
    }

    /** Tanggal kirim paling akhir (Y-m-d): hari ini + PREORDER_MAX_DAYS. */
    function preorder_latest_date(?DateTimeImmutable $now = null): string
    {
        $now = $now ?? preorder_now();
        return $now->setTime(0, 0)->modify('+' . PREORDER_MAX_DAYS . ' day')->format('Y-m-d');
    }

    /**
     * Daftar tanggal kirim tersedia. Tiap item: ['date' => 'Y-m-d', 'label' => 'Besok|Lusa|Sen 14 Des', 'weekday' => 'Senin'].
     */
    function preorder_available_dates(?DateTimeImmutable $now = null): array
    {
        $now = $now ?? preorder_now();
        $today = $now->setTime(0, 0);
        $first = new DateTimeImmutable(preorder_earliest_date($now), new DateTimeZone('Asia/Jakarta'));
        $last = new DateTimeImmutable(preorder_latest_date($now), new DateTimeZone('Asia/Jakarta'));
        $dayShort = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];
        $dayFull = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
        $mon = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];

        $out = [];
        for ($d = $first; $d <= $last; $d = $d->modify('+1 day')) {
            $diff = (int) $today->diff($d)->format('%a');
            $n = (int) $d->format('N');
            if ($diff === 1) {
                $label = 'Besok';
            } elseif ($diff === 2) {
                $label = 'Lusa';
            } else {
                $label = $dayShort[$n] . ' ' . (int) $d->format('j') . ' ' . $mon[(int) $d->format('n')];
            }
            $out[] = ['date' => $d->format('Y-m-d'), 'label' => $label, 'weekday' => $dayFull[$n]];
        }
        return $out;
    }

    /**
     * Validasi tanggal kirim dari klien. Mengembalikan ['ok' => bool, 'date' => ?string, 'message' => ?string].
     */
    function preorder_validate_delivery_date($raw, ?DateTimeImmutable $now = null): array
    {
        $now = $now ?? preorder_now();
        $s = is_string($raw) ? trim($raw) : '';
        if ($s === '') {
            return ['ok' => false, 'date' => null, 'code' => 'delivery_date_required', 'message' => 'Pesanan ayam adalah pre-order: pilih tanggal kirim terlebih dahulu.'];
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $s, new DateTimeZone('Asia/Jakarta'));
        if (!$dt || $dt->format('Y-m-d') !== $s) {
            return ['ok' => false, 'date' => null, 'code' => 'delivery_date_invalid', 'message' => 'Format tanggal kirim tidak valid.'];
        }
        $earliest = preorder_earliest_date($now);
        $latest = preorder_latest_date($now);
        if ($s < $earliest) {
            $cut = sprintf('%02d.00', PREORDER_CUTOFF_HOUR);
            return ['ok' => false, 'date' => null, 'code' => 'delivery_date_invalid',
                'message' => 'Tanggal kirim terlalu cepat. Order sebelum pukul ' . $cut . ' WIB dikirim paling cepat besok, setelah itu paling cepat lusa. Paling cepat: ' . $earliest . '.'];
        }
        if ($s > $latest) {
            return ['ok' => false, 'date' => null, 'code' => 'delivery_date_out_of_range', 'message' => 'Tanggal kirim maksimal ' . PREORDER_MAX_DAYS . ' hari dari sekarang (' . $latest . ').'];
        }
        return ['ok' => true, 'date' => $s, 'message' => null];
    }

    /**
     * Blok `delivery` untuk UI checkout (kontrak §8.1 dokumen desain): jam server, cut-off, dan H+1..H+max
     * lengkap dengan flag available/reason (UI tidak menghitung tanggal sendiri).
     */
    function preorder_delivery_block(?DateTimeImmutable $now = null): array
    {
        $now = $now ?? preorder_now();
        $today = $now->setTime(0, 0);
        $earliest = preorder_earliest_date($now);
        $passed = ((int) $now->format('G')) >= PREORDER_CUTOFF_HOUR;
        $dayShort = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];
        $mon = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
        $avail = [];
        foreach (preorder_available_dates($now) as $a) {
            $avail[$a['date']] = $a['label'];
        }
        $dates = [];
        for ($i = 1; $i <= PREORDER_MAX_DAYS; $i++) {
            $d = $today->modify("+$i day");
            $key = $d->format('Y-m-d');
            $isAvail = $key >= $earliest;
            $label = $avail[$key] ?? ($i === 1 ? 'Besok' : ($i === 2 ? 'Lusa' : $dayShort[(int) $d->format('N')] . ' ' . (int) $d->format('j') . ' ' . $mon[(int) $d->format('n')]));
            $dates[] = [
                'date' => $key,
                'weekday' => $dayShort[(int) $d->format('N')],
                'day' => (int) $d->format('j'),
                'month' => $mon[(int) $d->format('n')],
                'label' => $label,
                'available' => $isAvail,
                'reason' => $isAvail ? null : sprintf('Lewat batas order %02d.00 WIB', PREORDER_CUTOFF_HOUR),
            ];
        }
        return [
            'server_now' => $now->format('c'),
            'cutoff_label' => sprintf('%02d:00 WIB', PREORDER_CUTOFF_HOUR),
            'cutoff_passed' => $passed,
            'max_days' => PREORDER_MAX_DAYS,
            'dates' => $dates,
        ];
    }

    /** True bila kategori produk termasuk ayam (pre-order). */
    function preorder_is_poultry_category($category_id): bool
    {
        return $category_id !== null && in_array((int) $category_id, PREORDER_CATEGORY_IDS, true);
    }
}
