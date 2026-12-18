<?php
// Koneksi database untuk endpoint dashboard.

const DB_HOST = 'localhost';
const DB_NAME = 'agv';
const DB_USER = 'agvErik';
const DB_PASS = 'devAgv123';
const DB_CHARSET = 'utf8mb4';

// Batas toleransi (dalam detik) komponen dianggap "Menyala" jika ada data masuk
define('SENSOR_ONLINE_TIMEOUT', 60);

function getDBConnection(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            DB_HOST,
            DB_NAME,
            DB_CHARSET
        );
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_PERSISTENT         => true,
        ];
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    }
    return $pdo;
}