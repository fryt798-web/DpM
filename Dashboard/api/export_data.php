<?php
ob_start();
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

header('Cache-Control: max-age=0, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');

$exportTempFiles = [];
$exportStatement = null;
$exportPdo = null;
$exportBufferingAttribute = null;
$exportPreviousBuffering = null;
$exportStreamStarted = false;

function exportJsonResponse(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
}

function exportLabelGedung(string $value): string
{
    $value = strtoupper(trim($value));
    if (preg_match('/^(?:GEDUNG\s*)?N?(\d+)$/i', $value, $match)) {
        return 'N' . $match[1];
    }
    return $value;
}

function exportParseDate(string $value): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date
        || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
        || $date->format('Y-m-d') !== $value
    ) {
        return null;
    }
    return $date;
}

function exportComponentRows(PDO $pdo, string $building, string $machine, string $componentId): array
{
    $buildingValues = [];
    if ($building !== '') {
        $buildingStatement = $pdo->query(
            "SELECT DISTINCT TRIM(gedung) FROM dpm_informasi_komponen
             WHERE gedung IS NOT NULL AND TRIM(gedung) <> ''"
        );
        while (($rawBuilding = $buildingStatement->fetchColumn()) !== false) {
            if (exportLabelGedung((string)$rawBuilding) === exportLabelGedung($building)) {
                $buildingValues[] = (string)$rawBuilding;
            }
        }
        $buildingStatement->closeCursor();
        if (!$buildingValues) {
            throw new InvalidArgumentException('Gedung yang dipilih tidak tersedia');
        }
    }

    $conditions = [];
    $parameters = [];
    if ($buildingValues) {
        $conditions[] = 'TRIM(i.gedung) IN (' . implode(', ', array_fill(0, count($buildingValues), '?')) . ')';
        $parameters = array_merge($parameters, $buildingValues);
    }
    if ($machine !== '') {
        $conditions[] = 'TRIM(i.nama_mesin) = ?';
        $parameters[] = $machine;
    }
    if ($componentId !== '') {
        $conditions[] = 'i.id_komponen = ?';
        $parameters[] = (int)$componentId;
    }
    $conditions[] = '(
        EXISTS (
            SELECT 1 FROM dpm_sensor_suhu_log AS panel_log
            WHERE panel_log.id_komponen = i.id_komponen
        )
        OR EXISTS (
            SELECT 1 FROM dpm_sensor_getaran_log AS vibration_log
            WHERE vibration_log.id_komponen = i.id_komponen
        )
    )';

    $sql = 'SELECT i.id_komponen, TRIM(i.gedung) AS gedung,
        TRIM(i.nama_mesin) AS nama_mesin, TRIM(i.nama_komponen) AS nama_komponen,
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
        WHERE ' . implode(' AND ', $conditions) . '
        ORDER BY i.id_komponen';
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    $components = $statement->fetchAll(PDO::FETCH_ASSOC);
    $statement->closeCursor();
    return $components;
}

function exportDateBounds(PDO $pdo, array $ids): array
{
    if (!$ids) {
        return ['min_time' => null, 'max_time' => null];
    }
    $idList = implode(',', array_map('intval', $ids));
    $sql = 'SELECT MIN(min_time) AS min_time, MAX(max_time) AS max_time
        FROM (
            SELECT MIN(waktu_pengukuran) AS min_time, MAX(waktu_pengukuran) AS max_time
            FROM dpm_sensor_suhu_log WHERE id_komponen IN (' . $idList . ')
            UNION ALL
            SELECT MIN(waktu_pengukuran) AS min_time, MAX(waktu_pengukuran) AS max_time
            FROM dpm_sensor_getaran_log WHERE id_komponen IN (' . $idList . ')
        ) AS sensor_bounds';
    $statement = $pdo->query($sql);
    $bounds = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    $statement->closeCursor();
    return [
        'min_time' => $bounds['min_time'] ?? null,
        'max_time' => $bounds['max_time'] ?? null,
    ];
}

function exportSqlIdList(array $ids): string
{
    return implode(',', array_map('intval', $ids));
}

function exportRangeHasRows(PDO $pdo, array $ids, string $from, string $to): bool
{
    $idList = exportSqlIdList($ids);
    foreach (['dpm_sensor_suhu_log', 'dpm_sensor_getaran_log'] as $table) {
        $statement = $pdo->prepare(
            'SELECT 1 FROM ' . $table . '
             WHERE id_komponen IN (' . $idList . ')
               AND waktu_pengukuran BETWEEN ? AND ?
             LIMIT 1'
        );
        $statement->execute([$from, $to]);
        $hasRows = $statement->fetchColumn() !== false;
        $statement->closeCursor();
        if ($hasRows) {
            return true;
        }
    }
    return false;
}

function exportPrepareLogStatement(
    PDO $pdo,
    array $ids,
    string $from,
    string $to,
    ?int $bucketSeconds = null
): PDOStatement
{
    $idList = exportSqlIdList($ids);
    $dataColumns = [
        'suhu_panel', 'kelembapan', 'suhu_motor',
        'getaran_x', 'getaran_y', 'getaran_z',
        'perpindahan_x', 'perpindahan_y', 'perpindahan_z',
    ];
    $panelSelect = [
        'id_komponen',
        'waktu_pengukuran',
        'suhu_panel',
        'kelembapan',
    ];
    foreach (array_slice($dataColumns, 2) as $column) {
        $panelSelect[] = 'NULL AS `' . $column . '`';
    }
    $vibrationSelect = [
        'id_komponen',
        'waktu_pengukuran',
        'NULL AS `suhu_panel`',
        'NULL AS `kelembapan`',
        'suhu_motor',
        'getaran_x',
        'getaran_y',
        'getaran_z',
        'perpindahan_x',
        'perpindahan_y',
        'perpindahan_z',
    ];
    $panelSql = 'SELECT ' . implode(', ', $panelSelect) . '
        FROM dpm_sensor_suhu_log
        WHERE id_komponen IN (' . $idList . ')
          AND waktu_pengukuran BETWEEN ? AND ?';
    $vibrationSql = 'SELECT ' . implode(', ', $vibrationSelect) . '
        FROM dpm_sensor_getaran_log
        WHERE id_komponen IN (' . $idList . ')
          AND waktu_pengukuran BETWEEN ? AND ?';
    $sourceSql = '(' . $panelSql . ' UNION ALL ' . $vibrationSql . ') AS sensor_rows';
    if ($bucketSeconds === null) {
        $columns = array_merge(
            ['sensor_rows.id_komponen', 'sensor_rows.waktu_pengukuran'],
            array_map(
                static fn(string $column): string => 'MAX(sensor_rows.`' . $column . '`) AS `' . $column . '`',
                $dataColumns
            )
        );
        $sql = 'SELECT ' . implode(', ', $columns) . '
            FROM ' . $sourceSql . '
            GROUP BY sensor_rows.id_komponen, sensor_rows.waktu_pengukuran
            ORDER BY sensor_rows.waktu_pengukuran ASC, sensor_rows.id_komponen ASC';
    } else {
        $bucketExpression = 'FLOOR(UNIX_TIMESTAMP(sensor_rows.waktu_pengukuran) / '
            . (int)$bucketSeconds . ')';
        $bucketStartExpression = 'FROM_UNIXTIME((' . $bucketExpression . ') * '
            . (int)$bucketSeconds . ')';
        $columns = array_merge(
            [
                'sensor_rows.id_komponen',
                $bucketExpression . ' AS bucket_slot',
                $bucketStartExpression . ' AS waktu_bucket',
            ],
            array_map(
                static fn(string $column): string => 'AVG(sensor_rows.`' . $column . '`) AS `' . $column . '`',
                $dataColumns
            )
        );
        $sql = 'SELECT ' . implode(', ', $columns) . '
            FROM ' . $sourceSql . '
            GROUP BY sensor_rows.id_komponen, ' . $bucketExpression . ', ' . $bucketStartExpression . '
            ORDER BY bucket_slot ASC, sensor_rows.id_komponen ASC';
    }
    $statement = $pdo->prepare($sql);
    $statement->execute([$from, $to, $from, $to]);
    return $statement;
}

function exportHeaders(
    bool $aggregated = false,
    ?int $bucketSeconds = null,
    bool $includeDateHour = false
): array
{
    $timeHeader = $aggregated
        ? 'Waktu Bucket (AVG ' . exportBucketLabel($bucketSeconds ?? 3600) . ')'
        : 'Waktu';
    $headers = [$timeHeader];
    if ($includeDateHour) {
        $headers[] = 'Tanggal';
        $headers[] = 'Jam';
    }
    return array_merge($headers, [
        'Gedung',
        'Mesin',
        'Komponen',
        'Suhu Panel (°C)',
        'Kelembapan (%)',
        'Suhu Motor (°C)',
        'Getaran X (mm/s)',
        'Getaran Y (mm/s)',
        'Getaran Z (mm/s)',
        'Perpindahan X (µm)',
        'Perpindahan Y (µm)',
        'Perpindahan Z (µm)',
    ]);
}

function exportDateHour(string $timestamp): array
{
    $date = strlen($timestamp) >= 10 ? substr($timestamp, 0, 10) : '';
    $hour = strlen($timestamp) >= 13 ? substr($timestamp, 11, 2) . ':00' : '';
    return [$date, $hour];
}

function exportDataRow(
    array $row,
    array $componentById,
    bool $aggregated = false,
    bool $includeDateHour = false
): array
{
    $component = $componentById[(int)$row['id_komponen']];
    $timestamp = (string)($aggregated ? $row['waktu_bucket'] : $row['waktu_pengukuran']);
    $values = [$timestamp];
    if ($includeDateHour) {
        $values = array_merge($values, exportDateHour($timestamp));
    }
    return array_merge($values, [
        $component['gedung'],
        $component['nama_mesin'],
        $component['nama_komponen'],
        $row['suhu_panel'],
        $row['kelembapan'],
        $row['suhu_motor'],
        $row['getaran_x'],
        $row['getaran_y'],
        $row['getaran_z'],
        $row['perpindahan_x'],
        $row['perpindahan_y'],
        $row['perpindahan_z'],
    ]);
}

function exportBucketSeconds(): int
{
    return 300;
}

function exportBucketLabel(int $bucketSeconds): string
{
    if ($bucketSeconds < 3600) {
        return (int)max(1, round($bucketSeconds / 60)) . ' menit';
    }
    if ($bucketSeconds % 3600 === 0) {
        return (int)($bucketSeconds / 3600) . ' jam';
    }
    return $bucketSeconds . ' detik';
}

function exportFetchStatistics(PDO $pdo, array $ids, string $from, string $to): array
{
    $idList = exportSqlIdList($ids);
    $statistics = [];
    $queries = [
        [
            'dpm_sensor_suhu_log',
            ['suhu_panel', 'kelembapan'],
        ],
        [
            'dpm_sensor_getaran_log',
            ['suhu_motor', 'getaran_x', 'getaran_y', 'getaran_z',
                'perpindahan_x', 'perpindahan_y', 'perpindahan_z'],
        ],
    ];
    foreach ($queries as [$table, $columns]) {
        $select = ['id_komponen'];
        foreach ($columns as $column) {
            $select[] = 'MIN(`' . $column . '`) AS `' . $column . '_min`';
            $select[] = 'AVG(`' . $column . '`) AS `' . $column . '_avg`';
            $select[] = 'MAX(`' . $column . '`) AS `' . $column . '_max`';
        }
        $statement = $pdo->prepare(
            'SELECT ' . implode(', ', $select) . '
             FROM ' . $table . '
             WHERE id_komponen IN (' . $idList . ')
               AND waktu_pengukuran BETWEEN ? AND ?
             GROUP BY id_komponen'
        );
        $statement->execute([$from, $to]);
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $id = (int)$row['id_komponen'];
            $statistics[$id] = $statistics[$id] ?? [];
            foreach ($columns as $column) {
                $statistics[$id][$column] = [
                    $row[$column . '_min'],
                    $row[$column . '_avg'],
                    $row[$column . '_max'],
                ];
            }
        }
        $statement->closeCursor();
    }
    return $statistics;
}

function exportFetchTrendPoints(
    PDO $pdo,
    array $ids,
    string $from,
    string $to,
    int $bucketSeconds
): array {
    $idList = exportSqlIdList($ids);
    $bucket = max(1, $bucketSeconds);
    $sql = 'SELECT bucket_slot,
                FROM_UNIXTIME(MIN(bucket_slot) * ' . $bucket . ') AS waktu_bucket,
                AVG(suhu) AS avg_suhu, MAX(suhu) AS max_suhu,
                AVG(getaran) AS avg_getaran, MAX(getaran) AS max_getaran
            FROM (
                SELECT FLOOR(UNIX_TIMESTAMP(waktu_pengukuran) / ' . $bucket . ') AS bucket_slot,
                    suhu_panel AS suhu, NULL AS getaran
                FROM dpm_sensor_suhu_log
                WHERE id_komponen IN (' . $idList . ')
                  AND waktu_pengukuran BETWEEN ? AND ?
                UNION ALL
                SELECT FLOOR(UNIX_TIMESTAMP(waktu_pengukuran) / ' . $bucket . ') AS bucket_slot,
                    suhu_motor AS suhu,
                    CASE WHEN getaran_x IS NULL AND getaran_y IS NULL AND getaran_z IS NULL
                        THEN NULL
                        ELSE SQRT(POW(COALESCE(getaran_x, 0), 2)
                            + POW(COALESCE(getaran_y, 0), 2)
                            + POW(COALESCE(getaran_z, 0), 2))
                    END AS getaran
                FROM dpm_sensor_getaran_log
                WHERE id_komponen IN (' . $idList . ')
                  AND waktu_pengukuran BETWEEN ? AND ?
            ) AS trend_rows
            GROUP BY bucket_slot
            ORDER BY bucket_slot ASC';
    $statement = $pdo->prepare($sql);
    $statement->execute([$from, $to, $from, $to]);
    $points = $statement->fetchAll(PDO::FETCH_ASSOC);
    $statement->closeCursor();
    return $points;
}

function exportAlertWhere(): string
{
    return 'a.waktu_mulai BETWEEN ? AND ?';
}

function exportFetchAlertSummary(PDO $pdo, array $ids, string $from, string $to): array
{
    $idList = exportSqlIdList($ids);
    $statement = $pdo->prepare(
        'SELECT COUNT(*) AS total,
            SUM(CASE WHEN LOWER(a.status_terakhir) = \'critical\' THEN 1 ELSE 0 END) AS critical,
            SUM(CASE WHEN LOWER(a.status_terakhir) = \'warning\' THEN 1 ELSE 0 END) AS warning,
            SUM(CASE WHEN LOWER(REPLACE(REPLACE(REPLACE(
                TRIM(COALESCE(NULLIF(TRIM(a.status_penanganan), \'\'), \'Belum Ditangani\')),
                \' \', \'\'), \'_\', \'\'), \'-\', \'\')) = \'belumditangani\' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN LOWER(REPLACE(REPLACE(REPLACE(
                TRIM(COALESCE(NULLIF(TRIM(a.status_penanganan), \'\'), \'Belum Ditangani\')),
                \' \', \'\'), \'_\', \'\'), \'-\', \'\')) = \'sedangditangani\' THEN 1 ELSE 0 END) AS in_progress,
            SUM(CASE WHEN LOWER(REPLACE(REPLACE(REPLACE(
                TRIM(COALESCE(NULLIF(TRIM(a.status_penanganan), \'\'), \'Belum Ditangani\')),
                \' \', \'\'), \'_\', \'\'), \'-\', \'\')) = \'telahditangani\' THEN 1 ELSE 0 END) AS handled
         FROM dpm_laporan_kejadian AS a
         WHERE a.id_komponen IN (' . $idList . ')
           AND ' . exportAlertWhere()
    );
    $statement->execute([$from, $to]);
    $summary = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    $statement->closeCursor();
    return array_map('intval', $summary);
}

function exportFetchAlertCountsByComponent(PDO $pdo, array $ids, string $from, string $to): array
{
    $statement = $pdo->prepare(
        'SELECT i.id_komponen,
                CONCAT(TRIM(COALESCE(i.gedung, \'\')), \' / \',
                    TRIM(COALESCE(i.nama_mesin, \'\')), \' / \',
                    TRIM(COALESCE(i.nama_komponen, \'\'))) AS nama_komponen,
                COUNT(a.id_alert) AS total
         FROM dpm_informasi_komponen AS i
         LEFT JOIN dpm_laporan_kejadian AS a
            ON a.id_komponen = i.id_komponen AND ' . exportAlertWhere() . '
         WHERE i.id_komponen IN (' . exportSqlIdList($ids) . ')
         GROUP BY i.id_komponen, i.gedung, i.nama_mesin, i.nama_komponen
         ORDER BY total DESC, i.nama_komponen ASC'
    );
    $statement->execute([$from, $to]);
    $counts = $statement->fetchAll(PDO::FETCH_ASSOC);
    $statement->closeCursor();
    return $counts;
}

function exportPrepareAlertStatement(PDO $pdo, array $ids, string $from, string $to): PDOStatement
{
    $thresholdColumns = [
        'ambang_suhu_panel_warning', 'ambang_suhu_panel_critical',
        'ambang_kelembapan_warning', 'ambang_kelembapan_critical',
        'ambang_suhu_motor_warning', 'ambang_suhu_motor_critical',
        'ambang_getaran_x_warning', 'ambang_getaran_x_critical',
        'ambang_getaran_y_warning', 'ambang_getaran_y_critical',
        'ambang_getaran_z_warning', 'ambang_getaran_z_critical',
        'ambang_perpindahan_x_warning', 'ambang_perpindahan_x_critical',
        'ambang_perpindahan_y_warning', 'ambang_perpindahan_y_critical',
        'ambang_perpindahan_z_warning', 'ambang_perpindahan_z_critical',
    ];
    $thresholdSelect = array_map(static fn(string $column): string => 't.' . $column, $thresholdColumns);
    $statement = $pdo->prepare(
        'SELECT a.id_alert, a.id_komponen, a.indikator, a.status_terakhir,
                a.status_penanganan, a.waktu_mulai, a.waktu_update, a.waktu_selesai,
                a.nilai_tertinggi, a.waktu_puncak,
                TRIM(i.gedung) AS gedung, TRIM(i.nama_mesin) AS nama_mesin,
                TRIM(i.nama_komponen) AS nama_komponen,
                ' . implode(', ', $thresholdSelect) . '
         FROM dpm_laporan_kejadian AS a
         JOIN dpm_informasi_komponen AS i ON i.id_komponen = a.id_komponen
         LEFT JOIN dpm_konfigurasi_threshold AS t ON t.id_komponen = a.id_komponen
         WHERE a.id_komponen IN (' . exportSqlIdList($ids) . ')
           AND ' . exportAlertWhere() . '
         ORDER BY a.waktu_mulai DESC, a.id_alert DESC'
    );
    $statement->execute([$from, $to]);
    return $statement;
}

function exportAlertParameter(array $alert): array
{
    $indicator = strtolower(trim((string)$alert['indikator']));
    $definitions = [
        'suhu_panel' => ['Suhu Panel', '°C', 'ambang_suhu_panel'],
        'suhu_motor' => ['Suhu Motor', '°C', 'ambang_suhu_motor'],
        'kelembapan' => ['Kelembapan', '%', 'ambang_kelembapan'],
        'getaran_x' => ['Getaran X', 'mm/s', 'ambang_getaran_x'],
        'getaran_y' => ['Getaran Y', 'mm/s', 'ambang_getaran_y'],
        'getaran_z' => ['Getaran Z', 'mm/s', 'ambang_getaran_z'],
        'perpindahan_x' => ['Perpindahan X', 'µm', 'ambang_perpindahan_x'],
        'perpindahan_y' => ['Perpindahan Y', 'µm', 'ambang_perpindahan_y'],
        'perpindahan_z' => ['Perpindahan Z', 'µm', 'ambang_perpindahan_z'],
    ];
    if ($indicator === 'suhu') {
        $indicator = isset($alert['ambang_suhu_motor_warning']) ? 'suhu_motor' : 'suhu_panel';
    }
    if (isset($definitions[$indicator])) {
        [$label, $unit, $thresholdPrefix] = $definitions[$indicator];
        return [
            $label,
            $unit,
            $alert[$thresholdPrefix . '_warning'] ?? null,
            $alert[$thresholdPrefix . '_critical'] ?? null,
        ];
    }
    if (in_array($indicator, ['getaran', 'perpindahan'], true)) {
        $prefix = $indicator === 'getaran' ? 'ambang_getaran_' : 'ambang_perpindahan_';
        $warning = [];
        $critical = [];
        foreach (['x', 'y', 'z'] as $axis) {
            if (is_numeric($alert[$prefix . $axis . '_warning'] ?? null)) {
                $warning[] = (float)$alert[$prefix . $axis . '_warning'];
            }
            if (is_numeric($alert[$prefix . $axis . '_critical'] ?? null)) {
                $critical[] = (float)$alert[$prefix . $axis . '_critical'];
            }
        }
        return [
            $indicator === 'getaran' ? 'Getaran Resultan' : 'Perpindahan Resultan',
            $indicator === 'getaran' ? 'mm/s' : 'µm',
            $warning ? min($warning) : null,
            $critical ? min($critical) : null,
        ];
    }
    return [ucwords(str_replace('_', ' ', $indicator)), '', null, null];
}

function exportHandlingLabel(?string $value): string
{
    $normalized = strtolower(str_replace([' ', '_', '-'], '', trim((string)$value)));
    if ($normalized === '' || $normalized === 'belumditangani') {
        return 'Belum Ditangani';
    }
    if ($normalized === 'sedangditangani') {
        return 'Sedang Ditangani';
    }
    if ($normalized === 'telahditangani') {
        return 'Telah Ditangani';
    }
    return trim((string)$value);
}

function exportSafeFilenamePart(string $value): string
{
    $value = preg_replace('/[^A-Za-z0-9_-]+/', '_', trim($value));
    return trim((string)$value, '_') ?: 'semua';
}

function exportWriteAll($stream, string $content): void
{
    while ($content !== '') {
        $written = fwrite($stream, $content);
        if ($written === false || $written === 0) {
            throw new RuntimeException('Gagal menulis file ekspor sementara');
        }
        $content = substr($content, $written);
    }
}

function exportColumnName(int $number): string
{
    $name = '';
    while ($number > 0) {
        $number--;
        $name = chr(65 + ($number % 26)) . $name;
        $number = intdiv($number, 26);
    }
    return $name;
}

function exportXmlText(string $value): string
{
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
    return htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function exportWriteXlsxRow(
    $stream,
    int $rowNumber,
    array $values,
    array &$widths,
    bool $header = false,
    bool $numericData = false,
    bool $boldFirst = false,
    bool $title = false,
    array $numericStyles = [],
    array $cellStyles = []
): void {
    $xml = '<row r="' . $rowNumber . '">';
    foreach ($values as $index => $value) {
        $column = $index + 1;
        $text = $value === null ? '' : (string)$value;
        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        $widths[$index] = min(45, max($widths[$index] ?? 8, $length + 2));
        if ($value === null || $value === '') {
            continue;
        }
        $reference = exportColumnName($column) . $rowNumber;
        $style = $cellStyles[$index] ?? ($title ? 5 : ($header || ($boldFirst && $index === 0) ? 1 : 0));
        if ($numericData && is_numeric($value) && is_finite((float)$value) && !$title && !$header) {
            $style = $numericStyles[$index] ?? 2;
            $number = sprintf('%.15g', (float)$value);
            $xml .= '<c r="' . $reference . '" s="' . $style . '" t="n"><v>' . $number . '</v></c>';
        } else {
            $xml .= '<c r="' . $reference . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
                . exportXmlText($text) . '</t></is></c>';
        }
    }
    $xml .= '</row>';
    exportWriteAll($stream, $xml);
}

function exportStylesXml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="4">'
        . '<numFmt numFmtId="164" formatCode="0.0"/>'
        . '<numFmt numFmtId="165" formatCode="0.00"/>'
        . '<numFmt numFmtId="166" formatCode="0.000"/>'
        . '<numFmt numFmtId="167" formatCode="0"/>'
        . '</numFmts>'
        . '<fonts count="6"><font><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="16"/><color rgb="FF26364A"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FF9B1C1C"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FF8A4B08"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FF166534"/><name val="Calibri"/><family val="2"/></font></fonts>'
        . '<fills count="6"><fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF26364A"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEE2E2"/><bgColor rgb="FFFEE2E2"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEF3C7"/><bgColor rgb="FFFEF3C7"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFDCFCE7"/><bgColor rgb="FFDCFCE7"/></patternFill></fill></fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FFD9E0E7"/></left>'
        . '<right style="thin"><color rgb="FFD9E0E7"/></right>'
        . '<top style="thin"><color rgb="FFD9E0E7"/></top>'
        . '<bottom style="thin"><color rgb="FFD9E0E7"/></bottom><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="10">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
        . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
        . '<xf numFmtId="166" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="167" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
        . '<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
        . '<xf numFmtId="0" fontId="4" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
        . '<xf numFmtId="0" fontId="5" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
        . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';
}

function exportCreateTempFile(string $prefix): string
{
    global $exportTempFiles;
    $path = tempnam(sys_get_temp_dir(), $prefix);
    if ($path === false) {
        throw new RuntimeException('Gagal membuat file sementara workbook');
    }
    $exportTempFiles[] = $path;
    return $path;
}

function exportWorksheetXml(
    string $rowsPath,
    string $sheetPath,
    array $widths,
    int $lastRow,
    ?string $autoFilter,
    int $freezeRows = 0,
    ?string $drawingRelationshipId = null
): void {
    $columnCount = max(1, count($widths));
    $dimension = 'A1:' . exportColumnName($columnCount) . max(1, $lastRow);
    $stream = fopen($sheetPath, 'wb');
    if ($stream === false) {
        throw new RuntimeException('Gagal menulis worksheet Excel');
    }
    try {
        $root = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ($drawingRelationshipId !== null
                ? ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
                : '')
            . '>'
            . '<dimension ref="' . $dimension . '"/>';
        if ($freezeRows > 0) {
            $root .= '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $freezeRows
                . '" topLeftCell="A' . ($freezeRows + 1)
                . '" activePane="bottomLeft" state="frozen"/>'
                . '<selection pane="bottomLeft" activeCell="A' . ($freezeRows + 1)
                . '" sqref="A' . ($freezeRows + 1) . '"/></sheetView></sheetViews>';
        }
        exportWriteAll($stream, $root . '<sheetFormatPr defaultRowHeight="15"/><cols>');
        foreach ($widths as $index => $width) {
            $column = $index + 1;
            exportWriteAll(
                $stream,
                '<col min="' . $column . '" max="' . $column . '" width="' . (int)$width
                . '" customWidth="1"/>'
            );
        }
        exportWriteAll($stream, '</cols><sheetData>');
        $rows = fopen($rowsPath, 'rb');
        if ($rows === false || stream_copy_to_stream($rows, $stream) === false) {
            if (is_resource($rows)) {
                fclose($rows);
            }
            throw new RuntimeException('Gagal merakit worksheet Excel');
        }
        fclose($rows);
        exportWriteAll($stream, '</sheetData>');
        if ($autoFilter !== null) {
            exportWriteAll($stream, '<autoFilter ref="' . $autoFilter . '"/>');
        }
        if ($drawingRelationshipId !== null) {
            exportWriteAll($stream, '<drawing r:id="' . exportXmlText($drawingRelationshipId) . '"/>');
        }
        exportWriteAll($stream, '</worksheet>');
    } finally {
        fclose($stream);
    }
}

function exportDashboardWorksheetXml(string $sheetPath): void
{
    $stream = fopen($sheetPath, 'wb');
    if ($stream === false) {
        throw new RuntimeException('Gagal menulis worksheet dashboard Excel');
    }
    try {
        exportWriteAll(
            $stream,
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="A1"/><sheetViews><sheetView workbookViewId="0"/></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/><sheetData>'
            . '<row r="1"><c r="A1" s="5" t="inlineStr"><is><t>Dashboard Visual</t></is></c></row>'
            . '</sheetData><drawing r:id="rId1"/></worksheet>'
        );
    } finally {
        fclose($stream);
    }
}

function exportValidateXmlFile(string $path): void
{
    if (!class_exists('XMLReader')) {
        throw new RuntimeException('Validasi worksheet memerlukan ekstensi PHP XMLReader');
    }

    $previousInternalErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $reader = new XMLReader();
    try {
        if (!$reader->open($path, null, LIBXML_NONET)) {
            throw new RuntimeException('Gagal membuka worksheet untuk validasi XML');
        }
        while ($reader->read()) {
        }
        $errors = libxml_get_errors();
        if ($errors) {
            $firstError = $errors[0];
            throw new RuntimeException(
                'XML worksheet tidak valid (' . basename($path) . ':' . $firstError->line
                . '): ' . trim($firstError->message)
            );
        }
    } finally {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previousInternalErrors);
    }
}

function exportValidateXmlString(string $xml, string $partName): void
{
    if (!class_exists('XMLReader')) {
        throw new RuntimeException('Validasi OpenXML memerlukan ekstensi PHP XMLReader');
    }

    $previousInternalErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $reader = new XMLReader();
    try {
        if (!$reader->XML($xml, null, LIBXML_NONET)) {
            throw new RuntimeException('Gagal membuka bagian OpenXML untuk validasi: ' . $partName);
        }
        while ($reader->read()) {
        }
        $errors = libxml_get_errors();
        if ($errors) {
            $firstError = $errors[0];
            throw new RuntimeException(
                'XML tidak valid (' . $partName . ':' . $firstError->line
                . '): ' . trim($firstError->message)
            );
        }
    } finally {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previousInternalErrors);
    }
}

function exportNumericCellValue($value): float
{
    return is_numeric($value) && is_finite((float)$value) ? (float)$value : 0.0;
}

function exportChartStringCache(array $values): string
{
    $xml = '<c:strCache><c:ptCount val="' . count($values) . '"/>';
    foreach (array_values($values) as $index => $value) {
        $xml .= '<c:pt idx="' . $index . '"><c:v>'
            . exportXmlText((string)$value) . '</c:v></c:pt>';
    }
    return $xml . '</c:strCache>';
}

function exportChartNumberCache(array $values): string
{
    $xml = '<c:numCache><c:formatCode>General</c:formatCode>'
        . '<c:ptCount val="' . count($values) . '"/>';
    foreach (array_values($values) as $index => $value) {
        $xml .= '<c:pt idx="' . $index . '"><c:v>'
            . sprintf('%.15g', exportNumericCellValue($value)) . '</c:v></c:pt>';
    }
    return $xml . '</c:numCache>';
}

function exportChartSeriesXml(
    int $index,
    string $chartType,
    string $label,
    string $labelCell,
    string $categoryRange,
    string $valueRange,
    ?array $categories,
    ?array $values,
    string $color,
    array $pointColors = []
): string {
    if ($categories !== null && $values !== null && count($categories) !== count($values)) {
        throw new LogicException('Rentang kategori dan nilai grafik tidak sama panjang');
    }
    if ($chartType === 'line') {
        $style = '<c:spPr><a:ln w="28575"><a:solidFill><a:srgbClr val="' . $color
            . '"/></a:solidFill></a:ln></c:spPr>'
            . '<c:marker><c:symbol val="circle"/><c:size val="5"/></c:marker>';
    } elseif ($chartType === 'bar') {
        $style = '<c:spPr><a:solidFill><a:srgbClr val="' . $color
            . '"/></a:solidFill><a:ln><a:noFill/></a:ln></c:spPr>';
    } else {
        $style = '';
    }
    $pointStyles = '';
    foreach ($pointColors as $pointIndex => $pointColor) {
        $pointStyles .= '<c:dPt><c:idx val="' . $pointIndex . '"/>'
            . '<c:spPr><a:solidFill><a:srgbClr val="' . $pointColor
            . '"/></a:solidFill></c:spPr></c:dPt>';
    }
    $categoryCache = $categories !== null ? exportChartStringCache($categories) : '';
    $valueCache = $values !== null ? exportChartNumberCache($values) : '';
    return '<c:ser><c:idx val="' . $index . '"/><c:order val="' . $index . '"/>'
        . '<c:tx><c:strRef><c:f>' . exportXmlText($labelCell) . '</c:f>'
        . exportChartStringCache([$label]) . '</c:strRef></c:tx>'
        . $style
        . $pointStyles
        . '<c:cat><c:strRef><c:f>' . exportXmlText($categoryRange) . '</c:f>'
        . $categoryCache . '</c:strRef></c:cat>'
        . '<c:val><c:numRef><c:f>' . exportXmlText($valueRange) . '</c:f>'
        . $valueCache . '</c:numRef></c:val></c:ser>';
}

function exportChartXml(
    string $title,
    string $chartType,
    string $sourceSheetName,
    int $categoryColumn,
    int $headerRow,
    int $firstDataRow,
    int $lastDataRow,
    ?array $categories,
    array $series
): string {
    if ($firstDataRow > $lastDataRow) {
        return '';
    }
    if (!in_array($chartType, ['line', 'bar', 'doughnut'], true) || !$series
        || ($categories !== null && count($categories) !== $lastDataRow - $firstDataRow + 1)
    ) {
        throw new LogicException('Konfigurasi atau rentang data grafik tidak valid');
    }
    $sheetReference = "'" . str_replace("'", "''", $sourceSheetName) . "'!";
    $categoryColumnName = exportColumnName($categoryColumn);
    $categoryRange = $sheetReference . '$' . $categoryColumnName . '$' . $firstDataRow
        . ':$' . $categoryColumnName . '$' . $lastDataRow;
    $seriesXml = '';
    foreach ($series as $index => $item) {
        $columnName = exportColumnName((int)$item['column']);
        $seriesValues = $item['values'] ?? null;
        if ($seriesValues !== null && count($seriesValues) !== $lastDataRow - $firstDataRow + 1) {
            throw new LogicException('Rentang nilai grafik tidak sama panjang dengan rentang worksheet');
        }
        $seriesXml .= exportChartSeriesXml(
            $index,
            $chartType,
            (string)$item['label'],
            $sheetReference . '$' . $columnName . '$' . $headerRow,
            $categoryRange,
            $sheetReference . '$' . $columnName . '$' . $firstDataRow
                . ':$' . $columnName . '$' . $lastDataRow,
            $categories,
            $seriesValues,
            (string)($item['color'] ?? ''),
            $item['pointColors'] ?? []
        );
    }
    $titleXml = '<c:title><c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p>'
        . '<a:pPr><a:defRPr/></a:pPr><a:r><a:rPr lang="en-US" sz="1400"/>'
        . '<a:t>' . exportXmlText($title) . '</a:t></a:r>'
        . '<a:endParaRPr lang="en-US"/></a:p></c:rich></c:tx><c:overlay val="0"/></c:title>';
    $axisId = 61000000;
    $valueAxisId = 61000001;
    if ($chartType === 'line') {
        $plotChart = '<c:lineChart><c:grouping val="standard"/><c:varyColors val="0"/>'
            . $seriesXml . '<c:marker val="1"/><c:smooth val="0"/>'
            . '<c:axId val="' . $axisId . '"/><c:axId val="' . $valueAxisId . '"/></c:lineChart>';
        $axesXml = '<c:catAx><c:axId val="' . $axisId . '"/><c:scaling><c:orientation val="minMax"/>'
            . '</c:scaling><c:delete val="0"/><c:axPos val="b"/>'
            . '<c:majorTickMark val="none"/><c:minorTickMark val="none"/>'
            . '<c:tickLblPos val="nextTo"/><c:crossAx val="' . $valueAxisId . '"/>'
            . '<c:crosses val="autoZero"/><c:auto val="1"/><c:lblAlgn val="ctr"/>'
            . '<c:lblOffset val="100"/></c:catAx>'
            . '<c:valAx><c:axId val="' . $valueAxisId . '"/><c:scaling>'
            . '<c:orientation val="minMax"/></c:scaling><c:delete val="0"/>'
            . '<c:axPos val="l"/><c:numFmt formatCode="General" sourceLinked="1"/>'
            . '<c:majorTickMark val="none"/><c:minorTickMark val="none"/>'
            . '<c:tickLblPos val="nextTo"/><c:crossAx val="' . $axisId . '"/>'
            . '<c:crosses val="autoZero"/><c:crossBetween val="between"/></c:valAx>';
    } elseif ($chartType === 'bar') {
        $plotChart = '<c:barChart><c:barDir val="col"/><c:grouping val="clustered"/>'
            . '<c:varyColors val="0"/>' . $seriesXml . '<c:gapWidth val="150"/>'
            . '<c:axId val="' . $axisId . '"/><c:axId val="' . $valueAxisId . '"/></c:barChart>';
        $axesXml = '<c:catAx><c:axId val="' . $axisId . '"/><c:scaling><c:orientation val="minMax"/>'
            . '</c:scaling><c:delete val="0"/><c:axPos val="b"/>'
            . '<c:majorTickMark val="none"/><c:minorTickMark val="none"/>'
            . '<c:tickLblPos val="nextTo"/><c:crossAx val="' . $valueAxisId . '"/>'
            . '<c:crosses val="autoZero"/><c:auto val="1"/><c:lblAlgn val="ctr"/>'
            . '<c:lblOffset val="100"/></c:catAx>'
            . '<c:valAx><c:axId val="' . $valueAxisId . '"/><c:scaling>'
            . '<c:orientation val="minMax"/></c:scaling><c:delete val="0"/>'
            . '<c:axPos val="l"/><c:numFmt formatCode="General" sourceLinked="1"/>'
            . '<c:majorTickMark val="none"/><c:minorTickMark val="none"/>'
            . '<c:tickLblPos val="nextTo"/><c:crossAx val="' . $axisId . '"/>'
            . '<c:crosses val="autoZero"/><c:crossBetween val="between"/></c:valAx>';
    } else {
        $plotChart = '<c:doughnutChart><c:varyColors val="1"/>' . $seriesXml
            . '<c:firstSliceAng val="270"/><c:holeSize val="55"/></c:doughnutChart>';
        $axesXml = '';
    }
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"'
        . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
        . '<c:date1904 val="0"/><c:lang val="en-US"/><c:roundedCorners val="0"/>'
        . '<c:chart>' . $titleXml . '<c:plotArea><c:layout/>' . $plotChart
        . $axesXml
        . '</c:plotArea><c:legend><c:legendPos val="b"/><c:layout/>'
        . '<c:overlay val="0"/></c:legend><c:plotVisOnly val="1"/>'
        . '<c:dispBlanksAs val="gap"/><c:showDLblsOverMax val="0"/>'
        . '</c:chart></c:chartSpace>';
}

function exportDrawingXml(int $chartCount, int $firstRow): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
        . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
        . ' xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
    for ($index = 0; $index < $chartCount; $index++) {
        $column = ($index % 2) * 9;
        $row = $firstRow + intdiv($index, 2) * 18;
        $chartNumber = $index + 1;
        $xml .= '<xdr:twoCellAnchor editAs="oneCell">'
            . '<xdr:from><xdr:col>' . $column . '</xdr:col><xdr:colOff>0</xdr:colOff>'
            . '<xdr:row>' . $row . '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>'
            . '<xdr:to><xdr:col>' . ($column + 8) . '</xdr:col><xdr:colOff>0</xdr:colOff>'
            . '<xdr:row>' . ($row + 16) . '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to>'
            . '<xdr:graphicFrame macro=""><xdr:nvGraphicFramePr>'
            . '<xdr:cNvPr id="' . ($chartNumber + 1) . '" name="Chart ' . $chartNumber . '"/>'
            . '<xdr:cNvGraphicFramePr/></xdr:nvGraphicFramePr>'
            . '<xdr:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/></xdr:xfrm>'
            . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart">'
            . '<c:chart r:id="rId' . $chartNumber . '"/></a:graphicData></a:graphic>'
            . '</xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor>';
    }
    return $xml . '</xdr:wsDr>';
}

function exportDrawingRelationshipsXml(int $chartCount): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    for ($index = 1; $index <= $chartCount; $index++) {
        $xml .= '<Relationship Id="rId' . $index
            . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart"'
            . ' Target="../charts/chart' . $index . '.xml"/>';
    }
    return $xml . '</Relationships>';
}

function exportBuildXlsx(
    PDO $pdo,
    array $ids,
    array $componentById,
    array $summary,
    array $alertSummary,
    array $alertCounts,
    array $statistics,
    array $trendPoints,
    string $from,
    string $to,
    string $filename
): void {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Ekspor Excel memerlukan ekstensi PHP ZipArchive pada server');
    }

    global $exportTempFiles, $exportStatement, $exportStreamStarted;
    $summaryRowsPath = exportCreateTempFile('pm_export_summary_rows_');
    $statisticsRowsPath = exportCreateTempFile('pm_export_stats_rows_');
    $dataRowsPath = exportCreateTempFile('pm_export_data_rows_');
    $summarySheetPath = exportCreateTempFile('pm_export_summary_sheet_');
    $statisticsSheetPath = exportCreateTempFile('pm_export_stats_sheet_');
    $dataSheetPath = exportCreateTempFile('pm_export_data_sheet_');
    $dashboardSheetPath = exportCreateTempFile('pm_export_dashboard_sheet_');
    $xlsxPath = exportCreateTempFile('pm_export_xlsx_');
    $summaryWidths = array_fill(0, 15, 8);
    $statisticsWidths = [];
    $dataWidths = array_fill(0, count(exportHeaders(false, null, true)), 8);

    $summaryRows = fopen($summaryRowsPath, 'wb');
    $statisticsRows = fopen($statisticsRowsPath, 'wb');
    $dataRows = fopen($dataRowsPath, 'wb');
    if ($summaryRows === false || $statisticsRows === false || $dataRows === false) {
        foreach ([$summaryRows, $statisticsRows, $dataRows] as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        throw new RuntimeException('Gagal menulis data worksheet sementara');
    }

    $summaryRow = 1;
    exportWriteXlsxRow($summaryRows, $summaryRow++, ['Ringkasan & Alert Predictive Maintenance'], $summaryWidths, false, false, false, true);
    foreach ($summary as $label => $value) {
        exportWriteXlsxRow($summaryRows, $summaryRow++, [$label, $value], $summaryWidths, false, false, true);
    }
    $summaryRow++;
    exportWriteXlsxRow($summaryRows, $summaryRow++, ['Ringkasan KPI'], $summaryWidths, true);
    $kpiRows = [
        ['Total Alert', $alertSummary['total'] ?? 0],
        ['Critical', $alertSummary['critical'] ?? 0],
        ['Warning', $alertSummary['warning'] ?? 0],
        ['Belum Ditangani', $alertSummary['pending'] ?? 0],
        ['Sedang Ditangani', $alertSummary['in_progress'] ?? 0],
        ['Telah Ditangani', $alertSummary['handled'] ?? 0],
    ];
    foreach ($kpiRows as $kpiRow) {
        exportWriteXlsxRow($summaryRows, $summaryRow++, $kpiRow, $summaryWidths, false, true, true, false, [1 => 6]);
    }
    $summaryRow++;
    exportWriteXlsxRow($summaryRows, $summaryRow++, ['Daftar Alert'], $summaryWidths, true);
    $alertHeaderRow = $summaryRow;
    $alertHeaders = [
        'ID Alert', 'Waktu Mulai', 'Waktu Update', 'Gedung', 'Mesin', 'Komponen',
        'Parameter', 'Level', 'Status Penanganan', 'Nilai Puncak', 'Satuan',
        'Threshold Warning', 'Threshold Critical', 'Waktu Puncak', 'Waktu Selesai',
    ];
    exportWriteXlsxRow($summaryRows, $summaryRow++, $alertHeaders, $summaryWidths, true);
    $alertStatement = exportPrepareAlertStatement($pdo, $ids, $from, $to);
    $exportStatement = $alertStatement;
    while (($alert = $alertStatement->fetch(PDO::FETCH_ASSOC)) !== false) {
        [$parameter, $unit, $warning, $critical] = exportAlertParameter($alert);
        $level = strtolower((string)$alert['status_terakhir']) === 'critical' ? 'Critical' : 'Warning';
        $handlingLabel = exportHandlingLabel($alert['status_penanganan'] ?? null);
        $alertValues = [
            (int)$alert['id_alert'],
            $alert['waktu_mulai'],
            $alert['waktu_update'],
            exportLabelGedung((string)$alert['gedung']),
            $alert['nama_mesin'],
            $alert['nama_komponen'],
            $parameter,
            $level,
            $handlingLabel,
            $alert['nilai_tertinggi'],
            $unit,
            $warning,
            $critical,
            $alert['waktu_puncak'],
            $alert['waktu_selesai'],
        ];
        exportWriteXlsxRow(
            $summaryRows,
            $summaryRow++,
            $alertValues,
            $summaryWidths,
            false,
            true,
            false,
            false,
            [0 => 6, 9 => 3, 11 => 2, 12 => 2],
            [
                7 => $level === 'Critical' ? 7 : 8,
                8 => $handlingLabel === 'Telah Ditangani' ? 9 : 0,
            ]
        );
    }
    $alertStatement->closeCursor();
    $exportStatement = null;
    $alertLastRow = $summaryRow - 1;
    fclose($summaryRows);

    $statisticsWidths = array_fill(0, 48, 8);
    $statRow = 1;
    exportWriteXlsxRow($statisticsRows, $statRow++, ['Statistik Sensor dan Ringkasan Alert'], $statisticsWidths, false, false, false, true);
    foreach ($summary as $label => $value) {
        exportWriteXlsxRow($statisticsRows, $statRow++, [$label, $value], $statisticsWidths, false, false, true);
    }
    $statRow++;
    $metricDefinitions = [
        ['suhu_panel', 'Suhu Panel', '°C', 'ambang_suhu_panel'],
        ['kelembapan', 'Kelembapan', '%', 'ambang_kelembapan'],
        ['suhu_motor', 'Suhu Motor', '°C', 'ambang_suhu_motor'],
        ['getaran_x', 'Getaran X', 'mm/s', 'ambang_getaran_x'],
        ['getaran_y', 'Getaran Y', 'mm/s', 'ambang_getaran_y'],
        ['getaran_z', 'Getaran Z', 'mm/s', 'ambang_getaran_z'],
        ['perpindahan_x', 'Perpindahan X', 'µm', 'ambang_perpindahan_x'],
        ['perpindahan_y', 'Perpindahan Y', 'µm', 'ambang_perpindahan_y'],
        ['perpindahan_z', 'Perpindahan Z', 'µm', 'ambang_perpindahan_z'],
    ];
    $statsHeaders = ['Gedung', 'Mesin', 'Komponen'];
    foreach ($metricDefinitions as [$metric, $label, $unit]) {
        foreach (['MIN', 'AVG', 'MAX'] as $statisticLabel) {
            $statsHeaders[] = $label . ' ' . $statisticLabel . ' (' . $unit . ')';
        }
    }
    foreach ($metricDefinitions as [$metric, $label, $unit, $thresholdPrefix]) {
        $statsHeaders[] = $label . ' Threshold Warning (' . $unit . ')';
        $statsHeaders[] = $label . ' Threshold Critical (' . $unit . ')';
    }
    $statisticsWidths = array_fill(0, count($statsHeaders), 8);
    $statsHeaderRow = $statRow;
    exportWriteXlsxRow($statisticsRows, $statRow++, $statsHeaders, $statisticsWidths, true);
    $statsDataFirstRow = $statRow;
    $statsChartValues = [];
    foreach ($metricDefinitions as [$metric]) {
        $statsChartValues[$metric] = [[], [], []];
    }
    $statsNumericStyles = [];
    $column = 3;
    foreach ($metricDefinitions as [$metric, $label, $unit]) {
        $style = in_array($metric, ['getaran_x', 'getaran_y', 'getaran_z'], true) ? 3
            : (strpos($metric, 'perpindahan_') === 0 ? 4 : 2);
        for ($offset = 0; $offset < 3; $offset++) {
            $statsNumericStyles[$column++] = $style;
        }
    }
    foreach ($metricDefinitions as [$metric, $label, $unit]) {
        $style = in_array($metric, ['getaran_x', 'getaran_y', 'getaran_z'], true) ? 3
            : (strpos($metric, 'perpindahan_') === 0 ? 4 : 2);
        $statsNumericStyles[$column++] = $style;
        $statsNumericStyles[$column++] = $style;
    }
    foreach ($ids as $id) {
        $component = $componentById[$id];
        $values = [
            exportLabelGedung((string)$component['gedung']),
            $component['nama_mesin'],
            $component['nama_komponen'],
        ];
        $componentStatistics = $statistics[$id] ?? [];
        foreach ($metricDefinitions as [$metric]) {
            $metricValues = $componentStatistics[$metric] ?? [];
            $normalizedValues = [];
            foreach ([0, 1, 2] as $statisticIndex) {
                $normalizedValues[$statisticIndex] = exportNumericCellValue(
                    $metricValues[$statisticIndex] ?? null
                );
                $statsChartValues[$metric][$statisticIndex][] = $normalizedValues[$statisticIndex];
            }
            $values = array_merge($values, $normalizedValues);
        }
        foreach ($metricDefinitions as [$metric, $label, $unit, $thresholdPrefix]) {
            $values[] = $component[$thresholdPrefix . '_warning'] ?? null;
            $values[] = $component[$thresholdPrefix . '_critical'] ?? null;
        }
        exportWriteXlsxRow($statisticsRows, $statRow++, $values, $statisticsWidths, false, true, false, false, $statsNumericStyles);
    }
    $statsDataLastRow = $statRow - 1;
    $statRow += 2;
    exportWriteXlsxRow($statisticsRows, $statRow++, ['Tren Suhu dan Getaran per Bucket'], $statisticsWidths, true);
    $trendHeaders = [
        'Waktu Bucket',
        'Tanggal',
        'Jam',
        'Suhu AVG (°C)',
        'Suhu Puncak (°C)',
        'Getaran AVG (mm/s)',
        'Getaran Puncak (mm/s)',
    ];
    $trendHeaderRow = $statRow;
    exportWriteXlsxRow($statisticsRows, $statRow++, $trendHeaders, $statisticsWidths, true);
    $trendDataFirstRow = $statRow;
    if (!$trendPoints) {
        $trendPoints = [[
            'waktu_bucket' => 'Tidak ada data',
            'avg_suhu' => 0,
            'max_suhu' => 0,
            'avg_getaran' => 0,
            'max_getaran' => 0,
        ]];
    }
    foreach ($trendPoints as $point) {
        $timeLabel = (string)$point['waktu_bucket'];
        [$trendDate, $trendHour] = exportDateHour($timeLabel);
        exportWriteXlsxRow(
            $statisticsRows,
            $statRow++,
            [
                $timeLabel,
                $trendDate,
                $trendHour,
                exportNumericCellValue($point['avg_suhu'] ?? null),
                exportNumericCellValue($point['max_suhu'] ?? null),
                exportNumericCellValue($point['avg_getaran'] ?? null),
                exportNumericCellValue($point['max_getaran'] ?? null),
            ],
            $statisticsWidths,
            false,
            true,
            false,
            false,
            [3 => 2, 4 => 2, 5 => 3, 6 => 3]
        );
    }
    $trendDataLastRow = $statRow - 1;
    $statRow += 2;
    exportWriteXlsxRow($statisticsRows, $statRow++, ['Rekap Alert per Komponen'], $statisticsWidths, true);
    $alertCountsHeaderRow = $statRow;
    exportWriteXlsxRow($statisticsRows, $statRow++, ['Komponen', 'Total Alert'], $statisticsWidths, true);
    $alertCountsFirstRow = $statRow;
    if (!$alertCounts) {
        $alertCounts = [['nama_komponen' => 'Tidak ada alert', 'total' => 0]];
    }
    foreach ($alertCounts as $countRow) {
        $label = (string)$countRow['nama_komponen'];
        exportWriteXlsxRow(
            $statisticsRows,
            $statRow++,
            [$label, exportNumericCellValue($countRow['total'] ?? 0)],
            $statisticsWidths,
            false,
            true,
            false,
            false,
            [1 => 6]
        );
    }
    $alertCountsLastRow = $statRow - 1;
    $statRow += 2;
    exportWriteXlsxRow($statisticsRows, $statRow++, ['Rekap Alert per Level'], $statisticsWidths, true);
    $severityHeaderRow = $statRow;
    exportWriteXlsxRow($statisticsRows, $statRow++, ['Level', 'Jumlah'], $statisticsWidths, true);
    $severityFirstRow = $statRow;
    $severityCategories = ['Warning', 'Critical'];
    $severityValues = [
        (int)($alertSummary['warning'] ?? 0),
        (int)($alertSummary['critical'] ?? 0),
    ];
    foreach ($severityCategories as $index => $level) {
        exportWriteXlsxRow(
            $statisticsRows,
            $statRow++,
            [$level, $severityValues[$index]],
            $statisticsWidths,
            false,
            true,
            false,
            false,
            [1 => 6]
        );
    }
    $severityLastRow = $statRow - 1;
    $statRow += 2;
    exportWriteXlsxRow($statisticsRows, $statRow++, ['Rekap Alert per Status'], $statisticsWidths, true);
    $handlingHeaderRow = $statRow;
    exportWriteXlsxRow($statisticsRows, $statRow++, ['Status Penanganan', 'Jumlah'], $statisticsWidths, true);
    $handlingFirstRow = $statRow;
    $handlingCategories = ['Belum Ditangani', 'Sedang Ditangani', 'Telah Ditangani'];
    $handlingValues = [
        (int)($alertSummary['pending'] ?? 0),
        (int)($alertSummary['in_progress'] ?? 0),
        (int)($alertSummary['handled'] ?? 0),
    ];
    foreach ($handlingCategories as $index => $status) {
        exportWriteXlsxRow(
            $statisticsRows,
            $statRow++,
            [$status, $handlingValues[$index]],
            $statisticsWidths,
            false,
            true,
            false,
            false,
            [1 => 6]
        );
    }
    $handlingLastRow = $statRow - 1;
    fclose($statisticsRows);

    $dataRow = 1;
    exportWriteXlsxRow($dataRows, $dataRow++, ['Data Sensor Operasional'], $dataWidths, false, false, false, true);
    foreach ($summary as $label => $value) {
        exportWriteXlsxRow($dataRows, $dataRow++, [$label, $value], $dataWidths, false, false, true);
    }
    $dataRow++;
    $dataHeaderRow = $dataRow;
    exportWriteXlsxRow($dataRows, $dataRow++, exportHeaders(false, null, true), $dataWidths, true);
    $dataNumericStyles = [];
    for ($index = 6; $index <= 8; $index++) {
        $dataNumericStyles[$index] = 2;
    }
    for ($index = 9; $index <= 11; $index++) {
        $dataNumericStyles[$index] = 3;
    }
    for ($index = 12; $index <= 14; $index++) {
        $dataNumericStyles[$index] = 4;
    }
    $dataStatement = exportPrepareLogStatement($pdo, $ids, $from, $to);
    $exportStatement = $dataStatement;
    try {
        while (($row = $dataStatement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if ($dataRow > 1048576) {
                throw new OutOfBoundsException(
                    'Jumlah baris data melebihi batas maksimum worksheet Excel; gunakan CSV untuk ekspor lengkap'
                );
            }
            exportWriteXlsxRow(
                $dataRows,
                $dataRow++,
                exportDataRow($row, $componentById, false, true),
                $dataWidths,
                false,
                true,
                false,
                false,
                $dataNumericStyles
            );
        }
    } finally {
        fclose($dataRows);
    }
    $dataStatement->closeCursor();
    $exportStatement = null;
    $dataLastRow = $dataRow - 1;

    $trendCategories = array_map(
        static fn(array $point): string => (string)$point['waktu_bucket'],
        $trendPoints
    );
    $alertComponentCategories = array_map(
        static fn(array $row): string => (string)$row['nama_komponen'],
        $alertCounts
    );
    $dataFirstRow = $dataHeaderRow + 1;
    $chartDefinitions = [
        exportChartXml(
            'Tren Suhu: AVG vs Puncak (°C)',
            'line',
            'Statistik',
            1,
            $trendHeaderRow,
            $trendDataFirstRow,
            $trendDataLastRow,
            $trendCategories,
            [
                [
                    'label' => $trendHeaders[3],
                    'column' => 4,
                    'values' => array_map(static fn(array $point): float => exportNumericCellValue($point['avg_suhu'] ?? null), $trendPoints),
                    'color' => 'C2410C',
                ],
                [
                    'label' => $trendHeaders[4],
                    'column' => 5,
                    'values' => array_map(static fn(array $point): float => exportNumericCellValue($point['max_suhu'] ?? null), $trendPoints),
                    'color' => '2563EB',
                ],
            ]
        ),
        exportChartXml(
            'Getaran Velocity X / Y / Z (mm/s)',
            'line',
            'Data Sensor',
            1,
            $dataHeaderRow,
            $dataFirstRow,
            $dataLastRow,
            null,
            [
                [
                    'label' => 'Getaran X (mm/s)',
                    'column' => 10,
                    'values' => null,
                    'color' => '1D4ED8',
                ],
                [
                    'label' => 'Getaran Y (mm/s)',
                    'column' => 11,
                    'values' => null,
                    'color' => '16A34A',
                ],
                [
                    'label' => 'Getaran Z (mm/s)',
                    'column' => 12,
                    'values' => null,
                    'color' => 'DC2626',
                ],
            ]
        ),
        exportChartXml(
            'Displacement X / Y / Z (µm)',
            'line',
            'Data Sensor',
            1,
            $dataHeaderRow,
            $dataFirstRow,
            $dataLastRow,
            null,
            [
                [
                    'label' => 'Perpindahan X (µm)',
                    'column' => 13,
                    'values' => null,
                    'color' => 'C2410C',
                ],
                [
                    'label' => 'Perpindahan Y (µm)',
                    'column' => 14,
                    'values' => null,
                    'color' => '2563EB',
                ],
                [
                    'label' => 'Perpindahan Z (µm)',
                    'column' => 15,
                    'values' => null,
                    'color' => '16A34A',
                ],
            ]
        ),
        exportChartXml(
            'Jumlah Alert per Komponen',
            'bar',
            'Statistik',
            1,
            $alertCountsHeaderRow,
            $alertCountsFirstRow,
            $alertCountsLastRow,
            $alertComponentCategories,
            [[
                'label' => 'Total Alert',
                'column' => 2,
                'values' => array_map(
                    static fn(array $row): float => exportNumericCellValue($row['total'] ?? 0),
                    $alertCounts
                ),
                'color' => '2563EB',
            ]]
        ),
        exportChartXml(
            'Jumlah Alert per Level',
            'doughnut',
            'Statistik',
            1,
            $severityHeaderRow,
            $severityFirstRow,
            $severityLastRow,
            $severityCategories,
            [[
                'label' => 'Jumlah',
                'column' => 2,
                'values' => array_map('exportNumericCellValue', $severityValues),
                'pointColors' => ['F59E0B', 'DC2626'],
            ]]
        ),
        exportChartXml(
            'Status Penanganan Alert',
            'doughnut',
            'Statistik',
            1,
            $handlingHeaderRow,
            $handlingFirstRow,
            $handlingLastRow,
            $handlingCategories,
            [[
                'label' => 'Jumlah',
                'column' => 2,
                'values' => array_map('exportNumericCellValue', $handlingValues),
                'pointColors' => ['DC2626', 'F59E0B', '16A34A'],
            ]]
        ),
    ];
    $chartDefinitions = array_values(array_filter(
        $chartDefinitions,
        static fn(string $chartXml): bool => $chartXml !== ''
    ));
    foreach ($chartDefinitions as $index => $chartXml) {
        exportValidateXmlString($chartXml, 'xl/charts/chart' . ($index + 1) . '.xml');
    }
    $chartCount = count($chartDefinitions);
    $drawingXml = exportDrawingXml($chartCount, 2);
    exportValidateXmlString($drawingXml, 'xl/drawings/drawing1.xml');

    $summaryLastRow = $summaryRow - 1;
    exportWorksheetXml(
        $summaryRowsPath,
        $summarySheetPath,
        $summaryWidths,
        $summaryLastRow,
        'A' . $alertHeaderRow . ':'
            . exportColumnName(count($alertHeaders)) . max($alertHeaderRow, $alertLastRow),
        $alertHeaderRow - 1
    );
    exportWorksheetXml(
        $statisticsRowsPath,
        $statisticsSheetPath,
        $statisticsWidths,
        $statRow - 1,
        'A' . $trendHeaderRow . ':'
            . exportColumnName(count($trendHeaders)) . $trendDataLastRow,
        $statsHeaderRow - 1
    );
    exportWorksheetXml(
        $dataRowsPath,
        $dataSheetPath,
        $dataWidths,
        $dataLastRow,
        'A' . $dataHeaderRow . ':'
            . exportColumnName(count(exportHeaders(false, null, true)))
            . max($dataHeaderRow, $dataLastRow),
        $dataHeaderRow - 1
    );
    exportDashboardWorksheetXml($dashboardSheetPath);
    foreach ([$summarySheetPath, $statisticsSheetPath, $dataSheetPath, $dashboardSheetPath] as $worksheetPath) {
        exportValidateXmlFile($worksheetPath);
    }

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet4.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
    for ($index = 1; $index <= $chartCount; $index++) {
        $contentTypes .= '<Override PartName="/xl/charts/chart' . $index
            . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawingml.chart+xml"/>';
    }
    $contentTypes .= '</Types>';
    $parts = [
        '[Content_Types].xml' => $contentTypes,
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView activeTab="3"/></bookViews><sheets>'
            . '<sheet name="Ringkasan Alert" sheetId="1" r:id="rId1"/>'
            . '<sheet name="Statistik" sheetId="2" r:id="rId2"/>'
            . '<sheet name="Data Sensor" sheetId="3" r:id="rId3"/>'
            . '<sheet name="Dashboard Visual" sheetId="4" r:id="rId4"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/>'
            . '<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet4.xml"/>'
            . '<Relationship Id="rId5" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>',
        'xl/worksheets/_rels/sheet4.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>'
            . '</Relationships>',
        'xl/drawings/drawing1.xml' => $drawingXml,
        'xl/drawings/_rels/drawing1.xml.rels' => exportDrawingRelationshipsXml($chartCount),
        'xl/styles.xml' => exportStylesXml(),
    ];
    foreach ($chartDefinitions as $index => $chartXml) {
        $parts['xl/charts/chart' . ($index + 1) . '.xml'] = $chartXml;
    }
    foreach ($parts as $name => $contents) {
        if (strpos($name, 'xl/charts/') !== 0
            && $name !== 'xl/drawings/drawing1.xml') {
            exportValidateXmlString($contents, $name);
        }
    }
    $zip = new ZipArchive();
    if ($zip->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Gagal membuat file Excel');
    }
    foreach ($parts as $name => $contents) {
        if (!$zip->addFromString($name, $contents)) {
            $zip->close();
            throw new RuntimeException('Gagal menambahkan bagian workbook Excel');
        }
    }
    foreach ([
        [$summarySheetPath, 'xl/worksheets/sheet1.xml'],
        [$statisticsSheetPath, 'xl/worksheets/sheet2.xml'],
        [$dataSheetPath, 'xl/worksheets/sheet3.xml'],
        [$dashboardSheetPath, 'xl/worksheets/sheet4.xml'],
    ] as [$source, $target]) {
        if (!$zip->addFile($source, $target)) {
            $zip->close();
            throw new RuntimeException('Gagal menambahkan worksheet ke workbook Excel');
        }
    }
    if (!$zip->close()) {
        throw new RuntimeException('Gagal menyelesaikan workbook Excel');
    }

    clearstatcache(true, $xlsxPath);
    $xlsxSize = filesize($xlsxPath);
    if ($xlsxSize === false) {
        throw new RuntimeException('Gagal membaca ukuran file Excel');
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0, no-store, no-cache, must-revalidate');
    header('Content-Length: ' . $xlsxSize);
    $exportStreamStarted = true;
    if (readfile($xlsxPath) === false) {
        error_log('api/export_data.php: gagal mengirim file Excel hasil ekspor');
    }
}

try {
    require_once __DIR__ . '/../config/database.php';
    $exportPdo = getDBConnection();
    $building = trim((string)($_GET['gedung'] ?? ''));
    $machine = trim((string)($_GET['mesin'] ?? ''));
    $componentId = trim((string)($_GET['id_komponen'] ?? ''));
    $format = strtolower(trim((string)($_GET['format'] ?? '')));
    if (strlen($building) > 120 || strlen($machine) > 160) {
        throw new InvalidArgumentException('Filter aset terlalu panjang');
    }
    if ($componentId !== '' && (!ctype_digit($componentId) || (int)$componentId < 1)) {
        throw new InvalidArgumentException('ID komponen tidak valid');
    }
    if (!in_array($format, ['metadata', 'csv', 'xlsx'], true)) {
        throw new InvalidArgumentException('Format ekspor tidak valid');
    }

    $components = exportComponentRows($exportPdo, $building, $machine, $componentId);
    $ids = array_map(static fn(array $component): int => (int)$component['id_komponen'], $components);
    $componentById = [];
    foreach ($components as $component) {
        $componentById[(int)$component['id_komponen']] = $component;
    }
    $bounds = exportDateBounds($exportPdo, $ids);
    $databaseNow = (string)$exportPdo->query('SELECT NOW()')->fetchColumn();
    $today = substr($databaseNow, 0, 10);
    $minDate = $bounds['min_time'] ? substr((string)$bounds['min_time'], 0, 10) : null;
    $maxDate = $bounds['max_time'] ? substr((string)$bounds['max_time'], 0, 10) : null;

    if ($format === 'metadata') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => true,
            'min_date' => $minDate,
            'max_date' => $maxDate,
            'today' => $today,
            'filters' => [
                'gedung' => $building,
                'mesin' => $machine,
                'id_komponen' => $componentId,
            ],
        ], JSON_INVALID_UTF8_SUBSTITUTE);
    } else {
        if (!$ids || !$minDate || !$maxDate) {
            throw new OutOfBoundsException('Tidak ada data sensor untuk filter yang dipilih');
        }

        $now = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $databaseNow);
        if (!$now) {
            throw new RuntimeException('Waktu server database tidak valid');
        }
        $range = strtolower(trim((string)($_GET['range'] ?? '7hari')));
        if ($range === 'custom') {
            $startDate = exportParseDate(trim((string)($_GET['tanggal_mulai'] ?? '')));
            $endDate = exportParseDate(trim((string)($_GET['tanggal_akhir'] ?? '')));
            $selectableMax = min($maxDate, $today);
            if (!$startDate || !$endDate || $startDate > $endDate) {
                throw new InvalidArgumentException('Tanggal mulai dan selesai tidak valid');
            }
            if ($startDate->format('Y-m-d') < $minDate || $endDate->format('Y-m-d') > $selectableMax) {
                throw new OutOfBoundsException('Tanggal harus berada di antara tanggal data tersedia');
            }
            $from = $startDate->format('Y-m-d 00:00:00');
            $to = $endDate->format('Y-m-d 23:59:59');
            if ($to > $now->format('Y-m-d H:i:s')) {
                $to = $now->format('Y-m-d H:i:s');
            }
            $periodLabel = $startDate->format('Y-m-d') . ' s.d. ' . $endDate->format('Y-m-d');
        } elseif ($range === '7hari' || $range === '30hari') {
            $from = $now->modify($range === '7hari' ? '-7 days' : '-30 days')->format('Y-m-d H:i:s');
            if ($from < (string)$bounds['min_time']) {
                $from = (string)$bounds['min_time'];
            }
            $to = $now->format('Y-m-d H:i:s');
            $periodLabel = $range === '7hari' ? '7 hari terakhir' : '30 hari terakhir';
        } else {
            throw new InvalidArgumentException('Durasi ekspor tidak valid');
        }
        if (!exportRangeHasRows($exportPdo, $ids, $from, $to)) {
            throw new OutOfBoundsException('Tidak ada data sensor pada rentang tanggal yang dipilih');
        }

        $componentPart = $componentId !== ''
            ? '_' . exportSafeFilenamePart($componentById[(int)$componentId]['nama_komponen'] ?? $componentId)
            : '';
        $filenameBase = 'laporan_predictive_' . exportSafeFilenamePart($building ?: 'semua_gedung')
            . '_' . exportSafeFilenamePart($machine ?: 'semua_mesin')
            . $componentPart . '_' . substr($from, 0, 10) . '_sd_' . substr($to, 0, 10);
        $summary = [
            'Gedung' => $building ?: 'Semua gedung',
            'Mesin' => $machine ?: 'Semua mesin',
            'Komponen' => $componentId !== '' ? ($componentById[(int)$componentId]['nama_komponen'] ?? $componentId) : 'Semua komponen',
            'Periode' => $periodLabel,
            'Tanggal Export' => $databaseNow,
        ];

        if ($format === 'csv') {
            if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
                $exportBufferingAttribute = constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
                $exportPreviousBuffering = $exportPdo->getAttribute($exportBufferingAttribute);
                $exportPdo->setAttribute($exportBufferingAttribute, false);
            }
            $exportStatement = exportPrepareLogStatement($exportPdo, $ids, $from, $to);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filenameBase . '.csv"');
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                throw new RuntimeException('Gagal membuka output CSV');
            }
            $exportStreamStarted = true;
            if (fwrite($output, "\xEF\xBB\xBF") === false
                || fputcsv($output, exportHeaders(), ',', '"', '') === false
            ) {
                throw new RuntimeException('Gagal menulis header CSV');
            }
            while (($row = $exportStatement->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (fputcsv($output, exportDataRow($row, $componentById), ',', '"', '') === false) {
                    throw new RuntimeException('Gagal menulis baris CSV');
                }
            }
            fclose($output);
            $exportStatement->closeCursor();
            $exportStatement = null;
        } else {
            $alertSummary = exportFetchAlertSummary($exportPdo, $ids, $from, $to);
            $alertCounts = exportFetchAlertCountsByComponent($exportPdo, $ids, $from, $to);
            $statistics = exportFetchStatistics($exportPdo, $ids, $from, $to);
            $bucketSeconds = exportBucketSeconds();
            $trendPoints = exportFetchTrendPoints($exportPdo, $ids, $from, $to, $bucketSeconds);
            if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
                $exportBufferingAttribute = constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
                $exportPreviousBuffering = $exportPdo->getAttribute($exportBufferingAttribute);
                $exportPdo->setAttribute($exportBufferingAttribute, false);
            }
            exportBuildXlsx(
                $exportPdo,
                $ids,
                $componentById,
                $summary,
                $alertSummary,
                $alertCounts,
                $statistics,
                $trendPoints,
                $from,
                $to,
                $filenameBase . '.xlsx'
            );
        }
    }
} catch (Throwable $error) {
    error_log(
        'api/export_data.php: ' . $error->getMessage()
        . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')'
    );
    if (!$exportStreamStarted && !headers_sent()) {
        $status = $error instanceof InvalidArgumentException ? 400
            : ($error instanceof OutOfBoundsException ? 422 : 500);
        exportJsonResponse($status, [
            'ok' => false,
            'error' => $error->getMessage(),
            'file' => basename($error->getFile()),
            'line' => $error->getLine(),
        ]);
    }
} finally {
    if ($exportStatement instanceof PDOStatement) {
        $exportStatement->closeCursor();
    }
    if ($exportPdo instanceof PDO && $exportBufferingAttribute !== null
        && $exportPreviousBuffering !== null
    ) {
        $exportPdo->setAttribute($exportBufferingAttribute, $exportPreviousBuffering);
    }
    foreach ($exportTempFiles as $path) {
        if (is_string($path) && is_file($path)) {
            unlink($path);
        }
    }
}
exit;
