<?php

use Phinx\Migration\AbstractMigration;

/**
 * Dukungan periode Tahun/Bulan (LAPAK-TB).
 * - order_sequences: penomoran pesanan LB-YYYY-NNNNN per tahun (atomik via LAST_INSERT_ID di helpers/order_number.php).
 * - Index rentang tanggal untuk filter periode: orders.created_at dan operational_expenses.expense_date.
 * Non-destruktif: tidak mengubah data. Tanpa fitur yang butuh shell (aman untuk db/deploy_migrate.php).
 */
class YearPeriodSupport extends AbstractMigration
{
    private const ORDERS_INDEX = 'idx_orders_created_at';
    private const EXPENSES_INDEX = 'idx_expenses_date';

    public function up(): void
    {
        if (!$this->hasTable('order_sequences')) {
            $this->table('order_sequences', [
                'id' => false,
                'primary_key' => ['year'],
                'engine' => 'InnoDB',
                'encoding' => 'utf8mb4',
                'collation' => 'utf8mb4_general_ci',
                'comment' => 'Nomor urut pesanan per tahun (LB-YYYY-NNNNN)',
            ])
                ->addColumn('year', 'smallinteger', [
                    'signed' => false,
                    'null' => false,
                    'identity' => false,
                ])
                ->addColumn('last_no', 'integer', [
                    'signed' => false,
                    'null' => false,
                    'default' => 0,
                ])
                ->addColumn('updated_at', 'timestamp', [
                    'null' => false,
                    'default' => 'CURRENT_TIMESTAMP',
                    'update' => 'CURRENT_TIMESTAMP',
                ])
                ->create();
        }

        $orders = $this->table('orders');
        if (!$orders->hasIndex(['created_at']) && !$orders->hasIndexByName(self::ORDERS_INDEX)) {
            $orders->addIndex(['created_at'], ['name' => self::ORDERS_INDEX])->update();
        }

        $expenses = $this->table('operational_expenses');
        if (!$expenses->hasIndex(['expense_date']) && !$expenses->hasIndexByName(self::EXPENSES_INDEX)) {
            $expenses->addIndex(['expense_date'], ['name' => self::EXPENSES_INDEX])->update();
        }
    }

    public function down(): void
    {
        // Hanya index bernama milik migrasi ini yang dihapus; index lain pada kolom yang sama tidak disentuh.
        $expenses = $this->table('operational_expenses');
        if ($expenses->hasIndexByName(self::EXPENSES_INDEX)) {
            $expenses->removeIndexByName(self::EXPENSES_INDEX)->update();
        }

        $orders = $this->table('orders');
        if ($orders->hasIndexByName(self::ORDERS_INDEX)) {
            $orders->removeIndexByName(self::ORDERS_INDEX)->update();
        }

        if ($this->hasTable('order_sequences')) {
            $this->table('order_sequences')->drop()->save();
        }
    }
}
