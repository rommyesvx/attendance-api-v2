-- Migration: Remote-controlled App Announcements & Maintenance Mode
-- Database: MySQL / MariaDB (utf8mb4)

CREATE TABLE IF NOT EXISTS absensi_announcements (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    announcement_key VARCHAR(80) NOT NULL UNIQUE COMMENT 'Public stable ID used by client localStorage dismissal tracking',
    type ENUM('info', 'new_feature', 'maintenance', 'update', 'warning') NOT NULL DEFAULT 'info',
    title VARCHAR(160) NOT NULL,
    message TEXT NOT NULL,
    image_url VARCHAR(500) NULL COMMENT 'HTTPS-only banner image URL (optional)',
    is_active TINYINT(1) NOT NULL DEFAULT 0,
    is_blocking TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = overlay cannot be dismissed (maintenance/force update)',
    show_once TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = dismiss permanently per announcement_key; ignored when is_blocking=1',
    priority INT NOT NULL DEFAULT 0 COMMENT 'Higher value takes precedence when multiple rows match',
    cta_text VARCHAR(80) NULL,
    cta_action ENUM('none', 'retry', 'open_url') NOT NULL DEFAULT 'none',
    cta_url VARCHAR(500) NULL COMMENT 'HTTPS or market:// URL when cta_action=open_url',
    min_version VARCHAR(20) NULL COMMENT 'Optional inclusive minimum app version (e.g. 1.0.0)',
    max_version VARCHAR(20) NULL COMMENT 'Optional inclusive maximum app version (e.g. 1.0.2)',
    target_platform ENUM('all', 'android', 'ios', 'web') NOT NULL DEFAULT 'all',
    start_at DATETIME NULL,
    end_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, 
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ann_active_schedule (is_active, start_at, end_at, priority)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- CONTOH PENGGUNAAN (hapus komentar saat akan dipakai di database)
-- =====================================================================

-- 1) Pengumuman Fitur Baru (tampil sekali per user, bisa ditutup)
-- INSERT INTO absensi_announcements (
--     announcement_key, type, title, message,
--     is_active, is_blocking, show_once, priority,
--     cta_text, cta_action, target_platform, start_at, end_at
-- ) VALUES (
--     'feat-jadwal-shift-2026-12',
--     'new_feature',
--     'Fitur Baru: Ringkasan Jadwal Shift',
--     'Sekarang Anda dapat melihat jadwal shift harian dan pengingat presensi langsung dari halaman Home.',
--     1, 0, 1, 10,
--     'Mengerti', 'none', 'all', '2026-12-03 00:00:00', '2026-12-17 23:59:59'
-- );

-- 2) Mode Maintenance Aktif (blocking, memicu HTTP 503 di seluruh API /api/)
-- INSERT INTO absensi_announcements (
--     announcement_key, type, title, message,
--     is_active, is_blocking, show_once, priority,
--     cta_text, cta_action, target_platform, start_at, end_at
-- ) VALUES (
--     'maint-2026-12-05',
--     'maintenance',
--     'Pemeliharaan Server Presensi',
--     'Sistem sedang dalam pemeliharaan terjadwal. Layanan presensi akan kembali normal setelah proses selesai.',
--     1, 1, 0, 100,
--     'Coba Lagi', 'retry', 'all', '2026-12-05 22:00:00', '2026-12-06 02:00:00'
-- );

-- 3) Imbauan Update Khusus Versi Lama Android (target max_version = 1.0.1)
-- INSERT INTO absensi_announcements (
--     announcement_key, type, title, message,
--     is_active, is_blocking, show_once, priority,
--     cta_text, cta_action, cta_url, min_version, max_version, target_platform
-- ) VALUES (
--     'update-android-102',
--     'update',
--     'Pembaruan Aplikasi Tersedia',
--     'Versi 1.0.2 telah tersedia dengan peningkatan akurasi lokasi dan stabilitas. Silakan perbarui aplikasi Anda.',
--     1, 0, 1, 50,
--     'Perbarui Sekarang', 'open_url', 'market://details?id=com.nawakala.roum_pbj', '1.0.0', '1.0.1', 'android'
-- );

