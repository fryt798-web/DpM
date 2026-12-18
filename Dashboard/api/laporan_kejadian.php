<?php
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

function balas(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function ambilPuncakSensor(PDO $pdo, int $idKomponen, string $indikator, string $sejak): ?array
{
    $kolomSensor = [
        'suhu_motor' => ['dpm_sensor_getaran_log', 'suhu_motor'],
        'getaran_x' => ['dpm_sensor_getaran_log', 'getaran_x'],
        'getaran_y' => ['dpm_sensor_getaran_log', 'getaran_y'],
        'getaran_z' => ['dpm_sensor_getaran_log', 'getaran_z'],
        'perpindahan_x' => ['dpm_sensor_getaran_log', 'perpindahan_x'],
        'perpindahan_y' => ['dpm_sensor_getaran_log', 'perpindahan_y'],
        'perpindahan_z' => ['dpm_sensor_getaran_log', 'perpindahan_z'],
        'suhu_panel' => ['dpm_sensor_suhu_log', 'suhu_panel'],
        'kelembapan' => ['dpm_sensor_suhu_log', 'kelembapan'],
    ];

    if (isset($kolomSensor[$indikator])) {
        [$tabel, $kolom] = $kolomSensor[$indikator];
        $stmt = $pdo->prepare(
            "SELECT {$kolom} AS nilai, waktu_pengukuran
             FROM {$tabel}
             WHERE id_komponen = ? AND waktu_pengukuran >= ? AND {$kolom} IS NOT NULL"
            . ($tabel === 'dpm_sensor_getaran_log' ? ' AND suhu_motor > 0' : '')
            . " ORDER BY {$kolom} DESC, waktu_pengukuran DESC LIMIT 1"
        );
        $stmt->execute([$idKomponen, $sejak]);
    } elseif ($indikator === 'suhu') {
        $stmt = $pdo->prepare(
            'SELECT nilai, waktu_pengukuran
             FROM (
                 SELECT suhu_motor AS nilai, waktu_pengukuran
                 FROM dpm_sensor_getaran_log
                 WHERE id_komponen = ? AND waktu_pengukuran >= ? AND suhu_motor > 0
                 UNION ALL
                 SELECT suhu_panel AS nilai, waktu_pengukuran
                 FROM dpm_sensor_suhu_log
                 WHERE id_komponen = ? AND waktu_pengukuran >= ?
             ) AS pembacaan
             WHERE nilai IS NOT NULL
             ORDER BY nilai DESC, waktu_pengukuran DESC
             LIMIT 1'
        );
        $stmt->execute([$idKomponen, $sejak, $idKomponen, $sejak]);
    } elseif ($indikator === 'kelembapan') {
        $stmt = $pdo->prepare(
            'SELECT kelembapan AS nilai, waktu_pengukuran
             FROM dpm_sensor_suhu_log
             WHERE id_komponen = ? AND waktu_pengukuran >= ?
               AND kelembapan IS NOT NULL
             ORDER BY nilai DESC, waktu_pengukuran DESC
             LIMIT 1'
        );
        $stmt->execute([$idKomponen, $sejak]);
    } else {
        $stmt = $pdo->prepare(
            'SELECT GREATEST(
                        COALESCE(getaran_x, getaran_y, getaran_z),
                        COALESCE(getaran_y, getaran_z, getaran_x),
                        COALESCE(getaran_z, getaran_x, getaran_y)
                    ) AS nilai, waktu_pengukuran
             FROM dpm_sensor_getaran_log
             WHERE id_komponen = ? AND waktu_pengukuran >= ? AND suhu_motor > 0
             ORDER BY nilai DESC, waktu_pengukuran DESC
             LIMIT 1'
        );
        $stmt->execute([$idKomponen, $sejak]);
    }

    $puncak = $stmt->fetch();
    return $puncak
        ? ['nilai' => (float)$puncak['nilai'], 'waktu' => $puncak['waktu_pengukuran']]
        : null;
}

try {
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/alert_data.php';
    require_once __DIR__ . '/sensor_status.php';
    $pdo = getDBConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        balas(200, ['ok' => true, 'alert_aktif' => ambilAlert($pdo, null, true)]);
    }

    if ($method !== 'POST') {
        header('Allow: GET, POST');
        balas(405, ['ok' => false, 'err' => 'Metode tidak diizinkan']);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input) || !isset($input['alerts']) || !is_array($input['alerts']) || count($input['alerts']) > 500) {
        balas(400, ['ok' => false, 'err' => 'Format daftar alert tidak valid']);
    }

    $alerts = [];
    foreach ($input['alerts'] as $alert) {
        if (!is_array($alert)
            || !isset($alert['id_komponen'], $alert['indikator'], $alert['status'], $alert['nilai'], $alert['waktu_pengukuran'])
            || !is_numeric($alert['id_komponen'])
            || (int)$alert['id_komponen'] < 1
            || !is_numeric($alert['nilai'])
            || !is_finite((float)$alert['nilai'])
            || !in_array($alert['indikator'], [
                'suhu_motor', 'suhu_panel',
                'getaran_x', 'getaran_y', 'getaran_z',
                'perpindahan_x', 'perpindahan_y', 'perpindahan_z',
            ], true)
            || !in_array($alert['status'], ['warning', 'critical'], true)
        ) {
            balas(400, ['ok' => false, 'err' => 'Ada data alert yang tidak valid']);
        }

        $waktuPengukuran = (string)$alert['waktu_pengukuran'];
        $waktuTerurai = DateTime::createFromFormat('!Y-m-d H:i:s', $waktuPengukuran);
        if (!$waktuTerurai || $waktuTerurai->format('Y-m-d H:i:s') !== $waktuPengukuran) {
            balas(400, ['ok' => false, 'err' => 'Waktu pengukuran alert tidak valid']);
        }

        $idKomponen = (int)$alert['id_komponen'];
        $indikator = $alert['indikator'];
        $alerts[$idKomponen . ':' . $indikator] = [
            'id_komponen' => $idKomponen,
            'indikator' => $indikator,
        ];
    }

    $thresholdColumns = [
        'suhu_panel' => ['ambang_suhu_panel_warning', 'ambang_suhu_panel_critical'],
        'kelembapan' => ['ambang_kelembapan_warning', 'ambang_kelembapan_critical'],
        'suhu_motor' => ['ambang_suhu_motor_warning', 'ambang_suhu_motor_critical'],
        'getaran_x' => ['ambang_getaran_x_warning', 'ambang_getaran_x_critical'],
        'getaran_y' => ['ambang_getaran_y_warning', 'ambang_getaran_y_critical'],
        'getaran_z' => ['ambang_getaran_z_warning', 'ambang_getaran_z_critical'],
        'perpindahan_x' => ['ambang_perpindahan_x_warning', 'ambang_perpindahan_x_critical'],
        'perpindahan_y' => ['ambang_perpindahan_y_warning', 'ambang_perpindahan_y_critical'],
        'perpindahan_z' => ['ambang_perpindahan_z_warning', 'ambang_perpindahan_z_critical'],
    ];
    $stmtThreshold = $pdo->prepare(
        'SELECT i.status, i.last_seen,
                TIMESTAMPDIFF(SECOND, i.last_seen, NOW()) AS last_seen_age_seconds,
                ambang_suhu_panel_warning, ambang_suhu_panel_critical,
                ambang_kelembapan_warning, ambang_kelembapan_critical,
                ambang_suhu_motor_warning, ambang_suhu_motor_critical,
                ambang_getaran_x_warning, ambang_getaran_x_critical,
                ambang_getaran_y_warning, ambang_getaran_y_critical,
                ambang_getaran_z_warning, ambang_getaran_z_critical,
                ambang_perpindahan_x_warning, ambang_perpindahan_x_critical,
                ambang_perpindahan_y_warning, ambang_perpindahan_y_critical,
                ambang_perpindahan_z_warning, ambang_perpindahan_z_critical
         FROM dpm_informasi_komponen AS i
         LEFT JOIN dpm_konfigurasi_threshold AS t ON t.id_komponen = i.id_komponen
         WHERE i.id_komponen = ?'
    );
    $qualifiedAlerts = [];
    foreach ($alerts as $candidate) {
        $stmtThreshold->execute([$candidate['id_komponen']]);
        $thresholdRow = $stmtThreshold->fetch(PDO::FETCH_ASSOC) ?: [];
        $lastSeenAge = isset($thresholdRow['last_seen_age_seconds'])
            ? max(0, (int)$thresholdRow['last_seen_age_seconds'])
            : null;
        $systemStatus = strtoupper(trim((string)($thresholdRow['status'] ?? '')));
        if (!in_array($systemStatus, ['NORMAL', 'WARNING', 'CRITICAL'], true)
            || $lastSeenAge === null
            || $lastSeenAge > 60
        ) {
            continue;
        }
        $thresholds = [];
        foreach ($thresholdColumns as $key => [$warningColumn, $criticalColumn]) {
            $thresholds[$key] = [
                isset($thresholdRow[$warningColumn]) ? (float)$thresholdRow[$warningColumn] : null,
                isset($thresholdRow[$criticalColumn]) ? (float)$thresholdRow[$criticalColumn] : null,
            ];
        }
        $evaluations = evaluasiPersistensiSensor(
            $pdo,
            $candidate['id_komponen'],
            $thresholds,
            null,
            null,
            1
        );
        $keys = [$candidate['indikator']];
        $chosen = null;
        foreach ($keys as $key) {
            if (!isset($evaluations[$key]) || $evaluations[$key]['status'] === 'normal') {
                continue;
            }
            if ($chosen === null
                || ['normal' => 0, 'warning' => 1, 'critical' => 2][$evaluations[$key]['status']]
                    > ['normal' => 0, 'warning' => 1, 'critical' => 2][$chosen['status']]) {
                $chosen = $evaluations[$key];
            }
        }
        if ($chosen !== null && $chosen['value'] !== null && $chosen['time'] !== null) {
            $qualifiedAlerts[$candidate['id_komponen'] . ':' . $candidate['indikator']] = [
                'id_komponen' => $candidate['id_komponen'],
                'indikator' => $candidate['indikator'],
                'status' => $chosen['status'],
                'nilai' => $chosen['value'],
                'waktu_pengukuran' => $chosen['time'],
            ];
        }
    }
    $alertsByComponent = [];
    foreach ($qualifiedAlerts as $alert) {
        $id = (int)$alert['id_komponen'];
        $current = $alertsByComponent[$id] ?? null;
        $severity = ['warning' => 1, 'critical' => 2];
        if ($current === null
            || $severity[$alert['status']] > $severity[$current['status']]
        ) {
            $alertsByComponent[$id] = $alert;
        }
    }
    $alerts = $alertsByComponent;

    $pdo->beginTransaction();
    $alertBaruIds = [];
    $componentIds = array_map('intval', array_keys($alerts));
    $knownComponents = [];
    if ($componentIds) {
        $componentLock = $pdo->prepare(
            'SELECT id_komponen
             FROM dpm_informasi_komponen
             WHERE id_komponen IN (' . implode(', ', array_fill(0, count($componentIds), '?')) . ')
             ORDER BY id_komponen
             FOR UPDATE'
        );
        $componentLock->execute($componentIds);
        foreach ($componentLock->fetchAll(PDO::FETCH_COLUMN) as $componentId) {
            $knownComponents[(int)$componentId] = true;
        }
    }
    $aktif = $pdo->query(
        'SELECT id_alert, id_komponen, indikator, status_terakhir, waktu_mulai,
                waktu_update, status_penanganan, waktu_selesai, nilai_tertinggi, waktu_puncak,
                (COALESCE(waktu_selesai, waktu_status_update, waktu_update)
                    >= DATE_SUB(NOW(), INTERVAL 60 MINUTE)) AS cooldown_active
         FROM dpm_laporan_kejadian
         WHERE (LOWER(REPLACE(REPLACE(REPLACE(
                    TRIM(COALESCE(NULLIF(TRIM(status_penanganan), \'\'), \'Belum Ditangani\')),
                    \' \', \'\'), \'_\', \'\'), \'-\', \'\')) <> \'telahditangani\'
            OR COALESCE(waktu_selesai, waktu_status_update, waktu_update)
                >= DATE_SUB(NOW(), INTERVAL 60 MINUTE))
         FOR UPDATE'
    )->fetchAll();
    $aktifPerKomponen = [];
    $cooldownMap = [];
    foreach ($aktif as $row) {
        $handling = strtolower(str_replace(
            [' ', '_', '-'],
            '',
            trim((string)$row['status_penanganan'])
        ));
        if ($handling !== 'telahditangani') {
            $idKomponen = (int)$row['id_komponen'];
            if (!isset($aktifPerKomponen[$idKomponen])) {
                $aktifPerKomponen[$idKomponen] = [];
            }
            $aktifPerKomponen[$idKomponen][] = $row;
        } elseif ((int)$row['cooldown_active'] === 1
            && (strtolower((string)$row['status_terakhir']) === 'warning'
            || strtolower((string)$row['status_terakhir']) === 'critical'
        )) {
            $cooldownMap[(int)$row['id_komponen']] = true;
        }
    }

    $perbarui = $pdo->prepare(
        'UPDATE dpm_laporan_kejadian
         SET waktu_update = ?, status_terakhir = ?
         WHERE id_alert = ?'
    );
    $perbaruiPuncak = $pdo->prepare(
        'UPDATE dpm_laporan_kejadian
         SET nilai_tertinggi = ?, waktu_puncak = ?
         WHERE id_alert = ?'
    );
    $tambah = $pdo->prepare(
        'INSERT INTO dpm_laporan_kejadian
            (id_komponen, indikator, status_terakhir, status_penanganan,
             nilai_tertinggi, waktu_puncak, waktu_mulai, waktu_update, waktu_status_update)
         VALUES (?, ?, ?, \'Belum Ditangani\', ?, ?, ?, ?, NOW())'
    );
    $selesaikan = $pdo->prepare(
        'UPDATE dpm_laporan_kejadian
         SET waktu_selesai = NOW()
         WHERE id_alert = ? AND waktu_selesai IS NULL'
    );

    foreach ($alerts as $idKomponen => $alert) {
        if (!isset($knownComponents[$alert['id_komponen']])) {
            throw new RuntimeException('Komponen tidak ditemukan: ' . $alert['id_komponen']);
        }

        $activeRows = $aktifPerKomponen[$idKomponen] ?? [];
        usort($activeRows, static function (array $left, array $right): int {
            $severity = ['warning' => 1, 'critical' => 2];
            $levelOrder = ($severity[strtolower((string)$right['status_terakhir'])] ?? 0)
                <=> ($severity[strtolower((string)$left['status_terakhir'])] ?? 0);
            return $levelOrder ?: ((int)$left['id_alert'] <=> (int)$right['id_alert']);
        });

        if ($activeRows) {
            $row = $activeRows[0];
            $idAlert = (int)$row['id_alert'];
            $currentLevel = strtolower((string)$row['status_terakhir']);
            $escalated = $currentLevel === 'warning' && $alert['status'] === 'critical';
            $nextLevel = $currentLevel === 'critical' ? 'critical' : $alert['status'];
            $newerReading = empty($row['waktu_update'])
                || $alert['waktu_pengukuran'] > $row['waktu_update'];
            if ($escalated || $newerReading) {
                if ($escalated) {
                    $alertBaruIds[] = $idAlert;
                }
                $perbarui->execute([
                    $alert['waktu_pengukuran'],
                    $nextLevel,
                    $idAlert,
                ]);
            }
            if ($alert['indikator'] === $row['indikator']) {
                $puncak = ambilPuncakSensor(
                    $pdo,
                    $alert['id_komponen'],
                    (string)$row['indikator'],
                    $row['waktu_mulai']
                );
                $nilaiPuncak = $puncak['nilai'] ?? null;
                $waktuPuncak = $puncak['waktu'] ?? null;
                $nilaiTersimpan = $row['nilai_tertinggi'] === null
                    ? null : (float)$row['nilai_tertinggi'];
                if ($nilaiPuncak !== null && ($nilaiTersimpan === null
                    || $nilaiPuncak > $nilaiTersimpan
                    || ($nilaiPuncak === $nilaiTersimpan
                        && $waktuPuncak > ($row['waktu_puncak'] ?? ''))
                )) {
                    $perbaruiPuncak->execute([$nilaiPuncak, $waktuPuncak, $idAlert]);
                }
            }
            foreach (array_slice($activeRows, 1) as $duplicate) {
                $selesaikan->execute([(int)$duplicate['id_alert']]);
            }
        } elseif (!isset($cooldownMap[(int)$idKomponen])) {
            $tambah->execute([
                $alert['id_komponen'],
                $alert['indikator'],
                $alert['status'],
                $alert['nilai'],
                $alert['waktu_pengukuran'],
                $alert['waktu_pengukuran'],
                $alert['waktu_pengukuran'],
            ]);
            $idAlert = (int)$pdo->lastInsertId();
            $alertBaruIds[] = $idAlert;
            $pdo->prepare(
                'INSERT INTO dpm_alert_riwayat_penanganan
                    (id_alert, status_sebelum, status_sesudah, waktu_perubahan)
                 VALUES (?, NULL, \'Belum Ditangani\', NOW())'
            )->execute([$idAlert]);
            $puncak = ambilPuncakSensor(
                $pdo,
                $alert['id_komponen'],
                $alert['indikator'],
                $alert['waktu_pengukuran']
            );
            if ($puncak && $puncak['nilai'] > $alert['nilai']) {
                $perbaruiPuncak->execute([$puncak['nilai'], $puncak['waktu'], $idAlert]);
            }
        }
    }

    $pdo->commit();
    $alertAktif = ambilAlert($pdo, null, true);
    $alertBaru = array_values(array_filter(
        $alertAktif,
        static fn(array $alert): bool => in_array((int)$alert['id_alert'], $alertBaruIds, true)
    ));
    balas(200, ['ok' => true, 'alert_aktif' => $alertAktif, 'baru' => $alertBaru]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('api/laporan_kejadian.php: ' . $e->getMessage());
    balas(500, ['ok' => false, 'err' => $e->getMessage()]);
}
