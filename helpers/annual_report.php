<?php
// helpers/annual_report.php — ringkasan & xlsx laporan tahunan (LAPAK-CB, CB-2).
// Logika dipindah dari admin/reports/annual_export.php agar dipakai juga oleh penutupan buku (fiscal_close).
// Rumus Ringkasan = admin/reports/profit_loss.php; Konsinyasi = admin/reports/consignment_report.php.
// Dependensi: helpers/period.php (period_range, period_month_names), helpers/xlsx_writer.php (XlsxWriter).

if (!function_exists('annual_fetch_all')) {
    function annual_fetch_all(mysqli $conn, string $sql, string $types, array $params): array
    {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
}

if (!function_exists('annual_by_month')) {
    function annual_by_month(array $rows, string $col): array
    {
        $out = array_fill(1, 12, 0.0);
        foreach ($rows as $r) {
            $out[(int) $r['m']] = (float) $r[$col];
        }
        return $out;
    }
}

if (!function_exists('annual_summary')) {
    /**
     * Ringkasan tahunan (semua sheet laporan). Hasil: ['year', 'period', 'totals', 'sheets' => [ ['name','headers','rows','opts'] ... ]].
     * Hanya membaca DB. Dipakai untuk unduhan biasa dan snapshot tutup buku (summary_json).
     */
    function annual_summary(mysqli $conn, int $year): array
    {
        $monthNames = period_month_names();
        $yRange = period_range(['year' => $year, 'month' => 0]);
        $from = $yRange['from'];
        $to = $yRange['to'];
        $fromDate = $yRange['from_date'];
        $toDate = $yRange['to_date'];
        $itemTotalsJoin = "LEFT JOIN (SELECT order_id, SUM(subtotal) AS product_total FROM order_items GROUP BY order_id) item_totals ON o.id = item_totals.order_id";
        $finalStatus = financial_final_status_sql('o');
        $hppExpr = financial_hpp_expression('oi', 'p');
        $hasCourier = financial_has_courier_cost_column($conn);
        $shipExpr = financial_shipping_income_expr('o', 'item_totals');
        $discExpr = financial_discount_expr('o', 'item_totals');
        $courierSelect = $hasCourier
            ? "COALESCE(SUM(COALESCE(o.courier_cost, 0)), 0) AS courier_cost, COALESCE(SUM(" . financial_missing_courier_expr('o', 'item_totals') . "), 0) AS missing_courier_orders"
            : "0 AS courier_cost, 0 AS missing_courier_orders";

        // ---- Sheet 1: Ringkasan per bulan (rumus = profit_loss.php) ----
        $productRevenue = annual_by_month(annual_fetch_all($conn,
            "SELECT MONTH(o.created_at) AS m, COALESCE(SUM(oi.subtotal), 0) AS total
               FROM order_items oi JOIN orders o ON oi.order_id = o.id
              WHERE $finalStatus AND o.created_at >= ? AND o.created_at < ?
              GROUP BY m", 'ss', [$from, $to]), 'total');

        $orderAgg = annual_fetch_all($conn,
            "SELECT MONTH(o.created_at) AS m,
                    COUNT(*) AS order_count,
                    COALESCE(SUM(o.total_amount), 0) AS gross_revenue,
                    COALESCE(SUM($shipExpr), 0) AS shipping_income,
                    COALESCE(SUM($discExpr), 0) AS discount,
                    $courierSelect
               FROM orders o $itemTotalsJoin
              WHERE $finalStatus AND o.created_at >= ? AND o.created_at < ?
              GROUP BY m", 'ss', [$from, $to]);
        $orderCount = annual_by_month($orderAgg, 'order_count');
        $grossRevenue = annual_by_month($orderAgg, 'gross_revenue');
        $shippingIncome = annual_by_month($orderAgg, 'shipping_income');
        $discountByMonth = annual_by_month($orderAgg, 'discount');
        $courierCost = annual_by_month($orderAgg, 'courier_cost');
        $missingCourierOrders = array_sum(array_column($orderAgg, 'missing_courier_orders'));

        $hppAgg = annual_fetch_all($conn,
            "SELECT MONTH(o.created_at) AS m, COALESCE(SUM($hppExpr), 0) AS total,
                    COALESCE(SUM(CASE WHEN (oi.buy_price IS NULL OR oi.buy_price=0) AND COALESCE(p.buy_price,0)>0 THEN 1 ELSE 0 END),0) AS estimated_cost_items,
                    COALESCE(SUM(CASE WHEN (oi.buy_price IS NULL OR oi.buy_price=0) AND COALESCE(p.buy_price,0)<=0 THEN 1 ELSE 0 END),0) AS no_cost_items
               FROM order_items oi LEFT JOIN products p ON oi.product_id = p.id JOIN orders o ON oi.order_id = o.id
              WHERE $finalStatus AND o.created_at >= ? AND o.created_at < ?
              GROUP BY m", 'ss', [$from, $to]);
        $hpp = annual_by_month($hppAgg, 'total');
        $estimatedCostItems = (int) array_sum(array_column($hppAgg, 'estimated_cost_items'));
        $noCostItems = (int) array_sum(array_column($hppAgg, 'no_cost_items'));

        $expenseAgg = annual_fetch_all($conn,
            "SELECT MONTH(expense_date) AS m, COALESCE(SUM(CASE WHEN LOWER(TRIM(category))='pembelian bahan baku' THEN amount ELSE 0 END),0) AS inventory_purchase,
                    COALESCE(SUM(CASE WHEN LOWER(TRIM(category))<>'pembelian bahan baku' THEN amount ELSE 0 END),0) AS total
               FROM operational_expenses WHERE expense_date >= ? AND expense_date < ? GROUP BY m", 'ss', [$fromDate, $toDate]);
        $expenses = annual_by_month($expenseAgg, 'total');
        $inventoryPurchases = annual_by_month($expenseAgg, 'inventory_purchase');

        $summaryRows = [];
        $tot = array_fill(0, 10, 0.0);
        for ($m = 1; $m <= 12; $m++) {
            $discount = $discountByMonth[$m];
            $grossProfit = $productRevenue[$m] - $discount - $hpp[$m];
            $netProfit = financial_net_profit($productRevenue[$m], $discount, $hpp[$m], $shippingIncome[$m], $courierCost[$m], $expenses[$m]);
            $vals = [(int) $orderCount[$m], $productRevenue[$m], $discount, $shippingIncome[$m], $courierCost[$m], $grossRevenue[$m],
                $hpp[$m], $grossProfit, $expenses[$m], $netProfit];
            foreach ($vals as $i => $v) {
                $tot[$i] += $v;
            }
            $summaryRows[] = array_merge([$monthNames[$m]], $vals);
        }
        $summaryRows[] = array_merge(['TOTAL ' . $year], [(int) $tot[0]], array_slice($tot, 1, 9));

        // ---- Sheet 2: Pesanan (semua status) ----
        $courierCol = $hasCourier ? 'o.courier_cost' : 'NULL AS courier_cost';
        $orders = annual_fetch_all($conn,
            "SELECT o.created_at, o.order_number, o.channel, o.customer_name, o.status, o.payment_method,
                    COALESCE(item_totals.product_total, 0) AS subtotal,
                    ($discExpr) AS discount,
                    ($shipExpr) AS shipping,
                    o.total_amount, $courierCol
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
                (float) $o['discount'],
                (float) $o['shipping'],
                (float) $o['total_amount'],
                $o['courier_cost'] === null ? null : (float) $o['courier_cost'],
            ];
        }

        // ---- Sheet 3: Item Terjual (pesanan selesai) ----
        $items = annual_fetch_all($conn,
            "SELECT oi.product_name, MAX(p.unit) AS unit, SUM(oi.weight) AS qty, SUM(oi.subtotal) AS revenue,
                    SUM($hppExpr) AS hpp
               FROM order_items oi LEFT JOIN products p ON oi.product_id = p.id JOIN orders o ON oi.order_id = o.id
              WHERE $finalStatus AND o.created_at >= ? AND o.created_at < ?
              GROUP BY COALESCE(oi.product_id, oi.product_name), oi.product_name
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

        // ---- Sheet 4: Biaya Operasional ----
        $exp = annual_fetch_all($conn,
            "SELECT expense_date, category, description, amount FROM operational_expenses
              WHERE expense_date >= ? AND expense_date < ? ORDER BY expense_date ASC, id ASC", 'ss', [$fromDate, $toDate]);
        $expRows = [];
        $expTot = 0.0;
        $inventoryTotal = 0.0;
        foreach ($exp as $e) {
            if (financial_is_inventory_purchase((string) $e['category'])) {
                $inventoryTotal += (float) $e['amount'];
                $expRows[] = [(string) $e['expense_date'], '[INFO] ' . (string) $e['category'], (string) ($e['description'] ?? ''), (float) $e['amount']];
                continue;
            }
            $expRows[] = [(string) $e['expense_date'], (string) $e['category'], (string) ($e['description'] ?? ''), (float) $e['amount']];
            $expTot += (float) $e['amount'];
        }
        $expRows[] = ['TOTAL', '', '', $expTot];
        if ($inventoryTotal > 0) $expRows[] = ['INFO', 'Pembelian stok — tidak mengurangi laba (sudah tercakup di HPP)', '', $inventoryTotal];

        // ---- Sheet 5: Konsinyasi per bulan (logika consignment_report.php) ----
        $consRows = [];
        $cTot = [0.0, 0.0, 0.0, 0, 0];
        for ($m = 1; $m <= 12; $m++) {
            $r = period_range(['year' => $year, 'month' => $m]);
            $rows = annual_fetch_all($conn,
                "SELECT p.name AS product_name, p.unit, pt.name AS partner_name,
                        SUM(oi.weight) AS total_qty_sold, SUM(oi.subtotal) AS total_revenue_real, SUM(" . financial_partner_cost_expression('oi', 'p') . ") AS total_debt,
                        SUM(CASE WHEN (oi.buy_price IS NULL OR oi.buy_price=0) AND COALESCE(p.buy_price,0)>0 THEN 1 ELSE 0 END) AS estimated_cost_items,
                        SUM(CASE WHEN (oi.buy_price IS NULL OR oi.buy_price=0) AND COALESCE(p.buy_price,0)<=0 THEN 1 ELSE 0 END) AS no_cost_items,
                        CASE WHEN SUM(oi.weight) > 0 THEN SUM(" . financial_partner_cost_expression('oi', 'p') . ") / SUM(oi.weight) ELSE 0 END AS partner_price
                   FROM products p
                   JOIN partners pt ON p.partner_id = pt.id
                   JOIN order_items oi ON p.id = oi.product_id
                   JOIN orders o ON oi.order_id = o.id
                   WHERE p.product_type = 'consignment' AND $finalStatus
                    AND o.created_at >= ? AND o.created_at < ?
                  GROUP BY p.id, p.name, p.unit, pt.name
                  ORDER BY pt.name ASC, p.name ASC", 'ss', [$r['from'], $r['to']]);
            foreach ($rows as $c) {
                $rev = (float) $c['total_revenue_real'];
                $debt = (float) $c['total_debt'];
                $profit = $rev - $debt;
                $consRows[] = [$monthNames[$m], (string) $c['partner_name'], (string) $c['product_name'], (string) ($c['unit'] ?: 'kg'),
                    (float) $c['total_qty_sold'], (float) $c['partner_price'], $rev, $debt, $profit,
                    (int) $c['estimated_cost_items'], (int) $c['no_cost_items']];
                $cTot[0] += $rev;
                $cTot[1] += $debt;
                $cTot[2] += $profit;
                $cTot[3] += (int) $c['estimated_cost_items'];
                $cTot[4] += (int) $c['no_cost_items'];
            }
        }
        $consRows[] = ['TOTAL', '', '', '', '', '', $cTot[0], $cTot[1], $cTot[2], $cTot[3], $cTot[4]];

        return [
            'year' => $year,
            'period' => ['from' => $from, 'to' => $to],
            'totals' => [
                'completed_orders' => (int) $tot[0],
                'product_revenue' => round($tot[1], 2),
                'discount' => round($tot[2], 2),
                'shipping_income' => round($tot[3], 2),
                'courier_cost' => round($tot[4], 2),
                'total_paid' => round($tot[5], 2),
                'hpp' => round($tot[6], 2),
                'gross_profit' => round($tot[7], 2),
                'operational_expenses' => round($tot[8], 2),
                'inventory_purchase' => round(array_sum($inventoryPurchases), 2),
                'missing_courier_orders' => (int) $missingCourierOrders,
                'estimated_cost_items' => $estimatedCostItems,
                'no_cost_items' => $noCostItems,
                'net_profit' => round($tot[9], 2),
            ],
            'sheets' => [
                ['name' => 'Ringkasan',
                    'headers' => ['Bulan', 'Pesanan Selesai', 'Omset Produk', 'Diskon', 'Ongkir Diterima', 'Biaya Kurir', 'Total Dibayar Pelanggan', 'HPP', 'Laba Kotor Produk', 'Biaya Operasional', 'Laba Bersih'],
                    'rows' => $summaryRows,
                    'opts' => ['formats' => [1 => 'int', 2 => 'int', 3 => 'int', 4 => 'int', 5 => 'int', 6 => 'int', 7 => 'int', 8 => 'int', 9 => 'int', 10 => 'int'], 'total_row' => true]],
                ['name' => 'Pesanan',
                    'headers' => ['Tanggal', 'Nomor Pesanan', 'Kanal', 'Pelanggan', 'Status', 'Metode Bayar', 'Subtotal', 'Diskon', 'Ongkir', 'Total', 'Biaya Kurir'],
                    'rows' => $orderRows,
                    'opts' => ['formats' => [0 => 'text', 1 => 'text', 6 => 'int', 7 => 'int', 8 => 'int', 9 => 'int', 10 => 'int']]],
                ['name' => 'Item Terjual',
                    'headers' => ['Produk', 'Satuan', 'Qty/Berat', 'Pendapatan', 'HPP', 'Laba Kotor (sebelum diskon pesanan)'],
                    'rows' => $itemRows,
                    'opts' => ['formats' => [2 => 'dec', 3 => 'int', 4 => 'int', 5 => 'int'], 'total_row' => true]],
                ['name' => 'Biaya Operasional',
                    'headers' => ['Tanggal', 'Kategori', 'Keterangan', 'Jumlah'],
                    'rows' => $expRows,
                    'opts' => ['formats' => [0 => 'text', 3 => 'int'], 'total_row' => true, 'max_width' => 60]],
                ['name' => 'Konsinyasi',
                    'headers' => ['Bulan', 'Mitra', 'Produk', 'Satuan', 'Qty Terjual', 'Harga Mitra Saat Terjual', 'Pendapatan', 'Utang ke Mitra', 'Laba Internal', 'Item Pakai Perkiraan', 'Item Tanpa Modal'],
                    'rows' => $consRows,
                    'opts' => ['formats' => [4 => 'dec', 5 => 'int', 6 => 'int', 7 => 'int', 8 => 'int'], 'total_row' => true]],
                ['name' => 'Catatan Modal',
                    'headers' => ['Keterangan', 'Jumlah Item'],
                    'rows' => [
                        ['Item memakai perkiraan modal dari harga produk', $estimatedCostItems],
                        ['Item tidak punya modal sama sekali, dihitung Rp 0', $noCostItems],
                    ],
                    'opts' => ['formats' => [1 => 'int']]],
            ],
        ];
    }
}

if (!function_exists('annual_write_sheets')) {
    /** Tambahkan semua sheet dari hasil annual_summary() ke XlsxWriter. */
    function annual_write_sheets(XlsxWriter $x, array $summary): void
    {
        foreach ($summary['sheets'] as $s) {
            $x->addSheet($s['name'], $s['headers'], $s['rows'], $s['opts']);
        }
    }
}

if (!function_exists('annual_build_xlsx')) {
    /**
     * Tulis xlsx tahunan ke $dest_path. $summary opsional (dipakai ulang bila sudah dihitung).
     * Melempar RuntimeException bila gagal menulis.
     */
    function annual_build_xlsx(mysqli $conn, int $year, string $dest_path, ?array $summary = null): void
    {
        $summary = $summary ?? annual_summary($conn, $year);
        $x = new XlsxWriter();
        annual_write_sheets($x, $summary);
        $x->save($dest_path);
    }
}
