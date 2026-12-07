-- Composite indexes to optimize attendance history and late-summary queries (NWK-9).
-- Supports SARGable date/datetime range filters without full table scans or filesorts.

-- Supports WHERE user_id = ? AND is_confirmed = 1 AND date >= ? AND date < ? ORDER BY date DESC, clock_in_time DESC
ALTER TABLE absensi_attendances
    ADD INDEX idx_att_user_confirmed_date_in (user_id, is_confirmed, date, clock_in_time);

-- Supports WHERE user_id = ? AND created_at >= ? AND created_at < ? ORDER BY created_at DESC, id DESC
ALTER TABLE absensi_security_logs
    ADD INDEX idx_sec_logs_user_created (user_id, created_at, id);

-- Supports batched shift lookup WHERE user_id = ? AND shiftuser_active ... AND shiftuser_dari <= ? AND shiftuser_sampai >= ?
ALTER TABLE master_shift_user
    ADD INDEX idx_msu_user_active_range (user_id, shiftuser_active, shiftuser_dari, shiftuser_sampai);
