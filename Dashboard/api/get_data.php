<?php
// api/get_data.php
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

function formatRelatif(string $waktu): string
{
    $selisih = max(0, time() - strtotime($waktu));
    if ($selisih < 60) return $selisih . ' detik lalu';
    if ($selisih < 3600) return floor($selisih / 60) . ' mnt lalu';
    if ($selisih < 86400) return floor($selisih / 3600) . ' jam lalu';
    return floor($selisih / 86400) . ' hari lalu';
}

function namaGedungTampilan(string $nama): string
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

function ambilRiwayatDashboard(
    PDO $pdo,
    string $table,
    array $columns,
    array $ids,
    bool $validMotorOnly,
    bool $recentOnly
): array {
    $result = [];
    foreach (array_chunk($ids, 50) as $group) {
        $branches = [];
        $parameters = [];
        foreach ($group as $id) {
            $selectedColumns = array_map(
                static function (string $column): string {
                    return '`' . $column . '`';
                },
                $columns
            );
            $branches[] = '(SELECT id_komponen, ' . implode(', ', $selectedColumns)
                . ', waktu_pengukuran FROM ' . $table
                . ' WHERE id_komponen = ?'
                . ($recentOnly ? ' AND waktu_pengukuran >= DATE_SUB(NOW(), INTERVAL 30 DAY)' : '')
                . ($validMotorOnly ? ' AND suhu_motor > 0' : '')
                . ' ORDER BY waktu_pengukuran DESC LIMIT 28)';
            $parameters[] = (int)$id;
        }

        $sql = implode(' UNION ALL ', $branches)
            . ' ORDER BY id_komponen ASC, waktu_pengukuran ASC';
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int)$row['id_komponen']][] = $row;
        }
    }

    return $result;
}

try {
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/sensor_status.php';
    $pdo = getDBConnection();
    $hanyaDenganLog = isset($_GET['hanya_dengan_log']) && $_GET['hanya_dengan_log'] === '1';
    $statusAlertNormal = "LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(TRIM(a.status_penanganan), ''), 'Belum Ditangani')), ' ', ''), '_', ''), '-', ''))";
    $statusAlertTerbaru = "LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(TRIM(terbaru.status_penanganan), ''), 'Belum Ditangani')), ' ', ''), '_', ''), '-', ''))";

    // 1. Ambil master komponen dari database
    $stmtKomp = $pdo->query(
        'SELECT i.id_komponen, i.nama_komponen, i.gedung, i.nama_mesin,
                i.status, i.deskripsi, i.last_seen, i.ip_lan, i.ip_wifi,
                CASE WHEN i.last_seen IS NULL
                    OR i.last_seen < DATE_SUB(NOW(), INTERVAL 60 SECOND)
                    THEN 1 ELSE 0 END AS haiwell_offline,
                TIMESTAMPDIFF(SECOND, i.last_seen, NOW()) AS last_seen_age_seconds,
                CASE WHEN (
                    EXISTS (
                        SELECT 1 FROM dpm_sensor_suhu_log AS s
                        WHERE s.id_komponen = i.id_komponen
                    )
                    OR EXISTS (
                        SELECT 1 FROM dpm_sensor_getaran_log AS g
                        WHERE g.id_komponen = i.id_komponen
                    )
                ) THEN 1 ELSE 0 END AS ada_data_sensor,
                aa.id_alert AS alert_aktif_id, aa.status_terakhir AS status_alert_aktif,
                t.ambang_suhu_panel_warning, t.ambang_suhu_panel_critical,
                t.ambang_kelembapan_warning, t.ambang_kelembapan_critical,
                t.ambang_suhu_motor_warning, t.ambang_suhu_motor_critical,
                t.ambang_getaran_x_warning, t.ambang_getaran_x_critical,
                t.ambang_getaran_y_warning, t.ambang_getaran_y_critical,
                t.ambang_getaran_z_warning, t.ambang_getaran_z_critical,
                t.ambang_perpindahan_x_warning, t.ambang_perpindahan_x_critical,
                t.ambang_perpindahan_y_warning, t.ambang_perpindahan_y_critical,
                t.ambang_perpindahan_z_warning, t.ambang_perpindahan_z_critical
         FROM dpm_informasi_komponen AS i
         LEFT JOIN dpm_konfigurasi_threshold AS t ON t.id_komponen = i.id_komponen
         LEFT JOIN (
             SELECT a.id_alert, a.id_komponen, a.status_terakhir
             FROM dpm_laporan_kejadian AS a
             WHERE ' . $statusAlertNormal . ' IN (\'belumditangani\', \'sedangditangani\')
               AND NOT EXISTS (
                   SELECT 1
                   FROM dpm_laporan_kejadian AS terbaru
                   WHERE terbaru.id_komponen = a.id_komponen
                     AND ' . $statusAlertTerbaru . ' IN (\'belumditangani\', \'sedangditangani\')
                     AND (
                         terbaru.waktu_mulai > a.waktu_mulai
                         OR (terbaru.waktu_mulai = a.waktu_mulai AND terbaru.id_alert > a.id_alert)
                     )
               )
         ) AS aa ON aa.id_komponen = i.id_komponen
         ' . ($hanyaDenganLog ? '
         WHERE (
             EXISTS (
                 SELECT 1 FROM dpm_sensor_suhu_log AS s
                     WHERE s.id_komponen = i.id_komponen
             )
             OR EXISTS (
                 SELECT 1 FROM dpm_sensor_getaran_log AS g
                     WHERE g.id_komponen = i.id_komponen
             )
             OR aa.id_alert IS NOT NULL
         )' : '') . '
         ORDER BY i.gedung ASC, i.nama_mesin ASC, i.id_komponen ASC'
    );
    $rows = $stmtKomp->fetchAll();

    $componentIds = array_map(
        static function (array $row): int {
            return (int)$row['id_komponen'];
        },
        $rows
    );
    $historyPanel = ambilRiwayatDashboard(
        $pdo,
        'dpm_sensor_suhu_log',
        ['suhu_panel', 'kelembapan'],
        $componentIds,
        false,
        $hanyaDenganLog
    );
    $historyVibration = ambilRiwayatDashboard(
        $pdo,
        'dpm_sensor_getaran_log',
        [
            'suhu_motor', 'getaran_x', 'getaran_y', 'getaran_z',
            'perpindahan_x', 'perpindahan_y', 'perpindahan_z',
        ],
        $componentIds,
        false,
        $hanyaDenganLog
    );
    $statusEvaluationStart = date('Y-m-d H:i:s', time() - 30 * 86400);
    $definisiParameter = [
        'suhu_panel' => [
            'label' => 'Suhu Panel', 'unit' => '°C', 'log' => 'suhu_panel',
            'warning' => 'ambang_suhu_panel_warning', 'critical' => 'ambang_suhu_panel_critical',
        ],
        'kelembapan' => [
            'label' => 'Kelembapan', 'unit' => '% RH', 'log' => 'kelembapan',
            'warning' => 'ambang_kelembapan_warning', 'critical' => 'ambang_kelembapan_critical',
        ],
        'suhu_motor' => [
            'label' => 'Suhu Motor', 'unit' => '°C', 'log' => 'suhu_motor',
            'warning' => 'ambang_suhu_motor_warning', 'critical' => 'ambang_suhu_motor_critical',
        ],
        'getaran_x' => [
            'label' => 'Getaran Sumbu X (Velocity X)', 'unit' => 'mm/s', 'log' => 'getaran_x',
            'warning' => 'ambang_getaran_x_warning', 'critical' => 'ambang_getaran_x_critical',
        ],
        'getaran_y' => [
            'label' => 'Getaran Sumbu Y (Velocity Y)', 'unit' => 'mm/s', 'log' => 'getaran_y',
            'warning' => 'ambang_getaran_y_warning', 'critical' => 'ambang_getaran_y_critical',
        ],
        'getaran_z' => [
            'label' => 'Getaran Sumbu Z (Velocity Z)', 'unit' => 'mm/s', 'log' => 'getaran_z',
            'warning' => 'ambang_getaran_z_warning', 'critical' => 'ambang_getaran_z_critical',
        ],
        'perpindahan_x' => [
            'label' => 'Perpindahan Sumbu X (Displacement X)', 'unit' => 'µm', 'log' => 'perpindahan_x',
            'warning' => 'ambang_perpindahan_x_warning', 'critical' => 'ambang_perpindahan_x_critical',
        ],
        'perpindahan_y' => [
            'label' => 'Perpindahan Sumbu Y (Displacement Y)', 'unit' => 'µm', 'log' => 'perpindahan_y',
            'warning' => 'ambang_perpindahan_y_warning', 'critical' => 'ambang_perpindahan_y_critical',
        ],
        'perpindahan_z' => [
            'label' => 'Perpindahan Sumbu Z (Displacement Z)', 'unit' => 'µm', 'log' => 'perpindahan_z',
            'warning' => 'ambang_perpindahan_z_warning', 'critical' => 'ambang_perpindahan_z_critical',
        ],
    ];

    $thresholdsByComponent = [];
    foreach ($rows as $row) {
        $id = (int)$row['id_komponen'];
        foreach ($definisiParameter as $key => $definition) {
            $warning = $row[$definition['warning']] ?? null;
            $critical = $row[$definition['critical']] ?? null;
            $thresholdsByComponent[$id][$key] = [
                $warning !== null ? (float)$warning : null,
                $critical !== null ? (float)$critical : null,
            ];
        }
    }
    $statusEvaluationEnd = date('Y-m-d H:i:s');
    $statusByComponent = $hanyaDenganLog
        ? evaluasiPersistensiSensorBatch(
            $pdo,
            $componentIds,
            $thresholdsByComponent,
            $statusEvaluationStart,
            $statusEvaluationEnd,
            1
        )
        : [];
    $stmtKomp->closeCursor();
    unset($stmtKomp, $pdo);

    $mesinMap = [];

    foreach ($rows as $r) {
        $idKomp    = (int)$r['id_komponen'];
        $namaKomp  = trim($r['nama_komponen']);
        $gedungRaw = trim($r['gedung']);
        $gedung    = namaGedungTampilan($gedungRaw);
        $namaMesin = trim($r['nama_mesin']);
        $lastSeen = $r['last_seen'] !== null ? (string)$r['last_seen'] : null;
        $lastSeenAge = $r['last_seen_age_seconds'] === null
            ? null
            : max(0, (int)$r['last_seen_age_seconds']);
        $statusOperasional = strtoupper(trim((string)($r['status'] ?? '')));
        $statusSistem = $statusOperasional;
        $deskripsiSistem = (string)($r['deskripsi'] ?? '');
        if ((int)$r['haiwell_offline'] === 1) {
            $statusSistem = 'HAIWELL_OFFLINE';
            $deskripsiSistem = 'Koneksi Haiwell CBOX-10 terputus (Wi-Fi/LAN) atau perangkat mati > 1 menit.';
        }

        $logSuhu = $historyPanel[$idKomp] ?? [];
        $logGetaranRaw = $historyVibration[$idKomp] ?? [];
        $logGetaran = array_values(array_filter(
            $logGetaranRaw,
            static fn(array $reading): bool => $reading['suhu_motor'] !== null
                && (float)$reading['suhu_motor'] > 0
        ));
        $riwayatSuhu = ['suhu_panel' => 0, 'kelembapan' => 0];
        foreach ($logSuhu as $reading) {
            foreach (array_keys($riwayatSuhu) as $key) {
                if ($reading[$key] !== null) $riwayatSuhu[$key] = 1;
            }
        }
        $riwayatGetaran = array_fill_keys([
            'suhu_motor', 'getaran_x', 'getaran_y', 'getaran_z',
            'perpindahan_x', 'perpindahan_y', 'perpindahan_z',
        ], 0);
        foreach ($logGetaranRaw as $reading) {
            foreach (array_keys($riwayatGetaran) as $key) {
                if ($reading[$key] !== null) $riwayatGetaran[$key] = 1;
            }
        }

        $lastSuhu    = !empty($logSuhu) ? end($logSuhu) : null;
        $lastGetaran = !empty($logGetaran) ? end($logGetaran) : null;

        // Tentukan suhu aktual dari pembacaan valid terbaru.
        $suhu = null;
        $suhuParameter = 'suhu_panel';
        if ($lastGetaran && $lastGetaran['suhu_motor'] !== null) {
            $suhu = (float)$lastGetaran['suhu_motor'];
            $suhuParameter = 'suhu_motor';
        } elseif ($lastSuhu && $lastSuhu['suhu_panel'] !== null) {
            $suhu = (float)$lastSuhu['suhu_panel'];
        }

        // Tentukan getaran tertinggi dari sumbu X, Y, Z
        $getaran = null;
        if ($lastGetaran) {
            $sumbuGetaran = array_filter(
                [$lastGetaran['getaran_x'], $lastGetaran['getaran_y'], $lastGetaran['getaran_z']],
                static fn($nilai): bool => $nilai !== null
            );
            if ($sumbuGetaran) {
                $getaran = max(array_map('floatval', $sumbuGetaran));
            }
        }
        $nilaiParameter = [
            'suhu_panel' => $lastSuhu && $lastSuhu['suhu_panel'] !== null ? (float)$lastSuhu['suhu_panel'] : null,
            'kelembapan' => $lastSuhu && $lastSuhu['kelembapan'] !== null ? (float)$lastSuhu['kelembapan'] : null,
            'suhu_motor' => $lastGetaran && $lastGetaran['suhu_motor'] !== null ? (float)$lastGetaran['suhu_motor'] : null,
            'getaran_x' => $lastGetaran && $lastGetaran['getaran_x'] !== null ? (float)$lastGetaran['getaran_x'] : null,
            'getaran_y' => $lastGetaran && $lastGetaran['getaran_y'] !== null ? (float)$lastGetaran['getaran_y'] : null,
            'getaran_z' => $lastGetaran && $lastGetaran['getaran_z'] !== null ? (float)$lastGetaran['getaran_z'] : null,
            'perpindahan_x' => $lastGetaran && $lastGetaran['perpindahan_x'] !== null ? (float)$lastGetaran['perpindahan_x'] : null,
            'perpindahan_y' => $lastGetaran && $lastGetaran['perpindahan_y'] !== null ? (float)$lastGetaran['perpindahan_y'] : null,
            'perpindahan_z' => $lastGetaran && $lastGetaran['perpindahan_z'] !== null ? (float)$lastGetaran['perpindahan_z'] : null,
        ];
        $thresholds = [];
        $sensors = [];
        foreach ($definisiParameter as $kode => $definisi) {
            $warning = $r[$definisi['warning']] !== null ? (float)$r[$definisi['warning']] : null;
            $critical = $r[$definisi['critical']] !== null ? (float)$r[$definisi['critical']] : null;
            $thresholds[$kode] = [$warning, $critical];
            $riwayat = in_array($kode, ['suhu_panel', 'kelembapan'], true)
                ? $riwayatSuhu
                : $riwayatGetaran;
            $aktif = (int)($riwayat[$definisi['log']] ?? 0) > 0
                || $warning !== null
                || $critical !== null;
            if ($aktif) {
                $sensors[] = [
                    'key' => $kode,
                    'label' => $definisi['label'],
                    'unit' => $definisi['unit'],
                    'warning' => $warning,
                    'critical' => $critical,
                ];
            }
        }
        $statusParameter = $statusByComponent[$idKomp] ?? [];
        $parameter = [];
        foreach ($sensors as $sensor) {
            $parameter[$sensor['key']] = $nilaiParameter[$sensor['key']];
        }
        $parameterGetaran = ['suhu_motor', 'getaran_x', 'getaran_y', 'getaran_z', 'perpindahan_x', 'perpindahan_y', 'perpindahan_z'];
        $adaSensorGetaran = (bool)array_intersect(array_column($sensors, 'key'), $parameterGetaran);
        $ambangSuhu = $thresholds[$suhuParameter];
        $sumbuThreshold = array_values(array_filter(
            [$thresholds['getaran_x'] ?? null, $thresholds['getaran_y'] ?? null, $thresholds['getaran_z'] ?? null],
            static fn(?array $pair): bool => $pair !== null && $pair[0] !== null && $pair[1] !== null
        ));
        if ($adaSensorGetaran && $sumbuThreshold) {
            $ambangGetaran = [
                min(array_column($sumbuThreshold, 0)),
                min(array_column($sumbuThreshold, 1)),
            ];
        } elseif ($adaSensorGetaran) {
            $ambangGetaran = [null, null];
        } else {
            $ambangGetaran = [null, null];
        }
        $ambangKelembapan = $thresholds['kelembapan'];
        $waktuParameter = [];
        foreach ($parameter as $kodeParameter => $nilaiParameter) {
            $waktuParameter[$kodeParameter] = in_array($kodeParameter, ['suhu_panel', 'kelembapan'], true)
                ? ($lastSuhu['waktu_pengukuran'] ?? null)
                : ($lastGetaran['waktu_pengukuran'] ?? null);
        }

        // Kumpulkan deret waktu asli dari database untuk grafik
        $deretSuhu = [];
        $sourceSuhu = !empty($logGetaran) ? $logGetaran : $logSuhu;
        foreach ($sourceSuhu as $row) {
            $val = $row['suhu_motor'] ?? $row['suhu_panel'] ?? null;
            if ($val !== null) $deretSuhu[] = (float)$val;
        }

        $deretGetaran = [];
        $deretGetaranX = [];
        $deretGetaranY = [];
        $deretGetaranZ = [];
        foreach ($logGetaran as $row) {
            $deretGetaranX[] = $row['getaran_x'] === null ? null : (float)$row['getaran_x'];
            $deretGetaranY[] = $row['getaran_y'] === null ? null : (float)$row['getaran_y'];
            $deretGetaranZ[] = $row['getaran_z'] === null ? null : (float)$row['getaran_z'];
            $sumbuGetaran = array_filter(
                [$row['getaran_x'], $row['getaran_y'], $row['getaran_z']],
                static fn($nilai): bool => $nilai !== null
            );
            if ($sumbuGetaran) {
                $deretGetaran[] = max(array_map('floatval', $sumbuGetaran));
            }
        }

        // Status online ditentukan per komponen dari log sensor terbaru.
        $waktuSuhu    = $lastSuhu['waktu_pengukuran'] ?? null;
        $waktuGetaran = $lastGetaran['waktu_pengukuran'] ?? null;
        $waktuTerbaru = max($waktuSuhu ?? '', $waktuGetaran ?? '');
        $usiaSensor   = $waktuTerbaru !== '' ? max(0, time() - strtotime($waktuTerbaru)) : null;
        $adaDataSensor = (bool)$r['ada_data_sensor'];
        $alertAktif = $r['alert_aktif_id'] !== null;
        $statusSistemOffline = in_array($statusSistem, [
            'HAIWELL_OFFLINE', 'MACHINE_ERROR', 'STANDBY',
            'SENSOR_OFFLINE', 'SENSOR_ERROR', 'OFFLINE',
        ], true);
        $statusDashboard = $alertAktif
            ? 'alert'
            : (!$adaDataSensor || $usiaSensor === null || $usiaSensor > 10 * 60 || $statusSistemOffline
                ? 'offline'
                : 'normal');
        $isAktif = $adaDataSensor
            && $usiaSensor !== null
            && $usiaSensor <= 10 * 60
            && !$statusSistemOffline;

        $keyMesin = $gedung . '::' . $namaMesin;
        if (!isset($mesinMap[$keyMesin])) {
            $mesinMap[$keyMesin] = [
                'nama'       => $namaMesin,
                'gedung'     => $gedung,
                'nyala'      => 0,
                'waktuAktif' => '100.0%',
                'komponen_nyala' => 0,
                'komponen'   => [],
            ];
        }

        if ($isAktif) {
            $mesinMap[$keyMesin]['nyala'] = 1;
            $mesinMap[$keyMesin]['komponen_nyala']++;
        }

        $mulai = [];
        if ($waktuSuhu) {
            $mulai['suhu'] = [date('H:i', strtotime($waktuSuhu)), formatRelatif($waktuSuhu)];
        }
        if ($waktuGetaran) {
            $mulai['getaran'] = [date('H:i', strtotime($waktuGetaran)), formatRelatif($waktuGetaran)];
        }
        if ($lastSuhu && $lastSuhu['kelembapan'] !== null) {
            $mulai['kelembapan'] = [
                date('H:i', strtotime($lastSuhu['waktu_pengukuran'])),
                formatRelatif($lastSuhu['waktu_pengukuran']),
            ];
        }

        $mesinMap[$keyMesin]['komponen'][] = [
            'id_komponen'   => $idKomp,
            'nama'          => $namaKomp,
            'ada_data_sensor' => $adaDataSensor,
            'status_dashboard' => $statusDashboard,
            'status'        => $statusSistem,
            'status_operasional' => $statusOperasional,
            'deskripsi'     => $deskripsiSistem,
            'last_seen'     => $lastSeen,
            'last_seen_age_seconds' => $lastSeenAge,
            'ip_lan'        => $r['ip_lan'],
            'ip_wifi'       => $r['ip_wifi'],
            'ambang'        => [
                'suhu' => $ambangSuhu,
                'getaran' => $ambangGetaran,
                'kelembapan' => $ambangKelembapan,
            ],
            'ambang_parameter' => $thresholds,
            'sensors' => $sensors,
            'parameter' => $parameter,
            'status_parameter' => array_map(
                static fn(array $evaluation): string => $evaluation['status'],
                $statusParameter
            ),
            'evaluasi_parameter' => $statusParameter,
            'suhu_parameter' => $suhuParameter,
            'waktu_parameter' => $waktuParameter,
            'suhu'          => $suhu,
            'getaran'       => $getaran,
            'waktu_suhu'    => $lastGetaran && $lastGetaran['suhu_motor'] !== null
                ? $lastGetaran['waktu_pengukuran']
                : ($lastSuhu['waktu_pengukuran'] ?? null),
            'waktu_getaran' => $adaSensorGetaran ? ($lastGetaran['waktu_pengukuran'] ?? null) : null,
            'suhu_panel'    => $lastSuhu && $lastSuhu['suhu_panel'] !== null
                ? (float)$lastSuhu['suhu_panel']
                : null,
            'kelembapan'    => $lastSuhu && $lastSuhu['kelembapan'] !== null
                ? (float)$lastSuhu['kelembapan']
                : null,
            'waktu_kelembapan' => $lastSuhu && $lastSuhu['kelembapan'] !== null
                ? $lastSuhu['waktu_pengukuran']
                : null,
            'ada_sensor_getaran' => $adaSensorGetaran,
            'alert_aktif_id' => $r['alert_aktif_id'] !== null ? (int)$r['alert_aktif_id'] : null,
            'status_alert_aktif' => $r['status_alert_aktif'],
            'deret_suhu'    => $deretSuhu,
            'deret_getaran' => $deretGetaran,
            'deret_getaran_x' => $deretGetaranX,
            'deret_getaran_y' => $deretGetaranY,
            'deret_getaran_z' => $deretGetaranZ,
            'deret_kelembapan' => array_values(array_filter(
                array_map(
                    static fn(array $row): ?float => $row['kelembapan'] === null ? null : (float)$row['kelembapan'],
                    $logSuhu
                ),
                static fn(?float $nilai): bool => $nilai !== null
            )),
            'bentuk'        => 'datar',
            'mulai'         => $mulai,
            'waktu'         => $waktuTerbaru ?: null,
            'nyala'          => $isAktif,
            'terakhir_aktif' => $waktuTerbaru !== '' ? formatRelatif($waktuTerbaru) : null,
            'sensor_age_seconds' => $usiaSensor,
        ];
    }

    echo json_encode([
        'ok'         => true,
        'updated_at' => date('H:i:s'),
        'mesin'      => array_values($mesinMap),
    ]);
} catch (Throwable $e) {
    error_log('api/get_data.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok'  => false,
        'err' => $e->getMessage(),
    ]);
}