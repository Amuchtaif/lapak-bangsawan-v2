<?php
// Service transaksi bersama: dipakai POS (admin/pos_api/*.php) dan Transaksi Manual (admin/manual_transaction.php).
// Aturan sama untuk semua kanal: harga, diskon grosir, komponen paket, dan total dihitung ulang di server;
// stok (produk + komponen paket) dikunci FOR UPDATE dan tidak boleh minus; satu transaksi DB.
// Input dari klien hanya berisi item dan field pembayaran. Opsi kanal (channel, satuan qty,
// tanggal, ongkir, pelanggan baru) hanya datang dari kode server lewat $opts, tidak dari body klien.

class PosException extends Exception
{
    public string $errCode;
    public array $details;
    public int $httpStatus;

    public function __construct(string $errCode, string $message, array $details = [], int $httpStatus = 422)
    {
        parent::__construct($message);
        $this->errCode = $errCode;
        $this->details = $details;
        $this->httpStatus = $httpStatus;
    }
}

function pos_fail_validation(string $field, string $message): void
{
    throw new PosException('VALIDATION', $message, [['field' => $field, 'message' => $message]], 422);
}

// ---------------------------------------------------------------------------
// Katalog (GET)
// ---------------------------------------------------------------------------

function pos_catalog(mysqli $conn): array
{
    $res = $conn->query(
        "SELECT p.id, p.name, p.short_code, p.unit, p.price, p.stock, p.is_package, c.name AS category_name
         FROM products p
         LEFT JOIN categories c ON c.id = p.category_id
         WHERE p.status = 'active'
         ORDER BY p.name ASC"
    );
    $rows = [];
    $pkgIds = [];
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
        if ((int) $r['is_package'] === 1) {
            $pkgIds[] = (int) $r['id'];
        }
    }
    $components = pos_package_components($conn, $pkgIds);

    $products = [];
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        $isPkg = (int) $r['is_package'] === 1;
        $products[] = [
            'id' => $id,
            'name' => $r['name'],
            'short_code' => $r['short_code'],
            'unit' => $r['unit'],
            'price' => round((float) $r['price'], 2),
            // Paket: stok = jumlah paket yang bisa dibentuk dari komponen (lihat AppHelper::getPackageStock).
            'stock' => $isPkg ? (float) AppHelper::getPackageStock($conn, $id) : round((float) $r['stock'], 2),
            'category' => $r['category_name'] ?? 'Uncategorized',
            'is_package' => $isPkg,
            'components' => array_map(static function (array $c): array {
                return [
                    'product_id' => $c['product_id'],
                    'name' => $c['name'],
                    'unit' => $c['unit'],
                    'quantity' => $c['quantity'],
                ];
            }, $components[$id] ?? []),
        ];
    }

    $rules = [];
    foreach (pos_wholesale_rules($conn) as $cat => $list) {
        foreach ($list as $r) {
            $rules[] = ['category' => (string) $cat, 'min_weight_kg' => $r['min'], 'discount_per_kg' => $r['dpk']];
        }
    }

    return [
        'products' => $products,
        'wholesale_rules' => $rules,
        'csrf_token' => csrf_token(),
    ];
}

// ---------------------------------------------------------------------------
// Simpan transaksi (POS dan Manual)
// ---------------------------------------------------------------------------

/**
 * Simpan transaksi. $in = data dari klien (items, payment_method, manual_discount, amount_received,
 * customer, notes, idempotency_key). $opts = pengaturan dari kode server:
 *   channel       'pos' (default) | 'manual'
 *   qty_mode      'product' (default: kg 2 desimal untuk unit kg, bulat untuk lainnya) | 'ons' (manual: berat dalam ons, pcs/paket bulat)
 *   created_at    string tanggal ('Y-m-d\TH:i' atau 'Y-m-d H:i:s'); kosong = waktu server
 *   shipping_cost float >= 0 (default 0)
 *   cash_exact    true = uang diterima = total (pembayaran tunai tanpa input uang)
 *   customer      array pelanggan dari server; jika ada, 'new' diizinkan dan $in['customer'] diabaikan
 * Mengembalikan: order_id, order_number, total, amount_received, change, duplicate.
 */
function pos_create_order(mysqli $conn, array $in, int $userId, array $opts = []): array
{
    $channel = $opts['channel'] ?? 'pos';
    if (!in_array($channel, ['pos', 'manual'], true)) {
        throw new RuntimeException('Channel transaksi tidak valid.');
    }
    $qtyMode = $opts['qty_mode'] ?? 'product';
    if (!in_array($qtyMode, ['product', 'ons'], true)) {
        throw new RuntimeException('Mode satuan qty tidak valid.');
    }
    $createdAt = pos_resolve_created_at($opts['created_at'] ?? null);
    $shipping = pos_money($opts['shipping_cost'] ?? 0, 'shipping_cost');
    $cashExact = !empty($opts['cash_exact']);

    $key = pos_validate_key($in['idempotency_key'] ?? null);
    $existing = pos_find_by_key($conn, $key);
    if ($existing) {
        return pos_result($existing, true);
    }

    $payment = $in['payment_method'] ?? null;
    if (!in_array($payment, ['cash', 'transfer'], true)) {
        pos_fail_validation('payment_method', 'Metode pembayaran harus cash atau transfer.');
    }

    $items = pos_normalize_items($in['items'] ?? null);
    $discount = pos_money($in['manual_discount'] ?? 0, 'manual_discount');

    $received = null;
    if ($payment === 'cash' && !$cashExact) {
        if (!isset($in['amount_received']) || $in['amount_received'] === '') {
            pos_fail_validation('amount_received', 'Uang diterima wajib diisi untuk pembayaran tunai.');
        }
        $received = pos_money($in['amount_received'], 'amount_received');
    }

    $customerRaw = array_key_exists('customer', $opts) ? $opts['customer'] : ($in['customer'] ?? null);
    $customer = pos_resolve_customer($conn, $customerRaw, array_key_exists('customer', $opts));

    $notes = is_string($in['notes'] ?? null) ? mb_substr(trim($in['notes']), 0, 500) : '';
    if ($notes === '') {
        $notes = $channel === 'manual' ? 'Transaksi Manual (Admin)' : 'Transaksi POS';
    }

    $ctx = [
        'key' => $key,
        'channel' => $channel,
        'qty_mode' => $qtyMode,
        'created_at' => $createdAt,
        'items' => $items,
        'payment' => $payment,
        'discount' => $discount,
        'shipping' => $shipping,
        'cash_exact' => $cashExact,
        'received' => $received,
        'customer' => $customer,
        'notes' => $notes,
        'user_id' => $userId,
    ];

    // Retry hanya untuk tabrakan order_number (1062 di order_number); tabrakan key dibaca ulang.
    for ($attempt = 1; ; $attempt++) {
        try {
            $order = pos_commit($conn, $ctx);
            break;
        } catch (mysqli_sql_exception $e) {
            if ((int) $e->getCode() !== 1062) {
                throw $e;
            }
            $dup = pos_find_by_key($conn, $key);
            if ($dup) {
                return pos_result($dup, true);
            }
            if ($attempt >= 3) {
                throw $e;
            }
        }
    }

    $rupiah = number_format((float) $order['total_amount'], 0, ',', '.');
    if ($channel === 'manual') {
        log_activity('CREATE_ORDER', "Menambahkan pesanan manual baru #{$order['order_number']} senilai Rp $rupiah");
    } else {
        log_activity('CREATE_ORDER_POS', "Transaksi POS #{$order['order_number']} senilai Rp $rupiah");
    }
    if ($createdAt !== null && substr($createdAt, 0, 10) !== date('Y-m-d')) {
        log_activity('BACKDATE_ORDER', "Transaksi #{$order['order_number']} dicatat dengan tanggal $createdAt.");
    }

    return pos_result($order, false);
}

function pos_commit(mysqli $conn, array $c): array
{
    $conn->begin_transaction();
    try {
        $items = $c['items'];
        $pids = array_map('intval', array_keys($items));
        $components = pos_package_components($conn, $pids);

        // Kunci item dan komponen paket sekaligus, diurutkan id agar tidak deadlock.
        $lockIds = $pids;
        foreach ($components as $list) {
            foreach ($list as $comp) {
                $lockIds[] = $comp['product_id'];
            }
        }
        $lockIds = array_values(array_unique(array_map('intval', $lockIds)));
        sort($lockIds);
        $products = pos_lock_products($conn, $lockIds);

        $lines = [];
        $needs = [];        // product_id (yang stoknya dikurangi) => kebutuhan total
        $catWeights = [];   // kategori => berat total (untuk diskon grosir)
        $subtotal = 0.0;

        foreach ($items as $pid => $row) {
            $qty = $row['qty'];
            $idx = $row['idx'];
            $p = $products[$pid] ?? null;
            if ($p === null) {
                pos_fail_validation("items[$idx].product_id", 'Produk tidak ditemukan.');
            }
            if ($p['status'] !== 'active') {
                pos_fail_validation("items[$idx].product_id", "Produk {$p['name']} sedang nonaktif.");
            }
            $qty = pos_effective_qty($p, $qty, $idx, $c['qty_mode']);

            $isPkg = (int) $p['is_package'] === 1;
            if ($isPkg) {
                $list = $components[$pid] ?? [];
                if (!$list) {
                    pos_fail_validation("items[$idx].product_id", "Paket {$p['name']} belum memiliki komponen.");
                }
                foreach ($list as $comp) {
                    if (!isset($products[$comp['product_id']]) || $products[$comp['product_id']]['status'] !== 'active') {
                        pos_fail_validation("items[$idx].product_id", "Komponen paket {$p['name']} tidak aktif.");
                    }
                    $cid = $comp['product_id'];
                    $needs[$cid] = round(($needs[$cid] ?? 0) + round($comp['quantity'] * $qty, 2), 2);
                }
            } else {
                $needs[$pid] = round(($needs[$pid] ?? 0) + $qty, 2);
            }

            $lineSubtotal = round((float) $p['price'] * $qty, 2);
            $subtotal += $lineSubtotal;

            // Diskon grosir berbasis berat: hanya produk berat (kg) yang dihitung.
            if (pos_is_weight($p)) {
                $cat = $p['category_name'] ?? 'Uncategorized';
                $catWeights[$cat] = ($catWeights[$cat] ?? 0) + $qty;
            }

            $lines[] = [
                'product_id' => $pid,
                'name' => $p['name'],
                'qty' => $qty,
                'price' => (float) $p['price'],
                'buy_price' => $p['buy_price'] === null ? null : (float) $p['buy_price'],
                'subtotal' => $lineSubtotal,
            ];
        }
        $subtotal = round($subtotal, 2);

        // Stok tidak boleh minus: bandingkan kebutuhan total (termasuk komponen yang dipakai dua item).
        $shortages = [];
        foreach ($needs as $cid => $need) {
            $available = round((float) $products[$cid]['stock'], 2);
            if ($need > $available + 0.00001) {
                $shortages[] = [
                    'product_id' => $cid,
                    'name' => $products[$cid]['name'],
                    'available' => $available,
                    'requested' => $need,
                ];
            }
        }
        if ($shortages) {
            throw new PosException('STOCK_INSUFFICIENT', 'Stok tidak mencukupi.', $shortages, 409);
        }

        // Diskon grosir: ambang hanya dihitung dari produk berat (kg). Pcs/paket tidak ikut dihitung (2 pcs ≠ 2 kg). Keputusan PM.
        $systemDiscount = 0.0;
        $rules = pos_wholesale_rules($conn);
        foreach ($catWeights as $cat => $weight) {
            foreach ($rules[$cat] ?? [] as $rule) {
                if ($weight >= $rule['min']) {
                    $systemDiscount += round($weight * $rule['dpk'], 2);
                    break;
                }
            }
        }
        $systemDiscount = round($systemDiscount, 2);

        $discount = $c['discount'];
        $maxDiscount = round($subtotal - $systemDiscount, 2);
        if ($discount > $maxDiscount + 0.00001) {
            pos_fail_validation('manual_discount', 'Diskon melebihi subtotal (maksimal Rp ' . number_format($maxDiscount, 0, ',', '.') . ').');
        }
        $total = round($subtotal - $systemDiscount - $discount + $c['shipping'], 2);

        $received = $c['received'];
        if ($c['payment'] === 'cash' && $c['cash_exact']) {
            $received = $total;
        } elseif ($c['payment'] === 'cash' && $received + 0.00001 < $total) {
            pos_fail_validation('amount_received', 'Uang diterima kurang dari total.');
        }
        if ($c['payment'] === 'transfer') {
            $received = null;
        }

        $customer = pos_finalize_customer($conn, $c['customer']);

        // created_at NULL = waktu server (NOW()). Tanggal lampau hanya dari kanal manual.
        // Nomor per tahun (LB-YYYY-NNNNN) di dalam transaksi ini; tahun mengikuti tanggal pesanan (termasuk backdate).
        $orderNumber = next_order_number($conn, $c['created_at']);
        $status = 'completed';
        $stmt = $conn->prepare(
            "INSERT INTO orders (order_number, customer_id, customer_name, customer_phone, customer_address,
                total_amount, manual_discount, shipping_cost, status, payment_method, order_notes, created_at,
                channel, created_by_user_id, pos_request_key, amount_received)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, NOW()), ?, ?, ?, ?)"
        );
        $custId = $customer['customer_id'];
        $createdAt = $c['created_at'];
        $channel = $c['channel'];
        $userId = $c['user_id'];
        $key = $c['key'];
        $payment = $c['payment'];
        $notes = $c['notes'];
        $stmt->bind_param(
            'sisssdddsssssisd',
            $orderNumber,
            $custId,
            $customer['name'],
            $customer['phone'],
            $customer['address'],
            $total,
            $discount,
            $c['shipping'],
            $status,
            $payment,
            $notes,
            $createdAt,
            $channel,
            $userId,
            $key,
            $received
        );
        $stmt->execute();
        $orderId = (int) $conn->insert_id;

        $stmtItem = $conn->prepare(
            "INSERT INTO order_items (order_id, product_id, product_name, weight, price_per_kg, buy_price, subtotal)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($lines as $l) {
            $stmtItem->bind_param('iisdddd', $orderId, $l['product_id'], $l['name'], $l['qty'], $l['price'], $l['buy_price'], $l['subtotal']);
            $stmtItem->execute();
        }

        // Kurangi stok (produk biasa + komponen paket). Kondisi stock >= need dicek ulang di UPDATE.
        $stmtDec = $conn->prepare('UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?');
        foreach ($needs as $cid => $need) {
            $stmtDec->bind_param('did', $need, $cid, $need);
            $stmtDec->execute();
            if ($stmtDec->affected_rows !== 1) {
                throw new PosException('STOCK_INSUFFICIENT', 'Stok berubah saat diproses. Coba lagi.', [
                    ['product_id' => $cid, 'name' => $products[$cid]['name'], 'available' => round((float) $products[$cid]['stock'], 2), 'requested' => $need],
                ], 409);
            }
        }

        $conn->commit();

        return [
            'id' => $orderId,
            'order_number' => $orderNumber,
            'total_amount' => $total,
            'amount_received' => $received,
        ];
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

// ---------------------------------------------------------------------------
// Validasi dan helper
// ---------------------------------------------------------------------------

function pos_validate_key($raw): string
{
    if (!is_string($raw) || !preg_match('/^[A-Za-z0-9-]{8,64}$/', $raw)) {
        pos_fail_validation('idempotency_key', 'idempotency_key harus berupa UUID atau kunci acak 8–64 karakter.');
    }
    return $raw;
}

/**
 * Normalisasi item: [product_id => ['qty' => float, 'idx' => index asal]], qty digabung per produk.
 * Satuan (kg 2 desimal / bilangan bulat) dicek setelah produk dibaca dari DB.
 */
function pos_normalize_items($raw): array
{
    if (!is_array($raw) || count($raw) === 0) {
        pos_fail_validation('items', 'Keranjang kosong.');
    }
    if (count($raw) > 100) {
        pos_fail_validation('items', 'Maksimal 100 baris item per transaksi.');
    }
    $merged = [];
    foreach ($raw as $i => $row) {
        if (!is_array($row)) {
            pos_fail_validation("items[$i]", 'Format item tidak valid.');
        }
        $pid = filter_var($row['product_id'] ?? null, FILTER_VALIDATE_INT);
        if ($pid === false || $pid <= 0) {
            pos_fail_validation("items[$i].product_id", 'product_id tidak valid.');
        }
        $qty = $row['qty'] ?? null;
        if (!is_numeric($qty)) {
            pos_fail_validation("items[$i].qty", 'Jumlah harus berupa angka.');
        }
        $qty = (float) $qty;
        // Batas jumlah (maks per baris) dicek di pos_effective_qty setelah konversi ke satuan simpan.
        if ($qty <= 0) {
            pos_fail_validation("items[$i].qty", 'Jumlah harus lebih dari 0.');
        }
        if (!isset($merged[$pid])) {
            $merged[$pid] = ['qty' => 0.0, 'idx' => $i];
        }
        // Jangan dibulatkan ke 2 desimal di sini: presisi dicek per satuan produk (pos_check_qty_unit).
        $merged[$pid]['qty'] = round($merged[$pid]['qty'] + $qty, 6);
    }
    return $merged;
}

/** Satuan berat: produk unit kg dan bukan paket. Selain itu satuan pcs (paket juga pcs). */
function pos_is_weight(array $p): bool
{
    return (int) $p['is_package'] !== 1 && $p['unit'] === 'kg';
}

/**
 * Mengubah qty dari klien menjadi qty dalam satuan stok, sekaligus memvalidasi presisinya.
 *   qty_mode 'product' (POS): qty sudah dalam satuan produk. Berat (kg) maks 2 desimal; pcs dan paket bilangan bulat.
 *   qty_mode 'ons'   (Transaksi Manual): berat diketik dalam ons (÷10 = kg, kg maks 2 desimal);
 *                    pcs dan paket diketik dalam pcs bulat.
 */
function pos_effective_qty(array $p, float $qty, int $idx, string $qtyMode): float
{
    if (pos_is_weight($p)) {
        $kg = $qtyMode === 'ons' ? round($qty / 10, 6) : $qty;
        if (abs($kg * 100 - round($kg * 100)) > 0.000001) {
            pos_fail_validation("items[$idx].qty", "Berat {$p['name']} maksimal 2 desimal (0,01 kg).");
        }
        if ($kg > 999.99) {
            pos_fail_validation("items[$idx].qty", "Berat {$p['name']} maksimal 999,99 kg per baris.");
        }
        return $kg;
    }
    if (abs($qty - round($qty)) > 0.000001) {
        pos_fail_validation("items[$idx].qty", "{$p['name']} harus berupa bilangan bulat.");
    }
    if (round($qty) > 9999) {
        pos_fail_validation("items[$idx].qty", "Jumlah {$p['name']} maksimal 9999 pcs per baris.");
    }
    return (float) round($qty);
}

function pos_money($raw, string $field): float
{
    if ($raw === null || $raw === '') {
        return 0.0;
    }
    if (!is_numeric($raw) || (float) $raw < 0) {
        pos_fail_validation($field, 'Nilai uang tidak valid.');
    }
    return round((float) $raw, 2);
}

/** Tanggal transaksi: kosong = null (NOW()). Harus tidak di masa depan dan maksimal 30 hari ke belakang. */
function pos_resolve_created_at(?string $raw): ?string
{
    if ($raw === null || trim($raw) === '') {
        return null;
    }
    $raw = trim($raw);
    $dt = DateTime::createFromFormat('Y-m-d\TH:i', $raw)
        ?: DateTime::createFromFormat('Y-m-d H:i:s', $raw)
        ?: DateTime::createFromFormat('Y-m-d H:i', $raw);
    if (!$dt) {
        pos_fail_validation('transaction_time', 'Format waktu transaksi tidak valid.');
    }
    $ts = $dt->getTimestamp();
    if ($ts > time()) {
        pos_fail_validation('transaction_time', 'Waktu transaksi tidak boleh di masa depan.');
    }
    // LAPAK-TB L-02: semua kanal — tidak boleh mencatat ke tahun lalu (pesanan tahun lalu terkunci/view-only).
    $txYear = (int) $dt->format('Y');
    if ($txYear < (int) date('Y') && function_exists('fiscal_year_closed_global') && fiscal_year_closed_global($txYear)) {
        pos_fail_validation('transaction_time', "Tahun buku $txYear sudah ditutup. Transaksi tidak dapat dicatat di tahun tersebut.");
    }
    if ($txYear < (int) date('Y')) {
        pos_fail_validation('transaction_time', 'Tanggal transaksi tidak boleh berasal dari tahun lalu (' . $txYear . '). Pesanan tahun lalu hanya bisa dilihat.');
    }
    if ($ts < time() - 30 * 86400) {
        pos_fail_validation('transaction_time', 'Transaksi hanya boleh dicatat maksimal 30 hari ke belakang.');
    }
    return $dt->format('Y-m-d H:i:s');
}

/**
 * Menentukan pelanggan (tanpa menulis DB). Bentuk:
 *   ['customer_id' => int]                       pelanggan lama
 *   ['new' => ['name','phone','address']]        pelanggan baru (hanya jika $allowNew)
 *   ['walkin_name' => string] atau null          walk-in
 */
function pos_resolve_customer(mysqli $conn, $raw, bool $allowNew): array
{
    if (is_array($raw) && array_key_exists('new', $raw)) {
        if (!$allowNew) {
            pos_fail_validation('customer', 'Pelanggan baru hanya bisa dibuat dari Transaksi Manual.');
        }
        $n = is_array($raw['new']) ? $raw['new'] : [];
        $name = trim((string) ($n['name'] ?? ''));
        $phone = format_phone((string) ($n['phone'] ?? ''));
        $address = trim((string) ($n['address'] ?? ''));
        if ($name === '' || $phone === '') {
            pos_fail_validation('customer', 'Nama dan Telepon pelanggan wajib diisi.');
        }
        if (!preg_match('/^(08|628|8)\d{7,12}$/', $phone)) {
            pos_fail_validation('customer', 'Format Nomor WhatsApp pelanggan tidak valid! Harus berupa nomor Indonesia yang benar (contoh: 08123456789) dengan panjang 9 hingga 14 angka.');
        }
        return [
            'type' => 'create',
            'name' => mb_substr($name, 0, 100),
            'phone' => $phone,
            'address' => mb_substr($address, 0, 500),
        ];
    }

    if (is_array($raw) && array_key_exists('customer_id', $raw)) {
        $cid = filter_var($raw['customer_id'], FILTER_VALIDATE_INT);
        if ($cid === false || $cid <= 0) {
            pos_fail_validation('customer.customer_id', 'Pelanggan tidak ditemukan.');
        }
        $stmt = $conn->prepare('SELECT id, name, phone, address FROM customers WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $cid);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) {
            pos_fail_validation('customer.customer_id', 'Pelanggan tidak ditemukan.');
        }
        return [
            'type' => 'existing',
            'customer_id' => (int) $row['id'],
            'name' => mb_substr((string) $row['name'], 0, 100),
            'phone' => $row['phone'] ?? '-',
            'address' => $row['address'] ?? '-',
        ];
    }

    $name = is_array($raw) && isset($raw['walkin_name']) ? trim((string) $raw['walkin_name']) : '';
    if ($name === '') {
        $name = 'Walk-in Guest';
    }
    return [
        'type' => 'walkin',
        'name' => mb_substr($name, 0, 100),
        'phone' => '-',
        'address' => '-',
    ];
}

/** Dipanggil di dalam transaksi DB. Pelanggan baru dicari dulu berdasarkan nomor, baru dibuat. */
function pos_finalize_customer(mysqli $conn, array $plan): array
{
    if ($plan['type'] !== 'create') {
        return [
            'customer_id' => $plan['customer_id'] ?? null,
            'name' => $plan['name'],
            'phone' => $plan['phone'] ?? '-',
            'address' => $plan['address'] ?? '-',
        ];
    }
    $stmt = $conn->prepare('SELECT id FROM customers WHERE phone = ? LIMIT 1');
    $stmt->bind_param('s', $plan['phone']);
    $stmt->execute();
    $found = $stmt->get_result()->fetch_assoc();
    if ($found) {
        $custId = (int) $found['id'];
    } else {
        $ins = $conn->prepare("INSERT INTO customers (name, phone, address, email) VALUES (?, ?, ?, '')");
        $ins->bind_param('sss', $plan['name'], $plan['phone'], $plan['address']);
        $ins->execute();
        $custId = (int) $conn->insert_id;
    }
    return [
        'customer_id' => $custId,
        'name' => $plan['name'],
        'phone' => $plan['phone'],
        'address' => $plan['address'],
    ];
}

function pos_find_by_key(mysqli $conn, string $key): ?array
{
    $stmt = $conn->prepare('SELECT id, order_number, total_amount, amount_received FROM orders WHERE pos_request_key = ? LIMIT 1');
    $stmt->bind_param('s', $key);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

function pos_result(array $o, bool $duplicate): array
{
    $total = round((float) $o['total_amount'], 2);
    $received = $o['amount_received'] === null ? null : round((float) $o['amount_received'], 2);
    return [
        'order_id' => (int) $o['id'],
        'order_number' => $o['order_number'],
        'total' => $total,
        'amount_received' => $received,
        'change' => $received === null ? null : round(max(0, $received - $total), 2),
        'duplicate' => $duplicate,
    ];
}

/** Kunci produk (FOR UPDATE) dalam satu query, hasil berindeks product id. */
function pos_lock_products(mysqli $conn, array $ids): array
{
    if (!$ids) {
        return [];
    }
    $in = implode(',', array_map('intval', $ids));
    // Kunci hanya baris products (tanpa JOIN), lalu nama kategori dibaca terpisah tanpa kunci.
    // Dulu "FOR UPDATE OF p" (sintaks MySQL 8) — gagal di MariaDB (XAMPP lokal 10.4). Perilaku kunci sama.
    $res = $conn->query(
        "SELECT p.id, p.name, p.price, p.buy_price, p.stock, p.unit, p.is_package, p.status, p.category_id
         FROM products p
         WHERE p.id IN ($in)
         ORDER BY p.id
         FOR UPDATE"
    );
    $out = [];
    $catIds = [];
    while ($r = $res->fetch_assoc()) {
        $out[(int) $r['id']] = $r;
        if ($r['category_id'] !== null) {
            $catIds[(int) $r['category_id']] = true;
        }
    }
    $catNames = [];
    if ($catIds) {
        $cres = $conn->query('SELECT id, name FROM categories WHERE id IN (' . implode(',', array_keys($catIds)) . ')');
        while ($c = $cres->fetch_assoc()) {
            $catNames[(int) $c['id']] = $c['name'];
        }
    }
    foreach ($out as $id => $r) {
        $out[$id]['category_name'] = $r['category_id'] !== null ? ($catNames[(int) $r['category_id']] ?? null) : null;
        unset($out[$id]['category_id']);
    }
    return $out;
}

/** [package_id => [ ['product_id', 'name', 'unit', 'quantity'], ... ]] */
function pos_package_components(mysqli $conn, array $pkgIds): array
{
    if (!$pkgIds) {
        return [];
    }
    $in = implode(',', array_map('intval', $pkgIds));
    $res = $conn->query(
        "SELECT pi.package_id, pi.product_id, pi.quantity, p.name, p.unit
         FROM package_items pi
         JOIN products p ON p.id = pi.product_id
         WHERE pi.package_id IN ($in)"
    );
    $out = [];
    while ($r = $res->fetch_assoc()) {
        $out[(int) $r['package_id']][] = [
            'product_id' => (int) $r['product_id'],
            'name' => $r['name'],
            'unit' => $r['unit'],
            'quantity' => (float) $r['quantity'],
        ];
    }
    return $out;
}

/** [category => [ ['min' => float, 'dpk' => float], ... ]], urut dari ambang terbesar. */
function pos_wholesale_rules(mysqli $conn): array
{
    $res = $conn->query(
        'SELECT category_name, min_weight_kg, discount_per_kg FROM wholesale_rules WHERE is_active = 1 ORDER BY min_weight_kg DESC'
    );
    $out = [];
    while ($r = $res->fetch_assoc()) {
        $out[$r['category_name']][] = [
            'min' => (float) $r['min_weight_kg'],
            'dpk' => (float) $r['discount_per_kg'],
        ];
    }
    return $out;
}
