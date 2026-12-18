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

function validasiAmbangParameter($nilai, string $kode): array
{
    if ($nilai === null) {
        return [null, null];
    }
    if (!is_array($nilai) || count($nilai) !== 2) {
        throw new InvalidArgumentException('Setiap parameter harus memiliki batas Warning dan Critical');
    }

    $pasangan = array_values($nilai);
    if ($pasangan[0] === null && $pasangan[1] === null) {
        return [null, null];
    }
    if (!is_numeric($pasangan[0]) || !is_numeric($pasangan[1])
        || !is_finite((float)$pasangan[0]) || !is_finite((float)$pasangan[1])
    ) {
        throw new InvalidArgumentException('Batas Warning dan Critical harus diisi dengan angka');
    }

    $warning = (float)$pasangan[0];
    $critical = (float)$pasangan[1];
    if ($warning >= $critical) {
        throw new InvalidArgumentException('Batas Warning harus lebih kecil dari Critical');
    }
    if ($kode === 'kelembapan' && ($warning < 0 || $critical > 100)) {
        throw new InvalidArgumentException('Ambang kelembapan harus berada di antara 0 dan 100%');
    }

    return [$warning, $critical];
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        balas(405, ['ok' => false, 'err' => 'Metode tidak diizinkan']);
    }

    require_once __DIR__ . '/../config/database.php';
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input) || !isset($input['ambang']) || !is_array($input['ambang']) || count($input['ambang']) > 500) {
        balas(400, ['ok' => false, 'err' => 'Format konfigurasi ambang tidak valid']);
    }

    $kolomParameter = [
        'suhu_motor' => ['ambang_suhu_motor_warning', 'ambang_suhu_motor_critical'],
        'suhu_panel' => ['ambang_suhu_panel_warning', 'ambang_suhu_panel_critical'],
        'getaran_x' => ['ambang_getaran_x_warning', 'ambang_getaran_x_critical'],
        'getaran_y' => ['ambang_getaran_y_warning', 'ambang_getaran_y_critical'],
        'getaran_z' => ['ambang_getaran_z_warning', 'ambang_getaran_z_critical'],
        'perpindahan_x' => ['ambang_perpindahan_x_warning', 'ambang_perpindahan_x_critical'],
        'perpindahan_y' => ['ambang_perpindahan_y_warning', 'ambang_perpindahan_y_critical'],
        'perpindahan_z' => ['ambang_perpindahan_z_warning', 'ambang_perpindahan_z_critical'],
        'kelembapan' => ['ambang_kelembapan_warning', 'ambang_kelembapan_critical'],
    ];
    $konfigurasi = [];
    foreach ($input['ambang'] as $baris) {
        if (!is_array($baris)
            || !isset($baris['id_komponen'])
            || !is_numeric($baris['id_komponen'])
            || (int)$baris['id_komponen'] < 1
            || !isset($baris['parameters'])
            || !is_array($baris['parameters'])
        ) {
            balas(400, ['ok' => false, 'err' => 'ID komponen atau parameter tidak valid']);
        }

        $id = (int)$baris['id_komponen'];
        if (isset($konfigurasi[$id])) {
            balas(400, ['ok' => false, 'err' => 'ID komponen dikirim lebih dari sekali']);
        }

        $konfigurasi[$id] = [];
        foreach ($baris['parameters'] as $kode => $nilai) {
            if (!array_key_exists($kode, $kolomParameter)) {
                balas(400, ['ok' => false, 'err' => 'Kode parameter tidak dikenal']);
            }
            $konfigurasi[$id][$kode] = validasiAmbangParameter($nilai, $kode);
        }
    }

    $pdo = getDBConnection();
    $pdo->beginTransaction();
    $cek = $pdo->prepare('SELECT 1 FROM dpm_informasi_komponen WHERE id_komponen = ?');
    $cekThreshold = $pdo->prepare(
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
    $cekRiwayatSuhu = $pdo->prepare(
        'SELECT COUNT(suhu_panel) AS suhu_panel, COUNT(kelembapan) AS kelembapan
         FROM dpm_sensor_suhu_log WHERE id_komponen = ?'
    );
    $cekRiwayatGetaran = $pdo->prepare(
        'SELECT COUNT(suhu_motor) AS suhu_motor,
                COUNT(getaran_x) AS getaran_x, COUNT(getaran_y) AS getaran_y,
                COUNT(getaran_z) AS getaran_z,
                COUNT(perpindahan_x) AS perpindahan_x,
                COUNT(perpindahan_y) AS perpindahan_y,
                COUNT(perpindahan_z) AS perpindahan_z
         FROM dpm_sensor_getaran_log WHERE id_komponen = ?'
    );

    foreach ($konfigurasi as $id => $parameters) {
        $cek->execute([$id]);
        if (!$cek->fetchColumn()) {
            throw new RuntimeException('Komponen tidak ditemukan: ' . $id);
        }

        $cekThreshold->execute([$id]);
        $thresholds = $cekThreshold->fetch(PDO::FETCH_ASSOC) ?: [];
        $cekRiwayatSuhu->execute([$id]);
        $riwayatSuhu = $cekRiwayatSuhu->fetch(PDO::FETCH_ASSOC);
        $cekRiwayatGetaran->execute([$id]);
        $riwayatGetaran = $cekRiwayatGetaran->fetch(PDO::FETCH_ASSOC);

        $parameterYangDidukung = [];
        foreach ($kolomParameter as $kode => [$kolomWarning, $kolomCritical]) {
            $riwayat = in_array($kode, ['suhu_panel', 'kelembapan'], true)
                ? $riwayatSuhu
                : $riwayatGetaran;
            if ((int)($riwayat[$kode] ?? 0) > 0
                || ($thresholds[$kolomWarning] ?? null) !== null
                || ($thresholds[$kolomCritical] ?? null) !== null
            ) {
                $parameterYangDidukung[] = $kode;
            }
        }
        foreach (array_keys($parameters) as $kode) {
            if (!in_array($kode, $parameterYangDidukung, true)) {
                throw new InvalidArgumentException('Parameter sensor tidak terdeteksi untuk komponen ' . $id);
            }
        }

        if (!$parameters) {
            continue;
        }

        $kolom = ['id_komponen'];
        $nilai = [$id];
        $kolomUpdate = [];
        foreach ($parameters as $kode => $pasangan) {
            foreach ($kolomParameter[$kode] as $idx => $kolomAmbang) {
                $kolom[] = $kolomAmbang;
                $nilai[] = $pasangan[$idx];
                $kolomUpdate[] = "{$kolomAmbang} = VALUES({$kolomAmbang})";
            }
        }

        $daftarKolom = implode(', ', $kolom);
        $penanda = implode(', ', array_fill(0, count($kolom), '?'));
        $simpan = $pdo->prepare(
            "INSERT INTO dpm_konfigurasi_threshold ({$daftarKolom})
             VALUES ({$penanda})
             ON DUPLICATE KEY UPDATE " . implode(', ', $kolomUpdate)
        );
        $simpan->execute($nilai);
    }

    $pdo->commit();
    balas(200, ['ok' => true]);
} catch (InvalidArgumentException $e) {
    balas(400, ['ok' => false, 'err' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('api/update_ambang.php: ' . $e->getMessage());
    balas(500, ['ok' => false, 'err' => $e->getMessage()]);
}
