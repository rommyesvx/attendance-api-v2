-- Migration: log absensi (setiap klik presensi = 1 baris, tanpa UPDATE)
-- Stored procedure mengambil log paling awal (clock in) dan paling akhir (clock out)
-- per user per shift_date, lalu menyimpannya ke absensi_attendances.

CREATE TABLE IF NOT EXISTS absensi_attendance_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id VARCHAR(50) NOT NULL,
    shift_date DATE NOT NULL COMMENT 'Tanggal acuan shift (shift malam lintas hari tetap memakai tanggal masuk)',
    log_time DATETIME NOT NULL,
    latitude DECIMAL(10,7) NULL,
    longitude DECIMAL(10,7) NULL,
    location_type ENUM('KDK', 'KDM') NOT NULL,
    device_uuid VARCHAR(100) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_att_log_user_shift (user_id, shift_date, log_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
