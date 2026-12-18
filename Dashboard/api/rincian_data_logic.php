<?php

function rincianBalas(int $status, array $data): void
{
    global $rincianResponseSent, $rincianOutputBufferLevel, $rincianMemoryReserve;
    if ($status >= 400) {
        $rincianMemoryReserve = null;
    }
    http_response_code($status);
    while (ob_get_level() > $rincianOutputBufferLevel) {
        ob_end_clean();
    }
    $body = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($body === false) {
        http_response_code(500);
        $body = '{"ok":false,"status":"error","error":"Gagal membuat respons JSON","err":"Gagal membuat respons JSON"}';
    }
    $rincianResponseSent = true;
    echo $body;
    exit;
}

function rincianParameter(array $source, string $key, string $default = ''): string
{
    if (!array_key_exists($key, $source)) {
        return $default;
    }
    if (!is_string($source[$key])) {
        throw new InvalidArgumentException('Parameter filter ' . $key . ' tidak valid');
    }
    return trim($source[$key]);
}

function rincianTanggal(string $value): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
        || $date->format('Y-m-d') !== $value
    ) {
        return null;
    }
    return $date;
}

function rincianLabelGedung(string $value): string
{
    $value = strtoupper(trim($value));
    if (preg_match('/^(?:GEDUNG\s*)?N?(\d+)$/i', $value, $match)) {
        return 'N' . $match[1];
    }
    return $value;
}

function rincianAlamatIp(?string $value): ?string
{
    $value = trim((string)$value);
    return $value !== '' && $value !== '0.0.0.0'
        && filter_var($value, FILTER_VALIDATE_IP) ? $value : null;
}

function rincianWaktuDetik(?string $value): ?string
{
    if ($value === null) {
        return null;
    }

    $value = trim($value);
    if ($value === '' || preg_match('/^0000-00-00(?:[ T]|$)/', $value)) {
        return null;
    }

    $timestamp = strtotime($value);
    if ($timestamp === false) {
        throw new UnexpectedValueException('Format timestamp rincian tidak valid');
    }

    return date('Y-m-d H:i:s', $timestamp);
}

function rincianKunciMesin(string $building, string $machine): string
{
    return $building . "\x1F" . $machine;
}

function rincianKondisiAdaRiwayatSensor(): string
{
    return '(EXISTS (
        SELECT 1 FROM dpm_sensor_suhu_log AS panel_log
        WHERE panel_log.id_komponen = i.id_komponen
          AND panel_log.waktu_pengukuran >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ) OR EXISTS (
        SELECT 1 FROM dpm_sensor_getaran_log AS vibration_log
        WHERE vibration_log.id_komponen = i.id_komponen
          AND vibration_log.waktu_pengukuran >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ))';
}

function rincianPlaceholder(array $ids): string
{
    return implode(', ', array_fill(0, count($ids), '?'));
}

function rincianAmbilLog(
    PDO $pdo,
    string $table,
    array $columns,
    array $ids,
    string $from,
    string $to,
    ?int $bucketSeconds = null,
    bool $validMotorOnly = false,
    bool $includeMinimum = false,
    bool $incremental = false
): array {
    $result = [];
    foreach (array_chunk($ids, 500) as $group) {
        $parameters = array_merge($group, [$from, $to]);

        if ($incremental) {
            if ($bucketSeconds !== null) {
                $bucketExpression = 'FLOOR(UNIX_TIMESTAMP(log.waktu_pengukuran) / '
                    . (int)$bucketSeconds . ')';
                $bucketStartExpression = 'FROM_UNIXTIME((' . $bucketExpression . ') * '
                    . (int)$bucketSeconds . ')';
                $statistics = [];
                foreach ($columns as $column) {
                    $statistics[] = 'AVG(log.`' . $column . '`) AS `avg_' . $column . '`';
                    $statistics[] = 'MAX(log.`' . $column . '`) AS `max_' . $column . '`';
                    $statistics[] = 'MIN(log.`' . $column . '`) AS `min_' . $column . '`';
                    $statistics[] = 'COUNT(log.`' . $column . '`) AS `count_' . $column . '`';
                }
                $sql = 'SELECT log.id_komponen, ' . $bucketExpression . ' AS bucket_slot, '
                    . $bucketStartExpression . ' AS waktu_bucket, '
                    . implode(', ', $statistics) . '
                    FROM ' . $table . ' AS log
                    WHERE log.id_komponen IN (' . rincianPlaceholder($group) . ')
                        AND log.waktu_pengukuran > ? AND log.waktu_pengukuran <= ?'
                    . ($validMotorOnly ? ' AND log.suhu_motor > 0' : '')
                    . ' GROUP BY log.id_komponen, ' . $bucketExpression . ', ' . $bucketStartExpression
                    . ' ORDER BY bucket_slot ASC, log.id_komponen ASC';
            } else {
                $selectedColumns = array_map(
                    static function (string $column): string {
                        return 'log.`' . $column . '`';
                    },
                    $columns
                );
                $sql = 'SELECT log.id_komponen, ' . implode(', ', $selectedColumns)
                    . ', log.waktu_pengukuran
                    FROM ' . $table . ' AS log
                    WHERE log.id_komponen IN (' . rincianPlaceholder($group) . ')
                        AND log.waktu_pengukuran > ? AND log.waktu_pengukuran <= ?'
                    . ($validMotorOnly ? ' AND log.suhu_motor > 0' : '')
                    . ' ORDER BY log.waktu_pengukuran ASC, log.id_komponen ASC';
            }
            $statement = $pdo->prepare($sql);
            $statement->execute($parameters);
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                if ($bucketSeconds !== null) {
                    $point = [
                        'id_komponen' => (int)$row['id_komponen'],
                        'bucket_slot' => (int)$row['bucket_slot'],
                        'waktu_bucket' => $row['waktu_bucket'],
                        'waktu_pengukuran' => $row['waktu_bucket'],
                        'extremum' => 'envelope',
                    ];
                    foreach ($columns as $column) {
                        $point[$column] = $row['avg_' . $column] === null
                            ? null : (float)$row['avg_' . $column];
                        foreach (['avg', 'max', 'min'] as $statistic) {
                            $statisticColumn = $statistic . '_' . $column;
                            $point[$statisticColumn] = $row[$statisticColumn] === null
                                ? null : (float)$row[$statisticColumn];
                        }
                        $point['count_' . $column] = (int)$row['count_' . $column];
                        $point['waktu_' . $column] = $row['waktu_bucket'];
                    }
                    $result[] = $point;
                } else {
                    $result[] = $row;
                }
            }
        } elseif ($bucketSeconds !== null) {
            $bucketExpression = 'FLOOR(UNIX_TIMESTAMP(waktu_pengukuran) / ' . (int)$bucketSeconds . ')';
            $bucketStartExpression = 'FROM_UNIXTIME((' . $bucketExpression . ') * '
                . (int)$bucketSeconds . ')';
            $statistics = [];
            foreach ($columns as $column) {
                $statistics[] = 'AVG(`' . $column . '`) AS `avg_' . $column . '`';
                $statistics[] = 'MAX(`' . $column . '`) AS `max_' . $column . '`';
                $statistics[] = 'MIN(`' . $column . '`) AS `min_' . $column . '`';
                $statistics[] = 'COUNT(`' . $column . '`) AS `count_' . $column . '`';
            }
            $sql = 'SELECT id_komponen, ' . $bucketExpression . ' AS bucket_slot, '
                . $bucketStartExpression . ' AS waktu_bucket, '
                . implode(', ', $statistics) . '
                FROM ' . $table . '
                WHERE id_komponen IN (' . rincianPlaceholder($group) . ')'
                . ' AND waktu_pengukuran >= ? AND waktu_pengukuran <= ?'
                . ($validMotorOnly ? ' AND suhu_motor > 0' : '')
                . ' GROUP BY id_komponen, ' . $bucketExpression . ', ' . $bucketStartExpression
                . ' ORDER BY bucket_slot ASC, id_komponen ASC';
            $statement = $pdo->prepare($sql);
            $statement->execute($parameters);
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $point = [
                    'id_komponen' => (int)$row['id_komponen'],
                    'bucket_slot' => (int)$row['bucket_slot'],
                    'waktu_bucket' => $row['waktu_bucket'],
                    'waktu_pengukuran' => $row['waktu_bucket'],
                    'extremum' => 'envelope',
                ];
                foreach ($columns as $column) {
                    $point[$column] = $row['avg_' . $column] === null
                        ? null : (float)$row['avg_' . $column];
                    foreach (['avg', 'max', 'min'] as $statistic) {
                        $statisticColumn = $statistic . '_' . $column;
                        $point[$statisticColumn] = $row[$statisticColumn] === null
                            ? null : (float)$row[$statisticColumn];
                    }
                    $point['count_' . $column] = (int)$row['count_' . $column];
                    $point['waktu_' . $column] = $row['waktu_bucket'];
                }
                $result[] = $point;
            }
        } else {
            $select = array_merge(['id_komponen'], $columns, ['waktu_pengukuran']);
            $sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . $table
                . ' WHERE id_komponen IN (' . rincianPlaceholder($group) . ')'
                . ' AND waktu_pengukuran >= ? AND waktu_pengukuran <= ?'
                . ($validMotorOnly ? ' AND suhu_motor > 0' : '')
                . ' ORDER BY waktu_pengukuran ASC';
        }

        if (!$incremental && $bucketSeconds === null) {
            $statement = $pdo->prepare($sql);
            $statement->execute($parameters);
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $result[] = $row;
            }
        }
    }
    usort($result, static function (array $left, array $right): int {
        $timeOrder = strcmp(
            (string)$left['waktu_pengukuran'],
            (string)$right['waktu_pengukuran']
        );
        if ($timeOrder !== 0) {
            return $timeOrder;
        }
        $componentOrder = (int)$left['id_komponen'] <=> (int)$right['id_komponen'];
        if ($componentOrder !== 0) {
            return $componentOrder;
        }
        $bucketOrder = (int)($left['bucket_slot'] ?? 0) <=> (int)($right['bucket_slot'] ?? 0);
        if ($bucketOrder !== 0) {
            return $bucketOrder;
        }
        return strcmp((string)($left['extremum'] ?? ''), (string)($right['extremum'] ?? ''));
    });
    return ['rows' => $result, 'sampled' => $bucketSeconds !== null];
}

function rincianAmbilLogTerbaru(
    PDO $pdo,
    string $table,
    array $columns,
    array $ids,
    string $to,
    bool $validMotorOnly = false
): array {
    $latest = [];
    foreach (array_chunk($ids, 500) as $group) {
        $selectedColumns = array_map(
            static function (string $column): string {
                return 'log.`' . $column . '` AS `' . $column . '`';
            },
            $columns
        );
        $sql = 'SELECT log.id_komponen, ' . implode(', ', $selectedColumns)
            . ', log.waktu_pengukuran FROM ' . $table . ' AS log
            INNER JOIN (
                SELECT id_komponen, MAX(waktu_pengukuran) AS waktu_pengukuran
                FROM ' . $table . ' WHERE id_komponen IN (' . rincianPlaceholder($group) . ')'
                . ' AND waktu_pengukuran <= ?'
                . ($validMotorOnly ? ' AND suhu_motor > 0' : '')
                . ' GROUP BY id_komponen'
            . ') AS newest
                ON newest.id_komponen = log.id_komponen
                AND newest.waktu_pengukuran = log.waktu_pengukuran';
        $statement = $pdo->prepare($sql);
        $statement->execute(array_merge($group, [$to]));
        foreach ($statement->fetchAll() as $row) {
            $latest[(int)$row['id_komponen']] = $row;
        }
    }
    return $latest;
}

function rincianAmbilAlertTerbaru(PDO $pdo, array $ids, string $to): array
{
    $latest = [];
    $active = [];
    foreach (array_chunk($ids, 500) as $group) {
        $sql = 'SELECT a.id_alert, a.id_komponen, a.status_terakhir,
                a.status_penanganan, a.waktu_mulai, a.waktu_selesai
            FROM dpm_laporan_kejadian AS a
            WHERE a.id_komponen IN (' . rincianPlaceholder($group) . ')
                AND a.waktu_mulai <= ?
                AND NOT EXISTS (
                    SELECT 1 FROM dpm_laporan_kejadian AS newer
                    WHERE newer.id_komponen = a.id_komponen
                        AND newer.waktu_mulai <= ?
                        AND (
                            newer.waktu_mulai > a.waktu_mulai
                            OR (newer.waktu_mulai = a.waktu_mulai
                                AND newer.id_alert > a.id_alert)
                        )
                )';
        $statement = $pdo->prepare($sql);
        $statement->execute(array_merge($group, [$to, $to]));
        foreach ($statement->fetchAll() as $row) {
            $latest[(int)$row['id_komponen']] = $row;
        }
        $activeSql = 'SELECT a.id_alert, a.id_komponen, a.status_terakhir,
                a.status_penanganan, a.waktu_mulai, a.waktu_selesai
            FROM dpm_laporan_kejadian AS a
            WHERE a.id_komponen IN (' . rincianPlaceholder($group) . ')
                AND a.waktu_mulai <= ?
                AND LOWER(REPLACE(REPLACE(REPLACE(
                    TRIM(COALESCE(NULLIF(TRIM(a.status_penanganan), \'\'), \'Belum Ditangani\')),
                    \' \', \'\'), \'_\', \'\'), \'-\', \'\')) IN (\'belumditangani\', \'sedangditangani\')
                AND NOT EXISTS (
                    SELECT 1 FROM dpm_laporan_kejadian AS newer
                    WHERE newer.id_komponen = a.id_komponen
                        AND newer.waktu_mulai <= ?
                        AND LOWER(REPLACE(REPLACE(REPLACE(
                            TRIM(COALESCE(NULLIF(TRIM(newer.status_penanganan), \'\'), \'Belum Ditangani\')),
                            \' \', \'\'), \'_\', \'\'), \'-\', \'\')) IN (\'belumditangani\', \'sedangditangani\')
                        AND (
                            newer.waktu_mulai > a.waktu_mulai
                            OR (newer.waktu_mulai = a.waktu_mulai
                                AND newer.id_alert > a.id_alert)
                        )
                )';
        $activeStatement = $pdo->prepare($activeSql);
        $activeStatement->execute(array_merge($group, [$to, $to]));
        foreach ($activeStatement->fetchAll() as $row) {
            $active[(int)$row['id_komponen']] = $row;
        }
    }
    return $active + $latest;
}

function rincianNilai(array $row, string $key): ?float
{
    return !isset($row[$key]) && !array_key_exists($key, $row)
        ? null
        : ($row[$key] === null ? null : (float)$row[$key]);
}

function rincianStatusNilai(?float $value, ?float $warning, ?float $critical): string
{
    if ($value === null) {
        return 'normal';
    }
    if ($critical !== null && $value >= $critical) {
        return 'critical';
    }
    if ($warning !== null && $value >= $warning) {
        return 'warning';
    }
    return 'normal';
}

function rincianTambahTren(
    array &$buckets,
    string $machineKey,
    string $metric,
    int $bucket,
    string $time,
    float $value,
    string $component,
    string $status,
    ?float $warning,
    ?float $critical
): void {
    $current = $buckets[$machineKey][$metric][$bucket] ?? null;
    if ($current === null || $value > $current['nilai']) {
        $buckets[$machineKey][$metric][$bucket] = [
            'bucket_slot' => $bucket,
            'nilai' => $value,
            'waktu' => rincianWaktuDetik($time),
            'waktu_bucket' => date('Y-m-d H:i:s', $bucket),
            'peak_component' => $component,
            'status' => $status,
            'warning' => $warning,
            'critical' => $critical,
        ];
    }
}

function rincianTambahEnvelope(
    array &$buckets,
    string $seriesKey,
    string $metric,
    int $bucket,
    string $time,
    float $average,
    float $maximum,
    float $minimum,
    int $count,
    string $component,
    ?float $warning,
    ?float $critical
): void {
    $current = $buckets[$seriesKey][$metric][$bucket] ?? null;
    $count = max(1, $count);
    if ($current === null) {
        $buckets[$seriesKey][$metric][$bucket] = [
            'bucket_slot' => $bucket,
            'waktu' => rincianWaktuDetik($time),
            'waktu_bucket' => date('Y-m-d H:i:s', $bucket),
            'nilai' => $average,
            'avg' => $average,
            'max' => $maximum,
            'min' => $minimum,
            'count' => $count,
            'peak_component' => $component,
            'status' => rincianStatusNilai($average, $warning, $critical),
            'warning' => $warning,
            'critical' => $critical,
        ];
        return;
    }

    $combinedCount = $current['count'] + $count;
    $combinedAverage = (($current['avg'] * $current['count']) + ($average * $count)) / $combinedCount;
    $peakComponent = $maximum > $current['max'] ? $component : $current['peak_component'];
    $buckets[$seriesKey][$metric][$bucket] = array_merge($current, [
        'nilai' => $combinedAverage,
        'avg' => $combinedAverage,
        'max' => max($current['max'], $maximum),
        'min' => min($current['min'], $minimum),
        'count' => $combinedCount,
        'peak_component' => $peakComponent,
        'status' => rincianStatusNilai($combinedAverage, $warning, $critical),
    ]);
}

function rincianBandingkanTren(array $left, array $right): int
{
    $timeOrder = strcmp((string)$left['waktu'], (string)$right['waktu']);
    if ($timeOrder !== 0) {
        return $timeOrder;
    }
    $leftIsLatest = !empty($left['latest_observation']);
    $rightIsLatest = !empty($right['latest_observation']);
    $latestOrder = (int)$leftIsLatest <=> (int)$rightIsLatest;
    if ($latestOrder !== 0) {
        return $latestOrder;
    }
    $bucketOrder = (int)($left['bucket_slot'] ?? 0) <=> (int)($right['bucket_slot'] ?? 0);
    if ($bucketOrder !== 0) {
        return $bucketOrder;
    }
    return strcmp((string)($left['extremum'] ?? ''), (string)($right['extremum'] ?? ''));
}

function rincianWaktuPembacaan(array $reading, string $column): string
{
    return (string)($reading['waktu_' . $column] ?? $reading['waktu_pengukuran']);
}

function rincianAmbang(array $component, string $key): array
{
    if (isset($component['thresholds'][$key])) {
        return $component['thresholds'][$key];
    }
    foreach ($component['sensors'] as $sensor) {
        if ($sensor['key'] === $key) {
            return [$sensor['warning'], $sensor['critical']];
        }
    }
    return [null, null];
}

function rincianAmbangResultan(array $component, string $prefix): array
{
    $warning = [];
    $critical = [];
    foreach (['x', 'y', 'z'] as $axis) {
        [$warn, $crit] = rincianAmbang($component, $prefix . $axis);
        if ($warn !== null) {
            $warning[] = $warn * $warn;
        }
        if ($crit !== null) {
            $critical[] = $crit * $crit;
        }
    }
    return [
        $warning ? sqrt(array_sum($warning)) : null,
        $critical ? sqrt(array_sum($critical)) : null,
    ];
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        header('Allow: GET');
        rincianBalas(405, ['ok' => false, 'err' => 'Metode tidak diizinkan']);
    }

    $buildingInput = rincianParameter($_GET, 'gedung');
    $machineFilter = rincianParameter($_GET, 'mesin');
    $componentInput = rincianParameter($_GET, 'id_komponen');
    $range = rincianParameter($_GET, 'rentang', '1jam');
    $startInput = rincianParameter($_GET, 'tanggal_mulai');
    $endInput = rincianParameter($_GET, 'tanggal_akhir');
    $refreshOnlyInput = rincianParameter($_GET, 'refresh_only', '0');
    $lastTimestampInput = rincianParameter($_GET, 'last_timestamp');
    $includeAlertsInput = rincianParameter($_GET, 'include_alerts', '0');
    if (!in_array($refreshOnlyInput, ['0', '1'], true)
        || !in_array($includeAlertsInput, ['0', '1'], true)
    ) {
        throw new InvalidArgumentException('Parameter permintaan rincian tidak valid');
    }
    $refreshOnly = $refreshOnlyInput === '1';
    $includeAlerts = $includeAlertsInput === '1';
    if (!$refreshOnly || $lastTimestampInput === '') {
        $refreshOnly = false;
        $lastTimestampInput = '';
    }
    $isOverview = $machineFilter === '';
    if (strlen($buildingInput) > 120 || strlen($machineFilter) > 160) {
        throw new InvalidArgumentException('Nilai filter terlalu panjang');
    }
    if ($componentInput !== '' && (!ctype_digit($componentInput) || (int)$componentInput < 1)) {
        throw new InvalidArgumentException('ID komponen tidak valid');
    }
    if (!in_array($range, ['1jam', '24jam', '7hari', '30hari', 'custom'], true)) {
        throw new InvalidArgumentException('Rentang waktu tidak valid');
    }
    if ($lastTimestampInput !== '') {
        $lastTimestamp = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $lastTimestampInput);
        $timestampErrors = DateTimeImmutable::getLastErrors();
        if (!$lastTimestamp
            || ($timestampErrors !== false
                && ($timestampErrors['warning_count'] || $timestampErrors['error_count']))
            || $lastTimestamp->format('Y-m-d H:i:s') !== $lastTimestampInput
        ) {
            throw new InvalidArgumentException('Timestamp pembaruan tidak valid');
        }
    }

    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/sensor_status.php';
    $pdo = getDBConnection();
    $databaseNow = (string)$pdo->query('SELECT NOW()')->fetchColumn();
    $now = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $databaseNow);
    if (!$now) {
        throw new UnexpectedValueException('Waktu server database tidak valid');
    }
    $today = $now->setTime(0, 0, 0);
    if ($range === '1jam') {
        $periodStart = $now->modify('-1 hour');
        $periodEnd = $now;
        $periodLabel = '1 jam terakhir';
    } elseif ($range === '24jam') {
        $periodStart = $now->modify('-24 hours');
        $periodEnd = $now;
        $periodLabel = '24 jam terakhir';
    } else {
        if ($range === '7hari') {
            $periodStart = $today->modify('-6 days');
            $periodEnd = $now;
        } elseif ($range === '30hari') {
            $periodStart = $today->modify('-29 days');
            $periodEnd = $now;
        } else {
            $periodStart = rincianTanggal($startInput);
            $endDate = rincianTanggal($endInput);
            if (!$periodStart || !$endDate) {
                throw new InvalidArgumentException('Tanggal mulai dan akhir harus diisi dengan format yang valid');
            }
            if ($endDate > $today) {
                throw new InvalidArgumentException('Tanggal akhir tidak boleh di masa depan');
            }
            $periodEnd = $endDate->setTime(23, 59, 59);
            if ($periodEnd > $now) {
                $periodEnd = $now;
            }
        }
        if ($periodStart > $periodEnd) {
            throw new InvalidArgumentException('Tanggal mulai tidak boleh melewati tanggal akhir');
        }
        if ($periodStart->diff($periodEnd)->days > 89) {
            throw new InvalidArgumentException('Rentang tanggal maksimal 90 hari');
        }
        $periodStart = $periodStart->setTime(0, 0, 0);
        $periodLabel = $periodStart->format('d/m/Y') . ' - ' . $periodEnd->format('d/m/Y');
    }
    $sqlStart = $periodStart->format('Y-m-d H:i:s');
    $sqlEnd = $periodEnd->format('Y-m-d H:i:s');
    $historyStart = $refreshOnly
        ? max($sqlStart, $lastTimestampInput !== '' ? $lastTimestampInput : $sqlEnd)
        : $sqlStart;
    $duration = max(1, $periodEnd->getTimestamp() - $periodStart->getTimestamp());
    if ($duration < 21600) {
        $historyBucketSeconds = null;
    } elseif ($range === '24jam') {
        $historyBucketSeconds = 360;
    } elseif ($range === '7hari') {
        $historyBucketSeconds = 2700;
    } elseif ($range === '30hari') {
        $historyBucketSeconds = 10800;
    } else {
        $historyBucketSeconds = max(60, (int)floor($duration / 200));
    }

    $hasSensorHistory = rincianKondisiAdaRiwayatSensor();
    $buildingStatement = $pdo->query(
        'SELECT DISTINCT TRIM(i.gedung) FROM dpm_informasi_komponen AS i
         WHERE i.gedung IS NOT NULL AND TRIM(i.gedung) <> \'\'
           AND ' . $hasSensorHistory . '
         ORDER BY TRIM(i.gedung)'
    );
    $rawBuildings = $buildingStatement->fetchAll(PDO::FETCH_COLUMN);
    $buildingAliases = [];
    foreach ($rawBuildings as $rawBuilding) {
        $label = rincianLabelGedung((string)$rawBuilding);
        $buildingAliases[$label][] = (string)$rawBuilding;
    }
    $buildingOptions = array_keys($buildingAliases);
    sort($buildingOptions, SORT_NATURAL | SORT_FLAG_CASE);

    if (!$buildingOptions) {
        rincianBalas(200, [
            'ok' => true,
            'mode' => 'overview',
            'filters' => ['gedung' => [], 'gedung_terpilih' => '', 'mesin' => [], 'komponen' => []],
            'machines' => [],
            'components' => [],
            'haiwell_ip' => null,
            'alerts' => [],
            'alert_summary' => ['total' => 0, 'critical' => 0, 'warning' => 0],
            'history_truncated' => false,
            'history_sampled' => false,
            'period' => [
                'from' => $sqlStart,
                'to' => $sqlEnd,
                'label' => $periodLabel,
                'rentang' => $range,
                'bucket_seconds' => $historyBucketSeconds ?? 0,
            ],
            'updated_at' => $now->format('Y-m-d H:i:s'),
        ]);
    }

    $building = $buildingInput === ''
        ? $buildingOptions[0]
        : rincianLabelGedung($buildingInput);
    if (!isset($buildingAliases[$building])) {
        throw new InvalidArgumentException('Gedung yang dipilih tidak tersedia');
    }
    $buildingValues = array_values(array_unique($buildingAliases[$building]));
    $buildingPlaceholders = rincianPlaceholder($buildingValues);

    $machineOptions = [];
    $componentOptions = [];
    if (!$refreshOnly) {
        $machineSql = 'SELECT DISTINCT TRIM(i.nama_mesin) FROM dpm_informasi_komponen AS i
            WHERE i.nama_mesin IS NOT NULL AND LENGTH(TRIM(i.nama_mesin)) > 0
            AND TRIM(i.gedung) IN (' . $buildingPlaceholders . ')
            AND ' . $hasSensorHistory . '
            ORDER BY TRIM(i.nama_mesin)';
        $machineStatement = $pdo->prepare($machineSql);
        $machineStatement->execute($buildingValues);
        $machineOptions = $machineStatement->fetchAll(PDO::FETCH_COLUMN);

        if (!$isOverview && !$refreshOnly) {
            $componentSql = 'SELECT i.id_komponen, TRIM(i.nama_komponen) AS nama
                FROM dpm_informasi_komponen AS i
                WHERE TRIM(i.gedung) IN (' . $buildingPlaceholders . ')
                  AND ' . $hasSensorHistory;
            $componentParameters = $buildingValues;
            $componentSql .= ' AND TRIM(i.nama_mesin) = ?';
            $componentParameters[] = $machineFilter;
            $componentSql .= ' ORDER BY TRIM(i.nama_komponen), i.id_komponen';
            $componentStatement = $pdo->prepare($componentSql);
            $componentStatement->execute($componentParameters);
            $componentOptions = array_map(static function (array $row): array {
                return ['id_komponen' => (int)$row['id_komponen'], 'nama' => $row['nama']];
            }, $componentStatement->fetchAll());
        }
    }

    $machineIpLan = null;
    $machineIpWifi = null;
    if (!$isOverview && !$refreshOnly) {
        $machineIpStatement = $pdo->prepare(
            "SELECT MAX(NULLIF(TRIM(ip_lan), '')) AS ip_lan,
                MAX(NULLIF(TRIM(ip_wifi), '')) AS ip_wifi
             FROM dpm_informasi_komponen
             WHERE TRIM(gedung) IN (" . $buildingPlaceholders . ")
                AND TRIM(nama_mesin) = ?"
        );
        $machineIpStatement->execute(array_merge($buildingValues, [$machineFilter]));
        $machineIp = $machineIpStatement->fetch() ?: [];
        $machineIpLan = rincianAlamatIp($machineIp['ip_lan'] ?? null);
        $machineIpWifi = rincianAlamatIp($machineIp['ip_wifi'] ?? null);
    }

    $componentId = $componentInput === '' ? 0 : (int)$componentInput;
    $masterSql = 'SELECT i.id_komponen, TRIM(i.gedung) AS gedung,
        TRIM(i.nama_mesin) AS nama_mesin, TRIM(i.nama_komponen) AS nama_komponen,
        i.status, i.deskripsi, i.last_seen, i.ip_lan, i.ip_wifi,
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
        WHERE TRIM(i.gedung) IN (' . $buildingPlaceholders . ')
          AND ' . $hasSensorHistory;
    $masterParameters = $buildingValues;
    if ($machineFilter !== '') {
        $masterSql .= ' AND TRIM(i.nama_mesin) = ?';
        $masterParameters[] = $machineFilter;
    }
    if ($componentId > 0) {
        $masterSql .= ' AND i.id_komponen = ?';
        $masterParameters[] = $componentId;
    }
    $masterSql .= ' ORDER BY i.gedung, i.nama_mesin, i.nama_komponen, i.id_komponen';
    $masterStatement = $pdo->prepare($masterSql);
    $masterStatement->execute($masterParameters);
    $masterRows = $masterStatement->fetchAll();

    $ids = [];
    foreach ($masterRows as &$row) {
        $row['gedung'] = rincianLabelGedung((string)$row['gedung']);
        $id = (int)$row['id_komponen'];
        $ids[] = $id;
    }
    unset($row);

    $panelColumns = ['suhu_panel', 'kelembapan'];
    $vibrationColumns = [
        'suhu_motor', 'getaran_x', 'getaran_y', 'getaran_z',
        'perpindahan_x', 'perpindahan_y', 'perpindahan_z',
    ];
    $allLogColumns = array_merge($panelColumns, $vibrationColumns);
    $panelHistory = $ids
        ? rincianAmbilLog(
            $pdo,
            'dpm_sensor_suhu_log',
            $panelColumns,
            $ids,
            $historyStart,
            $sqlEnd,
            $historyBucketSeconds,
            false,
            !$isOverview,
            $refreshOnly
        )
        : ['rows' => [], 'sampled' => false];
    $vibrationHistory = $ids
        ? rincianAmbilLog(
            $pdo,
            'dpm_sensor_getaran_log',
            $vibrationColumns,
            $ids,
            $historyStart,
            $sqlEnd,
            $historyBucketSeconds,
            true,
            !$isOverview,
            $refreshOnly
        )
        : ['rows' => [], 'sampled' => false];
    $historySampled = $panelHistory['sampled'] || $vibrationHistory['sampled'];
    $historySensorKeys = [];
    if (!$isOverview) {
        foreach ([$panelHistory['rows'], $vibrationHistory['rows']] as $historyRows) {
            foreach ($historyRows as $reading) {
                $id = (int)$reading['id_komponen'];
                foreach ($allLogColumns as $key) {
                    if (array_key_exists($key, $reading) && $reading[$key] !== null) {
                        $historySensorKeys[$id][$key] = true;
                    }
                }
            }
        }
    }
    $latestPanel = $ids
        ? rincianAmbilLogTerbaru($pdo, 'dpm_sensor_suhu_log', $panelColumns, $ids, $sqlEnd)
        : [];
    $latestVibration = $ids
        ? rincianAmbilLogTerbaru($pdo, 'dpm_sensor_getaran_log', $vibrationColumns, $ids, $sqlEnd, true)
        : [];
    $latestAlertRows = $ids ? rincianAmbilAlertTerbaru($pdo, $ids, $sqlEnd) : [];

    $definitions = [
        'suhu_panel' => ['Suhu Panel', '°C', 'ambang_suhu_panel', 'panel'],
        'kelembapan' => ['Kelembapan', '% RH', 'ambang_kelembapan', 'panel'],
        'suhu_motor' => ['Suhu Motor', '°C', 'ambang_suhu_motor', 'vibration'],
        'getaran_x' => ['Getaran Sumbu X (Velocity X)', 'mm/s', 'ambang_getaran_x', 'vibration'],
        'getaran_y' => ['Getaran Sumbu Y (Velocity Y)', 'mm/s', 'ambang_getaran_y', 'vibration'],
        'getaran_z' => ['Getaran Sumbu Z (Velocity Z)', 'mm/s', 'ambang_getaran_z', 'vibration'],
        'perpindahan_x' => ['Perpindahan Sumbu X (Displacement X)', 'µm', 'ambang_perpindahan_x', 'vibration'],
        'perpindahan_y' => ['Perpindahan Sumbu Y (Displacement Y)', 'µm', 'ambang_perpindahan_y', 'vibration'],
        'perpindahan_z' => ['Perpindahan Sumbu Z (Displacement Z)', 'µm', 'ambang_perpindahan_z', 'vibration'],
    ];
    $components = [];
    $componentIndex = [];
    $activeAlerts = [];
    $latestAlerts = [];
    $periodEndTimestamp = $periodEnd->getTimestamp();
    $thresholdsByComponent = [];
    foreach ($masterRows as $row) {
        $id = (int)$row['id_komponen'];
        foreach ($definitions as $key => $definition) {
            $prefix = $definition[2];
            $warningValue = $row[$prefix . '_warning'];
            $criticalValue = $row[$prefix . '_critical'];
            $thresholdsByComponent[$id][$key] = [
                $warningValue === null ? null : (float)$warningValue,
                $criticalValue === null ? null : (float)$criticalValue,
            ];
        }
    }
    $statusByComponent = $ids
        ? evaluasiPersistensiSensorBatch(
            $pdo,
            $ids,
            $thresholdsByComponent,
            $periodEnd->modify('-10 minutes')->format('Y-m-d H:i:s'),
            $sqlEnd
        )
        : [];
    $alerts = [];
    $alertSummary = ['total' => 0, 'critical' => 0, 'warning' => 0];
    if ($ids) {
        $activeHandlingSql = "LOWER(REPLACE(REPLACE(REPLACE(
            TRIM(COALESCE(NULLIF(TRIM(a.status_penanganan), ''), 'Belum Ditangani')),
            ' ', ''), '_', ''), '-', '')) IN ('belumditangani', 'sedangditangani')";
        if ($includeAlerts) {
            $alertSql = 'SELECT a.id_alert, a.id_komponen, a.indikator, a.status_terakhir,
                a.status_penanganan, a.waktu_mulai, a.waktu_update, a.waktu_selesai,
                i.nama_komponen, i.nama_mesin, TRIM(i.gedung) AS gedung
                FROM dpm_laporan_kejadian AS a
                JOIN dpm_informasi_komponen AS i ON i.id_komponen = a.id_komponen
                WHERE a.id_komponen IN (' . rincianPlaceholder($ids) . ')
                AND ((a.waktu_mulai >= ? AND a.waktu_mulai <= ?)
                    OR ' . $activeHandlingSql . ')
                ORDER BY CASE WHEN ' . $activeHandlingSql . ' THEN 0 ELSE 1 END,
                    a.waktu_mulai DESC, a.id_alert DESC';
            $alertStatement = $pdo->prepare($alertSql);
            $alertStatement->execute(array_merge($ids, [$sqlStart, $sqlEnd]));
            $alerts = $alertStatement->fetchAll();
            foreach ($alerts as &$alert) {
                $alert['gedung'] = rincianLabelGedung((string)$alert['gedung']);
                $alert['id_alert'] = (int)$alert['id_alert'];
                $alert['id_komponen'] = (int)$alert['id_komponen'];
                foreach (['waktu_mulai', 'waktu_update', 'waktu_selesai'] as $timestampColumn) {
                    $alert[$timestampColumn] = rincianWaktuDetik($alert[$timestampColumn] ?? null);
                }
            }
            unset($alert);
            $representativeAlerts = [];
            foreach ($alerts as $alert) {
                $handlingKey = strtolower(str_replace(
                    [' ', '_', '-'],
                    '',
                    trim((string)$alert['status_penanganan'])
                ));
                $isActive = in_array($handlingKey, ['belumditangani', 'sedangditangani'], true);
                $hourSlot = substr((string)$alert['waktu_mulai'], 0, 13);
                $groupKey = $alert['id_komponen'] . ':' . ($isActive ? 'active' : $hourSlot);
                $existing = $representativeAlerts[$groupKey] ?? null;
                if ($existing === null
                    || (strtolower((string)$alert['status_terakhir']) === 'critical'
                        && strtolower((string)$existing['status_terakhir']) !== 'critical')
                    || ($isActive && $existing !== null
                        && (strtolower((string)$alert['status_terakhir']) === strtolower((string)$existing['status_terakhir'])
                            && $alert['waktu_mulai'] > $existing['waktu_mulai']))
                ) {
                    $representativeAlerts[$groupKey] = $alert;
                }
            }
            $alerts = array_values($representativeAlerts);
            $alertSummary['total'] = count($alerts);
            foreach ($alerts as $alert) {
                if (strtolower((string)$alert['status_terakhir']) === 'critical') {
                    $alertSummary['critical']++;
                }
            }
            $alertSummary['warning'] = $alertSummary['total'] - $alertSummary['critical'];
        } else {
            $alertSummarySql = 'SELECT COUNT(*) AS total,
                COALESCE(SUM(representative.is_critical), 0) AS critical
                FROM (
                    SELECT a.id_komponen,
                        CASE WHEN ' . $activeHandlingSql . '
                            THEN \'ACTIVE\'
                            ELSE DATE_FORMAT(a.waktu_mulai, \'%Y-%m-%d %H\')
                        END AS interval_slot,
                        MAX(CASE WHEN LOWER(status_terakhir) = \'critical\' THEN 1 ELSE 0 END)
                            AS is_critical
                    FROM dpm_laporan_kejadian AS a
                    WHERE a.id_komponen IN (' . rincianPlaceholder($ids) . ')
                        AND ((a.waktu_mulai >= ? AND a.waktu_mulai <= ?)
                            OR ' . $activeHandlingSql . ')
                    GROUP BY a.id_komponen, interval_slot
                ) AS representative';
            $alertSummaryStatement = $pdo->prepare($alertSummarySql);
            $alertSummaryStatement->execute(array_merge($ids, [$sqlStart, $sqlEnd]));
            $alertCounts = $alertSummaryStatement->fetch() ?: [];
            $alertSummary['total'] = (int)($alertCounts['total'] ?? 0);
            $alertSummary['critical'] = (int)($alertCounts['critical'] ?? 0);
            $alertSummary['warning'] = max(0, $alertSummary['total'] - $alertSummary['critical']);
        }
    }
    unset(
        $pdo,
        $buildingStatement,
        $machineStatement,
        $componentStatement,
        $machineIpStatement,
        $masterStatement,
        $alertStatement,
        $alertSummaryStatement
    );

    foreach ($masterRows as $row) {
        $id = (int)$row['id_komponen'];
        $lastSeen = rincianWaktuDetik($row['last_seen'] === null ? null : (string)$row['last_seen']);
        $lastSeenTimestamp = $lastSeen === null ? false : strtotime($lastSeen);
        $lastSeenAge = $lastSeenTimestamp === false
            ? null
            : max(0, $now->getTimestamp() - $lastSeenTimestamp);
        $operationalStatus = strtoupper(trim((string)($row['status'] ?? '')));
        $systemStatus = $operationalStatus;
        $operationalDescription = (string)($row['deskripsi'] ?? '');
        $systemDescription = $operationalDescription;
        $haiwellOffline = $lastSeenAge === null || $lastSeenAge > 60;
        if ($haiwellOffline) {
            $systemStatus = 'HAIWELL_OFFLINE';
            $systemDescription = 'Koneksi Haiwell CBOX-10 terputus (Wi-Fi/LAN) atau perangkat mati > 1 menit.';
        }
        $lastPanel = $latestPanel[$id] ?? [];
        $lastVibration = $latestVibration[$id] ?? [];
        $panelCurrent = $lastPanel;
        $vibrationCurrent = $lastVibration;
        if (($panelCurrent['waktu_pengukuran'] ?? '') < $sqlStart) {
            $panelCurrent = [];
        }
        if (($vibrationCurrent['waktu_pengukuran'] ?? '') < $sqlStart) {
            $vibrationCurrent = [];
        }
        $current = [];
        $lastRecorded = [];
        foreach ($definitions as $key => $definition) {
            $source = $definition[3] === 'panel' ? $panelCurrent : $vibrationCurrent;
            $value = rincianNilai($source, $key);
            $current[$key] = $value;
            $lastSource = $definition[3] === 'panel' ? $lastPanel : $lastVibration;
            $lastValue = rincianNilai($lastSource, $key);
            if ($lastValue !== null) {
                $lastRecorded[$key] = [
                    'value' => $lastValue,
                    'waktu' => rincianWaktuDetik($lastSource['waktu_pengukuran']),
                ];
            }
        }

        $panelTime = $lastPanel['waktu_pengukuran'] ?? '';
        $vibrationTime = $lastVibration['waktu_pengukuran'] ?? '';
        $latestTime = max((string)$panelTime, (string)$vibrationTime);
        $latestTimestamp = $latestTime === '' ? false : strtotime($latestTime);
        $offlineSeconds = $latestTimestamp === false
            ? null
            : max(0, $periodEndTimestamp - $latestTimestamp);
        $offline = $offlineSeconds === null || $offlineSeconds > 600;

        $sensors = [];
        $thresholds = [];
        $sensorSeverity = 'normal';
        foreach ($definitions as $key => $definition) {
            [$label, $unit, $thresholdPrefix] = $definition;
            $warningValue = $row[$thresholdPrefix . '_warning'];
            $criticalValue = $row[$thresholdPrefix . '_critical'];
            $warning = $warningValue === null ? null : (float)$warningValue;
            $critical = $criticalValue === null ? null : (float)$criticalValue;
            $thresholds[$key] = [$warning, $critical];
            $hasHistory = isset($historySensorKeys[$id][$key]);
            $hasCurrentValue = $current[$key] !== null || isset($lastRecorded[$key]);
            $hasThreshold = $warning !== null || $critical !== null;
            if (!$isOverview
                && ($hasHistory || ($refreshOnly && $hasCurrentValue) || $hasThreshold)
            ) {
                $sensors[] = [
                    'key' => $key,
                    'label' => $label,
                    'unit' => $unit,
                    'warning' => $warning,
                    'critical' => $critical,
                ];
            }
        }
        $statusParameter = $statusByComponent[$id] ?? [];
        foreach ($definitions as $key => $_definition) {
            if ($offline) {
                continue;
            }
            $valueStatus = $statusParameter[$key]['status'] ?? 'normal';
            if ($valueStatus === 'critical' || ($valueStatus === 'warning' && $sensorSeverity !== 'critical')) {
                $sensorSeverity = $valueStatus;
            }
        }

        $alertRow = $latestAlertRows[$id] ?? null;
        $alert = null;
        if ($alertRow) {
            $handlingKey = strtolower(str_replace(
                [' ', '_', '-'],
                '',
                trim((string)$alertRow['status_penanganan'])
            ));
            $handling = [
                'belumditangani' => 'Belum Ditangani',
                'sedangditangani' => 'Sedang Ditangani',
                'telahditangani' => 'Telah Ditangani',
            ][$handlingKey] ?? 'Belum Ditangani';
            $alert = [
                'id_alert' => (int)$alertRow['id_alert'],
                'level' => strtolower((string)$alertRow['status_terakhir']),
                'handling' => $handling,
                'started_at' => rincianWaktuDetik($alertRow['waktu_mulai']),
            ];
            $latestAlerts[$id] = $alert;
            if ($handlingKey !== 'telahditangani') {
                $activeAlerts[$id] = $alert;
            }
        }

        $activeAlert = $activeAlerts[$id] ?? null;
        $status = $activeAlert
            ? (in_array($activeAlert['level'], ['warning', 'critical'], true)
                ? $activeAlert['level']
                : 'alert')
            : ($sensorSeverity !== 'normal' ? $sensorSeverity : ($offline ? 'mati' : 'normal'));
        if ($offline) {
            foreach ($current as $key => $value) {
                $current[$key] = null;
            }
        }

        $component = [
            'id_komponen' => $id,
            'ada_data_sensor' => true,
            'gedung' => $row['gedung'],
            'mesin' => $row['nama_mesin'],
            'nama' => $row['nama_komponen'],
            'ip_lan' => rincianAlamatIp($row['ip_lan'] ?? null) ?? $machineIpLan,
            'ip_wifi' => rincianAlamatIp($row['ip_wifi'] ?? null) ?? $machineIpWifi,
            'status' => $systemStatus,
            'status_operasional' => $operationalStatus,
            'deskripsi' => $systemDescription,
            'deskripsi_operasional' => $operationalDescription,
            'last_seen' => $lastSeen,
            'last_seen_age_seconds' => $lastSeenAge,
            'haiwell_offline' => $haiwellOffline,
            'status_kondisi' => $status,
            'level' => $activeAlert['level'] ?? ($sensorSeverity === 'normal' ? null : $sensorSeverity),
            'offline' => $offline,
            'nyala' => !$offline,
            'alert_active' => $activeAlert !== null,
            'status_penanganan' => $activeAlert['handling'] ?? null,
            'waktu_alert_mulai' => $activeAlert['started_at'] ?? null,
            'alert_terakhir' => $latestAlerts[$id] ?? null,
            'waktu_terbaru' => rincianWaktuDetik($latestTime !== '' ? $latestTime : null),
            'offline_seconds' => $offlineSeconds,
            'sensors' => $sensors,
            'current' => $current,
            'last_recorded' => $lastRecorded,
            'thresholds' => $thresholds,
            'status_parameter' => array_map(
                static fn(array $evaluation): string => $evaluation['status'],
                $statusParameter
            ),
            'evaluasi_parameter' => $statusParameter,
            'history' => [],
        ];
        $componentIndex[$id] = count($components);
        $components[] = $component;
    }

    $selectedMachineIds = [];
    foreach ($components as $component) {
        if ($machineFilter !== '' && $component['mesin'] === $machineFilter) {
            $selectedMachineIds[] = (int)$component['id_komponen'];
        }
    }
    if ($machineFilter !== '' && $selectedMachineIds) {
        $appendHistory = static function (array $rows) use (&$components, $componentIndex, $allLogColumns): void {
            foreach ($rows as $reading) {
                $id = (int)$reading['id_komponen'];
                if (!isset($componentIndex[$id])) {
                    continue;
                }
                foreach ($allLogColumns as $key) {
                    if (array_key_exists($key, $reading) && $reading[$key] !== null) {
                        $time = rincianWaktuDetik(rincianWaktuPembacaan($reading, $key));
                        if ($time === null) {
                            continue;
                        }
                        $isEnvelope = isset($reading['bucket_slot'])
                            && array_key_exists('avg_' . $key, $reading);
                        $statistics = $isEnvelope
                            ? ['avg', 'max', 'min']
                            : ['sample'];
                        foreach ($statistics as $statistic) {
                            $column = $isEnvelope ? $statistic . '_' . $key : $key;
                            if (!array_key_exists($column, $reading) || $reading[$column] === null) {
                                continue;
                            }
                            $components[$componentIndex[$id]]['history'][] = [
                                'waktu' => $time,
                                'bucket_slot' => $reading['bucket_slot'] ?? null,
                                'extremum' => $statistic,
                                'counts' => [
                                    $key => (int)($reading['count_' . $key] ?? 1)
                                ],
                                'values' => [$key => (float)$reading[$column]],
                            ];
                        }
                    }
                }
            }
        };
        $appendHistory($panelHistory['rows']);
        $appendHistory($vibrationHistory['rows']);
        foreach ($components as &$component) {
            $id = (int)$component['id_komponen'];
            foreach ([
                [$latestPanel[$id] ?? [], $panelColumns],
                [$latestVibration[$id] ?? [], $vibrationColumns],
            ] as [$latestReading, $columns]) {
                $time = (string)($latestReading['waktu_pengukuran'] ?? '');
                if ($time < $sqlStart || $time > $sqlEnd) {
                    continue;
                }
                $normalizedTime = rincianWaktuDetik($time);
                if ($normalizedTime === null) {
                    continue;
                }
                foreach ($columns as $column) {
                    if (!array_key_exists($column, $latestReading) || $latestReading[$column] === null) {
                        continue;
                    }
                    $value = (float)$latestReading[$column];
                    $alreadyIncluded = false;
                    foreach ($component['history'] as $historyPoint) {
                        if (($historyPoint['extremum'] ?? '') === 'sample'
                            && $historyPoint['waktu'] === $normalizedTime
                            && array_key_exists($column, $historyPoint['values'])
                            && $historyPoint['values'][$column] === $value
                        ) {
                            $alreadyIncluded = true;
                            break;
                        }
                    }
                    if (!$alreadyIncluded) {
                        $component['history'][] = [
                            'waktu' => $normalizedTime,
                            'bucket_slot' => null,
                            'extremum' => 'latest',
                            'values' => [$column => $value],
                        ];
                    }
                }
            }
            usort($component['history'], static function (array $left, array $right): int {
                return strcmp($left['waktu'], $right['waktu']);
            });
        }
        unset($component);
    }

    $machineRows = [];
    foreach ($components as $component) {
        $key = rincianKunciMesin($component['gedung'], (string)$component['mesin']);
        if (!isset($machineRows[$key])) {
            $machineRows[$key] = [
                'gedung' => $component['gedung'],
                'nama' => $component['mesin'],
                'komponen' => [],
                'component_trends' => [],
                'trends' => [
                    'suhu_panel' => [],
                    'suhu_motor' => [],
                    'getaran' => [],
                    'getaran_x' => [],
                    'getaran_y' => [],
                    'getaran_z' => [],
                    'perpindahan' => [],
                    'perpindahan_x' => [],
                    'perpindahan_y' => [],
                    'perpindahan_z' => [],
                    'kelembapan' => [],
                ],
                'period_peaks' => [],
                'nyala' => 0,
                'waktuAktif' => '-',
                's' => 'normal',
                'komponen_nyala' => 0,
                'komponen_alert_aktif' => 0,
                'alert_count' => 0,
            ];
        }
        $machineRows[$key]['komponen'][] = [
            'id_komponen' => $component['id_komponen'],
            'nama' => $component['nama'],
            'nyala' => $component['nyala'],
            'alert_active' => $component['alert_active'],
            'ada_data_sensor' => true,
        ];
        if ($component['nyala']) {
            $machineRows[$key]['komponen_nyala']++;
        }
        if ($component['alert_active']) {
            $machineRows[$key]['komponen_alert_aktif']++;
        }
        if ($component['alert_active'] || in_array($component['status_kondisi'], ['warning', 'critical', 'alert'], true)) {
            $machineRows[$key]['alert_count']++;
        }
        $severity = ['normal' => 0, 'mati' => 1, 'warning' => 2, 'critical' => 3, 'alert' => 3];
        if ($severity[$component['status_kondisi']] > $severity[$machineRows[$key]['s']]) {
            $machineRows[$key]['s'] = $component['status_kondisi'];
        }
    }

    if ($isOverview) {
    $bucketSeconds = $historyBucketSeconds;
    $trendBuckets = [];
    $componentTrendBuckets = [];
    $latestTrendPoints = [];
    $componentLatestTrendPoints = [];
    $addMetric = static function (
        array $component,
        string $metric,
        array $reading,
        string $column,
        ?float $warning,
        ?float $critical
    ) use (&$trendBuckets, &$componentTrendBuckets, $bucketSeconds): void {
        $value = rincianNilai($reading, $column);
        $average = rincianNilai($reading, 'avg_' . $column);
        $maximum = rincianNilai($reading, 'max_' . $column);
        $minimum = rincianNilai($reading, 'min_' . $column);
        if ($value === null) {
            return;
        }
        $average = $average ?? $value;
        $maximum = $maximum ?? $value;
        $minimum = $minimum ?? $value;
        $bucketSlot = isset($reading['bucket_slot']) ? (int)$reading['bucket_slot'] : null;
        $time = $bucketSlot === null
            ? rincianWaktuPembacaan($reading, $column)
            : (string)($reading['waktu_bucket'] ?? $reading['waktu_pengukuran']);
        $timestamp = strtotime($time);
        if ($timestamp === false) {
            return;
        }
        $bucketWidth = max(1, (int)($bucketSeconds ?? 1));
        $bucket = $bucketSlot === null
            ? (int)(floor($timestamp / $bucketWidth) * $bucketWidth)
            : $bucketSlot * $bucketWidth;
        $machineKey = rincianKunciMesin($component['gedung'], (string)$component['mesin']);
        $seriesKey = $machineKey . "\x1f" . (int)$component['id_komponen'];
        rincianTambahTren(
            $trendBuckets,
            $machineKey,
            $metric,
            $bucket,
            $time,
            $maximum,
            $component['nama'],
            rincianStatusNilai($maximum, $warning, $critical),
            $warning,
            $critical
        );
        rincianTambahEnvelope(
            $componentTrendBuckets,
            $seriesKey,
            $metric,
            $bucket,
            $time,
            $average,
            $maximum,
            $minimum,
            (int)($reading['count_' . $column] ?? 1),
            $component['nama'],
            $warning,
            $critical
        );
    };
    $recordLatestMetric = static function (
        array $component,
        string $metric,
        array $reading,
        string $column,
        ?float $warning,
        ?float $critical
    ) use (&$latestTrendPoints, &$componentLatestTrendPoints, $periodEndTimestamp, $sqlStart): void {
        $value = rincianNilai($reading, $column);
        $time = (string)($reading['waktu_pengukuran'] ?? '');
        $timestamp = $time === '' ? false : strtotime($time);
        if ($value === null || $timestamp === false || $time < $sqlStart
            || $timestamp > $periodEndTimestamp
        ) {
            return;
        }
        $machineKey = rincianKunciMesin($component['gedung'], (string)$component['mesin']);
        $seriesKey = $machineKey . "\x1f" . (int)$component['id_komponen'];
        $point = [
            '_timestamp' => $timestamp,
            'nilai' => $value,
            'avg' => $value,
            'max' => $value,
            'min' => $value,
            'count' => 1,
            'waktu' => rincianWaktuDetik($time),
            'waktu_bucket' => rincianWaktuDetik($time),
            'peak_component' => $component['nama'],
            'status' => rincianStatusNilai($value, $warning, $critical),
            'warning' => $warning,
            'critical' => $critical,
            'latest_observation' => true,
        ];
        $current = $latestTrendPoints[$machineKey][$metric] ?? null;
        if ($current === null || $current['_timestamp'] < $timestamp
            || ($current['_timestamp'] === $timestamp && $current['nilai'] < $value)
        ) {
            $latestTrendPoints[$machineKey][$metric] = $point;
        }
        $componentCurrent = $componentLatestTrendPoints[$seriesKey][$metric] ?? null;
        if ($componentCurrent === null || $componentCurrent['_timestamp'] < $timestamp
            || ($componentCurrent['_timestamp'] === $timestamp && $componentCurrent['nilai'] < $value)
        ) {
            $componentLatestTrendPoints[$seriesKey][$metric] = $point;
        }
    };

    foreach ($panelHistory['rows'] as $reading) {
        $id = (int)$reading['id_komponen'];
        if (!isset($componentIndex[$id])) {
            continue;
        }
        $component = $components[$componentIndex[$id]];
        [$warning, $critical] = rincianAmbang($component, 'suhu_panel');
        if ($reading['suhu_panel'] !== null) {
            $addMetric($component, 'suhu_panel', $reading, 'suhu_panel', $warning, $critical);
        }
        [$warning, $critical] = rincianAmbang($component, 'kelembapan');
        if ($reading['kelembapan'] !== null) {
            $addMetric($component, 'kelembapan', $reading, 'kelembapan', $warning, $critical);
        }
    }
    foreach ($vibrationHistory['rows'] as $reading) {
        $id = (int)$reading['id_komponen'];
        if (!isset($componentIndex[$id])) {
            continue;
        }
        $component = $components[$componentIndex[$id]];
        if ($reading['suhu_motor'] !== null) {
            [$warning, $critical] = rincianAmbang($component, 'suhu_motor');
            $addMetric($component, 'suhu_motor', $reading, 'suhu_motor', $warning, $critical);
        }
        $displacement = ['avg' => [], 'max' => [], 'min' => []];
        $displacementCount = 1;
        foreach (['x', 'y', 'z'] as $axis) {
            $vibrationKey = 'getaran_' . $axis;
            if ($reading[$vibrationKey] !== null) {
                [$warning, $critical] = rincianAmbang($component, $vibrationKey);
                $addMetric(
                    $component,
                    'getaran',
                    $reading,
                    $vibrationKey,
                    $warning,
                    $critical
                );
                $addMetric(
                    $component,
                    $vibrationKey,
                    $reading,
                    $vibrationKey,
                    $warning,
                    $critical
                );
            }
            $displacementKey = 'perpindahan_' . $axis;
            if ($reading[$displacementKey] !== null) {
                [$warning, $critical] = rincianAmbang($component, $displacementKey);
                $addMetric(
                    $component,
                    $displacementKey,
                    $reading,
                    $displacementKey,
                    $warning,
                    $critical
                );
                foreach (['avg', 'max', 'min'] as $statistic) {
                    $displacement[$statistic][] = (float)($reading[$statistic . '_' . $displacementKey]
                        ?? $reading[$displacementKey]);
                }
                $displacementCount = max(
                    $displacementCount,
                    (int)($reading['count_' . $displacementKey] ?? 1)
                );
            }
        }
        if ($displacement['avg']) {
            [$warning, $critical] = rincianAmbangResultan($component, 'perpindahan_');
            $resultantValues = [];
            foreach (['avg', 'max', 'min'] as $statistic) {
                $resultantValues[$statistic] = sqrt(array_sum(array_map(
                    static function (float $value): float {
                        return $value * $value;
                    },
                    $displacement[$statistic]
                )));
            }
            $resultantReading = [
                'perpindahan' => $resultantValues['avg'],
                'avg_perpindahan' => $resultantValues['avg'],
                'max_perpindahan' => $resultantValues['max'],
                'min_perpindahan' => $resultantValues['min'],
                'count_perpindahan' => $displacementCount,
                'waktu_perpindahan' => $reading['waktu_bucket'] ?? $reading['waktu_pengukuran'],
                'waktu_pengukuran' => $reading['waktu_pengukuran'],
            ];
            if (isset($reading['bucket_slot'])) {
                $resultantReading['bucket_slot'] = (int)$reading['bucket_slot'];
                $resultantReading['waktu_bucket'] = $reading['waktu_bucket'];
            }
            $addMetric(
                $component,
                'perpindahan',
                $resultantReading,
                'perpindahan',
                $warning,
                $critical
            );
        }
    }

    foreach ($components as $component) {
        $id = (int)$component['id_komponen'];
        foreach ([
            ['suhu_panel', 'suhu_panel'],
            ['kelembapan', 'kelembapan'],
        ] as [$column, $metric]) {
            $reading = $latestPanel[$id] ?? [];
            [$warning, $critical] = rincianAmbang($component, $column);
            $recordLatestMetric($component, $metric, $reading, $column, $warning, $critical);
        }
        $reading = $latestVibration[$id] ?? [];
        foreach ([
            'suhu_motor', 'getaran_x', 'getaran_y', 'getaran_z',
            'perpindahan_x', 'perpindahan_y', 'perpindahan_z',
        ] as $column) {
            [$warning, $critical] = rincianAmbang($component, $column);
            $metric = $column;
            $recordLatestMetric($component, $metric, $reading, $column, $warning, $critical);
            if (strpos($column, 'getaran_') === 0) {
                $recordLatestMetric($component, 'getaran', $reading, $column, $warning, $critical);
            }
        }
        $displacementValues = array_filter([
            rincianNilai($reading, 'perpindahan_x'),
            rincianNilai($reading, 'perpindahan_y'),
            rincianNilai($reading, 'perpindahan_z'),
        ], static fn(?float $value): bool => $value !== null);
        if ($displacementValues) {
            [$warning, $critical] = rincianAmbangResultan($component, 'perpindahan_');
            $latestTime = (string)($reading['waktu_pengukuran'] ?? '');
            $resultant = sqrt(array_sum(array_map(static function (float $value): float {
                return $value * $value;
            }, $displacementValues)));
            $latestValueRow = ['perpindahan' => $resultant, 'waktu_pengukuran' => $latestTime];
            $recordLatestMetric($component, 'perpindahan', $latestValueRow, 'perpindahan', $warning, $critical);
        }
    }

    unset($panelHistory, $vibrationHistory, $latestPanel, $latestVibration);

    $periodPeakMetrics = ['suhu_panel', 'suhu_motor', 'getaran', 'perpindahan', 'kelembapan'];
    $trendMetrics = [
        'suhu_panel', 'suhu_motor',
        'getaran', 'getaran_x', 'getaran_y', 'getaran_z',
        'perpindahan', 'perpindahan_x', 'perpindahan_y', 'perpindahan_z',
        'kelembapan',
    ];
    foreach ($machineRows as $machineKey => &$machineRow) {
        foreach ($trendMetrics as $metric) {
            $points = [];
            if (isset($trendBuckets[$machineKey][$metric])) {
                ksort($trendBuckets[$machineKey][$metric], SORT_NUMERIC);
                $points = array_values($trendBuckets[$machineKey][$metric]);
                unset($trendBuckets[$machineKey][$metric]);
            }
            $latestPoint = $latestTrendPoints[$machineKey][$metric] ?? null;
            unset($latestTrendPoints[$machineKey][$metric]);
            if ($latestPoint !== null) {
                unset($latestPoint['_timestamp']);
                $duplicate = false;
                foreach ($points as $point) {
                    if ($point['waktu'] === $latestPoint['waktu']
                        && $point['nilai'] === $latestPoint['nilai']
                    ) {
                        $duplicate = true;
                        break;
                    }
                }
                if (!$duplicate) {
                    $points[] = $latestPoint;
                }
            }
            usort($points, 'rincianBandingkanTren');
            $peak = null;
            foreach ($points as $point) {
                $machineRow['trends'][$metric][] = $point;
                if ($peak === null || $point['nilai'] > $peak['nilai']) {
                    $peak = [
                        'nilai' => $point['nilai'],
                        'peak_component' => $point['peak_component'],
                        'waktu' => $point['waktu'],
                    ];
                }
            }
            if (in_array($metric, $periodPeakMetrics, true) && $peak !== null) {
                $machineRow['period_peaks'][$metric] = $peak;
            }
        }
        foreach ($machineRow['komponen'] as $component) {
            $componentId = (int)$component['id_komponen'];
            $seriesKey = $machineKey . "\x1f" . $componentId;
            $series = [
                'id_komponen' => $componentId,
                'nama' => $component['nama'],
                'trends' => [],
            ];
            foreach ($trendMetrics as $metric) {
                $points = [];
                if (isset($componentTrendBuckets[$seriesKey][$metric])) {
                    ksort($componentTrendBuckets[$seriesKey][$metric], SORT_NUMERIC);
                    $points = array_values($componentTrendBuckets[$seriesKey][$metric]);
                    unset($componentTrendBuckets[$seriesKey][$metric]);
                }
                $latestPoint = $componentLatestTrendPoints[$seriesKey][$metric] ?? null;
                unset($componentLatestTrendPoints[$seriesKey][$metric]);
                if ($latestPoint !== null) {
                    unset($latestPoint['_timestamp']);
                    $duplicate = false;
                    foreach ($points as $point) {
                        if ($point['waktu'] === $latestPoint['waktu']
                            && $point['avg'] === $latestPoint['nilai']
                            && $point['max'] === $latestPoint['nilai']
                            && $point['min'] === $latestPoint['nilai']
                        ) {
                            $duplicate = true;
                            break;
                        }
                    }
                    if (!$duplicate) {
                        $points[] = $latestPoint;
                    }
                }
                usort($points, 'rincianBandingkanTren');
                if ($points) {
                    $series['trends'][$metric] = $points;
                }
            }
            if ($series['trends']) {
                $machineRow['component_trends'][] = $series;
            }
        }
    }
    unset($machineRow);
    unset($trendBuckets, $componentTrendBuckets, $latestTrendPoints, $componentLatestTrendPoints);
    }

    foreach ($machineRows as &$machineRow) {
        $componentCount = count($machineRow['komponen']);
        $machineRow['nyala'] = $machineRow['komponen_nyala'] > 0 ? 1 : 0;
        $machineRow['waktuAktif'] = $componentCount
            ? number_format($machineRow['komponen_nyala'] * 100 / $componentCount, 1, '.', '') . '%'
            : '-';
        if ($machineRow['s'] === 'alert') {
            $machineRow['s'] = 'critical';
        }
    }
    unset($machineRow);

    $haiwellIp = null;
    if ($machineFilter !== '') {
        foreach ($components as $component) {
            if ($component['ip_lan'] !== null) {
                $haiwellIp = $component['ip_lan'];
                break;
            }
            if ($haiwellIp === null && $component['ip_wifi'] !== null) {
                $haiwellIp = $component['ip_wifi'];
            }
        }
    }

    $responseComponents = $isOverview ? [] : $components;
    foreach ($machineRows as &$machineRow) {
        if ($isOverview) {
            $machineRow['komponen'] = array_map(static function (array $component): array {
                return [
                    'id_komponen' => $component['id_komponen'],
                    'nyala' => $component['nyala'],
                    'alert_active' => $component['alert_active'],
                    'ada_data_sensor' => $component['ada_data_sensor'],
                ];
            }, $machineRow['komponen']);
        } else {
            $machineRow['komponen'] = [];
        }
    }
    unset($machineRow);

    rincianBalas(200, [
        'ok' => true,
        'mode' => $isOverview ? 'overview' : 'detail',
        'filters' => [
            'gedung' => $buildingOptions,
            'gedung_terpilih' => $building,
            'mesin' => $machineOptions,
            'komponen' => $componentOptions,
        ],
        'machines' => array_values($machineRows),
        'components' => $responseComponents,
        'haiwell_ip' => $haiwellIp,
        'alerts' => $alerts,
        'alert_summary' => $alertSummary,
        'history_truncated' => false,
        'history_sampled' => $historySampled,
        'period' => [
            'from' => $sqlStart,
            'to' => $sqlEnd,
            'label' => $periodLabel,
            'rentang' => $range,
            'bucket_seconds' => $historyBucketSeconds ?? 0,
        ],
        'updated_at' => $now->format('Y-m-d H:i:s'),
    ]);
} catch (InvalidArgumentException $error) {
    rincianBalas(400, [
        'ok' => false,
        'status' => 'error',
        'error' => $error->getMessage(),
        'err' => $error->getMessage(),
        'message' => $error->getMessage(),
        'file' => basename($error->getFile()),
        'line' => $error->getLine(),
    ]);
} catch (Throwable $error) {
    error_log(
        'api/rincian_data.php: ' . $error->getMessage()
        . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')'
    );
    rincianBalas(500, [
        'ok' => false,
        'status' => 'error',
        'error' => $error->getMessage(),
        'err' => $error->getMessage(),
        'message' => $error->getMessage(),
        'file' => basename($error->getFile()),
        'line' => $error->getLine(),
    ]);
}
