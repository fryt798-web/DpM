<?php

function evaluasiPersistensiSensor(
    PDO $pdo,
    int $idKomponen,
    array $thresholds,
    ?string $sampai = null,
    ?string $sejak = null,
    int $minimumSamples = 3
): array
{
    $minimumSamples = max(1, min(3, $minimumSamples));
    $parameter = [
        'suhu_panel' => ['dpm_sensor_suhu_log', 'suhu_panel', false],
        'kelembapan' => ['dpm_sensor_suhu_log', 'kelembapan', false],
        'suhu_motor' => ['dpm_sensor_getaran_log', 'suhu_motor', true],
        'getaran_x' => ['dpm_sensor_getaran_log', 'getaran_x', true],
        'getaran_y' => ['dpm_sensor_getaran_log', 'getaran_y', true],
        'getaran_z' => ['dpm_sensor_getaran_log', 'getaran_z', true],
        'perpindahan_x' => ['dpm_sensor_getaran_log', 'perpindahan_x', true],
        'perpindahan_y' => ['dpm_sensor_getaran_log', 'perpindahan_y', true],
        'perpindahan_z' => ['dpm_sensor_getaran_log', 'perpindahan_z', true],
    ];
    $hasil = [];
    $cabang = [];
    $parameterQuery = [];

    foreach ($parameter as $key => [$table, $column, $requiresValidMotor]) {
        $hasil[$key] = ['status' => 'normal', 'count' => 0, 'value' => null, 'time' => null];
        $threshold = $thresholds[$key] ?? [null, null];
        $warning = $threshold[0] ?? null;
        $critical = $threshold[1] ?? null;
        if ($warning === null && $critical === null) {
            continue;
        }

        $where = 'id_komponen = ? AND `' . $column . '` IS NOT NULL';
        if ($requiresValidMotor) {
            $where .= ' AND suhu_motor > 0';
        }
        if ($sejak !== null) {
            $where .= ' AND waktu_pengukuran >= ?';
        }
        if ($sampai !== null) {
            $where .= ' AND waktu_pengukuran <= ?';
        }
        $cabang[] = '(SELECT \'' . $key . '\' AS parameter, `' . $column . '` AS nilai,
                            waktu_pengukuran
                     FROM ' . $table . '
                     WHERE ' . $where . '
                     ORDER BY waktu_pengukuran DESC
                     LIMIT ' . $minimumSamples . ')';
        $parameterQuery[] = $idKomponen;
        if ($sejak !== null) {
            $parameterQuery[] = $sejak;
        }
        if ($sampai !== null) {
            $parameterQuery[] = $sampai;
        }
    }

    if (!$cabang) {
        return $hasil;
    }

    $stmt = $pdo->prepare(implode(' UNION ALL ', $cabang));
    $stmt->execute($parameterQuery);
    $pembacaan = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $pembacaan[$row['parameter']][] = [
            'value' => (float)$row['nilai'],
            'time' => (string)$row['waktu_pengukuran'],
        ];
    }

    foreach ($pembacaan as $key => $samples) {
        usort($samples, static fn(array $left, array $right): int => strcmp($right['time'], $left['time']));
        $hasil[$key]['count'] = count($samples);
        $hasil[$key]['value'] = $samples[0]['value'];
        $hasil[$key]['time'] = $samples[0]['time'];
        if (count($samples) < $minimumSamples) {
            continue;
        }

        $threshold = $thresholds[$key] ?? [null, null];
        $warning = $threshold[0] ?? null;
        $critical = $threshold[1] ?? null;
        $values = array_column($samples, 'value');
        if ($critical !== null && count(array_filter(
            $values,
            static fn(float $value): bool => $value >= (float)$critical
        )) === $minimumSamples) {
            $hasil[$key]['status'] = 'critical';
        } elseif ($warning !== null && count(array_filter(
            $values,
            static fn(float $value): bool => $value >= (float)$warning
        )) === $minimumSamples) {
            $hasil[$key]['status'] = 'warning';
        }
    }

    return $hasil;
}

function evaluasiPersistensiSensorBatch(
    PDO $pdo,
    array $idKomponen,
    array $thresholdsByComponent,
    string $sejak,
    string $sampai,
    int $minimumSamples = 3
): array {
    $minimumSamples = max(1, min(3, $minimumSamples));
    $parameter = [
        'suhu_panel' => ['dpm_sensor_suhu_log', 'suhu_panel', false],
        'kelembapan' => ['dpm_sensor_suhu_log', 'kelembapan', false],
        'suhu_motor' => ['dpm_sensor_getaran_log', 'suhu_motor', true],
        'getaran_x' => ['dpm_sensor_getaran_log', 'getaran_x', true],
        'getaran_y' => ['dpm_sensor_getaran_log', 'getaran_y', true],
        'getaran_z' => ['dpm_sensor_getaran_log', 'getaran_z', true],
        'perpindahan_x' => ['dpm_sensor_getaran_log', 'perpindahan_x', true],
        'perpindahan_y' => ['dpm_sensor_getaran_log', 'perpindahan_y', true],
        'perpindahan_z' => ['dpm_sensor_getaran_log', 'perpindahan_z', true],
    ];
    $hasil = [];
    foreach ($idKomponen as $id) {
        foreach ($parameter as $key => $_definition) {
            $hasil[$id][$key] = [
                'status' => 'normal',
                'count' => 0,
                'value' => null,
                'time' => null,
            ];
        }
    }

    foreach (array_chunk($idKomponen, 6) as $group) {
        $cabang = [];
        $parameterQuery = [];
        foreach ($group as $id) {
            foreach ($parameter as $key => [$table, $column, $requiresValidMotor]) {
                $threshold = $thresholdsByComponent[$id][$key] ?? [null, null];
                if ($threshold[0] === null && $threshold[1] === null) {
                    continue;
                }

                $cabang[] = '(SELECT id_komponen, \'' . $key . '\' AS parameter,
                        `' . $column . '` AS nilai, waktu_pengukuran
                    FROM ' . $table . '
                    WHERE id_komponen = ?
                        AND `' . $column . '` IS NOT NULL
                        AND waktu_pengukuran >= ? AND waktu_pengukuran <= ?'
                    . ($requiresValidMotor ? ' AND suhu_motor > 0' : '')
                    . ' ORDER BY waktu_pengukuran DESC LIMIT ' . $minimumSamples . ')';
                $parameterQuery[] = (int)$id;
                $parameterQuery[] = $sejak;
                $parameterQuery[] = $sampai;
            }
        }
        if (!$cabang) {
            continue;
        }

        $stmt = $pdo->prepare(implode(' UNION ALL ', $cabang));
        $stmt->execute($parameterQuery);
        $pembacaan = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int)$row['id_komponen'];
            $key = (string)$row['parameter'];
            $pembacaan[$id][$key][] = [
                'value' => (float)$row['nilai'],
                'time' => (string)$row['waktu_pengukuran'],
            ];
        }

        foreach ($pembacaan as $id => $byParameter) {
            foreach ($byParameter as $key => $samples) {
                usort(
                    $samples,
                    static fn(array $left, array $right): int => strcmp($right['time'], $left['time'])
                );
                $samples = array_slice($samples, 0, $minimumSamples);
                $result = &$hasil[$id][$key];
                $result['count'] = count($samples);
                $result['value'] = $samples[0]['value'];
                $result['time'] = $samples[0]['time'];
                if (count($samples) === $minimumSamples) {
                    [$warning, $critical] = $thresholdsByComponent[$id][$key] ?? [null, null];
                    $values = array_column($samples, 'value');
                    if ($critical !== null && count(array_filter(
                        $values,
                        static fn(float $value): bool => $value >= (float)$critical
                    )) === $minimumSamples) {
                        $result['status'] = 'critical';
                    } elseif ($warning !== null && count(array_filter(
                        $values,
                        static fn(float $value): bool => $value >= (float)$warning
                    )) === $minimumSamples) {
                        $result['status'] = 'warning';
                    }
                }
                unset($result);
            }
        }
    }

    return $hasil;
}
