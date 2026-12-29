<?php
// =====================================================================
// server/koneksi.php  --  Konfigurasi .env + koneksi PDO ke MySQL/MariaDB
// =====================================================================

date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/env.php';

// Muat file .env dari root proyek (satu tingkat di atas folder server/)
muat_env(__DIR__ . '/../.env');

// Pengaturan database dari .env (atau environment variable Docker)
$host    = getenv('DB_HOST') ?: 'localhost';
$port    = getenv('DB_PORT') ?: '3306';
$nama_db = getenv('DB_NAME') ?: 'hotel_db';
$user    = getenv('DB_USER') ?: 'root';
$pass    = getenv('DB_PASS');
if ($pass === false) {
    $pass = 'root'; // default MAMP macOS jika .env belum dibuat
}

// Pengaturan keamanan JWT & Rate Limit
$jwt_secret  = getenv('JWT_SECRET') ?: '';
$jwt_berlaku = (int) (getenv('JWT_EXPIRE') ?: 3600);
if ($jwt_berlaku <= 0 || $jwt_berlaku > 3600) {
    $jwt_berlaku = 3600; // Ketentuan F3: maks 1 jam
}

$batas_login = (int) (getenv('LOGIN_RATE_LIMIT') ?: 5);
$batas_umum  = (int) (getenv('GENERAL_RATE_LIMIT') ?: 120);

// Pengaturan API Pihak Ketiga (F6 — timeout maksimal 5 detik)
$exchange_rate_url = getenv('EXCHANGE_RATE_URL') ?: 'https://open.er-api.com/v6/latest/IDR';
$nager_date_url    = getenv('NAGER_DATE_URL') ?: 'https://date.nager.at/api/v3/PublicHolidays';
$external_timeout  = (int) (getenv('EXTERNAL_API_TIMEOUT') ?: 5);
if ($external_timeout <= 0 || $external_timeout > 5) {
    $external_timeout = 5;
}

if ($jwt_secret === '') {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => 'error',
        'pesan'  => 'Konfigurasi JWT_SECRET belum diatur. Salin .env.example menjadi .env terlebih dahulu.'
    ], JSON_PRETTY_PRINT);
    exit;
}

try {
    $dsn = "mysql:host=$host;port=$port;dbname=$nama_db;charset=utf8mb4";
    $db  = new PDO($dsn, $user, $pass);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => 'error',
        'pesan'  => 'Tidak bisa terhubung ke database. Pastikan MAMP/MariaDB aktif dan .env sudah benar.'
    ], JSON_PRETTY_PRINT);
    exit;
}
