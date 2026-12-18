<?php

function namaGedungAlertTampilan(string $nama): string
{
    $nilai = trim($nama);
    if ($nilai === '') {
        return 'Gedung N5';
    }

    if (preg_match('/^(?:gedung\s*)?n?(\d+)$/i', $nilai, $cocok)) {
        return 'Gedung N' . $cocok[1];
    }

    return stripos($nilai, 'gedung') === 0 ? $nilai : 'Gedung ' . $nilai;
}

function ambilAlert(PDO $pdo, ?int $idAlert = null, bool $hanyaAktif = false): array
{
    $statusNormal = "LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(TRIM(a.status_penanganan), ''), 'Belum Ditangani')), ' ', ''), '_', ''), '-', ''))";
    $sql =
        'SELECT a.id_alert, a.id_komponen, i.gedung AS gedung_raw,
                COALESCE(i.nama_mesin, \'Mesin tidak diketahui\') AS nama_mesin,
                COALESCE(i.nama_komponen, \'Komponen tidak diketahui\') AS nama_komponen,
                a.indikator, a.status_terakhir,
                CASE
                    WHEN ' . $statusNormal . ' = \'sedangditangani\' THEN \'Sedang Ditangani\'
                    WHEN ' . $statusNormal . ' = \'telahditangani\' THEN \'Telah Ditangani\'
                    ELSE \'Belum Ditangani\'
                END AS status_penanganan,
                a.waktu_status_update,
                a.waktu_update AS waktu_update_db,
                CASE a.indikator
                    WHEN \'suhu_motor\' THEN (
                        SELECT gl.suhu_motor FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'suhu_panel\' THEN (
                        SELECT sl.suhu_panel FROM dpm_sensor_suhu_log AS sl
                        WHERE sl.id_komponen = a.id_komponen
                        ORDER BY sl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'getaran_x\' THEN (
                        SELECT gl.getaran_x FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                          AND gl.getaran_x IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'getaran_y\' THEN (
                        SELECT gl.getaran_y FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                          AND gl.getaran_y IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'getaran_z\' THEN (
                        SELECT gl.getaran_z FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                          AND gl.getaran_z IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'perpindahan_x\' THEN (
                        SELECT gl.perpindahan_x FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                          AND gl.perpindahan_x IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'perpindahan_y\' THEN (
                        SELECT gl.perpindahan_y FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                          AND gl.perpindahan_y IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'perpindahan_z\' THEN (
                        SELECT gl.perpindahan_z FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                          AND gl.perpindahan_z IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'suhu\' THEN COALESCE(
                        (SELECT gl.suhu_motor
                         FROM dpm_sensor_getaran_log AS gl
                         WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                         ORDER BY gl.waktu_pengukuran DESC
                         LIMIT 1),
                        (SELECT sl.suhu_panel
                         FROM dpm_sensor_suhu_log AS sl
                         WHERE sl.id_komponen = a.id_komponen
                         ORDER BY sl.waktu_pengukuran DESC
                         LIMIT 1)
                    )
                    WHEN \'getaran\' THEN (
                        SELECT GREATEST(
                            COALESCE(gl.getaran_x, gl.getaran_y, gl.getaran_z),
                            COALESCE(gl.getaran_y, gl.getaran_z, gl.getaran_x),
                            COALESCE(gl.getaran_z, gl.getaran_x, gl.getaran_y)
                        )
                        FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                        ORDER BY gl.waktu_pengukuran DESC
                        LIMIT 1
                    )
                    WHEN \'kelembapan\' THEN (
                        SELECT sl.kelembapan
                        FROM dpm_sensor_suhu_log AS sl
                        WHERE sl.id_komponen = a.id_komponen
                        ORDER BY sl.waktu_pengukuran DESC
                        LIMIT 1
                    )
                END AS nilai,
                CASE a.indikator
                    WHEN \'suhu_motor\' THEN (
                        SELECT gl.suhu_motor FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.waktu_pengukuran <= a.waktu_mulai
                          AND gl.suhu_motor > 0
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'suhu_panel\' THEN (
                        SELECT sl.suhu_panel FROM dpm_sensor_suhu_log AS sl
                        WHERE sl.id_komponen = a.id_komponen AND sl.waktu_pengukuran <= a.waktu_mulai
                        ORDER BY sl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'getaran_x\' THEN (
                        SELECT gl.getaran_x FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.waktu_pengukuran <= a.waktu_mulai
                          AND gl.suhu_motor > 0
                          AND gl.getaran_x IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'getaran_y\' THEN (
                        SELECT gl.getaran_y FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.waktu_pengukuran <= a.waktu_mulai
                          AND gl.suhu_motor > 0
                          AND gl.getaran_y IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'getaran_z\' THEN (
                        SELECT gl.getaran_z FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.waktu_pengukuran <= a.waktu_mulai
                          AND gl.suhu_motor > 0
                          AND gl.getaran_z IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'perpindahan_x\' THEN (
                        SELECT gl.perpindahan_x FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.waktu_pengukuran <= a.waktu_mulai
                          AND gl.suhu_motor > 0
                          AND gl.perpindahan_x IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'perpindahan_y\' THEN (
                        SELECT gl.perpindahan_y FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.waktu_pengukuran <= a.waktu_mulai
                          AND gl.suhu_motor > 0
                          AND gl.perpindahan_y IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'perpindahan_z\' THEN (
                        SELECT gl.perpindahan_z FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.waktu_pengukuran <= a.waktu_mulai
                          AND gl.suhu_motor > 0
                          AND gl.perpindahan_z IS NOT NULL
                        ORDER BY gl.waktu_pengukuran DESC LIMIT 1
                    )
                    WHEN \'suhu\' THEN COALESCE(
                        (SELECT gl.suhu_motor
                         FROM dpm_sensor_getaran_log AS gl
                         WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                           AND gl.waktu_pengukuran <= a.waktu_mulai
                         ORDER BY gl.waktu_pengukuran DESC
                         LIMIT 1),
                        (SELECT sl.suhu_panel
                         FROM dpm_sensor_suhu_log AS sl
                         WHERE sl.id_komponen = a.id_komponen
                           AND sl.waktu_pengukuran <= a.waktu_mulai
                         ORDER BY sl.waktu_pengukuran DESC
                         LIMIT 1)
                    )
                    WHEN \'getaran\' THEN (
                        SELECT GREATEST(
                            COALESCE(gl.getaran_x, gl.getaran_y, gl.getaran_z),
                            COALESCE(gl.getaran_y, gl.getaran_z, gl.getaran_x),
                            COALESCE(gl.getaran_z, gl.getaran_x, gl.getaran_y)
                        )
                        FROM dpm_sensor_getaran_log AS gl
                        WHERE gl.id_komponen = a.id_komponen AND gl.suhu_motor > 0
                          AND gl.waktu_pengukuran <= a.waktu_mulai
                        ORDER BY gl.waktu_pengukuran DESC
                        LIMIT 1
                    )
                    WHEN \'kelembapan\' THEN (
                        SELECT sl.kelembapan
                        FROM dpm_sensor_suhu_log AS sl
                        WHERE sl.id_komponen = a.id_komponen
                          AND sl.waktu_pengukuran <= a.waktu_mulai
                        ORDER BY sl.waktu_pengukuran DESC
                        LIMIT 1
                    )
                END AS nilai_pemicu,
                CASE a.indikator
                    WHEN \'suhu_motor\' THEN t.ambang_suhu_motor_warning
                    WHEN \'suhu_panel\' THEN t.ambang_suhu_panel_warning
                    WHEN \'getaran_x\' THEN t.ambang_getaran_x_warning
                    WHEN \'getaran_y\' THEN t.ambang_getaran_y_warning
                    WHEN \'getaran_z\' THEN t.ambang_getaran_z_warning
                    WHEN \'perpindahan_x\' THEN t.ambang_perpindahan_x_warning
                    WHEN \'perpindahan_y\' THEN t.ambang_perpindahan_y_warning
                    WHEN \'perpindahan_z\' THEN t.ambang_perpindahan_z_warning
                    WHEN \'suhu\' THEN COALESCE(t.ambang_suhu_motor_warning, t.ambang_suhu_panel_warning)
                    WHEN \'getaran\' THEN LEAST(
                        COALESCE(t.ambang_getaran_x_warning, t.ambang_getaran_y_warning, t.ambang_getaran_z_warning),
                        COALESCE(t.ambang_getaran_y_warning, t.ambang_getaran_z_warning, t.ambang_getaran_x_warning),
                        COALESCE(t.ambang_getaran_z_warning, t.ambang_getaran_x_warning, t.ambang_getaran_y_warning)
                    )
                    WHEN \'kelembapan\' THEN t.ambang_kelembapan_warning
                END AS ambang_warning,
                CASE a.indikator
                    WHEN \'suhu_motor\' THEN t.ambang_suhu_motor_critical
                    WHEN \'suhu_panel\' THEN t.ambang_suhu_panel_critical
                    WHEN \'getaran_x\' THEN t.ambang_getaran_x_critical
                    WHEN \'getaran_y\' THEN t.ambang_getaran_y_critical
                    WHEN \'getaran_z\' THEN t.ambang_getaran_z_critical
                    WHEN \'perpindahan_x\' THEN t.ambang_perpindahan_x_critical
                    WHEN \'perpindahan_y\' THEN t.ambang_perpindahan_y_critical
                    WHEN \'perpindahan_z\' THEN t.ambang_perpindahan_z_critical
                    WHEN \'suhu\' THEN COALESCE(t.ambang_suhu_motor_critical, t.ambang_suhu_panel_critical)
                    WHEN \'getaran\' THEN LEAST(
                        COALESCE(t.ambang_getaran_x_critical, t.ambang_getaran_y_critical, t.ambang_getaran_z_critical),
                        COALESCE(t.ambang_getaran_y_critical, t.ambang_getaran_z_critical, t.ambang_getaran_x_critical),
                        COALESCE(t.ambang_getaran_z_critical, t.ambang_getaran_x_critical, t.ambang_getaran_y_critical)
                    )
                    WHEN \'kelembapan\' THEN t.ambang_kelembapan_critical
                END AS ambang_critical,
                a.nilai_tertinggi,
                DATE_FORMAT(a.waktu_puncak, \'%d/%m/%Y %H:%i:%s\') AS waktu_puncak,
                a.waktu_mulai AS waktu_mulai_db,
                a.waktu_selesai AS waktu_selesai_db,
                DATE_FORMAT(a.waktu_mulai, \'%d/%m/%Y %H:%i:%s\') AS waktu_mulai,
                DATE_FORMAT(a.waktu_mulai, \'%Y-%m-%dT%H:%i:%s\') AS waktu_mulai_iso,
                DATE_FORMAT(a.waktu_update, \'%d/%m/%Y %H:%i:%s\') AS waktu_update,
                DATE_FORMAT(a.waktu_selesai, \'%d/%m/%Y %H:%i:%s\') AS waktu_selesai,
                DATE_FORMAT(a.waktu_selesai, \'%Y-%m-%dT%H:%i:%s\') AS waktu_selesai_iso,
                DATE_FORMAT(a.waktu_status_update, \'%Y-%m-%dT%H:%i:%s\') AS status_diperbarui_iso,
                DATE_FORMAT(a.waktu_status_update, \'%d/%m/%Y %H:%i:%s\') AS status_diperbarui
         FROM dpm_laporan_kejadian AS a
         LEFT JOIN dpm_informasi_komponen AS i ON i.id_komponen = a.id_komponen
         LEFT JOIN dpm_konfigurasi_threshold AS t ON t.id_komponen = i.id_komponen';
    $where = [];
    if (!$hanyaAktif) {
        $where[] = '(EXISTS (
            SELECT 1 FROM dpm_sensor_suhu_log AS sensor_suhu
            WHERE sensor_suhu.id_komponen = a.id_komponen
        ) OR EXISTS (
            SELECT 1 FROM dpm_sensor_getaran_log AS sensor_getaran
            WHERE sensor_getaran.id_komponen = a.id_komponen
        ))';
    }
    $params = [];

    if ($idAlert !== null) {
        $where[] = 'a.id_alert = ?';
        $params[] = $idAlert;
    }
    if ($hanyaAktif) {
        $where[] = $statusNormal . ' <> \'telahditangani\'';
        $where[] = 'NOT EXISTS (
            SELECT 1
            FROM dpm_laporan_kejadian AS terbaru
            WHERE terbaru.id_komponen = a.id_komponen
              AND LOWER(REPLACE(REPLACE(REPLACE(
                  TRIM(COALESCE(NULLIF(TRIM(terbaru.status_penanganan), \'\'), \'Belum Ditangani\')),
                  \' \', \'\'), \'_\', \'\'), \'-\', \'\')) <> \'telahditangani\'
              AND (
                  terbaru.waktu_mulai > a.waktu_mulai
                  OR (terbaru.waktu_mulai = a.waktu_mulai AND terbaru.id_alert > a.id_alert)
              )
        )';
    }
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY a.waktu_mulai DESC, a.id_alert DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $alerts = $stmt->fetchAll();
    foreach ($alerts as &$alert) {
        $alert['gedung'] = namaGedungAlertTampilan((string)($alert['gedung_raw'] ?? ''));
        unset($alert['gedung_raw']);
    }
    unset($alert);
    return $alerts;
}

function ambilTrenAlert(PDO $pdo, array $alert, string $window = 'default'): array
{
    $durasiSebelum = [
        'default' => 30,
        '1h' => 60,
        '2h' => 120,
        'event' => 30,
    ][$window] ?? null;
    if ($durasiSebelum === null) {
        throw new InvalidArgumentException('Rentang grafik alert tidak valid');
    }
    $alertStart = new DateTimeImmutable($alert['waktu_mulai_db']);
    $now = new DateTimeImmutable((string)$pdo->query('SELECT NOW()')->fetchColumn());
    $rentangMulai = $alertStart
        ->modify('-' . $durasiSebelum . ' minutes')
        ->format('Y-m-d H:i:s');
    $rentangSelesai = $window === 'event'
        ? ($alert['waktu_selesai_db']
            ? (new DateTimeImmutable($alert['waktu_selesai_db']))->modify('+30 minutes')
            : $now)
        : $alertStart->modify('+30 minutes');
    if ($rentangSelesai > $now) {
        $rentangSelesai = $now;
    }
    $rentangSelesai = $rentangSelesai->format('Y-m-d H:i:s');
    $idKomponen = (int)$alert['id_komponen'];

    $definisi = [
        'suhu_panel' => [
            'label' => 'Suhu Panel', 'unit' => '°C', 'decimals' => 1,
            'warning' => 'ambang_suhu_panel_warning',
            'critical' => 'ambang_suhu_panel_critical', 'warna' => '#2563eb',
        ],
        'kelembapan' => [
            'label' => 'Kelembapan', 'unit' => '% RH', 'decimals' => 1,
            'warning' => 'ambang_kelembapan_warning',
            'critical' => 'ambang_kelembapan_critical', 'warna' => '#059669',
        ],
        'suhu_motor' => [
            'label' => 'Suhu Motor', 'unit' => '°C', 'decimals' => 1,
            'warning' => 'ambang_suhu_motor_warning',
            'critical' => 'ambang_suhu_motor_critical', 'warna' => '#7c3aed',
        ],
        'getaran_x' => [
            'label' => 'Velocity X', 'unit' => 'mm/s', 'decimals' => 2,
            'warning' => 'ambang_getaran_x_warning',
            'critical' => 'ambang_getaran_x_critical', 'warna' => '#2563eb',
        ],
        'getaran_y' => [
            'label' => 'Velocity Y', 'unit' => 'mm/s', 'decimals' => 2,
            'warning' => 'ambang_getaran_y_warning',
            'critical' => 'ambang_getaran_y_critical', 'warna' => '#dc2626',
        ],
        'getaran_z' => [
            'label' => 'Velocity Z', 'unit' => 'mm/s', 'decimals' => 2,
            'warning' => 'ambang_getaran_z_warning',
            'critical' => 'ambang_getaran_z_critical', 'warna' => '#059669',
        ],
        'perpindahan_x' => [
            'label' => 'Displacement X', 'unit' => 'µm', 'decimals' => 3,
            'warning' => 'ambang_perpindahan_x_warning',
            'critical' => 'ambang_perpindahan_x_critical', 'warna' => '#0f766e',
        ],
        'perpindahan_y' => [
            'label' => 'Displacement Y', 'unit' => 'µm', 'decimals' => 3,
            'warning' => 'ambang_perpindahan_y_warning',
            'critical' => 'ambang_perpindahan_y_critical', 'warna' => '#9333ea',
        ],
        'perpindahan_z' => [
            'label' => 'Displacement Z', 'unit' => 'µm', 'decimals' => 3,
            'warning' => 'ambang_perpindahan_z_warning',
            'critical' => 'ambang_perpindahan_z_critical', 'warna' => '#ea580c',
        ],
    ];

    $stmtThreshold = $pdo->prepare(
        'SELECT ambang_suhu_panel_warning, ambang_suhu_panel_critical,
                ambang_kelembapan_warning, ambang_kelembapan_critical,
                ambang_suhu_motor_warning, ambang_suhu_motor_critical,
                ambang_getaran_x_warning, ambang_getaran_x_critical,
                ambang_getaran_y_warning, ambang_getaran_y_critical,
                ambang_getaran_z_warning, ambang_getaran_z_critical,
                ambang_perpindahan_x_warning, ambang_perpindahan_x_critical,
                ambang_perpindahan_y_warning, ambang_perpindahan_y_critical,
                ambang_perpindahan_z_warning, ambang_perpindahan_z_critical
         FROM dpm_konfigurasi_threshold WHERE id_komponen = ?'
    );
    $stmtThreshold->execute([$idKomponen]);
    $threshold = $stmtThreshold->fetch(PDO::FETCH_ASSOC) ?: [];

    $sensorKeys = array_keys($definisi);
    $presenceSql = [];
    foreach ($sensorKeys as $key) {
        $table = in_array($key, ['suhu_panel', 'kelembapan'], true)
            ? 'dpm_sensor_suhu_log'
            : 'dpm_sensor_getaran_log';
        $presenceSql[] = 'EXISTS (SELECT 1 FROM ' . $table
            . ' WHERE id_komponen = ? AND `' . $key . '` IS NOT NULL'
            . ($table === 'dpm_sensor_getaran_log' ? ' AND suhu_motor > 0' : '')
            . ' LIMIT 1) AS `' . $key . '`';
    }
    $presenceStatement = $pdo->prepare('SELECT ' . implode(', ', $presenceSql));
    $presenceStatement->execute(array_fill(0, count($sensorKeys), $idKomponen));
    $sensorPresence = $presenceStatement->fetch(PDO::FETCH_ASSOC) ?: [];
    $sensorAktif = [];
    foreach ($definisi as $key => $sensor) {
        $warning = $threshold[$sensor['warning']] ?? null;
        $critical = $threshold[$sensor['critical']] ?? null;
        if (!empty($sensorPresence[$key]) || $warning !== null || $critical !== null) {
            $sensorAktif[$key] = [
                'key' => $key,
                'label' => $sensor['label'],
                'unit' => $sensor['unit'],
                'decimals' => $sensor['decimals'],
                'warning' => $warning !== null ? (float)$warning : null,
                'critical' => $critical !== null ? (float)$critical : null,
                'warna' => $sensor['warna'],
                'points' => [],
            ];
        }
    }

    $butuhLogSuhu = isset($sensorAktif['suhu_panel']) || isset($sensorAktif['kelembapan']);
    if ($butuhLogSuhu) {
        $stmtLogSuhu = $pdo->prepare(
            'SELECT waktu_pengukuran, suhu_panel, kelembapan
             FROM dpm_sensor_suhu_log
             WHERE id_komponen = ? AND waktu_pengukuran >= ? AND waktu_pengukuran <= ?
             ORDER BY waktu_pengukuran ASC'
        );
        $stmtLogSuhu->execute([$idKomponen, $rentangMulai, $rentangSelesai]);
        foreach ($stmtLogSuhu->fetchAll(PDO::FETCH_ASSOC) as $baris) {
            foreach (['suhu_panel', 'kelembapan'] as $key) {
                if (isset($sensorAktif[$key]) && $baris[$key] !== null) {
                    $sensorAktif[$key]['points'][] = [
                        'waktu' => str_replace(' ', 'T', $baris['waktu_pengukuran']),
                        'nilai' => (float)$baris[$key],
                        'level' => $baris[$key] >= (float)($sensorAktif[$key]['critical'] ?? INF)
                            ? 'critical'
                            : ($baris[$key] >= (float)($sensorAktif[$key]['warning'] ?? INF)
                                ? 'warning' : null),
                    ];
                }
            }
        }
    }

    $keysGetaran = ['suhu_motor', 'getaran_x', 'getaran_y', 'getaran_z', 'perpindahan_x', 'perpindahan_y', 'perpindahan_z'];
    if (array_intersect($keysGetaran, array_keys($sensorAktif))) {
        $stmtLogGetaran = $pdo->prepare(
            'SELECT waktu_pengukuran, suhu_motor, getaran_x, getaran_y, getaran_z,
                    perpindahan_x, perpindahan_y, perpindahan_z
             FROM dpm_sensor_getaran_log
             WHERE id_komponen = ? AND waktu_pengukuran >= ? AND waktu_pengukuran <= ?
               AND suhu_motor > 0
             ORDER BY waktu_pengukuran ASC'
        );
        $stmtLogGetaran->execute([$idKomponen, $rentangMulai, $rentangSelesai]);
        foreach ($stmtLogGetaran->fetchAll(PDO::FETCH_ASSOC) as $baris) {
            foreach ($keysGetaran as $key) {
                if (isset($sensorAktif[$key]) && $baris[$key] !== null) {
                    $sensorAktif[$key]['points'][] = [
                        'waktu' => str_replace(' ', 'T', $baris['waktu_pengukuran']),
                        'nilai' => (float)$baris[$key],
                        'level' => $baris[$key] >= (float)($sensorAktif[$key]['critical'] ?? INF)
                            ? 'critical'
                            : ($baris[$key] >= (float)($sensorAktif[$key]['warning'] ?? INF)
                                ? 'warning' : null),
                    ];
                }
            }
        }
    }

    $grupGrafik = [
        'suhu_panel' => ['title' => 'Suhu Panel', 'unit' => '°C', 'key' => 'suhu_panel'],
        'kelembapan' => ['title' => 'Kelembapan', 'unit' => '% RH', 'key' => 'kelembapan'],
        'suhu_motor' => ['title' => 'Suhu Motor', 'unit' => '°C', 'key' => 'suhu_motor'],
        'velocity_x' => ['title' => 'Getaran (Velocity X)', 'unit' => 'mm/s', 'key' => 'getaran_x'],
        'velocity_y' => ['title' => 'Getaran (Velocity Y)', 'unit' => 'mm/s', 'key' => 'getaran_y'],
        'velocity_z' => ['title' => 'Getaran (Velocity Z)', 'unit' => 'mm/s', 'key' => 'getaran_z'],
        'displacement_x' => ['title' => 'Perpindahan (Displacement X)', 'unit' => 'µm', 'key' => 'perpindahan_x'],
        'displacement_y' => ['title' => 'Perpindahan (Displacement Y)', 'unit' => 'µm', 'key' => 'perpindahan_y'],
        'displacement_z' => ['title' => 'Perpindahan (Displacement Z)', 'unit' => 'µm', 'key' => 'perpindahan_z'],
    ];
    $charts = [];
    foreach ($grupGrafik as $keyGrup => $grup) {
        $series = [];
        $key = $grup['key'];
        if (isset($sensorAktif[$key])) {
            $series[] = $sensorAktif[$key];
        }
        if ($series) {
            $charts[] = [
                'key' => $keyGrup,
                'title' => $grup['title'],
                'unit' => $grup['unit'],
                'series' => $series,
            ];
        }
    }

    return [
        'range' => [
            'start' => str_replace(' ', 'T', $rentangMulai),
            'end' => str_replace(' ', 'T', $rentangSelesai),
            'alert_start' => str_replace(' ', 'T', $alert['waktu_mulai_db']),
            'escalation_at' => strtolower((string)$alert['status_terakhir']) === 'critical'
                && ($alert['waktu_update_db'] ?? '') > ($alert['waktu_mulai_db'] ?? '')
                ? str_replace(' ', 'T', $alert['waktu_update_db'])
                : null,
        ],
        'charts' => $charts,
    ];
}
