<?php

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/** Store actual carrier charge per order; reversible and non-destructive. */
class AddCourierCost extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->table('orders')->hasColumn('courier_cost')) {
            $this->table('orders')->addColumn('courier_cost', 'decimal', [
                'precision' => 12,
                'scale' => 2,
                'null' => true,
                'default' => null,
                'after' => 'shipping_cost',
                'comment' => 'Actual courier charge; NULL means not recorded',
            ])->update();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('orders') && $this->table('orders')->hasColumn('courier_cost')) {
            $this->table('orders')->removeColumn('courier_cost')->update();
        }
    }
}
