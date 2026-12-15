-- Migration: Stored procedure sinkronisasi log absensi ke absensi_attendances
-- Mengambil log paling awal (clock in) dan paling akhir (clock out) per user per shift_date.

DROP PROCEDURE IF EXISTS sp_sync_attendance_from_logs;

DELIMITER $$

CREATE PROCEDURE sp_sync_attendance_from_logs(
    IN p_user_id VARCHAR(50),
    IN p_shift_date DATE
)
proc_main: BEGIN
    DECLARE v_log_count INT DEFAULT 0;
    DECLARE v_existing_id BIGINT DEFAULT NULL;

    DECLARE v_in_time DATETIME DEFAULT NULL;
    DECLARE v_in_lat DECIMAL(10,7) DEFAULT NULL;
    DECLARE v_in_lng DECIMAL(10,7) DEFAULT NULL;
    DECLARE v_location_type ENUM('KDK', 'KDM') DEFAULT 'KDK';

    DECLARE v_out_time DATETIME DEFAULT NULL;
    DECLARE v_out_lat DECIMAL(10,7) DEFAULT NULL;
    DECLARE v_out_lng DECIMAL(10,7) DEFAULT NULL;

    SELECT COUNT(*)
    INTO v_log_count
    FROM absensi_attendance_logs
    WHERE user_id = p_user_id
      AND shift_date = p_shift_date;

    IF v_log_count = 0 THEN
        LEAVE proc_main;
    END IF;

    -- Log paling awal = Clock In
    SELECT log_time, latitude, longitude, location_type
    INTO v_in_time, v_in_lat, v_in_lng, v_location_type
    FROM absensi_attendance_logs
    WHERE user_id = p_user_id
      AND shift_date = p_shift_date
    ORDER BY log_time ASC, id ASC
    LIMIT 1;

    -- Log paling akhir = Clock Out (hanya jika ada lebih dari 1 log)
    IF v_log_count > 1 THEN
        SELECT log_time, latitude, longitude
        INTO v_out_time, v_out_lat, v_out_lng
        FROM absensi_attendance_logs
        WHERE user_id = p_user_id
          AND shift_date = p_shift_date
        ORDER BY log_time DESC, id DESC
        LIMIT 1;
    END IF;

    -- Cek apakah record absensi_attendances untuk shift_date ini sudah ada
    SELECT id
    INTO v_existing_id
    FROM absensi_attendances
    WHERE user_id = p_user_id
      AND date = p_shift_date
      AND is_confirmed = 1
    ORDER BY id DESC
    LIMIT 1;

    IF v_existing_id IS NOT NULL THEN
        UPDATE absensi_attendances
        SET clock_in_time = v_in_time,
            clock_in_lat = v_in_lat,
            clock_in_lng = v_in_lng,
            clock_out_time = v_out_time,
            clock_out_lat = v_out_lat,
            clock_out_lng = v_out_lng,
            location_type = v_location_type,
            status = 'on_time'
        WHERE id = v_existing_id;
    ELSE
        INSERT INTO absensi_attendances (
            user_id,
            date,
            clock_in_time,
            clock_in_lat,
            clock_in_lng,
            clock_out_time,
            clock_out_lat,
            clock_out_lng,
            location_type,
            is_confirmed,
            status
        ) VALUES (
            p_user_id,
            p_shift_date,
            v_in_time,
            v_in_lat,
            v_in_lng,
            v_out_time,
            v_out_lat,
            v_out_lng,
            v_location_type,
            1,
            'on_time'
        );
    END IF;
END$$

DELIMITER ;

-- ============================================================================
-- Trigger Database: Otomatis dijalankan setiap kali ada log baru masuk
-- ============================================================================
-- Karena trigger ini sudah memanggil sp_sync_attendance_from_logs secara otomatis
-- setelah INSERT, biarkan ATTENDANCE_SYNC_PROCEDURE di .env tetap kosong/tidak diset
-- agar procedure tidak terpanggil dua kali dari API.

DROP TRIGGER IF EXISTS trg_after_insert_attendance_log;

DELIMITER $$

CREATE TRIGGER trg_after_insert_attendance_log
AFTER INSERT ON absensi_attendance_logs
FOR EACH ROW
BEGIN
    CALL sp_sync_attendance_from_logs(NEW.user_id, NEW.shift_date);
END$$

DELIMITER ;
