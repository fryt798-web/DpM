<?php
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/alert_data.php';
header('Content-Type: application/json; charset=utf-8');

function balasAlert(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

try {
    $pdo = getDBConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $idAlert = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
        if (!$idAlert || $idAlert < 1) {
            balasAlert(400, ['ok' => false, 'err' => 'ID alert tidak valid']);
        }

        $daftar = ambilAlert($pdo, $idAlert);
        if (!$daftar) {
            balasAlert(404, ['ok' => false, 'err' => 'Alert tidak ditemukan']);
        }
        $window = (string)($_GET['window'] ?? 'default');
        if (!in_array($window, ['default', '1h', '2h', 'event'], true)) {
            balasAlert(400, ['ok' => false, 'err' => 'Rentang grafik alert tidak valid']);
        }

        $riwayat = $pdo->prepare(
            'SELECT status_sebelum, status_sesudah,
                    DATE_FORMAT(waktu_perubahan, \'%d/%m/%Y %H:%i:%s\') AS waktu_perubahan
             FROM dpm_alert_riwayat_penanganan
             WHERE id_alert = ?
             ORDER BY waktu_perubahan DESC, id_riwayat DESC'
        );
        $riwayat->execute([$idAlert]);
        $alert = $daftar[0];
        balasAlert(200, [
            'ok' => true,
            'alert' => $alert,
            'riwayat' => $riwayat->fetchAll(),
            'tren_sensor' => ambilTrenAlert($pdo, $alert, $window),
        ]);
    }

    if ($method !== 'POST') {
        header('Allow: GET, POST');
        balasAlert(405, ['ok' => false, 'err' => 'Metode tidak diizinkan']);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    $idAlert = is_array($input) && isset($input['id_alert']) && is_numeric($input['id_alert'])
        ? (int)$input['id_alert']
        : 0;
    $statusBaru = is_array($input) ? ($input['status_penanganan'] ?? '') : '';
    $statusValid = ['Belum Ditangani', 'Sedang Ditangani', 'Telah Ditangani'];
    if ($idAlert < 1 || !in_array($statusBaru, $statusValid, true)) {
        balasAlert(400, ['ok' => false, 'err' => 'ID alert atau status penanganan tidak valid']);
    }

    $pdo->beginTransaction();
    $stmtStatus = $pdo->prepare(
        'SELECT status_penanganan
         FROM dpm_laporan_kejadian
         WHERE id_alert = ?
         FOR UPDATE'
    );
    $stmtStatus->execute([$idAlert]);
    $statusLama = $stmtStatus->fetchColumn();
    if ($statusLama === false) {
        $pdo->rollBack();
        balasAlert(404, ['ok' => false, 'err' => 'Alert tidak ditemukan']);
    }

    if ($statusLama !== $statusBaru) {
        $pdo->prepare(
            'UPDATE dpm_laporan_kejadian
             SET status_penanganan = ?, waktu_status_update = NOW()
             WHERE id_alert = ?'
        )->execute([$statusBaru, $idAlert]);
        $pdo->prepare(
            'INSERT INTO dpm_alert_riwayat_penanganan
                (id_alert, status_sebelum, status_sesudah, waktu_perubahan)
             VALUES (?, ?, ?, NOW())'
        )->execute([$idAlert, $statusLama, $statusBaru]);
    }

    $pdo->commit();
    $daftar = ambilAlert($pdo, $idAlert);
    balasAlert(200, ['ok' => true, 'alert' => $daftar[0]]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    balasAlert(500, ['ok' => false, 'err' => $e->getMessage()]);
}
