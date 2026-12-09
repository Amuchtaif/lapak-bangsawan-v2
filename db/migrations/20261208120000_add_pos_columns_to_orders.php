<?php

use Phinx\Migration\AbstractMigration;

/**
 * Kolom untuk mode kasir (POS). Non-destruktif: hanya menambah kolom, index, dan FK.
 * Baris lama mendapat channel = 'online' (default). Backfill transaksi manual lama
 * TIDAK dilakukan di sini; itu perubahan data dan butuh persetujuan terpisah.
 */
class AddPosColumnsToOrders extends AbstractMigration
{
    public function up(): void
    {
        $this->table('orders')
            ->addColumn('channel', 'enum', [
                'values' => ['online', 'manual', 'pos'],
                'default' => 'online',
                'null' => false,
            ])
            ->addColumn('created_by_user_id', 'integer', [
                'signed' => true,
                'null' => true,
                'default' => null,
            ])
            ->addColumn('pos_request_key', 'string', [
                'limit' => 64,
                'null' => true,
                'default' => null,
            ])
            ->addColumn('amount_received', 'decimal', [
                'precision' => 15,
                'scale' => 2,
                'null' => true,
                'default' => null,
            ])
            ->update();

        $this->table('orders')
            ->addIndex(['pos_request_key'], [
                'unique' => true,
                'name' => 'unique_pos_request_key',
            ])
            ->addIndex(['channel', 'created_at'], [
                'name' => 'idx_orders_channel_created',
            ])
            ->update();

        $this->table('orders')
            ->addForeignKey('created_by_user_id', 'users', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_orders_created_by_user',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('orders')
            ->dropForeignKey('created_by_user_id')
            ->update();

        $this->table('orders')
            ->removeIndexByName('idx_orders_channel_created')
            ->removeIndexByName('unique_pos_request_key')
            ->update();

        $this->table('orders')
            ->removeColumn('amount_received')
            ->removeColumn('pos_request_key')
            ->removeColumn('created_by_user_id')
            ->removeColumn('channel')
            ->update();
    }
}
