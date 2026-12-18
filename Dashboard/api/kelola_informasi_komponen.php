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

class KelolaNotFoundException extends RuntimeException
{
}

class KelolaConflictException extends RuntimeException
{
}

function balasKelola(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function teksWajib(array $input, string $key, string $label, int $maksimum = 100): string
{
    if (!isset($input[$key]) || !is_string($input[$key])) {
        throw new InvalidArgumentException($label . ' wajib diisi');
    }

    $nilai = trim($input[$key]);
    if ($nilai === '' || preg_match('//u', $nilai) !== 1) {
        throw new InvalidArgumentException($label . ' wajib diisi dengan teks yang valid');
    }
    preg_match_all('/./us', $nilai, $karakter);
    if (count($karakter[0]) > $maksimum) {
        throw new InvalidArgumentException($label . ' maksimal ' . $maksimum . ' karakter');
    }

    return $nilai;
}

function idKomponenWajib(array $input, string $key = 'component_id'): string
{
    if (!isset($input[$key]) || (!is_string($input[$key]) && !is_int($input[$key]))) {
        throw new InvalidArgumentException('ID komponen wajib diisi');
    }
    $id = filter_var((string)$input[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        throw new InvalidArgumentException('ID komponen harus berupa bilangan bulat positif');
    }

    return (string)$id;
}

function kunciGedung(string $nama): string
{
    $nilai = trim($nama);
    if ($nilai === '') {
        return 'n5';
    }
    if (preg_match('/^(?:gedung\\s*)?n?(\\d+)$/i', $nilai, $cocok)) {
        return 'n' . $cocok[1];
    }
    if (stripos($nilai, 'gedung') === 0) {
        $nilai = trim(substr($nilai, 6));
    }

    return function_exists('mb_strtolower') ? mb_strtolower($nilai, 'UTF-8') : strtolower($nilai);
}

function daftarNilaiGedung(PDO $pdo, string $nama): array
{
    $stmt = $pdo->query('SELECT DISTINCT COALESCE(TRIM(gedung), \'\') FROM dpm_informasi_komponen');
    $semuaGedung = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $target = kunciGedung($nama);
    $cocok = [];
    foreach ($semuaGedung as $gedung) {
        $nilai = (string)$gedung;
        if (kunciGedung($nilai) === $target) {
            $cocok[] = $nilai;
        }
    }
    $cocok = array_values(array_unique($cocok));
    if (!$cocok) {
        throw new KelolaNotFoundException('Gedung tidak ditemukan');
    }

    return $cocok;
}

function bagianIn(array $nilai): string
{
    return implode(', ', array_fill(0, count($nilai), '?'));
}

function adaMesin(PDO $pdo, array $gedung, string $namaMesin): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM dpm_informasi_komponen
         WHERE TRIM(gedung) IN (' . bagianIn($gedung) . ')
           AND LOWER(TRIM(nama_mesin)) = LOWER(?)
         LIMIT 1'
    );
    $stmt->execute(array_merge($gedung, [$namaMesin]));
    return (bool)$stmt->fetchColumn();
}

function adaKomponenDenganNama(
    PDO $pdo,
    array $gedung,
    string $namaMesin,
    string $namaKomponen,
    ?string $idDiabaikan = null
): bool {
    $sql = 'SELECT 1 FROM dpm_informasi_komponen
            WHERE TRIM(gedung) IN (' . bagianIn($gedung) . ')
              AND LOWER(TRIM(nama_mesin)) = LOWER(?)
              AND LOWER(TRIM(nama_komponen)) = LOWER(?)';
    $nilai = array_merge($gedung, [$namaMesin, $namaKomponen]);
    if ($idDiabaikan !== null) {
        $sql .= ' AND id_komponen <> ?';
        $nilai[] = $idDiabaikan;
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($nilai);
    return (bool)$stmt->fetchColumn();
}

function idKomponenSudahAda(PDO $pdo, string $id): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM dpm_informasi_komponen WHERE id_komponen = ? LIMIT 1');
    $stmt->execute([$id]);
    return (bool)$stmt->fetchColumn();
}

function idKomponenMesin(PDO $pdo, array $gedung, string $namaMesin): array
{
    $stmt = $pdo->prepare(
        'SELECT id_komponen FROM dpm_informasi_komponen
         WHERE TRIM(gedung) IN (' . bagianIn($gedung) . ')
           AND LOWER(TRIM(nama_mesin)) = LOWER(?)
         FOR UPDATE'
    );
    $stmt->execute(array_merge($gedung, [$namaMesin]));
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function pastikanBelumAdaRiwayat(PDO $pdo, array $ids): void
{
    $placeholder = bagianIn($ids);
    $cek = [
        'data sensor suhu' => 'SELECT 1 FROM dpm_sensor_suhu_log WHERE id_komponen IN (' . $placeholder . ') LIMIT 1',
        'data sensor getaran' => 'SELECT 1 FROM dpm_sensor_getaran_log WHERE id_komponen IN (' . $placeholder . ') LIMIT 1',
        'alert' => 'SELECT 1 FROM dpm_laporan_kejadian WHERE id_komponen IN (' . $placeholder . ') LIMIT 1',
    ];
    foreach ($cek as $jenis => $sql) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($ids);
        if ($stmt->fetchColumn()) {
            throw new KelolaConflictException(
                'Tidak dapat menghapus karena komponen memiliki ' . $jenis . '. Riwayat yang tersimpan perlu dipertahankan.'
            );
        }
    }
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        balasKelola(405, ['ok' => false, 'err' => 'Metode tidak diizinkan']);
    }
    $contentType = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    if (strpos($contentType, 'application/json') !== 0) {
        balasKelola(415, ['ok' => false, 'err' => 'Content-Type harus application/json']);
    }

    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 8192) {
        balasKelola(413, ['ok' => false, 'err' => 'Ukuran permintaan tidak valid']);
    }
    $input = json_decode($raw, true);
    if (!is_array($input) || json_last_error() !== JSON_ERROR_NONE) {
        balasKelola(400, ['ok' => false, 'err' => 'Format JSON tidak valid']);
    }

    $aksi = teksWajib($input, 'action', 'Aksi', 32);
    $namaGedung = teksWajib($input, 'building', 'Gedung', 150);
    require_once __DIR__ . '/../config/database.php';
    $pdo = getDBConnection();
    $gedung = daftarNilaiGedung($pdo, $namaGedung);
    $pdo->beginTransaction();

    if ($aksi === 'add-machine') {
        $namaMesin = teksWajib($input, 'machine_name', 'Nama mesin');
        $id = idKomponenWajib($input);
        $namaKomponen = teksWajib($input, 'component_name', 'Nama komponen');
        if (adaMesin($pdo, $gedung, $namaMesin)) {
            throw new KelolaConflictException('Nama mesin tersebut sudah digunakan di gedung ini');
        }
        if (idKomponenSudahAda($pdo, $id)) {
            throw new KelolaConflictException('ID komponen tersebut sudah digunakan');
        }
        $insert = $pdo->prepare(
            'INSERT INTO dpm_informasi_komponen (id_komponen, nama_komponen, gedung, nama_mesin)
             VALUES (?, ?, ?, ?)'
        );
        $insert->execute([$id, $namaKomponen, $gedung[0], $namaMesin]);
    } elseif ($aksi === 'add-component') {
        $namaMesin = teksWajib($input, 'machine_name', 'Nama mesin');
        $id = idKomponenWajib($input);
        $namaKomponen = teksWajib($input, 'component_name', 'Nama komponen');
        if (!adaMesin($pdo, $gedung, $namaMesin)) {
            throw new KelolaNotFoundException('Mesin tidak ditemukan di gedung tersebut');
        }
        if (idKomponenSudahAda($pdo, $id)) {
            throw new KelolaConflictException('ID komponen tersebut sudah digunakan');
        }
        if (adaKomponenDenganNama($pdo, $gedung, $namaMesin, $namaKomponen)) {
            throw new KelolaConflictException('Nama komponen tersebut sudah digunakan pada mesin ini');
        }
        $insert = $pdo->prepare(
            'INSERT INTO dpm_informasi_komponen (id_komponen, nama_komponen, gedung, nama_mesin)
             VALUES (?, ?, ?, ?)'
        );
        $insert->execute([$id, $namaKomponen, $gedung[0], $namaMesin]);
    } elseif ($aksi === 'rename-machine') {
        $namaMesinLama = teksWajib($input, 'machine_name', 'Nama mesin saat ini');
        $namaMesinBaru = teksWajib($input, 'new_name', 'Nama mesin baru');
        if (!adaMesin($pdo, $gedung, $namaMesinLama)) {
            throw new KelolaNotFoundException('Mesin tidak ditemukan di gedung tersebut');
        }
        $cekNama = $pdo->prepare(
            'SELECT 1 FROM dpm_informasi_komponen
             WHERE TRIM(gedung) IN (' . bagianIn($gedung) . ')
               AND LOWER(TRIM(nama_mesin)) = LOWER(?)
               AND LOWER(TRIM(nama_mesin)) <> LOWER(?)
             LIMIT 1'
        );
        $cekNama->execute(array_merge($gedung, [$namaMesinBaru, $namaMesinLama]));
        if ($cekNama->fetchColumn()) {
            throw new KelolaConflictException('Nama mesin tersebut sudah digunakan di gedung ini');
        }
        if ($namaMesinBaru === $namaMesinLama) {
            throw new InvalidArgumentException('Nama baru sama dengan nama saat ini');
        }
        $update = $pdo->prepare(
            'UPDATE dpm_informasi_komponen SET nama_mesin = ?
             WHERE TRIM(gedung) IN (' . bagianIn($gedung) . ')
               AND LOWER(TRIM(nama_mesin)) = LOWER(?)'
        );
        $update->execute(array_merge([$namaMesinBaru], $gedung, [$namaMesinLama]));
    } elseif ($aksi === 'rename-component') {
        $namaMesin = teksWajib($input, 'machine_name', 'Nama mesin');
        $id = idKomponenWajib($input, 'id_komponen');
        $namaKomponenBaru = teksWajib($input, 'new_name', 'Nama komponen baru');
        $cekKomponen = $pdo->prepare(
            'SELECT 1 FROM dpm_informasi_komponen
             WHERE id_komponen = ? AND TRIM(gedung) IN (' . bagianIn($gedung) . ')
               AND LOWER(TRIM(nama_mesin)) = LOWER(?)
             LIMIT 1'
        );
        $cekKomponen->execute(array_merge([$id], $gedung, [$namaMesin]));
        if (!$cekKomponen->fetchColumn()) {
            throw new KelolaNotFoundException('Komponen tidak ditemukan pada mesin tersebut');
        }
        if (adaKomponenDenganNama($pdo, $gedung, $namaMesin, $namaKomponenBaru, $id)) {
            throw new KelolaConflictException('Nama komponen tersebut sudah digunakan pada mesin ini');
        }
        $update = $pdo->prepare(
            'UPDATE dpm_informasi_komponen SET nama_komponen = ?
             WHERE id_komponen = ? AND TRIM(gedung) IN (' . bagianIn($gedung) . ')
               AND LOWER(TRIM(nama_mesin)) = LOWER(?)'
        );
        $update->execute(array_merge([$namaKomponenBaru, $id], $gedung, [$namaMesin]));
    } elseif ($aksi === 'delete-component') {
        $namaMesin = teksWajib($input, 'machine_name', 'Nama mesin');
        $id = idKomponenWajib($input, 'id_komponen');
        $komponenMesin = idKomponenMesin($pdo, $gedung, $namaMesin);
        if (!in_array($id, $komponenMesin, true)) {
            throw new KelolaNotFoundException('Komponen tidak ditemukan pada mesin tersebut');
        }
        pastikanBelumAdaRiwayat($pdo, [$id]);
        $hapusAmbang = $pdo->prepare('DELETE FROM dpm_konfigurasi_threshold WHERE id_komponen = ?');
        $hapusAmbang->execute([$id]);
        $hapus = $pdo->prepare(
            'DELETE FROM dpm_informasi_komponen WHERE id_komponen = ?
             AND TRIM(gedung) IN (' . bagianIn($gedung) . ')
             AND LOWER(TRIM(nama_mesin)) = LOWER(?)'
        );
        $hapus->execute(array_merge([$id], $gedung, [$namaMesin]));
        if ($hapus->rowCount() !== 1) {
            throw new KelolaNotFoundException('Komponen tidak ditemukan');
        }
    } elseif ($aksi === 'delete-machine') {
        $namaMesin = teksWajib($input, 'machine_name', 'Nama mesin');
        $ids = idKomponenMesin($pdo, $gedung, $namaMesin);
        if (!$ids) {
            throw new KelolaNotFoundException('Mesin tidak ditemukan di gedung tersebut');
        }
        pastikanBelumAdaRiwayat($pdo, $ids);
        $hapusAmbang = $pdo->prepare(
            'DELETE FROM dpm_konfigurasi_threshold WHERE id_komponen IN (' . bagianIn($ids) . ')'
        );
        $hapusAmbang->execute($ids);
        $hapus = $pdo->prepare(
            'DELETE FROM dpm_informasi_komponen
             WHERE id_komponen IN (' . bagianIn($ids) . ')
               AND TRIM(gedung) IN (' . bagianIn($gedung) . ')
               AND LOWER(TRIM(nama_mesin)) = LOWER(?)'
        );
        $hapus->execute(array_merge($ids, $gedung, [$namaMesin]));
        if ($hapus->rowCount() !== count($ids)) {
            throw new RuntimeException('Jumlah komponen yang dihapus tidak sesuai dengan data mesin');
        }
    } else {
        throw new InvalidArgumentException('Aksi pengelolaan tidak dikenal');
    }

    $pdo->commit();
    balasKelola(200, ['ok' => true]);
} catch (InvalidArgumentException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    balasKelola(400, ['ok' => false, 'err' => $e->getMessage()]);
} catch (KelolaNotFoundException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    balasKelola(404, ['ok' => false, 'err' => $e->getMessage()]);
} catch (KelolaConflictException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    balasKelola(409, ['ok' => false, 'err' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('api/kelola_informasi_komponen.php: ' . $e->getMessage());
    balasKelola(500, ['ok' => false, 'err' => 'Terjadi kesalahan saat menyimpan informasi komponen']);
}
