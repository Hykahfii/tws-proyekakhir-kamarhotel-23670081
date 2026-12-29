<?php
// =====================================================================
// server/fungsi.php  --  Helper JSON, Logging (durasi_ms), Auth, Role, Rate Limit
// =====================================================================

$mulai_request = microtime(true);
$username_log  = null;

// ---------------------------------------------------------------------
// set_cors() : Izinkan akses dari Client Web (browser)
// ---------------------------------------------------------------------
function set_cors()
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
}

// ---------------------------------------------------------------------
// catat_log() : Simpan setiap request ke tabel log_api (F5)
//   PENTING: Jangan pernah mencatat password atau token JWT ke log!
// ---------------------------------------------------------------------
function catat_log($status, $pesan = '', $tipe = 'api', $path_khusus = null)
{
    global $db, $username_log, $mulai_request;

    $waktu     = date('Y-m-d H:i:s');
    $method    = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path      = $path_khusus ?? ($_SERVER['REQUEST_URI'] ?? '/');
    $ip        = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $durasi_ms = (int) round((microtime(true) - $mulai_request) * 1000);

    try {
        $sql  = "INSERT INTO log_api (waktu, method, path, status, ip, username, durasi_ms, tipe, pesan)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $db->prepare($sql);
        $stmt->execute([
            $waktu,
            $method,
            substr($path, 0, 255),
            $status,
            $ip,
            $username_log,
            $durasi_ms,
            $tipe,
            substr($pesan, 0, 255)
        ]);
    } catch (PDOException $e) {
        // Jangan sampai gagal log menghentikan respons utama
    }
}

// ---------------------------------------------------------------------
// kirim() : Kirim jawaban JSON, catat log, lalu hentikan eksekusi
// ---------------------------------------------------------------------
function kirim($data, $status = 200)
{
    $pesan = isset($data['pesan']) ? $data['pesan'] : 'OK';
    catat_log($status, $pesan, 'api');

    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------------------------------------------------------------
// baca_json() : Membaca body JSON dari request POST/PUT/PATCH
// ---------------------------------------------------------------------
function baca_json()
{
    $mentah = file_get_contents('php://input');
    if (trim($mentah) === '') {
        return [];
    }
    $data = json_decode($mentah, true);
    if (!is_array($data)) {
        kirim(['status' => 'error', 'pesan' => 'Format body JSON tidak valid'], 400);
    }
    return $data;
}

// ---------------------------------------------------------------------
// ambil_token() : Membaca header Authorization: Bearer <token>
// ---------------------------------------------------------------------
function ambil_token()
{
    $header = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $header = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $header = $v;
                break;
            }
        }
    }

    if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $cocok)) {
        return $cocok[1];
    }
    return null;
}

// ---------------------------------------------------------------------
// wajib_login() : AUTENTIKASI (F3) -> Cek JWT, kalau tidak sah -> 401
// ---------------------------------------------------------------------
function wajib_login()
{
    global $jwt_secret, $username_log;

    $token   = ambil_token();
    $payload = $token ? cek_token($token, $jwt_secret) : null;

    if (!$payload) {
        header('WWW-Authenticate: Bearer');
        kirim(['status' => 'error', 'pesan' => 'Token tidak ada, rusak, atau sudah kedaluwarsa'], 401);
    }

    $username_log = $payload['username'] ?? null;
    return $payload;
}

// ---------------------------------------------------------------------
// wajib_role() : OTORISASI (F2) -> Cek apakah role pengguna diizinkan
//   Contoh pemakaian: wajib_role($pengguna, ['admin']);
//                     wajib_role($pengguna, ['admin', 'resepsionis']);
// ---------------------------------------------------------------------
function wajib_role($pengguna, $daftar_role)
{
    $role_sekarang = $pengguna['role'] ?? '';
    if (!in_array($role_sekarang, $daftar_role, true)) {
        kirim([
            'status' => 'error',
            'pesan'  => 'Akses ditolak: role Anda (' . $role_sekarang . ') tidak memiliki izin untuk aksi ini'
        ], 403);
    }
}

// ---------------------------------------------------------------------
// batasi_request() : Rate limiting umum per IP per menit
// ---------------------------------------------------------------------
function batasi_request()
{
    global $db, $batas_umum;

    $semenit_lalu = date('Y-m-d H:i:s', time() - 60);
    $ip           = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    $stmt = $db->prepare("SELECT COUNT(*) FROM log_api WHERE ip = ? AND waktu >= ?");
    $stmt->execute([$ip, $semenit_lalu]);
    $jumlah = (int) $stmt->fetchColumn();

    if ($jumlah >= $batas_umum) {
        header('Retry-After: 60');
        kirim(['status' => 'error', 'pesan' => 'Terlalu banyak request. Coba lagi 1 menit lagi.'], 429);
    }
}

// ---------------------------------------------------------------------
// batasi_login() : Rate limiting khusus login (F3)
//   Mencegah brute-force: maksimal $batas_login kali gagal (401) dalam 1 menit
// ---------------------------------------------------------------------
function batasi_login($username)
{
    global $db, $batas_login;

    $semenit_lalu = date('Y-m-d H:i:s', time() - 60);
    $ip           = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    $sql = "SELECT COUNT(*) FROM log_api
            WHERE path LIKE '%/auth/login%'
              AND status = 401
              AND waktu >= ?
              AND (ip = ? OR username = ?)";
    $stmt = $db->prepare($sql);
    $stmt->execute([$semenit_lalu, $ip, $username]);
    $gagal = (int) $stmt->fetchColumn();

    if ($gagal >= $batas_login) {
        header('Retry-After: 60');
        kirim([
            'status' => 'error',
            'pesan'  => 'Terlalu banyak percobaan login gagal. Coba lagi 1 menit lagi.'
        ], 429);
    }
}
