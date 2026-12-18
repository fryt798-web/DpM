<?php
// api_mesin_sensor.php — endpoint penerima data sensor XY-MD02, RS-WZ3, IP Perangkat, & Status Sistem Haiwell
//
// 1. Data suhu (form-urlencoded / JSON):
//    kode=5101&suhu_panel=29.5&kelembapan=64.2
//
// 2. Data getaran (form-urlencoded / JSON):
//    kode=5108&suhu_motor=34.1&getaran_x=2.1&getaran_y=2.5&getaran_z=0.2
//    &perpindahan_x=25.6&perpindahan_y=50.8&perpindahan_z=0
//
// 3. Data IP perangkat (dikirim saat startup / perubahan jaringan):
//    id_komponen=5101&ip_lan=192.168.1.50&ip_wifi=192.168.1.51
//
// 4. Data status sistem & diagnostik RS485 (JSON dari Data Group DPM_status):
//    {"tipe":"status_sistem","status_mesin":"ON","sensor_comm":{"5101":0,"5102":1,...}}

require __DIR__ . '/mc_config.php';
header('Content-Type: application/json; charset=utf-8');

// Jeda minimal antar-data log sensor per komponen (dalam detik)
const MIN_INTERVAL_DETIK = 2;

function out(int $code, array $d): void
{
    http_response_code($code);
    echo json_encode($d);
    exit;
}

$in  = $_REQUEST;
$raw = file_get_contents('php://input');
if ($raw !== '' && is_array($j = json_decode($raw, true))) {
    $in = $j + $in;
}

if (API_KEY !== '' && !hash_equals(API_KEY, (string)($in['key'] ?? ''))) {
    out(403, ['ok' => false, 'err' => 'key salah']);
}

/**
 * Memproses payload JSON dari Data Group DPM_status (Heartbeat & Status RS485 per komponen)
 */
function proses_status_sistem(PDO $pdo, array $in): array
{
    $statusMesin = strtoupper(trim((string)($in['status_mesin'] ?? 'OFF')));
    $sensorComm  = is_array($in['sensor_comm'] ?? null) ? $in['sensor_comm'] : [];

    if (empty($sensorComm)) {
        return ['ok' => false, 'err' => 'sensor_comm kosong'];
    }

    $stmtCek = $pdo->prepare(
        'SELECT status, deskripsi 
         FROM dpm_informasi_komponen 
         WHERE id_komponen = ?'
    );
    $stmtUpdFull = $pdo->prepare(
        'UPDATE dpm_informasi_komponen 
         SET status = ?, deskripsi = ?, last_seen = NOW() 
         WHERE id_komponen = ?'
    );
    $stmtUpdHeartbeat = $pdo->prepare(
        'UPDATE dpm_informasi_komponen 
         SET last_seen = NOW() 
         WHERE id_komponen = ?'
    );

    $updated = 0;
    foreach ($sensorComm as $idKomponen => $commState) {
        $idStr = trim((string)$idKomponen);
        if ($idStr === '') {
            continue;
        }

        // Prioritas status: Sensor Putus -> Mesin Error -> Mesin Standby (Idle/Off) -> Normal
        if ((int)$commState === 1) {
            $statusBaru    = 'SENSOR_OFFLINE';
            $deskripsiBaru = 'Sensor tidak merespons (RS485 timeout). Periksa kabel A/B atau suplai 24V DC.';
        } elseif ($statusMesin === 'ERROR') {
            $statusBaru    = 'MACHINE_ERROR';
            $deskripsiBaru = 'Mesin mengalami trip / alarm internal PLC (M5003 aktif).';
        } elseif ($statusMesin === 'IDLE' || $statusMesin === 'OFF') {
            $statusBaru    = 'STANDBY';
            $deskripsiBaru = 'Mesin dalam kondisi ' . $statusMesin . ' (tidak sedang berproduksi).';
        } else {
            $statusBaru    = 'NORMAL';
            $deskripsiBaru = 'Mesin beroperasi normal, komunikasi sensor stabil.';
        }

        $stmtCek->execute([$idStr]);
        $lama = $stmtCek->fetch(PDO::FETCH_ASSOC);
        if (!$lama) {
            continue;
        }

        // Jangan timpa SENSOR_ERROR jika sedang terdeteksi dari data sensor, kecuali sensor timeout / mesin mati
        if ($lama['status'] === 'SENSOR_ERROR' && $statusBaru === 'NORMAL') {
            $stmtUpdHeartbeat->execute([$idStr]);
        } elseif ($lama['status'] !== $statusBaru || $lama['deskripsi'] !== $deskripsiBaru) {
            $stmtUpdFull->execute([$statusBaru, $deskripsiBaru, $idStr]);
        } else {
            $stmtUpdHeartbeat->execute([$idStr]);
        }
        $updated++;
    }

    return [
        'ok'                  => true,
        'tipe'                => 'status_sistem',
        'status_mesin'        => $statusMesin,
        'komponen_diperbarui' => $updated,
    ];
}

// Tangani request khusus dari Data Group DPM_status
if (($in['tipe'] ?? '') === 'status_sistem') {
    try {
        $res = proses_status_sistem(db(), $in);
        out($res['ok'] ? 200 : 400, $res);
    } catch (Throwable $e) {
        out(500, ['ok' => false, 'err' => $e->getMessage()]);
    }
}

$items = (isset($in['data']) && is_array($in['data'])) ? $in['data'] : [$in];

function ekstrak_kelompok(array $input, array $fields): ?array
{
    $hasil     = [];
    $adaData   = false;
    $adaNonNol = false;

    foreach ($fields as $field) {
        if (isset($input[$field]) && $input[$field] !== '' && is_numeric($input[$field])) {
            $nilai         = (float)$input[$field];
            $hasil[$field] = $nilai;
            $adaData       = true;

            if ($nilai != 0.0) {
                $adaNonNol = true;
            }
        } else {
            $hasil[$field] = null;
        }
    }

    // Tolak jika tidak ada field yang valid ATAU semua nilai sensor bernilai 0
    if (!$adaData || !$adaNonNol) {
        return null;
    }

    return $hasil;
}

function ekstrak_ip(array $input): ?array
{
    $adaField = array_key_exists('ip_lan', $input) || array_key_exists('ip_wifi', $input);
    if (!$adaField) {
        return null;
    }

    $bersihkanIp = static function ($val): ?string {
        if (!is_string($val) && !is_numeric($val)) {
            return null;
        }
        $ip = trim((string)$val);
        if ($ip === '' || $ip === '0.0.0.0') {
            return null;
        }
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    };

    $ipLan  = $bersihkanIp($input['ip_lan'] ?? null);
    $ipWifi = $bersihkanIp($input['ip_wifi'] ?? null);

    // Abaikan jika kedua IP kosong / 0.0.0.0 / belum mendapat DHCP saat booting
    if ($ipLan === null && $ipWifi === null) {
        return null;
    }

    return [
        'ip_lan'  => $ipLan,
        'ip_wifi' => $ipWifi,
    ];
}

/**
 * Deteksi anomali nilai sensor (elemen ukur error / angka di luar batas datasheet)
 */
function cek_anomali_sensor(?array $suhu, ?array $getaran): bool
{
    if ($suhu !== null) {
        $t = $suhu['suhu_panel'];
        $h = $suhu['kelembapan'];
        if (($t !== null && ($t <= -40.0 || $t >= 120.0)) ||
            ($h !== null && ($h < 0.0 || $h > 100.0))) {
            return true;
        }
    }

    if ($getaran !== null) {
        $tm = $getaran['suhu_motor'];
        $vx = $getaran['getaran_x'];
        $vy = $getaran['getaran_y'];
        $vz = $getaran['getaran_z'];
        $dx = $getaran['perpindahan_x'];
        $dy = $getaran['perpindahan_y'];
        $dz = $getaran['perpindahan_z'];

        if (($tm !== null && ($tm <= -40.0 || $tm >= 150.0)) ||
            ($vx !== null && ($vx < 0.0 || $vx > 50.0)) ||
            ($vy !== null && ($vy < 0.0 || $vy > 50.0)) ||
            ($vz !== null && ($vz < 0.0 || $vz > 50.0)) ||
            ($dx !== null && ($dx < 0.0 || $dx > 5000.0)) ||
            ($dy !== null && ($dy < 0.0 || $dy > 5000.0)) ||
            ($dz !== null && ($dz < 0.0 || $dz > 5000.0))) {
            return true;
        }
    }

    return false;
}

function terlalu_cepat(PDO $pdo, string $tabel, string $idKomponen, int $minDetik): bool
{
    $stmt = $pdo->prepare(
        "SELECT TIMESTAMPDIFF(SECOND, waktu_pengukuran, NOW()) 
         FROM {$tabel} 
         WHERE id_komponen = ? 
         ORDER BY id DESC 
         LIMIT 1"
    );
    $stmt->execute([$idKomponen]);
    $selisih = $stmt->fetchColumn();

    if ($selisih === false || $selisih === null) {
        return false;
    }

    return ((int)$selisih < $minDetik);
}

function simpan_sensor(
    PDO $pdo,
    string $kode,
    ?array $suhu,
    ?array $getaran,
    ?array $ipInfo,
    bool $suhuMotorNol = false
): array
{
    $m = $pdo->prepare('SELECT id_komponen, ip_lan, ip_wifi, status FROM dpm_informasi_komponen WHERE id_komponen = ?');
    $m->execute([$kode]);
    $rowKomponen = $m->fetch(PDO::FETCH_ASSOC);

    if (!$rowKomponen) {
        return ['hasil' => 'kode tidak dikenal'];
    }

    $idKomponen = $rowKomponen['id_komponen'];
    $idStr      = (string)$idKomponen;
    $lockName   = 'sensor_lock_' . $idStr;

    // Kunci proses per id_komponen agar request di milidetik sama tidak balapan (race condition)
    $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 3)');
    $lockStmt->execute([$lockName]);
    $locked = (int)$lockStmt->fetchColumn();

    if ($locked !== 1) {
        return ['hasil' => 'ok', 'tabel' => ['info' => 'dilewati: antrean sibuk']];
    }

    $statusSuhu    = 'dilewati: tidak ada data suhu / bernilai 0 semua';
    $statusGetaran = $suhuMotorNol
        ? 'dilewati: data getaran tidak disimpan karena nilai suhu = 0'
        : 'dilewati: tidak ada data getaran / bernilai 0 semua';
    $statusIp      = 'dilewati: tidak ada data ip';

    try {
        $pdo->beginTransaction();

        // 1. Update IP Address di dpm_informasi_komponen (tanpa terhalang rate-limit 2 detik)
        if ($ipInfo !== null) {
            $ipLanBaru  = $ipInfo['ip_lan']  ?? $rowKomponen['ip_lan'];
            $ipWifiBaru = $ipInfo['ip_wifi'] ?? $rowKomponen['ip_wifi'];

            if ($ipLanBaru === $rowKomponen['ip_lan'] && $ipWifiBaru === $rowKomponen['ip_wifi']) {
                $statusIp = 'dilewati: ip tidak berubah';
            } else {
                $pdo->prepare(
                    'UPDATE dpm_informasi_komponen 
                     SET ip_lan = ?, ip_wifi = ? 
                     WHERE id_komponen = ?'
                )->execute([
                    $ipLanBaru,
                    $ipWifiBaru,
                    $idKomponen,
                ]);
                $statusIp = 'diperbarui';
            }
        }

        // 2. Cek apakah nilai sensor di luar batas wajar (SENSOR_ERROR) atau valid
        $sensorAnomali = cek_anomali_sensor($suhu, $getaran);
        if ($sensorAnomali) {
            $pdo->prepare(
                'UPDATE dpm_informasi_komponen 
                 SET status = ?, deskripsi = ?, last_seen = NOW() 
                 WHERE id_komponen = ?'
            )->execute([
                'SENSOR_ERROR',
                'Nilai sensor di luar batas wajar (elemen ukur error). Periksa fisik sensor.',
                $idKomponen,
            ]);
        } elseif ($suhu !== null || $getaran !== null) {
            // Pulihkan status jika sebelumnya SENSOR_ERROR / HAIWELL_OFFLINE saat data valid masuk
            if (in_array($rowKomponen['status'], ['SENSOR_ERROR', 'HAIWELL_OFFLINE', 'SENSOR_OFFLINE'], true)) {
                $pdo->prepare(
                    'UPDATE dpm_informasi_komponen 
                     SET status = ?, deskripsi = ?, last_seen = NOW() 
                     WHERE id_komponen = ?'
                )->execute([
                    'NORMAL',
                    'Mesin beroperasi normal, komunikasi sensor stabil.',
                    $idKomponen,
                ]);
            } else {
                $pdo->prepare(
                    'UPDATE dpm_informasi_komponen 
                     SET last_seen = NOW() 
                     WHERE id_komponen = ?'
                )->execute([$idKomponen]);
            }
        }

        // 3. Simpan Log Suhu (jika data valid & tidak anomali ekstrem)
        if ($suhu !== null && !$sensorAnomali) {
            if (terlalu_cepat($pdo, 'dpm_sensor_suhu_log', $idStr, MIN_INTERVAL_DETIK)) {
                $statusSuhu = 'dilewati: duplikat dalam ' . MIN_INTERVAL_DETIK . ' detik';
            } else {
                $pdo->prepare(
                    'INSERT INTO dpm_sensor_suhu_log (
                        id_komponen, suhu_panel, kelembapan, waktu_pengukuran, created_at
                     ) VALUES (?, ?, ?, NOW(), NOW())'
                )->execute([
                    $idKomponen,
                    $suhu['suhu_panel'],
                    $suhu['kelembapan'],
                ]);
                $statusSuhu = 'tersimpan';
            }
        } elseif ($sensorAnomali && $suhu !== null) {
            $statusSuhu = 'ditolak: nilai sensor anomali (SENSOR_ERROR)';
        }

        // 4. Simpan Log Getaran (jika data valid & tidak anomali ekstrem)
        if ($getaran !== null && $getaran['suhu_motor'] !== null
            && (float)$getaran['suhu_motor'] === 0.0
        ) {
            $statusGetaran = 'dilewati: data getaran tidak disimpan karena nilai suhu = 0';
        } elseif ($getaran !== null && !$sensorAnomali) {
            if (terlalu_cepat($pdo, 'dpm_sensor_getaran_log', $idStr, MIN_INTERVAL_DETIK)) {
                $statusGetaran = 'dilewati: duplikat dalam ' . MIN_INTERVAL_DETIK . ' detik';
            } else {
                $pdo->prepare(
                    'INSERT INTO dpm_sensor_getaran_log (
                        id_komponen, suhu_motor,
                        getaran_x, getaran_y, getaran_z,
                        perpindahan_x, perpindahan_y, perpindahan_z,
                        waktu_pengukuran, created_at
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
                )->execute([
                    $idKomponen,
                    $getaran['suhu_motor'],
                    $getaran['getaran_x'],
                    $getaran['getaran_y'],
                    $getaran['getaran_z'],
                    $getaran['perpindahan_x'],
                    $getaran['perpindahan_y'],
                    $getaran['perpindahan_z'],
                ]);
                $statusGetaran = 'tersimpan';
            }
        } elseif ($sensorAnomali && $getaran !== null) {
            $statusGetaran = 'ditolak: nilai sensor anomali (SENSOR_ERROR)';
        }

        $pdo->commit();

        return [
            'hasil' => 'ok',
            'tabel' => [
                'ip'      => $statusIp,
                'suhu'    => $statusSuhu,
                'getaran' => $statusGetaran,
            ],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['hasil' => 'gagal simpan: ' . $e->getMessage()];
    } finally {
        $unlockStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $unlockStmt->execute([$lockName]);
    }
}

try {
    $pdo   = db();
    $hasil = [];
    $semua = true;

    foreach ($items as $x) {
        $kodeInput = is_array($x) ? ($x['kode'] ?? $x['id_komponen'] ?? '') : '';

        if ($kodeInput === '') {
            $hasil[] = ['kode' => null, 'hasil' => 'kode kosong'];
            $semua   = false;
            continue;
        }

        if (!isset($x['suhu_motor']) && isset($x['suhu_mesin'])) {
            $x['suhu_motor'] = $x['suhu_mesin'];
        }
        $suhuMotorNol = isset($x['suhu_motor'])
            && is_numeric($x['suhu_motor'])
            && (float)$x['suhu_motor'] === 0.0;

        $suhu = ekstrak_kelompok($x, ['suhu_panel', 'kelembapan']);
        $getaran = ekstrak_kelompok($x, [
            'suhu_motor',
            'getaran_x',
            'getaran_y',
            'getaran_z',
            'perpindahan_x',
            'perpindahan_y',
            'perpindahan_z',
        ]);
        $ipInfo = ekstrak_ip($x);

        if ($suhu === null && $getaran === null && $ipInfo === null) {
            $hasil[] = [
                'kode'  => (string)$kodeInput,
                'hasil' => $suhuMotorNol
                    ? 'dilewati: data getaran tidak disimpan karena nilai suhu = 0'
                    : 'diabaikan: data sensor/ip kosong atau tidak valid',
            ];
            continue;
        }

        $r = simpan_sensor($pdo, (string)$kodeInput, $suhu, $getaran, $ipInfo, $suhuMotorNol);
        $hasil[] = ['kode' => (string)$kodeInput] + $r;
        if ($r['hasil'] !== 'ok') {
            $semua = false;
        }
    }

    out($semua ? 200 : 400, ['ok' => $semua, 'hasil' => $hasil]);
} catch (Throwable $e) {
    out(500, ['ok' => false, 'err' => $e->getMessage()]);
}