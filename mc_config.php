<?php
// mc_config.php — koneksi database & pengaturan bersama (dipakai halaman + endpoint IoT)
// Kalau proyek sudah punya file koneksi sendiri, ganti isi db() dengan koneksi itu.

const DB_HOST = 'localhost';
const DB_NAME = 'agv';
const DB_USER = 'agvErik';
const DB_PASS = 'devAgv123';

const OFFLINE_SEC = 60;  // tidak ada data IoT lebih dari ini = mesin tampil Offline (abu-abu)
const API_KEY     = '';  // isi bila endpoint IoT mau dikunci; IoT kirim sebagai parameter "key"

function db(): PDO
{
    static $pdo = null;
    if (!$pdo) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    }
    return $pdo;
}