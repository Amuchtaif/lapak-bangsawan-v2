-- Perluas tabel stock_adjustments agar mendukung pencatatan stok masuk, stok awal, retur, dan catatan.
-- Aman dijalankan ulang (idempoten bila kolom notes belum ada).
ALTER TABLE stock_adjustments
    MODIFY COLUMN reason ENUM('Restock', 'Initial', 'Return', 'Opname', 'Shrinkage', 'Spoilage') NOT NULL;

ALTER TABLE stock_adjustments
    ADD COLUMN notes VARCHAR(255) NULL DEFAULT NULL AFTER reason;
