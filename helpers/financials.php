<?php
/** Shared financial report definitions. Income is recognized by order creation date. */
if (!function_exists('financial_final_status_sql')) {
    function financial_final_status_sql(string $alias = 'o'): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $alias)) {
            throw new InvalidArgumentException('Invalid SQL alias');
        }
        return "{$alias}.status IN ('completed','delivered')";
    }
}

if (!function_exists('financial_hpp_expression')) {
    /** Use the sale-time cost, then the current product cost when no sale-time value was saved. */
    function financial_hpp_expression(string $itemAlias = 'oi', string $productAlias = 'p'): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $itemAlias)) {
            throw new InvalidArgumentException('Invalid SQL alias');
        }
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $productAlias)) {
            throw new InvalidArgumentException('Invalid SQL alias');
        }
        return "({$itemAlias}.weight * COALESCE(NULLIF({$itemAlias}.buy_price, 0), NULLIF({$productAlias}.buy_price, 0), 0))";
    }
}

if (!function_exists('financial_partner_cost_expression')) {
    function financial_partner_cost_expression(string $itemAlias = 'oi', string $productAlias = 'prod'): string
    {
        return financial_hpp_expression($itemAlias, $productAlias);
    }
}

if (!function_exists('financial_is_inventory_purchase')) {
    function financial_is_inventory_purchase(string $category): bool
    {
        return mb_strtolower(trim($category), 'UTF-8') === 'pembelian bahan baku';
    }
}

if (!function_exists('financial_net_profit')) {
    function financial_net_profit(float $productRevenue, float $discount, float $hpp, float $shippingIncome, float $courierCost, float $operationalExpenses): float
    {
        return round($productRevenue - $discount - $hpp + $shippingIncome - $courierCost - $operationalExpenses, 2);
    }
}

if (!function_exists('financial_has_courier_cost_column')) {
    /** Cache column check so deploys before phinx migrate do not crash reports. */
    function financial_has_courier_cost_column(mysqli $conn): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $res = $conn->query("SHOW COLUMNS FROM orders LIKE 'courier_cost'");
            $cached = $res instanceof mysqli_result && $res->num_rows > 0;
        } catch (Throwable $e) {
            error_log('financial_has_courier_cost_column: ' . $e->getMessage());
            $cached = false;
        }
        return $cached;
    }
}

if (!function_exists('financial_shipping_income_expr')) {
    function financial_shipping_income_expr(string $o = 'o', string $it = 'it'): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $o) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $it)) {
            throw new InvalidArgumentException('Invalid SQL alias');
        }
        return "CASE WHEN COALESCE({$o}.shipping_cost,0)>0 THEN {$o}.shipping_cost ELSE GREATEST({$o}.total_amount-COALESCE({$it}.product_total,0)+COALESCE({$o}.manual_discount,0),0) END";
    }
}

if (!function_exists('financial_discount_expr')) {
    function financial_discount_expr(string $o = 'o', string $it = 'it'): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $o) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $it)) {
            throw new InvalidArgumentException('Invalid SQL alias');
        }
        return "COALESCE({$o}.manual_discount,0)+GREATEST(COALESCE({$it}.product_total,0)+COALESCE({$o}.shipping_cost,0)-{$o}.total_amount-COALESCE({$o}.manual_discount,0),0)";
    }
}

if (!function_exists('financial_missing_courier_expr')) {
    /** Count only final orders with shipping > 0 or courier tracking/biteship id. */
    function financial_missing_courier_expr(string $o = 'o', string $it = 'it'): string
    {
        $ship = financial_shipping_income_expr($o, $it);
        return "CASE WHEN {$o}.courier_cost IS NULL AND (({$ship}) > 0 OR COALESCE(NULLIF(TRIM({$o}.biteship_order_id),''), NULLIF(TRIM({$o}.tracking_id),'')) IS NOT NULL) THEN 1 ELSE 0 END";
    }
}

if (!function_exists('financial_period_totals')) {
    /** Shared P&L aggregation for a half-open order timestamp and expense date range. */
    function financial_period_totals(mysqli $conn, string $from, string $to, string $expenseFrom, string $expenseTo): array
    {
        $status = financial_final_status_sql('o');
        $hasCourier = financial_has_courier_cost_column($conn);
        $shipExpr = financial_shipping_income_expr('o', 'it');
        $discExpr = financial_discount_expr('o', 'it');
        $courierSelect = $hasCourier
            ? "COALESCE(SUM(COALESCE(o.courier_cost,0)),0) AS courier_cost, COALESCE(SUM(" . financial_missing_courier_expr('o', 'it') . "),0) AS missing_courier_orders"
            : "0 AS courier_cost, 0 AS missing_courier_orders";

        $hppExpr = financial_hpp_expression('oi', 'p');
        $stmt = $conn->prepare("SELECT COALESCE(SUM(oi.subtotal),0) AS product_revenue,
            COALESCE(SUM({$hppExpr}),0) AS hpp,
            COALESCE(SUM(CASE WHEN (oi.buy_price IS NULL OR oi.buy_price = 0) AND COALESCE(p.buy_price,0) > 0 THEN 1 ELSE 0 END),0) AS estimated_cost_items,
            COALESCE(SUM(CASE WHEN (oi.buy_price IS NULL OR oi.buy_price = 0) AND COALESCE(p.buy_price,0) <= 0 THEN 1 ELSE 0 END),0) AS no_cost_items
            FROM order_items oi LEFT JOIN products p ON p.id=oi.product_id JOIN orders o ON o.id=oi.order_id WHERE {$status} AND o.created_at>=? AND o.created_at<?");
        $stmt->bind_param('ss', $from, $to);
        $stmt->execute();
        $items = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        $stmt = $conn->prepare("SELECT COALESCE(SUM(o.total_amount),0) AS total_paid,
            COALESCE(SUM({$shipExpr}),0) AS shipping_income,
            COALESCE(SUM({$discExpr}),0) AS discount,
            {$courierSelect}
            FROM orders o LEFT JOIN (SELECT order_id,SUM(subtotal) AS product_total FROM order_items GROUP BY order_id) it ON it.order_id=o.id
            WHERE {$status} AND o.created_at>=? AND o.created_at<?");
        $stmt->bind_param('ss', $from, $to);
        $stmt->execute();
        $orders = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        $stmt = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN LOWER(TRIM(category))='pembelian bahan baku' THEN amount ELSE 0 END),0) AS inventory_purchase,
            COALESCE(SUM(CASE WHEN LOWER(TRIM(category))<>'pembelian bahan baku' THEN amount ELSE 0 END),0) AS operational_expenses
            FROM operational_expenses WHERE expense_date>=? AND expense_date<?");
        $stmt->bind_param('ss', $expenseFrom, $expenseTo);
        $stmt->execute();
        $expenses = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        return array_merge(array_map('floatval', $items), array_map('floatval', $orders), array_map('floatval', $expenses));
    }
}
