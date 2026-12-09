<?php
// admin/reports/annual_export.php?year=YYYY — unduh Laporan-Tahunan-Lapak-Bangsawan-YYYY.xlsx (LAPAK-TB, TB-3).
// Angka sheet "Ringkasan" memakai rumus yang SAMA dengan admin/reports/profit_loss.php (per bulan),
// "Konsinyasi" mengikuti admin/reports/consignment_report.php. Filter tanggal: rentang setengah-terbuka.
require("../auth_session.php");
require_once dirname(dirname(__DIR__)) . "/config/init.php";
require_once ROOT_PATH . "helpers/xlsx_writer.php";

$curYear = (int) date('Y');
$year = isset($_GET['year']) && preg_match('/^\d{4}$/', (string) $_GET['year']) ? (int) $_GET['year'] : (int) period_get()['year'];
if ($year < PERIOD_MIN_YEAR || $year > $curYear + 1) {
    header('Location: ' . BASE_URL . 'admin/reports/profit_loss?error=' . urlencode('Tahun laporan tidak valid.'));
    exit;
}

$monthNames = period_month_names();
$yRange = period_range(['year' => $year, 'month' => 0]);
$from = $yRange['from'];
$to = $yRange['to'];
$fromDate = $yRange['from_date'];
$toDate = $yRange['to_date'];

function ae_fetch_all(mysqli $conn, string $sql, string $types, array $params): array
{
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function ae_by_month(array $rows, string $col): array
{
    $out = array_fill(1, 12, 0.0);
    foreach ($rows as $r) {
        $out[(int) $r['m']] = (float) $r[$col];
    }
    return $out;
}

try {
    // ============================================================
    // Sheet 1: Ringkasan per bulan (rumus = profit_loss.php)
    // ============================================================
    $itemTotalsJoin = "LEFT JOIN (SELECT order_id, SUM(subtotal) AS product_total FROM order_items GROUP BY order_id) item_totals ON o.id = item_totals.order_id";

    // 1. Omset produk (order_items.subtotal)
    $productRevenue = ae_by_month(ae_fetch_all($conn,
        "SELECT MONTH(o.created_at) AS m, COALESCE(SUM(oi.subtotal), 0) AS total
           FROM order_items oi JOIN orders o ON oi.order_id = o.id
          WHERE o.status = 'completed' AND o.created_at >= ? AND o.created_at < ?
          GROUP BY m", 'ss', [$from, $to]), 'total');

    // 2. Pendapatan ongkir, 3. diskon manual + sistem, 4. total dibayar, 10. jumlah pesanan
    $orderAgg = ae_fetch_all($conn,
        "SELECT MONTH(o.created_at) AS m,
                COUNT(*) AS order_count,
                COALESCE(SUM(o.total_amount), 0) AS gross_revenue,
                COALESCE(SUM(CASE WHEN COALESCE(o.shipping_cost, 0) > 0 THEN o.shipping_cost
                                  ELSE GREATEST(o.total_amount - COALESCE(item_totals.product_total, 0) + COALESCE(o.manual_discount, 0), 0) END), 0) AS shipping_income,
                COALESCE(SUM(COALESCE(o.manual_discount, 0)), 0) AS manual_discount,
                COALESCE(SUM(GREATEST(COALESCE(item_totals.product_total, 0) + COALESCE(o.shipping_cost, 0) - o.total_amount - COALESCE(o.manual_discount, 0), 0)), 0) AS system_discount
           FROM orders o $itemTotalsJoin
          WHERE o.status = 'completed' AND o.created_at >= ? AND o.created_at < ?
          GROUP BY m", 'ss', [$from, $to]);
    $orderCount = ae_by_month($orderAgg, 'order_count');
    $grossRevenue = ae_by_month($orderAgg, 'gross_revenue');
    $shippingIncome = ae_by_month($orderAgg, 'shipping_income');
    $manualDiscount = ae_by_month($orderAgg, 'manual_discount');
    $systemDiscount = ae_by_month($orderAgg, 'system_discount');

    // 5. HPP dengan fallback harga beli produk
    $hpp = ae_by_month(ae_fetch_all($conn,
        "SELECT MONTH(o.created_at) AS m, COALESCE(SUM(oi.weight * COALESCE(NULLIF(oi.buy_price, 0), p.buy_price, 0)), 0) AS total
           FROM order_items oi LEFT JOIN products p ON oi.product_id = p.id JOIN orders o ON oi.order_id = o.id
          WHERE o.status = 'completed' AND o.created_at >= ? AND o.created_at < ?
          GROUP BY m", 'ss', [$from, $to]), 'total');

    // 7. Biaya operasional
    $expenses = ae_by_month(ae_fetch_all($conn,
        "SELECT MONTH(expense_date) AS m, COALESCE(SUM(amount), 0) AS total
           FROM operational_expenses WHERE expense_date >= ? AND expense_date < ?
          GROUP BY m", 'ss', [$fromDate, $toDate]), 'total');

    $summaryRows = [];
    $tot = array_fill(0, 10, 0.0);
    for ($m = 1; $m <= 12; $m++) {
        $discount = $manualDiscount[$m] + $systemDiscount[$m];
        $grossProfit = $productRevenue[$m] - $discount - $hpp[$m];          // Laba Kotor (profit_loss.php)
        $netProfit = $grossProfit + $shippingIncome[$m] - $expenses[$m];     // Laba Bersih (profit_loss.php)
        $vals = [(int) $orderCount[$m], $productRevenue[$m], $discount, $shippingIncome[$m], $grossRevenue[$m],
            $hpp[$m], $grossProfit, $expenses[$m], $netProfit];
        foreach ($vals as $i => $v) {
            $tot[$i] += $v;
        }
        $summaryRows[] = array_merge([$monthNames[$m]], $vals);
    }
    $summaryRows[] = array_merge(['TOTAL ' . $year], [(int) $tot[0]], array_slice($tot, 1, 8));

    // ============================================================
    // Sheet 2: Pesanan (semua status) dalam tahun
    // ============================================================
    $orders = ae_fetch_all($conn,
        "SELECT o.created_at, o.order_number, o.channel, o.customer_name, o.customer_phone, o.status, o.payment_method, o.payment_status,
                COALESCE(item_totals.product_total, 0) AS subtotal,
                COALESCE(o.manual_discount, 0) AS manual_discount,
                GREATEST(COALESCE(item_totals.product_total, 0) + COALESCE(o.shipping_cost, 0) - o.total_amount - COALESCE(o.manual_discount, 0), 0) AS system_discount,
                CASE WHEN COALESCE(o.shipping_cost, 0) > 0 THEN o.shipping_cost
                     ELSE GREATEST(o.total_amount - COALESCE(item_totals.product_total, 0) + COALESCE(o.manual_discount, 0), 0) END AS shipping,
                o.total_amount
           FROM orders o $itemTotalsJoin
          WHERE o.created_at >= ? AND o.created_at < ?
          ORDER BY o.created_at ASC, o.id ASC", 'ss', [$from, $to]);
    $channelLabel = ['online' => 'Online', 'manual' => 'Manual', 'pos' => 'POS'];
    $statusLabel = ['pending' => 'Menunggu', 'confirmed' => 'Dikonfirmasi', 'ready_to_ship' => 'Siap Kirim', 'shipped' => 'Dikirim',
        'delivered' => 'Terkirim', 'completed' => 'Selesai', 'cancelled' => 'Dibatalkan'];
    $orderRows = [];
    foreach ($orders as $o) {
        $orderRows[] = [
            substr((string) $o['created_at'], 0, 16),
            (string) $o['order_number'],
            $channelLabel[$o['channel']] ?? (string) $o['channel'],
            (string) $o['customer_name'],
            $statusLabel[$o['status']] ?? (string) $o['status'],
            (string) $o['payment_method'],
            (float) $o['subtotal'],
            (float) $o['manual_discount'] + (float) $o['system_discount'],
            (float) $o['shipping'],
            (float) $o['total_amount'],
        ];
    }

    // ============================================================
    // Sheet 3: Item Terjual (pesanan selesai), per produk
    // ============================================================
    $items = ae_fetch_all($conn,
        "SELECT oi.product_name, MAX(p.unit) AS unit, SUM(oi.weight) AS qty, SUM(oi.subtotal) AS revenue,
                SUM(oi.weight * COALESCE(NULLIF(oi.buy_price, 0), p.buy_price, 0)) AS hpp
           FROM order_items oi LEFT JOIN products p ON oi.product_id = p.id JOIN orders o ON oi.order_id = o.id
          WHERE o.status = 'completed' AND o.created_at >= ? AND o.created_at < ?
          GROUP BY oi.product_name
          ORDER BY revenue DESC", 'ss', [$from, $to]);
    $itemRows = [];
    $itTot = [0.0, 0.0, 0.0];
    foreach ($items as $it) {
        $rev = (float) $it['revenue'];
        $h = (float) $it['hpp'];
        $itemRows[] = [(string) $it['product_name'], (string) ($it['unit'] ?: 'kg'), (float) $it['qty'], $rev, $h, $rev - $h];
        $itTot[0] += $rev;
        $itTot[1] += $h;
        $itTot[2] += $rev - $h;
    }
    $itemRows[] = ['TOTAL', '', '', $itTot[0], $itTot[1], $itTot[2]];

    // ============================================================
    // Sheet 4: Biaya Operasional
    // ============================================================
    $exp = ae_fetch_all($conn,
        "SELECT expense_date, category, description, amount FROM operational_expenses
          WHERE expense_date >= ? AND expense_date < ? ORDER BY expense_date ASC, id ASC", 'ss', [$fromDate, $toDate]);
    $expRows = [];
    $expTot = 0.0;
    foreach ($exp as $e) {
        $expRows[] = [(string) $e['expense_date'], (string) $e['category'], (string) ($e['description'] ?? ''), (float) $e['amount']];
        $expTot += (float) $e['amount'];
    }
    $expRows[] = ['TOTAL', '', '', $expTot];

    // ============================================================
    // Sheet 5: Konsinyasi per bulan (logika consignment_report.php)
    // ============================================================
    $consRows = [];
    $cTot = [0.0, 0.0, 0.0];
    for ($m = 1; $m <= 12; $m++) {
        $r = period_range(['year' => $year, 'month' => $m]);
        $rows = ae_fetch_all($conn,
            "SELECT p.name AS product_name, p.unit, p.buy_price AS partner_price, pt.name AS partner_name,
                    SUM(oi.weight) AS total_qty_sold, SUM(oi.subtotal) AS total_revenue_real, SUM(oi.weight * p.buy_price) AS total_debt
               FROM products p
               JOIN partners pt ON p.partner_id = pt.id
               JOIN order_items oi ON p.id = oi.product_id
               JOIN orders o ON oi.order_id = o.id
              WHERE p.product_type = 'consignment' AND o.status = 'completed'
                AND o.created_at >= ? AND o.created_at < ?
              GROUP BY p.id
              ORDER BY pt.name ASC, p.name ASC", 'ss', [$r['from'], $r['to']]);
        foreach ($rows as $c) {
            $rev = (float) $c['total_revenue_real'];
            $debt = (float) $c['total_debt'];
            $profit = $rev - $debt;
            $consRows[] = [$monthNames[$m], (string) $c['partner_name'], (string) $c['product_name'], (string) ($c['unit'] ?: 'kg'),
                (float) $c['total_qty_sold'], (float) $c['partner_price'], $rev, $debt, $profit];
            $cTot[0] += $rev;
            $cTot[1] += $debt;
            $cTot[2] += $profit;
        }
    }
    $consRows[] = ['TOTAL', '', '', '', '', '', $cTot[0], $cTot[1], $cTot[2]];

    // ============================================================
    // Tulis xlsx
    // ============================================================
    $x = new XlsxWriter();
    $x->addSheet('Ringkasan',
        ['Bulan', 'Pesanan Selesai', 'Omset Produk', 'Diskon', 'Pendapatan Ongkir', 'Total Dibayar Pelanggan', 'HPP', 'Laba Kotor', 'Biaya Operasional', 'Laba Bersih'],
        $summaryRows,
        ['formats' => [1 => 'int', 2 => 'int', 3 => 'int', 4 => 'int', 5 => 'int', 6 => 'int', 7 => 'int', 8 => 'int', 9 => 'int'], 'total_row' => true]);
    $x->addSheet('Pesanan',
        ['Tanggal', 'Nomor Pesanan', 'Kanal', 'Pelanggan', 'Status', 'Metode Bayar', 'Subtotal', 'Diskon', 'Ongkir', 'Total'],
        $orderRows,
        ['formats' => [0 => 'text', 1 => 'text', 6 => 'int', 7 => 'int', 8 => 'int', 9 => 'int']]);
    $x->addSheet('Item Terjual',
        ['Produk', 'Satuan', 'Qty/Berat', 'Pendapatan', 'HPP', 'Laba Kotor'],
        $itemRows,
        ['formats' => [2 => 'dec', 3 => 'int', 4 => 'int', 5 => 'int'], 'total_row' => true]);
    $x->addSheet('Biaya Operasional',
        ['Tanggal', 'Kategori', 'Keterangan', 'Jumlah'],
        $expRows,
        ['formats' => [0 => 'text', 3 => 'int'], 'total_row' => true, 'max_width' => 60]);
    $x->addSheet('Konsinyasi',
        ['Bulan', 'Mitra', 'Produk', 'Satuan', 'Qty Terjual', 'Harga Mitra (kini)', 'Pendapatan', 'Utang ke Mitra', 'Laba Internal'],
        $consRows,
        ['formats' => [4 => 'dec', 5 => 'int', 6 => 'int', 7 => 'int', 8 => 'int'], 'total_row' => true]);

    if (function_exists('log_activity')) {
        log_activity('EXPORT_ANNUAL_REPORT', "Mengunduh laporan tahunan $year (xlsx)");
    }
    $x->download("Laporan-Tahunan-Lapak-Bangsawan-$year.xlsx");
} catch (Throwable $e) {
    error_log('annual_export: ' . $e->getMessage());
    header('Location: ' . BASE_URL . 'admin/reports/profit_loss?error=' . urlencode('Gagal membuat laporan tahunan. Silakan coba lagi.'));
    exit;
}
