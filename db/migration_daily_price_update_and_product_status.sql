-- ==========================================================
-- MIGRATION DATABASE: Quick Update Harga & Status Produk
-- Lapak Bangsawan (LaBa)
-- Jalankan kode SQL ini di database hosting (phpMyAdmin / MySQL)
-- ==========================================================

-- 1. TABEL BATCH UPDATE HARGA
CREATE TABLE IF NOT EXISTS `price_update_batches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch_code` varchar(50) NOT NULL,
  `updated_by` int(11) NOT NULL DEFAULT 0,
  `admin_name` varchar(100) NOT NULL DEFAULT '',
  `total_products` int(11) NOT NULL DEFAULT 0,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `batch_code` (`batch_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 2. TABEL RIWAYAT PERUBAHAN HARGA PRODUK
CREATE TABLE IF NOT EXISTS `price_histories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `old_cost_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `new_cost_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `old_selling_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `new_selling_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_batch_id` (`batch_id`),
  KEY `idx_product_id` (`product_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 3. KOLOM STATUS PADA TABEL PRODUK (AKTIF / NONAKTIF)
-- Jika kolom status belum ada di tabel products, jalankan query berikut:
ALTER TABLE `products` 
ADD COLUMN IF NOT EXISTS `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active' AFTER `weight`;

-- (Alternatif jika versi MySQL hosting Anda belum mendukung 'IF NOT EXISTS' pada ALTER TABLE):
-- ALTER TABLE `products` ADD COLUMN `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active';

-- 4. PENGATURAN JAM PENGINGAT HARGA PADA SITE_SETTINGS
INSERT INTO `site_settings` (`setting_key`, `setting_value`) VALUES
('price_reminder_start_time', '06:00'),
('price_reminder_warning_time', '08:00'),
('price_reminder_urgent_time', '10:00')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);
