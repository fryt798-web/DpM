CREATE TABLE dpm_konfigurasi_threshold (
    id_komponen BIGINT NOT NULL,
    ambang_suhu_panel_warning DECIMAL(10,3) DEFAULT NULL,
    ambang_suhu_panel_critical DECIMAL(10,3) DEFAULT NULL,
    ambang_kelembapan_warning DECIMAL(10,3) DEFAULT NULL,
    ambang_kelembapan_critical DECIMAL(10,3) DEFAULT NULL,
    ambang_suhu_motor_warning DECIMAL(10,3) DEFAULT NULL,
    ambang_suhu_motor_critical DECIMAL(10,3) DEFAULT NULL,
    ambang_getaran_x_warning DECIMAL(10,3) DEFAULT NULL,
    ambang_getaran_x_critical DECIMAL(10,3) DEFAULT NULL,
    ambang_getaran_y_warning DECIMAL(10,3) DEFAULT NULL,
    ambang_getaran_y_critical DECIMAL(10,3) DEFAULT NULL,
    ambang_getaran_z_warning DECIMAL(10,3) DEFAULT NULL,
    ambang_getaran_z_critical DECIMAL(10,3) DEFAULT NULL,
    ambang_perpindahan_x_warning DECIMAL(10,3) DEFAULT NULL,
    ambang_perpindahan_x_critical DECIMAL(10,3) DEFAULT NULL,
    ambang_perpindahan_y_warning DECIMAL(10,3) DEFAULT NULL,
    ambang_perpindahan_y_critical DECIMAL(10,3) DEFAULT NULL,
    ambang_perpindahan_z_warning DECIMAL(10,3) DEFAULT NULL,
    ambang_perpindahan_z_critical DECIMAL(10,3) DEFAULT NULL,
    PRIMARY KEY (id_komponen),
    CONSTRAINT fk_dpm_konfigurasi_threshold_komponen
        FOREIGN KEY (id_komponen)
        REFERENCES dpm_informasi_komponen (id_komponen)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A legacy vibration threshold applies to all velocity axes until operators tune each axis separately.
INSERT INTO dpm_konfigurasi_threshold (
    id_komponen,
    ambang_suhu_panel_warning, ambang_suhu_panel_critical,
    ambang_kelembapan_warning, ambang_kelembapan_critical,
    ambang_suhu_motor_warning, ambang_suhu_motor_critical,
    ambang_getaran_x_warning, ambang_getaran_x_critical,
    ambang_getaran_y_warning, ambang_getaran_y_critical,
    ambang_getaran_z_warning, ambang_getaran_z_critical
)
SELECT
    i.id_komponen,
    CASE
        WHEN EXISTS (
            SELECT 1
            FROM dpm_sensor_getaran_log AS gl
            WHERE gl.id_komponen = i.id_komponen
        ) OR i.ambang_getaran_warning IS NOT NULL OR i.ambang_getaran_critical IS NOT NULL
        THEN NULL
        ELSE i.ambang_suhu_warning
    END,
    CASE
        WHEN EXISTS (
            SELECT 1
            FROM dpm_sensor_getaran_log AS gl
            WHERE gl.id_komponen = i.id_komponen
        ) OR i.ambang_getaran_warning IS NOT NULL OR i.ambang_getaran_critical IS NOT NULL
        THEN NULL
        ELSE i.ambang_suhu_critical
    END,
    i.ambang_kelembapan_warning,
    i.ambang_kelembapan_critical,
    CASE
        WHEN EXISTS (
            SELECT 1
            FROM dpm_sensor_getaran_log AS gl
            WHERE gl.id_komponen = i.id_komponen
        ) OR i.ambang_getaran_warning IS NOT NULL OR i.ambang_getaran_critical IS NOT NULL
        THEN i.ambang_suhu_warning
        ELSE NULL
    END,
    CASE
        WHEN EXISTS (
            SELECT 1
            FROM dpm_sensor_getaran_log AS gl
            WHERE gl.id_komponen = i.id_komponen
        ) OR i.ambang_getaran_warning IS NOT NULL OR i.ambang_getaran_critical IS NOT NULL
        THEN i.ambang_suhu_critical
        ELSE NULL
    END,
    i.ambang_getaran_warning,
    i.ambang_getaran_critical,
    i.ambang_getaran_warning,
    i.ambang_getaran_critical,
    i.ambang_getaran_warning,
    i.ambang_getaran_critical
FROM dpm_informasi_komponen AS i;

ALTER TABLE dpm_informasi_komponen
    DROP COLUMN ambang_suhu_warning,
    DROP COLUMN ambang_suhu_critical,
    DROP COLUMN ambang_getaran_warning,
    DROP COLUMN ambang_getaran_critical,
    DROP COLUMN ambang_kelembapan_warning,
    DROP COLUMN ambang_kelembapan_critical;
