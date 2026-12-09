<?php

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Tutup Buku tahunan (LAPAK-CB).
 * - fiscal_closings: status tutup/buka kembali per tahun + snapshot ringkasan + nama file arsip.
 * - fiscal_closing_logs: riwayat setiap aksi tutup/buka kembali (tidak pernah dihapus aplikasi).
 * Non-destruktif: hanya membuat tabel baru bila belum ada. Tanpa fitur yang butuh shell.
 */
class FiscalClosing extends AbstractMigration
{
    private const TABLE_OPTIONS = [
        'engine' => 'InnoDB',
        'encoding' => 'utf8mb4',
        'collation' => 'utf8mb4_general_ci',
    ];

    public function up(): void
    {
        if (!$this->hasTable('fiscal_closings')) {
            $this->table('fiscal_closings', self::TABLE_OPTIONS + [
                'id' => false,
                'primary_key' => ['year'],
                'comment' => 'Status Tutup Buku per tahun',
            ])
                ->addColumn('year', 'smallinteger', ['signed' => false, 'null' => false, 'identity' => false])
                ->addColumn('status', 'enum', ['values' => ['closed', 'reopened'], 'null' => false])
                ->addColumn('closed_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('closed_by', 'integer', ['signed' => true, 'null' => true, 'default' => null])
                ->addColumn('reopened_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('reopened_by', 'integer', ['signed' => true, 'null' => true, 'default' => null])
                ->addColumn('reopen_reason', 'string', ['limit' => 500, 'null' => true, 'default' => null])
                ->addColumn('summary_json', 'text', ['limit' => MysqlAdapter::TEXT_LONG, 'null' => true, 'default' => null])
                ->addColumn('archive_file', 'string', ['limit' => 255, 'null' => true, 'default' => null])
                ->addColumn('updated_at', 'timestamp', [
                    'null' => false,
                    'default' => 'CURRENT_TIMESTAMP',
                    'update' => 'CURRENT_TIMESTAMP',
                ])
                ->addForeignKey('closed_by', 'users', 'id', [
                    'delete' => 'SET_NULL',
                    'update' => 'NO_ACTION',
                    'constraint' => 'fk_fiscal_closings_closed_by',
                ])
                ->addForeignKey('reopened_by', 'users', 'id', [
                    'delete' => 'SET_NULL',
                    'update' => 'NO_ACTION',
                    'constraint' => 'fk_fiscal_closings_reopened_by',
                ])
                ->create();
        }

        if (!$this->hasTable('fiscal_closing_logs')) {
            $this->table('fiscal_closing_logs', self::TABLE_OPTIONS + [
                'comment' => 'Riwayat aksi Tutup Buku / Buka Kembali',
            ])
                ->addColumn('year', 'smallinteger', ['signed' => false, 'null' => false])
                ->addColumn('action', 'enum', ['values' => ['close', 'reopen'], 'null' => false])
                ->addColumn('user_id', 'integer', ['signed' => true, 'null' => true, 'default' => null])
                ->addColumn('reason', 'string', ['limit' => 500, 'null' => true, 'default' => null])
                ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['year'], ['name' => 'idx_fiscal_closing_logs_year'])
                ->create();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('fiscal_closing_logs')) {
            $this->table('fiscal_closing_logs')->drop()->save();
        }
        if ($this->hasTable('fiscal_closings')) {
            $this->table('fiscal_closings')->drop()->save();
        }
    }
}
