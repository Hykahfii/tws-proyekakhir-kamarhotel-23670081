<?php
// =====================================================================
// server/index.php  --  Router Utama REST API Reservasi Hotel
// Mahasiswa : AL FATH MAULANA KAHFI (23670081)
// Aktif     : Tahap 1–3 (F1 Register, F2 Role/Users, F3 Login JWT,
//                        F4 CRUD /kamar & /reservasi, F5 Logging /logs)
// =====================================================================

require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/jwt.php';
require_once __DIR__ . '/fungsi.php';
require_once __DIR__ . '/routes/kamar.php';
require_once __DIR__ . '/routes/reservasi.php';
require_once __DIR__ . '/routes/logs.php';
require_once __DIR__ . '/routes/external.php';

set_cors();

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

batasi_request();

// Ambil path endpoint bersih (bekerja baik di MAMP subfolder maupun Docker root)
$request_path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$script_dir   = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($script_dir !== '' && $script_dir !== '/' && strpos($request_path, $script_dir) === 0) {
    $path = substr($request_path, strlen($script_dir));
} else {
    $path = $request_path;
}
$path = '/' . trim($path, '/');

// =====================================================================
// 0. HEALTH CHECK  (GET /)
// =====================================================================
if ($method === 'GET' && $path === '/') {
    kirim([
        'status'    => 'ok',
        'aplikasi'  => 'API Reservasi Hotel — Proyek Akhir TWS',
        'mahasiswa' => 'AL FATH MAULANA KAHFI (23670081)',
        'tahap'     => 'Tahap 1–4 (F1–F6 aktif + 2 API Pihak Ketiga)',
        'endpoint_aktif' => [
            'POST /auth/register',
            'POST /auth/login',
            'GET /auth/me',
            'GET /users (admin)',
            'PATCH /users/{id}/role (admin)',
            'GET/POST/PUT/DELETE /kamar',
            'GET/POST/PUT/PATCH/DELETE /reservasi',
            'GET /logs (admin)',
            'GET /kamar/{id}/kurs (ExchangeRate-API)',
            'GET /reservasi/cek-libur?tanggal=YYYY-MM-DD (Nager.Date)'
        ]
    ], 200);
}

// =====================================================================
// 1. F1 — PENDAFTARAN  (POST /auth/register)
// =====================================================================
if ($method === 'POST' && $path === '/auth/register') {
    $input    = baca_json();
    $nama     = trim((string) ($input['nama'] ?? ''));
    $username = trim((string) ($input['username'] ?? ''));
    $email    = trim((string) ($input['email'] ?? ''));
    $password = (string) ($input['password'] ?? '');

    $errors = [];
    if ($nama === '' || mb_strlen($nama) < 2) {
        $errors['nama'] = 'Nama wajib diisi (minimal 2 karakter).';
    }
    if ($username === '' || !preg_match('/^[a-zA-Z0-9]{4,30}$/', $username)) {
        $errors['username'] = 'Username wajib diisi, 4–30 karakter huruf/angka tanpa spasi.';
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Email wajib diisi dengan format yang valid.';
    }
    if ($password === '' || strlen($password) < 8) {
        $errors['password'] = 'Password wajib diisi (minimal 8 karakter).';
    }

    if (!empty($errors)) {
        kirim(['status' => 'error', 'pesan' => 'Validasi pendaftaran gagal.', 'errors' => $errors], 422);
    }

    $cek = $db->prepare("SELECT id, username, email FROM users WHERE username = ? OR email = ? LIMIT 1");
    $cek->execute([$username, $email]);
    $ada = $cek->fetch();
    if ($ada) {
        $pesan_duplikat = ($ada['username'] === $username)
            ? 'Username sudah digunakan.'
            : 'Email sudah terdaftar.';
        kirim(['status' => 'error', 'pesan' => $pesan_duplikat], 409);
    }

    $hash          = password_hash($password, PASSWORD_DEFAULT);
    $role_otomatis = 'tamu';

    $stmt = $db->prepare(
        "INSERT INTO users (nama, username, email, password_hash, role) VALUES (?, ?, ?, ?, ?)"
    );
    $stmt->execute([$nama, $username, $email, $hash, $role_otomatis]);
    $id_baru = (int) $db->lastInsertId();

    $username_log = $username;

    kirim([
        'status' => 'ok',
        'pesan'  => 'Pendaftaran berhasil.',
        'data'   => [
            'id'       => $id_baru,
            'nama'     => $nama,
            'username' => $username,
            'email'    => $email,
            'role'     => $role_otomatis
        ]
    ], 201);
}

// =====================================================================
// 2. F3 — LOGIN & TOKEN JWT  (POST /auth/login)
// =====================================================================
if ($method === 'POST' && $path === '/auth/login') {
    $input    = baca_json();
    $username = trim((string) ($input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');

    if ($username === '' || $password === '') {
        kirim(['status' => 'error', 'pesan' => 'Username dan password wajib diisi.'], 422);
    }

    $username_log = $username;
    batasi_login($username);

    $stmt = $db->prepare(
        "SELECT id, nama, username, email, password_hash, role FROM users WHERE username = ? LIMIT 1"
    );
    $stmt->execute([$username]);
    $user_db = $stmt->fetch();

    if (!$user_db || !password_verify($password, $user_db['password_hash'])) {
        kirim(['status' => 'error', 'pesan' => 'Username atau password salah.'], 401);
    }

    $token = buat_token([
        'sub'      => (int) $user_db['id'],
        'username' => $user_db['username'],
        'role'     => $user_db['role']
    ], $jwt_secret, $jwt_berlaku);

    kirim([
        'status'        => 'ok',
        'pesan'         => 'Login berhasil.',
        'token'         => $token,
        'tipe_token'    => 'Bearer',
        'berlaku_detik' => $jwt_berlaku,
        'pengguna'      => [
            'id'       => (int) $user_db['id'],
            'nama'     => $user_db['nama'],
            'username' => $user_db['username'],
            'email'    => $user_db['email'],
            'role'     => $user_db['role']
        ]
    ], 200);
}

// =====================================================================
// 3. F3 — PROFIL PENGGUNA AKTIF  (GET /auth/me)
// =====================================================================
if ($method === 'GET' && $path === '/auth/me') {
    $pengguna = wajib_login();

    $stmt = $db->prepare("SELECT id, nama, username, email, role, created_at FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$pengguna['sub']]);
    $profil = $stmt->fetch();

    if (!$profil) {
        kirim(['status' => 'error', 'pesan' => 'Pengguna tidak ditemukan.'], 404);
    }

    kirim([
        'status' => 'ok',
        'pesan'  => 'Profil pengguna aktif.',
        'data'   => [
            'id'         => (int) $profil['id'],
            'nama'       => $profil['nama'],
            'username'   => $profil['username'],
            'email'      => $profil['email'],
            'role'       => $profil['role'],
            'created_at' => $profil['created_at'],
            'token_exp'  => date('Y-m-d H:i:s', $pengguna['exp'])
        ]
    ], 200);
}

// =====================================================================
// 4. F2 — KELOLA USER (GET /users & PATCH /users/{id}/role — ADMIN)
// =====================================================================
if ($method === 'GET' && $path === '/users') {
    $pengguna = wajib_login();
    wajib_role($pengguna, ['admin']);

    $filter_role = trim((string) ($_GET['role'] ?? ''));
    if ($filter_role !== '') {
        if (!in_array($filter_role, ['admin', 'resepsionis', 'tamu'], true)) {
            kirim(['status' => 'error', 'pesan' => 'Filter role tidak valid. Gunakan: admin, resepsionis, atau tamu.'], 400);
        }
        $stmt = $db->prepare(
            "SELECT id, nama, username, email, role, created_at FROM users WHERE role = ? ORDER BY id ASC"
        );
        $stmt->execute([$filter_role]);
    } else {
        $stmt = $db->query("SELECT id, nama, username, email, role, created_at FROM users ORDER BY id ASC");
    }

    $daftar = $stmt->fetchAll();
    kirim(['status' => 'ok', 'pesan' => 'Daftar pengguna berhasil diambil.', 'total' => count($daftar), 'data' => $daftar], 200);
}

if ($method === 'PATCH' && preg_match('#^/users/(\d+)/role$#', $path, $cocok)) {
    $pengguna  = wajib_login();
    wajib_role($pengguna, ['admin']);

    $id_target = (int) $cocok[1];
    $input     = baca_json();
    $role_baru = trim((string) ($input['role'] ?? ''));

    if (!in_array($role_baru, ['admin', 'resepsionis', 'tamu'], true)) {
        kirim(['status' => 'error', 'pesan' => 'Role tidak valid. Pilihan: admin, resepsionis, tamu.'], 422);
    }
    if ($id_target === (int) $pengguna['sub'] && $role_baru !== 'admin') {
        kirim(['status' => 'error', 'pesan' => 'Admin tidak boleh menurunkan role akunnya sendiri.'], 400);
    }

    $cek = $db->prepare("SELECT id, nama, username, email, role FROM users WHERE id = ? LIMIT 1");
    $cek->execute([$id_target]);
    $target = $cek->fetch();
    if (!$target) {
        kirim(['status' => 'error', 'pesan' => 'Pengguna tidak ditemukan.'], 404);
    }

    $upd = $db->prepare("UPDATE users SET role = ? WHERE id = ?");
    $upd->execute([$role_baru, $id_target]);
    $target['role'] = $role_baru;

    kirim(['status' => 'ok', 'pesan' => 'Role pengguna berhasil diperbarui.', 'data' => $target], 200);
}

// =====================================================================
// 5. F4 & F5 — MODUL /kamar, /reservasi, DAN /logs
// =====================================================================
// F6: Cek route API pihak ketiga lebih dulu (/kamar/{id}/kurs & /reservasi/cek-libur)
tangani_external($method, $path);

if (strpos($path, '/kamar') === 0) {
    tangani_kamar($method, $path);
}

if (strpos($path, '/reservasi') === 0) {
    tangani_reservasi($method, $path);
}

if (strpos($path, '/logs') === 0) {
    tangani_logs($method, $path);
}

// =====================================================================
// ROUTE TIDAK DITEMUKAN
// =====================================================================
kirim(['status' => 'error', 'pesan' => "Endpoint $method $path tidak ditemukan."], 404);
