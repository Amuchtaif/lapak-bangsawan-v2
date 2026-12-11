<?php
// helpers/delivery_order.php — Delivery Order (DO / surat jalan) untuk Pre-Order ayam (PODO-02).
// Kontrak: Shared/LAPAK_PO_DO_API.md. Skema: db/migrations/20261211100000_preorder_delivery.php (ORACLE).
// Semua fungsi tulis memakai transaksi + SELECT ... FOR UPDATE biasa (tanpa FOR UPDATE OF; MariaDB 11.4 produksi).
// Hak akses/CSRF/kunci tahun dicek di endpoint (admin/do_api/*); fungsi ini tetap menolak pesanan terkunci (order_is_locked).

require_once __DIR__ . '/preorder.php';

if (!class_exists('DoException')) {
    /** Kesalahan yang pesannya aman ditampilkan ke admin. */
    class DoException extends RuntimeException
    {
        /** Kode galat untuk UI (mis. courier_required); null = galat umum. */
        public ?string $errorCode;

        public function __construct(string $message, ?string $errorCode = null)
        {
            parent::__construct($message);
            $this->errorCode = $errorCode;
        }
    }
}

if (!function_exists('next_do_number')) {
    /**
     * Nomor DO per tahun DO-YYYY-NNNNN (atomik lewat do_sequences). Panggil DI DALAM transaksi yang sama dengan INSERT delivery_orders.
     */
    function next_do_number(mysqli $conn, ?string $datetime = null): string
    {
        $year = (int) date('Y');
        if ($datetime !== null && preg_match('/^(\d{4})-\d{2}-\d{2}/', trim($datetime), $m)) {
            $year = (int) $m[1];
        }
        // Seed dari nomor DO tertinggi yang sudah ada (aman setelah restore), sama dengan pola next_order_number().
        $like = sprintf('DO-%04d-%%', $year);
        $stmt = $conn->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING(do_number, 9) AS UNSIGNED)), 0) AS mx FROM delivery_orders WHERE do_number LIKE ? AND do_number REGEXP '^DO-[0-9]{4}-[0-9]+$'");
        $stmt->bind_param('s', $like);
        $stmt->execute();
        $seed = (int) $stmt->get_result()->fetch_assoc()['mx'];
        $stmt->close();

        $first = $seed + 1;
        $stmt = $conn->prepare(
            'INSERT INTO do_sequences (year, last_no) VALUES (?, LAST_INSERT_ID(?))
             ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(GREATEST(last_no, ?) + 1)'
        );
        $stmt->bind_param('iii', $year, $first, $seed);
        $stmt->execute();
        $stmt->close();

        $no = (int) $conn->query('SELECT LAST_INSERT_ID() AS n')->fetch_assoc()['n'];
        if ($no < 1) {
            throw new RuntimeException('Gagal membuat nomor DO.');
        }
        return sprintf('DO-%04d-%05d', $year, $no);
    }

    /** Jalankan $fn di dalam transaksi (flag lokal, bukan inTransaction()). DoException → ['ok'=>false,'message']. */
    function do_tx(mysqli $conn, callable $fn): array
    {
        $tx = false;
        try {
            $conn->begin_transaction();
            $tx = true;
            $result = $fn($conn);
            $conn->commit();
            $tx = false;
            return $result;
        } catch (Throwable $e) {
            if ($tx) {
                try {
                    $conn->rollback();
                } catch (Throwable $e2) {
                    error_log('do_tx rollback: ' . $e2->getMessage());
                }
            }
            if ($e instanceof DoException) {
                $err = ['ok' => false, 'message' => $e->getMessage()];
                if ($e->errorCode !== null) {
                    $err['code'] = $e->errorCode;
                }
                return $err;
            }
            error_log('delivery_order: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
            return ['ok' => false, 'message' => 'Terjadi kesalahan server. Tidak ada perubahan yang disimpan.'];
        }
    }

    function do_is_cod(?string $payment_method): bool
    {
        return strtolower(trim((string) $payment_method)) === 'cod';
    }

    /** Pastikan pesanan tidak terkunci (tahun ditutup / tahun lalu final). */
    function do_assert_order_open(array $order): void
    {
        if (order_is_locked((string) $order['created_at'], $order['status'] !== null ? (string) $order['status'] : null)) {
            throw new DoException('Pesanan tahun ' . substr((string) $order['created_at'], 0, 4) . ' terkunci dan tidak dapat diubah.');
        }
    }

    /** Perbarui nama kurir bila dikirim ($name null = tidak diubah; '' = dikosongkan). */
    function do_set_courier(mysqli $conn, int $do_id, ?string $name): void
    {
        if ($name === null) {
            return;
        }
        $name = mb_substr(trim($name), 0, 100);
        $name = $name === '' ? null : $name;
        $stmt = $conn->prepare("UPDATE delivery_orders SET courier_name = ? WHERE id = ?");
        $stmt->bind_param('si', $name, $do_id);
        $stmt->execute();
        $stmt->close();
    }

    function do_log(string $action, string $details): void
    {
        if (function_exists('log_activity')) {
            log_activity($action, $details);
        }
    }

    /** DO + pesanan + item (null bila tidak ada). */
    function do_get(mysqli $conn, int $do_id): ?array
    {
        $stmt = $conn->prepare(
            "SELECT d.*, o.order_number, o.customer_name, o.customer_phone, o.customer_address, o.payment_method,
                    o.payment_status, o.status AS order_status, o.total_amount AS order_total, o.shipping_cost,
                    o.courier_company, o.tracking_id, o.weight_total, o.created_at AS order_created_at
               FROM delivery_orders d JOIN orders o ON o.id = d.order_id WHERE d.id = ? LIMIT 1"
        );
        $stmt->bind_param('i', $do_id);
        $stmt->execute();
        $do = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$do) {
            return null;
        }
        $do['is_cod'] = do_is_cod($do['payment_method']);
        $do['items'] = do_order_items($conn, (int) $do['order_id']);
        return $do;
    }

    function do_order_items(mysqli $conn, int $order_id): array
    {
        $stmt = $conn->prepare(
            "SELECT oi.id, oi.product_id, oi.product_name, oi.weight, oi.ordered_weight, oi.price_per_kg, oi.subtotal,
                    oi.requires_weighing, p.unit
               FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id
              WHERE oi.order_id = ? ORDER BY oi.id"
        );
        $stmt->bind_param('i', $order_id);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as &$r) {
            $r['requires_weighing'] = (int) $r['requires_weighing'];
            $r['weighed'] = $r['ordered_weight'] !== null;
        }
        return $rows;
    }

    /**
     * Buat DO untuk satu pesanan pre-order. Pesanan → ready_to_ship.
     * @return array ['ok'=>bool,'message'=>string,'do_id'=>?int,'do_number'=>?string]
     */
    function do_create(mysqli $conn, int $order_id, int $user_id, ?string $method = null, ?string $courier_name = null, ?string $notes = null): array
    {
        // $method null/'' → diturunkan dari pesanan: courier_company 'local' → internal, kurir Biteship → biteship, kosong → internal.
        if ($method === '') {
            $method = null;
        }
        if ($method !== null && !in_array($method, ['internal', 'biteship'], true)) {
            return ['ok' => false, 'message' => 'Metode pengiriman tidak valid (internal atau biteship).'];
        }
        $courier_name = $courier_name !== null ? mb_substr(trim($courier_name), 0, 100) : null;
        if ($courier_name === '') {
            $courier_name = null;
        }

        $res = do_tx($conn, function (mysqli $conn) use ($order_id, $user_id, $method, $courier_name, $notes): array {
            $stmt = $conn->prepare("SELECT id, order_number, status, created_at, total_amount, is_preorder, delivery_date, courier_company FROM orders WHERE id = ? FOR UPDATE");
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $o = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$o) {
                throw new DoException('Pesanan tidak ditemukan.');
            }
            do_assert_order_open($o);
            if ((int) $o['is_preorder'] !== 1 || empty($o['delivery_date'])) {
                throw new DoException('Pesanan ' . $o['order_number'] . ' bukan pesanan pre-order (tidak punya tanggal kirim).');
            }
            if (!in_array($o['status'], ['pending', 'confirmed'], true)) {
                throw new DoException('Pesanan ' . $o['order_number'] . ' berstatus ' . $o['status'] . ' dan tidak dapat dibuatkan DO.');
            }
            $stmt = $conn->prepare("SELECT id FROM delivery_orders WHERE order_id = ? LIMIT 1");
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $exists = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($exists) {
                throw new DoException('Pesanan ' . $o['order_number'] . ' sudah punya DO.');
            }

            if ($method === null) {
                $cc = strtolower(trim((string) $o['courier_company']));
                $method = ($cc === '' || $cc === 'local') ? 'internal' : 'biteship';
            }
            $do_number = next_do_number($conn);
            $total = (float) $o['total_amount'];
            $stmt = $conn->prepare("INSERT INTO delivery_orders (do_number, order_id, delivery_date, method, courier_name, status, original_total, adjusted_total, notes, created_by)
                                    VALUES (?, ?, ?, ?, ?, 'draft', ?, ?, ?, ?)");
            $stmt->bind_param('sisssddsi', $do_number, $order_id, $o['delivery_date'], $method, $courier_name, $total, $total, $notes, $user_id);
            $stmt->execute();
            $do_id = (int) $conn->insert_id;
            $stmt->close();

            $conn->query("UPDATE orders SET status = 'ready_to_ship' WHERE id = " . (int) $order_id);

            return ['ok' => true, 'message' => "DO $do_number dibuat untuk pesanan {$o['order_number']}.", 'do_id' => $do_id, 'do_number' => $do_number];
        });
        if ($res['ok']) {
            do_log('CREATE_DELIVERY_ORDER', $res['message']);
        }
        return $res;
    }

    /**
     * Buat DO massal untuk semua pesanan pre-order tanggal kirim $date yang belum punya DO (status pending/confirmed).
     * @return array ['ok'=>true,'message','created'=>[...],'skipped'=>[['order_number','reason']]]
     */
    function do_create_bulk(mysqli $conn, string $date, int $user_id, ?string $method = null, ?string $courier_name = null): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return ['ok' => false, 'message' => 'Tanggal kirim tidak valid.'];
        }
        $stmt = $conn->prepare(
            "SELECT o.id, o.order_number FROM orders o LEFT JOIN delivery_orders d ON d.order_id = o.id
              WHERE o.is_preorder = 1 AND o.delivery_date = ? AND d.id IS NULL AND o.status IN ('pending','confirmed')
              ORDER BY o.id"
        );
        $stmt->bind_param('s', $date);
        $stmt->execute();
        $orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $created = [];
        $skipped = [];
        foreach ($orders as $o) {
            $r = do_create($conn, (int) $o['id'], $user_id, $method, $courier_name);
            if ($r['ok']) {
                $created[] = ['do_id' => $r['do_id'], 'do_number' => $r['do_number'], 'order_number' => $o['order_number']];
            } else {
                $skipped[] = ['order_number' => $o['order_number'], 'reason' => $r['message']];
            }
        }
        return [
            'ok' => true,
            'message' => count($created) . ' DO dibuat' . ($skipped ? ', ' . count($skipped) . ' dilewati' : '') . '.',
            'created' => $created,
            'skipped' => $skipped,
        ];
    }

    /**
     * Simpan hasil timbang. $weights = [order_item_id => berat_aktual_kg] untuk SEMUA item requires_weighing pesanan.
     * - ordered_weight diisi sekali (berat pesanan asli), weight = aktual (dibulatkan 0,01 kg).
     * - Stok produk dipotong sebesar selisih terhadap timbang sebelumnya (timbang ulang saat draft diperbolehkan).
     *   Stok kurang → ditolak (catat stok masuk dulu).
     * - COD: subtotal = aktual × harga/kg dan orders.total_amount disesuaikan; transfer: tidak berubah.
     * - orders.weight_total (gram) dihitung ulang dari berat aktual.
     */
    function do_weigh(mysqli $conn, int $do_id, array $weights, int $user_id, ?string $courier_name = null): array
    {
        $res = do_tx($conn, function (mysqli $conn) use ($do_id, $weights, $user_id, $courier_name): array {
            $stmt = $conn->prepare("SELECT id, do_number, order_id, status FROM delivery_orders WHERE id = ? FOR UPDATE");
            $stmt->bind_param('i', $do_id);
            $stmt->execute();
            $do = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$do) {
                throw new DoException('DO tidak ditemukan.');
            }
            if ($do['status'] !== 'draft') {
                throw new DoException('DO ' . $do['do_number'] . ' berstatus ' . $do['status'] . '; timbang hanya bisa saat draft.');
            }
            $order_id = (int) $do['order_id'];
            $stmt = $conn->prepare("SELECT id, order_number, status, created_at, total_amount, payment_method, biteship_order_id, tracking_id FROM orders WHERE id = ? FOR UPDATE");
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $o = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$o) {
                throw new DoException('Pesanan DO tidak ditemukan.');
            }
            do_assert_order_open($o);
            // H-01: pesanan harus masih ready_to_ship (batal/selesai/dikirim → tolak)
            do_assert_order_status($o, ['ready_to_ship'], 'DO ' . $do['do_number']);
            // M-03: order kurir (Biteship) sudah dibuat dengan berat/COD lama → timbang ditolak
            if (!empty($o['biteship_order_id']) || !empty($o['tracking_id'])) {
                throw new DoException('Order kurir untuk pesanan ' . $o['order_number'] . ' sudah dibuat, hasil timbang tidak dapat diubah. Batalkan pesanan/DO lalu buat ulang.', 'courier_order_exists');
            }
            $is_cod = do_is_cod($o['payment_method']);

            $stmt = $conn->prepare("SELECT id, product_id, product_name, weight, ordered_weight, price_per_kg, subtotal FROM order_items WHERE order_id = ? AND requires_weighing = 1 ORDER BY id FOR UPDATE");
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            if (!$items) {
                throw new DoException('Pesanan ini tidak punya item yang perlu ditimbang.');
            }

            // Validasi input: semua item wajib ada, angka > 0, ≤ 999,99, ≤ 3× berat pesanan (M-04); satuan non-kg → bilangan bulat (M-05)
            $actual = [];
            foreach ($items as &$it) {
                $key = (int) $it['id'];
                $stmt = $conn->prepare("SELECT unit FROM products WHERE id = ?");
                $stmt->bind_param('i', $it['product_id']);
                $stmt->execute();
                $pu = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $it['unit'] = strtolower(trim((string) ($pu['unit'] ?? 'kg'))) ?: 'kg';
                $is_kg = $it['unit'] === 'kg';
                $name = trim($it['product_name']);
                if (!array_key_exists($key, $weights) && !array_key_exists((string) $key, $weights)) {
                    throw new DoException('Berat aktual untuk "' . $name . '" belum diisi.');
                }
                $raw = $weights[$key] ?? $weights[(string) $key];
                $raw = is_string($raw) ? str_replace(',', '.', trim($raw)) : $raw;
                if (!is_numeric($raw) || (float) $raw <= 0) {
                    throw new DoException('Berat aktual "' . $name . '" harus berupa angka lebih dari 0.');
                }
                $val = (float) $raw;
                if (!$is_kg) {
                    if (abs($val - round($val)) > 1e-9) {
                        throw new DoException('"' . $name . '" dihitung per ' . $it['unit'] . ': isi jumlah bulat (tanpa desimal).');
                    }
                    $val = round($val);
                } else {
                    $val = round($val, 2);
                    if ($val <= 0) {
                        throw new DoException('Berat aktual "' . $name . '" terlalu kecil (minimal 0,01).');
                    }
                }
                $orig = $it['ordered_weight'] === null ? (float) $it['weight'] : (float) $it['ordered_weight'];
                $unit_label = $is_kg ? 'kg' : $it['unit'];
                if ($val > 999.99) {
                    throw new DoException('Berat aktual "' . $name . '" terlalu besar (maksimal 999,99 ' . $unit_label . ').');
                }
                if ($val > 3 * $orig + 1e-9) {
                    throw new DoException('Berat aktual "' . $name . '" (' . rtrim(rtrim(number_format($val, 2, ',', ''), '0'), ',') . ' ' . $unit_label . ') melebihi 3× jumlah pesanan ('
                        . rtrim(rtrim(number_format($orig, 3, ',', ''), '0'), ',') . ' ' . $unit_label . '). Periksa kembali salah ketik.');
                }
                $actual[$key] = $val;
            }
            unset($it);
            foreach ($weights as $k => $_) {
                $found = false;
                foreach ($items as $it) {
                    if ((int) $it['id'] === (int) $k) {
                        $found = true;
                    }
                }
                if (!$found) {
                    throw new DoException('Item #' . (int) $k . ' bukan item timbang pada pesanan ini.');
                }
            }

            // Kunci produk berurutan (cegah deadlock), hitung kebutuhan stok per produk
            $need = [];
            foreach ($items as $it) {
                $prev = $it['ordered_weight'] === null ? 0.0 : (float) $it['weight'];
                $need[(int) $it['product_id']] = ($need[(int) $it['product_id']] ?? 0.0) + ($actual[(int) $it['id']] - $prev);
            }
            ksort($need);
            $stock = [];
            $names = [];
            foreach ($need as $pid => $delta) {
                $stmt = $conn->prepare("SELECT stock, name FROM products WHERE id = ? FOR UPDATE");
                $stmt->bind_param('i', $pid);
                $stmt->execute();
                $p = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$p) {
                    throw new DoException('Produk item tidak ditemukan.');
                }
                if ($delta > 0 && (float) $p['stock'] + 1e-9 < $delta) {
                    throw new DoException('Stok "' . trim($p['name']) . '" tidak cukup: sisa ' . rtrim(rtrim(number_format((float) $p['stock'], 2, '.', ''), '0'), '.')
                        . ', dibutuhkan ' . rtrim(rtrim(number_format($delta, 2, '.', ''), '0'), '.') . '. Catat stok masuk dulu (menu Inventori), lalu timbang lagi.');
                }
                $stock[$pid] = (float) $p['stock'];
                $names[$pid] = trim($p['name']);
            }

            $total_delta = 0.0;
            foreach ($items as $it) {
                $iid = (int) $it['id'];
                $a = $actual[$iid];
                $ordered3 = $it['ordered_weight'] === null ? round((float) $it['weight'], 3) : (float) $it['ordered_weight'];
                if ($is_cod) {
                    $new_sub = round($a * (float) $it['price_per_kg'], 2);
                    if ($new_sub > 99999999.99) {
                        throw new DoException('Subtotal "' . trim($it['product_name']) . '" melebihi batas. Periksa berat aktual.');
                    }
                    $total_delta += $new_sub - (float) $it['subtotal'];
                } else {
                    $new_sub = (float) $it['subtotal'];
                }
                $stmt = $conn->prepare("UPDATE order_items SET weight = ?, ordered_weight = ?, subtotal = ? WHERE id = ?");
                $stmt->bind_param('dddi', $a, $ordered3, $new_sub, $iid);
                $stmt->execute();
                $stmt->close();
            }
            foreach ($need as $pid => $delta) {
                if (abs($delta) < 1e-9) {
                    continue;
                }
                $new_stock = round($stock[$pid] - $delta, 2);
                $stmt = $conn->prepare("UPDATE products SET stock = ? WHERE id = ?");
                $stmt->bind_param('di', $new_stock, $pid);
                $stmt->execute();
                $stmt->close();
            }

            // Total pesanan (COD saja) + berat total (gram) dari berat aktual
            $new_total = round((float) $o['total_amount'] + $total_delta, 2);
            if ($new_total > 99999999.99) {
                throw new DoException('Total pesanan melebihi batas. Periksa berat aktual.');
            }
            if ($is_cod && abs($total_delta) > 0.004) {
                $stmt = $conn->prepare("UPDATE orders SET total_amount = ? WHERE id = ?");
                $stmt->bind_param('di', $new_total, $order_id);
                $stmt->execute();
                $stmt->close();
            }
            $wt_items = [];
            $stmt = $conn->prepare("SELECT oi.product_id, oi.weight, COALESCE(p.unit, 'kg') AS unit FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ?");
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                $wt_items[] = ['product_id' => $r['product_id'], 'weight' => $r['weight'], 'unit' => $r['unit']];
            }
            $stmt->close();
            $grams = function_exists('getCartTotalWeight') ? (int) getCartTotalWeight($wt_items) : 0;
            $stmt = $conn->prepare("UPDATE orders SET weight_total = ? WHERE id = ?");
            $stmt->bind_param('ii', $grams, $order_id);
            $stmt->execute();
            $stmt->close();

            $adjusted = $is_cod ? $new_total : (float) $o['total_amount'];
            $stmt = $conn->prepare("UPDATE delivery_orders SET adjusted_total = ?, weighed_by = ?, weighed_at = NOW() WHERE id = ?");
            $stmt->bind_param('dii', $adjusted, $user_id, $do_id);
            $stmt->execute();
            $stmt->close();
            do_set_courier($conn, $do_id, $courier_name);

            return [
                'ok' => true,
                'message' => 'Hasil timbang DO ' . $do['do_number'] . ' disimpan' . ($is_cod ? '. Total COD: Rp ' . number_format($adjusted, 0, ',', '.') : ' (transfer: harga tidak berubah)') . '.',
                'do_id' => $do_id,
                'order_number' => $o['order_number'],
                'is_cod' => $is_cod,
                'adjusted_total' => $adjusted,
                'weight_total' => $grams,
            ];
        });
        if ($res['ok']) {
            do_log('WEIGH_DELIVERY_ORDER', $res['message'] . ' (' . $res['order_number'] . ')');
        }
        return $res;
    }

    /** Draft → dispatched; pesanan → shipped. Item timbang harus sudah ditimbang. */
    function do_dispatch(mysqli $conn, int $do_id, int $user_id, ?string $courier_name = null): array
    {
        $res = do_tx($conn, function (mysqli $conn) use ($do_id, $courier_name): array {
            [$do, $o] = do_lock_pair($conn, $do_id);
            if ($do['status'] !== 'draft') {
                throw new DoException('DO ' . $do['do_number'] . ' berstatus ' . $do['status'] . '; hanya DO draft yang bisa dikirim.');
            }
            do_assert_order_status($o, ['ready_to_ship'], 'DO ' . $do['do_number']);
            $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM order_items WHERE order_id = ? AND requires_weighing = 1 AND ordered_weight IS NULL");
            $stmt->bind_param('i', $o['id']);
            $stmt->execute();
            $unweighed = (int) $stmt->get_result()->fetch_assoc()['c'];
            $stmt->close();
            if ($unweighed > 0) {
                throw new DoException("Masih ada $unweighed item ayam yang belum ditimbang pada DO {$do['do_number']}.");
            }
            // Metode internal wajib punya nama kurir (nilai di request menimpa nilai tersimpan); Biteship tidak wajib.
            $effective = $courier_name !== null ? trim($courier_name) : trim((string) $do['courier_name']);
            if ($do['method'] === 'internal' && $effective === '') {
                throw new DoException('Isi nama kurir dulu sebelum mengirim DO ' . $do['do_number'] . ' (kurir internal).', 'courier_required');
            }
            do_set_courier($conn, $do_id, $courier_name);
            $conn->query("UPDATE delivery_orders SET status = 'dispatched', dispatched_at = NOW() WHERE id = " . (int) $do_id);
            $conn->query("UPDATE orders SET status = 'shipped' WHERE id = " . (int) $o['id']);
            return ['ok' => true, 'message' => "DO {$do['do_number']} dikirim (pesanan {$o['order_number']} → shipped).", 'do_id' => $do_id];
        });
        if ($res['ok']) {
            do_log('DISPATCH_DELIVERY_ORDER', $res['message']);
        }
        return $res;
    }

    /** Dispatched → delivered; pesanan → completed. */
    function do_deliver(mysqli $conn, int $do_id, int $user_id, ?string $receiver_name = null): array
    {
        $receiver = $receiver_name !== null ? mb_substr(trim($receiver_name), 0, 100) : null;
        if ($receiver === '') {
            $receiver = null;
        }
        $res = do_tx($conn, function (mysqli $conn) use ($do_id, $receiver): array {
            [$do, $o] = do_lock_pair($conn, $do_id);
            if ($do['status'] !== 'dispatched') {
                throw new DoException('DO ' . $do['do_number'] . ' berstatus ' . $do['status'] . '; hanya DO yang sedang dikirim bisa dikonfirmasi diterima.');
            }
            do_assert_order_status($o, ['shipped'], 'DO ' . $do['do_number']);
            $stmt = $conn->prepare("UPDATE delivery_orders SET status = 'delivered', delivered_at = NOW(), receiver_name = ? WHERE id = ?");
            $stmt->bind_param('si', $receiver, $do_id);
            $stmt->execute();
            $stmt->close();
            $conn->query("UPDATE orders SET status = 'completed' WHERE id = " . (int) $o['id']);
            return ['ok' => true, 'message' => "DO {$do['do_number']} diterima (pesanan {$o['order_number']} selesai).", 'do_id' => $do_id];
        });
        if ($res['ok']) {
            do_log('DELIVER_DELIVERY_ORDER', $res['message']);
        }
        return $res;
    }

    /** H-01: status pesanan harus salah satu dari $allowed; pesan khusus untuk pesanan yang sudah dibatalkan. */
    function do_assert_order_status(array $order, array $allowed, string $label): void
    {
        $st = (string) ($order['status'] ?? '');
        if (in_array($st, $allowed, true)) {
            return;
        }
        if ($st === 'cancelled') {
            throw new DoException("Pesanan {$order['order_number']} sudah dibatalkan; $label tidak dapat diproses.", 'order_cancelled');
        }
        throw new DoException("Status pesanan {$order['order_number']} adalah $st (dibutuhkan: " . implode('/', $allowed) . "); $label tidak dapat diproses.", 'order_status_invalid');
    }

    /**
     * Lepaskan DO milik pesanan (dipakai pembatalan DO/pesanan dan hapus pesanan; M-01, M-02).
     * - Tidak ada DO → ok, tanpa perubahan ('had_do' false).
     * - DO draft → stok yang sudah dipotong saat timbang dikembalikan (sebesar berat aktual), DO → cancelled,
     *   dan (mode 'cancel') pesanan → cancelled. Mode 'delete': pesanan TIDAK diubah (pemanggil menghapusnya; DO ikut terhapus FK CASCADE).
     * - DO dispatched/delivered → ditolak (code do_in_progress).
     * - $check_courier: tolak bila order kurir (biteship_order_id/tracking_id) masih ada (code courier_order_exists).
     * - $in_tx true bila pemanggil sudah di dalam transaksi (tanpa begin/commit di sini).
     * @return array ['ok','message','had_do','do_id','do_number','restored'=>[{product_id,qty}]] (+ 'code' bila ditolak)
     */
    function do_release_for_order(mysqli $conn, int $order_id, string $reason, ?int $user_id = null, string $mode = 'cancel', bool $in_tx = false, bool $check_courier = false): array
    {
        $reason = mb_substr(trim($reason), 0, 500);
        $work = function (mysqli $conn) use ($order_id, $reason, $user_id, $mode, $check_courier): array {
            $stmt = $conn->prepare("SELECT id FROM delivery_orders WHERE order_id = ? LIMIT 1");
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $d0 = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$d0) {
                return ['ok' => true, 'had_do' => false, 'restored' => [], 'message' => 'Pesanan tidak punya DO.'];
            }
            // Urutan kunci sama dengan do_weigh/do_lock_pair: DO dulu, lalu pesanan
            $stmt = $conn->prepare("SELECT id, do_number, status, notes FROM delivery_orders WHERE id = ? FOR UPDATE");
            $stmt->bind_param('i', $d0['id']);
            $stmt->execute();
            $do = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $stmt = $conn->prepare("SELECT id, order_number, status, created_at, biteship_order_id, tracking_id FROM orders WHERE id = ? FOR UPDATE");
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $o = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$do || !$o) {
                throw new DoException('DO atau pesanan tidak ditemukan.');
            }
            do_assert_order_open($o);
            if ($do['status'] === 'dispatched' || $do['status'] === 'delivered') {
                throw new DoException('DO ' . $do['do_number'] . ' sudah ' . ($do['status'] === 'delivered' ? 'diterima' : 'dikirim') . '; tidak dapat dibatalkan atau dihapus.', 'do_in_progress');
            }
            if ($do['status'] === 'cancelled') {
                if ($mode === 'cancel' && $o['status'] !== 'cancelled') {
                    $conn->query("UPDATE orders SET status = 'cancelled' WHERE id = " . (int) $order_id);
                }
                return ['ok' => true, 'had_do' => true, 'do_id' => (int) $do['id'], 'do_number' => $do['do_number'], 'restored' => [], 'message' => 'DO ' . $do['do_number'] . ' sudah dibatalkan sebelumnya.'];
            }
            if ($check_courier && (!empty($o['biteship_order_id']) || !empty($o['tracking_id']))) {
                throw new DoException('Order kurir untuk pesanan ' . $o['order_number'] . ' masih aktif. Batalkan lewat "Batalkan Pesanan" agar order kurir ikut dibatalkan.', 'courier_order_exists');
            }

            // Kembalikan stok item yang sudah ditimbang (berat aktual yang dipotong), kunci produk berurutan id
            $stmt = $conn->prepare("SELECT product_id, SUM(weight) AS qty FROM order_items WHERE order_id = ? AND requires_weighing = 1 AND ordered_weight IS NOT NULL AND product_id IS NOT NULL GROUP BY product_id ORDER BY product_id");
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $restored = [];
            foreach ($rows as $r) {
                $pid = (int) $r['product_id'];
                $qty = (float) $r['qty'];
                $stmt = $conn->prepare("SELECT stock FROM products WHERE id = ? FOR UPDATE");
                $stmt->bind_param('i', $pid);
                $stmt->execute();
                $p = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$p || $qty <= 0) {
                    continue;
                }
                $new_stock = round((float) $p['stock'] + $qty, 2);
                $stmt = $conn->prepare("UPDATE products SET stock = ? WHERE id = ?");
                $stmt->bind_param('di', $new_stock, $pid);
                $stmt->execute();
                $stmt->close();
                $restored[] = ['product_id' => $pid, 'qty' => round($qty, 2)];
            }

            $note = trim((string) $do['notes']);
            $note .= ($note !== '' ? "\n" : '') . '[' . ($mode === 'delete' ? 'Hapus pesanan' : 'Batal') . ($user_id ? " oleh user #$user_id" : '') . '] ' . $reason;
            $stmt = $conn->prepare("UPDATE delivery_orders SET status = 'cancelled', notes = ? WHERE id = ?");
            $stmt->bind_param('si', $note, $do['id']);
            $stmt->execute();
            $stmt->close();
            if ($mode === 'cancel') {
                $conn->query("UPDATE orders SET status = 'cancelled' WHERE id = " . (int) $order_id);
            }
            return [
                'ok' => true, 'had_do' => true, 'do_id' => (int) $do['id'], 'do_number' => $do['do_number'], 'restored' => $restored,
                'message' => 'DO ' . $do['do_number'] . ' dibatalkan' . ($mode === 'cancel' ? " dan pesanan {$o['order_number']} dibatalkan" : '')
                    . ($restored ? '; stok dikembalikan untuk ' . count($restored) . ' produk' : '') . '.',
            ];
        };

        if ($in_tx) {
            try {
                $res = $work($conn);
            } catch (DoException $e) {
                $res = ['ok' => false, 'message' => $e->getMessage()] + ($e->errorCode !== null ? ['code' => $e->errorCode] : []);
            }
        } else {
            $res = do_tx($conn, $work);
        }
        if (!empty($res['ok']) && !empty($res['had_do']) && strpos($res['message'], 'sebelumnya') === false) {
            do_log('CANCEL_DELIVERY_ORDER', $res['message'] . " Alasan: $reason");
        }
        return $res;
    }

    /** Batalkan DO draft + pesanan (endpoint admin/do_api/cancel.php). Alasan wajib. */
    function do_cancel(mysqli $conn, int $do_id, int $user_id, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            return ['ok' => false, 'message' => 'Alasan pembatalan wajib diisi.', 'code' => 'reason_required'];
        }
        $stmt = $conn->prepare("SELECT order_id FROM delivery_orders WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $do_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return ['ok' => false, 'message' => 'DO tidak ditemukan.'];
        }
        return do_release_for_order($conn, (int) $row['order_id'], $reason, $user_id, 'cancel', false, true);
    }

    /** Kunci DO + pesanannya dan pastikan pesanan belum terkunci. @return array [do, order] */
    function do_lock_pair(mysqli $conn, int $do_id): array
    {
        $stmt = $conn->prepare("SELECT id, do_number, order_id, status, method, courier_name FROM delivery_orders WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $do_id);
        $stmt->execute();
        $do = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$do) {
            throw new DoException('DO tidak ditemukan.');
        }
        $stmt = $conn->prepare("SELECT id, order_number, status, created_at FROM orders WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $do['order_id']);
        $stmt->execute();
        $o = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$o) {
            throw new DoException('Pesanan DO tidak ditemukan.');
        }
        do_assert_order_open($o);
        return [$do, $o];
    }

    /** DO per tanggal kirim (+ ringkasan item). Tanpa $status → semua status selain cancelled. */
    function do_list(mysqli $conn, string $date, ?string $status = null): array
    {
        $sql = "SELECT d.id FROM delivery_orders d WHERE d.delivery_date = ?" . ($status !== null ? " AND d.status = ?" : " AND d.status <> 'cancelled'") . " ORDER BY d.id";
        $stmt = $conn->prepare($sql);
        if ($status !== null) {
            $stmt->bind_param('ss', $date, $status);
        } else {
            $stmt->bind_param('s', $date);
        }
        $stmt->execute();
        $ids = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
        $stmt->close();
        $out = [];
        foreach ($ids as $id) {
            $out[] = do_get($conn, (int) $id);
        }
        return $out;
    }

    /**
     * Rekap PO per tanggal kirim: total per produk, jumlah pesanan, daftar pesanan (+ nomor DO bila ada).
     * Pesanan batal tidak dihitung. Berat 'actual' hanya terisi untuk item yang sudah ditimbang.
     * @return array ['date','order_count','products'=>[{product_id,product_name,unit,ordered_kg,actual_kg,order_count}],'orders'=>[...],'totals'=>{ordered_kg,actual_kg}]
     */
    function preorder_recap(mysqli $conn, string $date): array
    {
        $stmt = $conn->prepare(
            "SELECT o.id, o.order_number, o.customer_name, o.customer_phone, o.customer_address, o.payment_method, o.payment_status, o.status,
                    o.total_amount, d.id AS do_id, d.do_number, d.status AS do_status
               FROM orders o LEFT JOIN delivery_orders d ON d.order_id = o.id
              WHERE o.is_preorder = 1 AND o.delivery_date = ? AND o.status <> 'cancelled'
              ORDER BY o.id"
        );
        $stmt->bind_param('s', $date);
        $stmt->execute();
        $orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $products = [];
        $tot_o = 0.0;
        $tot_a = 0.0;
        $by_unit = [];
        foreach ($orders as &$o) {
            $o['is_cod'] = do_is_cod($o['payment_method']);
            $o['items'] = do_order_items($conn, (int) $o['id']);
            foreach ($o['items'] as $it) {
                if (!$it['requires_weighing']) {
                    continue;
                }
                $pid = (int) $it['product_id'];
                if (!isset($products[$pid])) {
                    $products[$pid] = ['product_id' => $pid, 'product_name' => trim($it['product_name']), 'unit' => $it['unit'] ?? 'kg', 'ordered_kg' => 0.0, 'actual_kg' => 0.0, 'order_count' => 0];
                }
                $ordered = $it['weighed'] ? (float) $it['ordered_weight'] : (float) $it['weight'];
                // Satuan dipisah (M-05): ordered_kg/actual_kg di baris produk berarti "jumlah dalam satuan produk" (lihat `unit`);
                // totals.ordered_kg/actual_kg hanya menjumlah produk berunit kg; totals_by_unit memuat semua satuan.
                $u = strtolower((string) ($it['unit'] ?? 'kg')) ?: 'kg';
                $products[$pid]['ordered_kg'] += $ordered;
                $products[$pid]['order_count']++;
                $by_unit[$u] = $by_unit[$u] ?? ['ordered' => 0.0, 'actual' => 0.0];
                $by_unit[$u]['ordered'] += $ordered;
                if ($u === 'kg') {
                    $tot_o += $ordered;
                }
                if ($it['weighed']) {
                    $products[$pid]['actual_kg'] += (float) $it['weight'];
                    $by_unit[$u]['actual'] += (float) $it['weight'];
                    if ($u === 'kg') {
                        $tot_a += (float) $it['weight'];
                    }
                }
            }
        }
        unset($o);
        $products = array_values($products);
        usort($products, fn($a, $b) => strcmp($a['product_name'], $b['product_name']));
        foreach ($products as &$p) {
            $p['ordered_kg'] = round($p['ordered_kg'], 3);
            $p['actual_kg'] = round($p['actual_kg'], 2);
        }
        unset($p);

        return [
            'date' => $date,
            'order_count' => count($orders),
            'products' => $products,
            'orders' => $orders,
            'totals' => ['ordered_kg' => round($tot_o, 3), 'actual_kg' => round($tot_a, 2)],
            'totals_by_unit' => array_map(fn($v) => ['ordered' => round($v['ordered'], 3), 'actual' => round($v['actual'], 2)], $by_unit),
        ];
    }
}
