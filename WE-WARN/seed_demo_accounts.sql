-- WE-WARN Non-Destructive Database Patch & Demo Account Seeding
-- Target database: we_warn_db (MariaDB 10.4 / XAMPP)
-- Safe to run on existing database without dropping tables or wiping records.

USE we_warn_db;

-- 1. Remove ON UPDATE current_timestamp() from ai_predictions.forecast_target_time
--    so +30 minute forecast target timestamps stay locked after insertion.
ALTER TABLE ai_predictions
    MODIFY forecast_target_time TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP;

-- 2. Insert missing staff demo accounts alongside existing brgy_admin
--    All demo accounts use password: "password"
INSERT IGNORE INTO users (username, password_hash, full_name, role) VALUES
    ('sys_admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'System Administrator', 'system_admin'),
    ('brgy_admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Juan Dela Cruz', 'barangay_official'),
    ('enforcer_01', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'PO2 Marco Reyes', 'traffic_enforcer');

-- 3. Set Olivarez College Node 01 to Online so the public dashboard starts in active mode
UPDATE sensor_nodes
SET node_status = 'Online'
WHERE node_id = 1;
