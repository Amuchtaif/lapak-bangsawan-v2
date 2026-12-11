<?php

use Phinx\Migration\AbstractMigration;

/**
 * Pre-Order ayam + Delivery Order (PODO-01).
 * - orders.delivery_date / is_preorder
 * - order_items.requires_weighing / ordered_weight
 * - delivery_orders (1 pesanan = 1 DO) dan do_sequences (DO-YYYY-NNNNN, reset per tahun)
 * Non-destruktif dan idempoten: kolom/index/tabel dibuat hanya bila belum ada; baris lama mendapat default
 * (is_preorder=0, requires_weighing=0, delivery_date/ordered_weight NULL). Tanpa fitur yang butuh shell.
 */
class PreorderDelivery extends AbstractMigration
{
    private const TABLE_OPTIONS = [
        'engine' => 'InnoDB',
        'encoding' => 'utf8mb4',
        'collation' => 'utf8mb4_general_ci',
    ];

    public function up(): void
    {
        // --- orders ---
        $orders = $this->table('orders');
        if (!$orders->hasColumn('delivery_date')) {
            $orders->addColumn('delivery_date', 'date', ['null' => true, 'default' => null]);
        }
        if (!$orders->hasColumn('is_preorder')) {
            $orders->addColumn('is_preorder', 'boolean', ['null' => false, 'default' => 0]);
        }
        $orders->update();

        $orders = $this->table('orders');
        if (!$orders->hasIndexByName('idx_orders_delivery_date')) {
            $orders->addIndex(['delivery_date'], ['name' => 'idx_orders_delivery_date'])->update();
        }

        // --- order_items ---
        $items = $this->table('order_items');
        if (!$items->hasColumn('requires_weighing')) {
            $items->addColumn('requires_weighing', 'boolean', ['null' => false, 'default' => 0]);
        }
        if (!$items->hasColumn('ordered_weight')) {
            // Berat pesanan asli (kg); diisi sekali saat item ditimbang. NULL = belum/tidak ditimbang.
            $items->addColumn('ordered_weight', 'decimal', ['precision' => 10, 'scale' => 3, 'null' => true, 'default' => null]);
        }
        $items->update();

        // --- delivery_orders ---
        if (!$this->hasTable('delivery_orders')) {
            $this->table('delivery_orders', self::TABLE_OPTIONS + [
                'comment' => 'Delivery Order / surat jalan (1 pesanan = 1 DO)',
            ])
                ->addColumn('do_number', 'string', ['limit' => 30, 'null' => false])
                ->addColumn('order_id', 'integer', ['signed' => true, 'null' => false])
                ->addColumn('delivery_date', 'date', ['null' => false])
                ->addColumn('method', 'enum', ['values' => ['internal', 'biteship'], 'null' => false])
                ->addColumn('courier_name', 'string', ['limit' => 100, 'null' => true, 'default' => null])
                ->addColumn('status', 'enum', [
                    'values' => ['draft', 'dispatched', 'delivered', 'cancelled'],
                    'null' => false,
                    'default' => 'draft',
                ])
                ->addColumn('original_total', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => 0])
                ->addColumn('adjusted_total', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => 0])
                ->addColumn('weighed_by', 'integer', ['signed' => true, 'null' => true, 'default' => null])
                ->addColumn('weighed_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('dispatched_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('delivered_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('receiver_name', 'string', ['limit' => 100, 'null' => true, 'default' => null])
                ->addColumn('notes', 'text', ['null' => true, 'default' => null])
                ->addColumn('created_by', 'integer', ['signed' => true, 'null' => true, 'default' => null])
                ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
                ->addColumn('updated_at', 'timestamp', [
                    'null' => false,
                    'default' => 'CURRENT_TIMESTAMP',
                    'update' => 'CURRENT_TIMESTAMP',
                ])
                ->addIndex(['do_number'], ['unique' => true, 'name' => 'uq_delivery_orders_do_number'])
                ->addIndex(['order_id'], ['unique' => true, 'name' => 'uq_delivery_orders_order_id'])
                ->addIndex(['delivery_date', 'status'], ['name' => 'idx_delivery_orders_date_status'])
                ->addForeignKey('order_id', 'orders', 'id', [
                    'delete' => 'CASCADE',
                    'update' => 'NO_ACTION',
                    'constraint' => 'fk_delivery_orders_order',
                ])
                ->addForeignKey('weighed_by', 'users', 'id', [
                    'delete' => 'SET_NULL',
                    'update' => 'NO_ACTION',
                    'constraint' => 'fk_delivery_orders_weighed_by',
                ])
                ->addForeignKey('created_by', 'users', 'id', [
                    'delete' => 'SET_NULL',
                    'update' => 'NO_ACTION',
                    'constraint' => 'fk_delivery_orders_created_by',
                ])
                ->create();
        }

        // --- do_sequences (pola sama dengan order_sequences) ---
        if (!$this->hasTable('do_sequences')) {
            $this->table('do_sequences', self::TABLE_OPTIONS + [
                'id' => false,
                'primary_key' => ['year'],
                'comment' => 'Nomor urut DO per tahun (DO-YYYY-NNNNN)',
            ])
                ->addColumn('year', 'integer', ['signed' => false, 'null' => false, 'identity' => false])
                ->addColumn('last_no', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
                ->addColumn('updated_at', 'timestamp', [
                    'null' => false,
                    'default' => 'CURRENT_TIMESTAMP',
                    'update' => 'CURRENT_TIMESTAMP',
                ])
                ->create();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('do_sequences')) {
            $this->table('do_sequences')->drop()->save();
        }
        if ($this->hasTable('delivery_orders')) {
            $this->table('delivery_orders')->drop()->save();
        }

        $items = $this->table('order_items');
        if ($items->hasColumn('ordered_weight')) {
            $items->removeColumn('ordered_weight');
        }
        if ($items->hasColumn('requires_weighing')) {
            $items->removeColumn('requires_weighing');
        }
        $items->update();

        $orders = $this->table('orders');
        if ($orders->hasIndexByName('idx_orders_delivery_date')) {
            $orders->removeIndexByName('idx_orders_delivery_date')->update();
        }
        $orders = $this->table('orders');
        if ($orders->hasColumn('is_preorder')) {
            $orders->removeColumn('is_preorder');
        }
        if ($orders->hasColumn('delivery_date')) {
            $orders->removeColumn('delivery_date');
        }
        $orders->update();
    }
}
