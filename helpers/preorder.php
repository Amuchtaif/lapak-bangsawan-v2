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

// ---------------------------------------------------------------------------------------------
// PODO-07: input Pre-Order manual oleh admin (pesanan WhatsApp/telepon). Dipanggil admin/do_api/create_order.php.
// ---------------------------------------------------------------------------------------------
if (!class_exists('PreorderAdminException')) {
    class PreorderAdminException extends Exception
    {
        public string $errorCode;

        public function __construct(string $message, string $errorCode)
        {
            parent::__construct($message);
            $this->errorCode = $errorCode;
        }
    }
}

if (!function_exists('preorder_admin_dates')) {
    /** Tanggal kirim untuk admin: hari ini .. hari ini + PREORDER_MAX_DAYS (tanpa cut-off). Item: date,label,weekday. */
    function preorder_admin_dates(?DateTimeImmutable $now = null): array
    {
        $now = $now ?? preorder_now();
        $today = $now->setTime(0, 0);
        $full = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
        $short = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];
        $mon = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
        $out = [];
        for ($i = 0; $i <= PREORDER_MAX_DAYS; $i++) {
            $d = $today->modify("+$i day");
            $n = (int) $d->format('N');
            $label = $i === 0 ? 'Hari ini' : ($i === 1 ? 'Besok' : ($i === 2 ? 'Lusa' : $short[$n] . ' ' . (int) $d->format('j') . ' ' . $mon[(int) $d->format('n')]));
            $out[] = ['date' => $d->format('Y-m-d'), 'label' => $label, 'weekday' => $full[$n]];
        }
        return $out;
    }

    /**
     * Buat pesanan pre-order manual. $input: customer_id | customer{name,phone,address}, items[{product_id,qty}],
     * delivery_date, payment_method (cod|transfer), shipping_cost, notes, idempotency_key.
     * @return array ['ok'=>true,'order_id','order_number','duplicate'=>bool]; melempar PreorderAdminException(code).
     */
    function preorder_create_admin_order(mysqli $conn, array $input, int $user_id): array
    {
        // --- validasi non-DB
        $pay = strtolower(trim((string) ($input['payment_method'] ?? '')));
        if (!in_array($pay, ['cod', 'transfer'], true)) {
            throw new PreorderAdminException('Metode pembayaran harus cod atau transfer.', 'invalid_payment');
        }
        $ship = $input['shipping_cost'] ?? 0;
        $ship = is_string($ship) ? str_replace(',', '.', trim($ship)) : $ship;
        if ($ship === '' || $ship === null) {
            $ship = 0;
        }
        if (!is_numeric($ship) || (float) $ship < 0 || (float) $ship > 99999999) {
            throw new PreorderAdminException('Ongkir harus angka 0 atau lebih.', 'invalid_shipping');
        }
        $ship = round((float) $ship, 0); // F-03: ongkir rupiah bulat
        $str = static function ($v): string { return is_scalar($v) ? trim((string) $v) : ''; }; // L-02: array/objek tidak jadi "Array"
        $notes = mb_substr($str($input['notes'] ?? ''), 0, 1000);
        $key = $str($input['idempotency_key'] ?? '');
        if ($key !== '' && !preg_match('/^[A-Za-z0-9_\-]{8,60}$/', $key)) {
            throw new PreorderAdminException('idempotency_key tidak valid (8-60 karakter huruf/angka/_/-).', 'invalid_key');
        }
        // L-04: ruang nama terpisah dari order_token checkout publik
        $token = $key !== '' ? 'adm-' . $key : null;

        // tanggal kirim: hari ini..H+7, tanpa cut-off
        $ds = trim((string) ($input['delivery_date'] ?? ''));
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ds, new DateTimeZone('Asia/Jakarta'));
        $dates = array_column(preorder_admin_dates(), 'date');
        if (!$dt || $dt->format('Y-m-d') !== $ds || !in_array($ds, $dates, true)) {
            throw new PreorderAdminException('Tanggal kirim harus antara hari ini sampai ' . end($dates) . '.', 'delivery_date_invalid');
        }

        // item mentah
        $raw_items = $input['items'] ?? null;
        if (!is_array($raw_items) || !$raw_items) {
            throw new PreorderAdminException('Tambahkan minimal satu produk.', 'invalid_item');
        }

        // pelanggan
        $cid_raw = $input['customer_id'] ?? 0;
        $cust_id = (is_int($cid_raw) || (is_string($cid_raw) && preg_match('/^\d{1,10}$/', $cid_raw))) ? (int) $cid_raw : 0; // L-01
        $name = $phone = $address = '';
        if ($cust_id > 0) {
            $st = $conn->prepare("SELECT id, name, phone, address FROM customers WHERE id = ? LIMIT 1");
            $st->bind_param('i', $cust_id);
            $st->execute();
            $c = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$c) {
                throw new PreorderAdminException('Pelanggan tidak ditemukan.', 'customer_required');
            }
            $name = trim($c['name']);
            $phone = function_exists('format_phone') ? format_phone($c['phone']) : $c['phone'];
            $address = trim($c['address']);
        } else {
            $cu = $input['customer'] ?? null;
            if (!is_array($cu)) {
                throw new PreorderAdminException('Pilih pelanggan atau isi data pelanggan baru.', 'customer_required');
            }
            $name = $str($cu['name'] ?? '');
            $address = $str($cu['address'] ?? '');
            $phone = function_exists('format_phone') ? format_phone($str($cu['phone'] ?? '')) : $str($cu['phone'] ?? '');
            if ($name === '' || $address === '' || $phone === '') {
                throw new PreorderAdminException('Nama, nomor WhatsApp, dan alamat pelanggan wajib diisi.', 'customer_required');
            }
        }
        if (!preg_match('/^(08|628|8)\d{7,12}$/', (string) $phone)) {
            throw new PreorderAdminException('Format nomor WhatsApp tidak valid (contoh: 08123456789).', 'invalid_phone');
        }
        $name = mb_substr($name, 0, 100);
        if (mb_strlen($address) > 1000) { // L-05
            throw new PreorderAdminException('Alamat terlalu panjang (maks. 1000 karakter).', 'customer_required');
        }

        // idempotensi (sebelum membuat apa pun). M-01: kunci sama dengan isi berbeda → ditolak, bukan diam-diam memakai pesanan lama.
        if ($token !== null) {
            $st = $conn->prepare("SELECT id, order_number, customer_phone, delivery_date FROM orders WHERE order_token = ? LIMIT 1");
            $st->bind_param('s', $token);
            $st->execute();
            $ex = $st->get_result()->fetch_assoc();
            $st->close();
            if ($ex) {
                if ((string) $ex['customer_phone'] !== (string) $phone || (string) $ex['delivery_date'] !== $ds) {
                    throw new PreorderAdminException('Form ini sudah pernah disimpan sebagai ' . $ex['order_number'] . '. Muat ulang halaman untuk membuat pesanan baru.', 'idempotency_conflict');
                }
                return ['ok' => true, 'order_id' => (int) $ex['id'], 'order_number' => $ex['order_number'], 'duplicate' => true, 'delivery_date' => $ds];
            }
        }

        $tx = false;
        try {
            $conn->begin_transaction();
            $tx = true;

            // item: gabungkan produk sama, kunci berurutan id
            $qtys = [];
            foreach ($raw_items as $ri) {
                $pid = is_array($ri) && isset($ri['product_id']) && preg_match('/^\d{1,10}$/', (string) $ri['product_id']) ? (int) $ri['product_id'] : 0;
                $q = is_array($ri) ? ($ri['qty'] ?? null) : null;
                $q = is_string($q) ? str_replace(',', '.', trim($q)) : $q;
                if ($pid <= 0 || !is_numeric($q) || (float) $q <= 0 || (float) $q > 999.99) {
                    throw new PreorderAdminException('Item tidak valid: produk dan jumlah (> 0, maks 999,99) wajib diisi.', 'invalid_item');
                }
                $qtys[$pid] = ($qtys[$pid] ?? 0.0) + round((float) $q, 2);
            }
            ksort($qtys);

            $verified = [];
            $has_po = false;
            foreach ($qtys as $pid => $qty) {
                $st = $conn->prepare("SELECT id, name, price, buy_price, stock, category_id, unit, is_package, status FROM products WHERE id = ? FOR UPDATE");
                $st->bind_param('i', $pid);
                $st->execute();
                $p = $st->get_result()->fetch_assoc();
                $st->close();
                if (!$p || ($p['status'] ?? 'active') !== 'active') {
                    throw new PreorderAdminException("Produk #$pid tidak ditemukan atau nonaktif.", 'invalid_item');
                }
                if ((int) $p['is_package']) {
                    throw new PreorderAdminException('Produk paket belum didukung di input manual: ' . trim($p['name']) . '.', 'invalid_item');
                }
                $unit = strtolower(trim((string) $p['unit'])) ?: 'kg';
                if ($unit !== 'kg' && abs($qty - round($qty)) > 1e-9) {
                    throw new PreorderAdminException(trim($p['name']) . ' dihitung per ' . $unit . ': isi jumlah bulat.', 'invalid_item');
                }
                $poultry = preorder_is_poultry_category($p['category_id']);
                if ($poultry) {
                    $has_po = true;
                } elseif ((float) $p['stock'] + 1e-9 < $qty) {
                    throw new PreorderAdminException('Stok tidak mencukupi untuk ' . trim($p['name']) . '. Sisa stok: ' . (float) $p['stock'], 'insufficient_stock');
                }
                $cat = 'Uncategorized';
                if ($p['category_id']) {
                    $cq = $conn->prepare("SELECT name FROM categories WHERE id = ?");
                    $cq->bind_param('i', $p['category_id']);
                    $cq->execute();
                    $cr = $cq->get_result()->fetch_assoc();
                    $cq->close();
                    $cat = $cr['name'] ?? $cat;
                }
                $verified[] = ['product_id' => $pid, 'name' => $p['name'], 'price' => (float) $p['price'], 'buy_price' => (float) $p['buy_price'],
                    'weight' => $qty, 'stock' => (float) $p['stock'], 'category' => $cat, 'unit' => $p['unit'] ?: 'kg', 'is_package' => false, 'is_poultry' => $poultry];
            }
            if (!$has_po) {
                throw new PreorderAdminException('Pesanan pre-order wajib berisi minimal satu produk ayam.', 'no_preorder_item');
            }

            $calc = calculateCartTotal($verified);
            $grand = round($calc['total'] + $ship, 2);
            if ($grand > 99999999.99) {
                throw new PreorderAdminException('Total pesanan melebihi batas.', 'invalid_item');
            }
            $grams = (int) getCartTotalWeight($verified);

            // pelanggan baru / lama (berdasar nomor)
            if ($cust_id <= 0) {
                $st = $conn->prepare("SELECT id FROM customers WHERE phone = ? LIMIT 1");
                $st->bind_param('s', $phone);
                $st->execute();
                $c = $st->get_result()->fetch_assoc();
                $st->close();
                if ($c) {
                    $cust_id = (int) $c['id'];
                } else {
                    $email = '';
                    $st = $conn->prepare("INSERT INTO customers (name, email, phone, address) VALUES (?, ?, ?, ?)");
                    $st->bind_param('ssss', $name, $email, $phone, $address);
                    $st->execute();
                    $cust_id = (int) $conn->insert_id;
                    $st->close();
                }
            }

            $created_at = date('Y-m-d H:i:s');
            $order_number = next_order_number($conn, $created_at);
            $status = 'pending';
            $channel = 'manual';
            $courier = 'local';
            $ctype = 'internal';
            $st = $conn->prepare("INSERT INTO orders (order_number, customer_id, customer_name, customer_phone, customer_address, total_amount, shipping_cost, status, payment_method, order_token, order_notes, courier_company, courier_type, weight_total, created_at, channel, created_by_user_id, is_preorder, delivery_date)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)");
            $st->bind_param('sisssddssssssissis', $order_number, $cust_id, $name, $phone, $address, $grand, $ship, $status, $pay, $token, $notes, $courier, $ctype, $grams, $created_at, $channel, $user_id, $ds);
            $st->execute();
            $order_id = (int) $conn->insert_id;
            $st->close();

            foreach ($verified as $it) {
                $sub = round($it['price'] * $it['weight'], 2);
                $rw = $it['is_poultry'] ? 1 : 0;
                if (!$it['is_poultry']) {
                    $ns = round($it['stock'] - $it['weight'], 2);
                    $u = $conn->prepare("UPDATE products SET stock = ? WHERE id = ?");
                    $u->bind_param('di', $ns, $it['product_id']);
                    $u->execute();
                    $u->close();
                }
                $ins = $conn->prepare("INSERT INTO order_items (order_id, product_id, product_name, weight, price_per_kg, buy_price, subtotal, requires_weighing) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $ins->bind_param('iisddddi', $order_id, $it['product_id'], $it['name'], $it['weight'], $it['price'], $it['buy_price'], $sub, $rw);
                $ins->execute();
                $ins->close();
            }
            $conn->commit();
            $tx = false;
        } catch (Throwable $e) {
            if ($tx) {
                try {
                    $conn->rollback();
                } catch (Throwable $e2) {
                    error_log('preorder_create_admin_order rollback: ' . $e2->getMessage());
                }
            }
            if ($e instanceof PreorderAdminException) {
                throw $e;
            }
            // balapan idempotensi: token unik sudah dipakai request lain
            if ($token !== null && $e instanceof mysqli_sql_exception && (int) $e->getCode() === 1062) {
                $st = $conn->prepare("SELECT id, order_number FROM orders WHERE order_token = ? LIMIT 1");
                $st->bind_param('s', $token);
                $st->execute();
                $ex = $st->get_result()->fetch_assoc();
                $st->close();
                if ($ex) {
                    return ['ok' => true, 'order_id' => (int) $ex['id'], 'order_number' => $ex['order_number'], 'duplicate' => true];
                }
            }
            error_log('preorder_create_admin_order: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
            throw new PreorderAdminException('Terjadi kesalahan server. Tidak ada perubahan yang disimpan.', 'server_error');
        }

        if (function_exists('log_activity')) {
            log_activity('CREATE_MANUAL_PREORDER', "Input PO manual $order_number ($name), kirim $ds, $pay, " . count($verified) . ' item');
        }
        return ['ok' => true, 'order_id' => $order_id, 'order_number' => $order_number, 'duplicate' => false];
    }
}
