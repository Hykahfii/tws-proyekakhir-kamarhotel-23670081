<?php
// =====================================================================
// server/routes/reservasi.php  --  F4 Resource Kedua: /reservasi
// Berelasi ke tabel users (user_id) dan kamar (kamar_id)
// Kepemilikan Data (F2):
//   - admin & resepsionis : bisa melihat & mengelola semua reservasi
//   - tamu                : hanya bisa melihat, mengubah, atau menghapus
//                           reservasi miliknya sendiri (milik orang lain -> 403)
// =====================================================================

function tangani_reservasi($method, $path)
{
    global $db;

    // -----------------------------------------------------------------
    // GET /reservasi  (?page=, ?limit=, ?q=, ?status=, ?sort=)
    // -----------------------------------------------------------------
    if ($method === 'GET' && $path === '/reservasi') {
        $pengguna = wajib_login();

        $page   = max(1, (int) ($_GET['page'] ?? 1));
        $limit  = max(1, min(50, (int) ($_GET['limit'] ?? 10)));
        $offset = ($page - 1) * $limit;
        $q      = trim($_GET['q'] ?? '');
        $status = trim($_GET['status'] ?? '');
        $sort   = trim($_GET['sort'] ?? '-id');

        $arah = 'ASC';
        if (strpos($sort, '-') === 0) {
            $arah = 'DESC';
            $sort = substr($sort, 1);
        } elseif (strtolower($_GET['order'] ?? '') === 'desc') {
            $arah = 'DESC';
        }

        $kolom_map = [
            'id'               => 'r.id',
            'tanggal_checkin'  => 'r.tanggal_checkin',
            'tanggal_checkout' => 'r.tanggal_checkout',
            'total_harga'      => 'r.total_harga',
            'status'           => 'r.status',
            'created_at'       => 'r.created_at'
        ];
        $kolom_sql = $kolom_map[$sort] ?? 'r.id';

        $where  = [];
        $params = [];

        // Kepemilikan data: tamu hanya melihat reservasi miliknya sendiri
        if ($pengguna['role'] === 'tamu') {
            $where[]  = "r.user_id = ?";
            $params[] = (int) $pengguna['sub'];
        }

        if ($q !== '') {
            $where[]  = "(k.no_kamar LIKE ? OR k.tipe LIKE ? OR u.nama LIKE ? OR r.catatan LIKE ?)";
            $like     = "%$q%";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if ($status !== '') {
            $status_valid = ['pending', 'confirmed', 'checkin', 'checkout', 'batal'];
            if (!in_array($status, $status_valid, true)) {
                kirim(['status' => 'error', 'pesan' => 'Filter status reservasi tidak valid.'], 400);
            }
            $where[]  = "r.status = ?";
            $params[] = $status;
        }

        $sql_where = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

        $sql_count = "SELECT COUNT(*)
                      FROM reservasi r
                      JOIN users u ON u.id = r.user_id
                      JOIN kamar k ON k.id = r.kamar_id
                      $sql_where";
        $stmt_total = $db->prepare($sql_count);
        $stmt_total->execute($params);
        $total = (int) $stmt_total->fetchColumn();

        $sql = "SELECT r.id, r.user_id, u.nama AS nama_tamu, u.username,
                       r.kamar_id, k.no_kamar, k.tipe AS tipe_kamar, k.harga_per_malam,
                       r.tanggal_checkin, r.tanggal_checkout, r.total_harga,
                       r.status, r.catatan, r.created_at
                FROM reservasi r
                JOIN users u ON u.id = r.user_id
                JOIN kamar k ON k.id = r.kamar_id
                $sql_where
                ORDER BY $kolom_sql $arah
                LIMIT $limit OFFSET $offset";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $daftar = $stmt->fetchAll();

        kirim([
            'status' => 'ok',
            'pesan'  => 'Daftar reservasi berhasil diambil.',
            'meta'   => [
                'page'        => $page,
                'limit'       => $limit,
                'total'       => $total,
                'total_pages' => (int) ceil($total / $limit),
                'scope'       => ($pengguna['role'] === 'tamu') ? 'milik_sendiri' : 'semua'
            ],
            'data'   => $daftar
        ], 200);
    }

    // -----------------------------------------------------------------
    // GET /reservasi/{id}
    // -----------------------------------------------------------------
    if ($method === 'GET' && preg_match('#^/reservasi/(\d+)$#', $path, $cocok)) {
        $pengguna = wajib_login();
        $id       = (int) $cocok[1];

        $row = ambil_reservasi_detail($id);
        if (!$row) {
            kirim(['status' => 'error', 'pesan' => 'Reservasi tidak ditemukan.'], 404);
        }

        // Cek kepemilikan data untuk role tamu
        if ($pengguna['role'] === 'tamu' && (int) $row['user_id'] !== (int) $pengguna['sub']) {
            kirim(['status' => 'error', 'pesan' => 'Akses ditolak: Anda hanya boleh melihat reservasi milik Anda sendiri.'], 403);
        }

        kirim(['status' => 'ok', 'pesan' => 'Detail reservasi berhasil diambil.', 'data' => $row], 200);
    }

    // -----------------------------------------------------------------
    // POST /reservasi  (semua role login; tamu otomatis atas nama sendiri)
    // -----------------------------------------------------------------
    if ($method === 'POST' && $path === '/reservasi') {
        $pengguna = wajib_login();
        $input    = baca_json();

        $kamar_id = (int) ($input['kamar_id'] ?? 0);
        $checkin  = trim((string) ($input['tanggal_checkin'] ?? ''));
        $checkout = trim((string) ($input['tanggal_checkout'] ?? ''));
        $catatan  = isset($input['catatan']) ? trim((string) $input['catatan']) : null;

        // Tamu selalu membuat reservasi atas namanya sendiri
        if ($pengguna['role'] === 'tamu') {
            $user_id = (int) $pengguna['sub'];
        } else {
            $user_id = isset($input['user_id']) ? (int) $input['user_id'] : (int) $pengguna['sub'];
        }

        $errors = validasi_tanggal_reservasi($kamar_id, $checkin, $checkout);
        if (!empty($errors)) {
            kirim(['status' => 'error', 'pesan' => 'Validasi reservasi gagal.', 'errors' => $errors], 422);
        }

        // Pastikan user target ada (khusus jika admin/resepsionis mengisi user_id lain)
        $cek_user = $db->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
        $cek_user->execute([$user_id]);
        if (!$cek_user->fetch()) {
            kirim(['status' => 'error', 'pesan' => 'Pengguna (user_id) tidak ditemukan.'], 404);
        }

        // Pastikan kamar ada & tidak sedang perawatan
        $cek_kamar = $db->prepare("SELECT id, no_kamar, harga_per_malam, status FROM kamar WHERE id = ? LIMIT 1");
        $cek_kamar->execute([$kamar_id]);
        $kamar = $cek_kamar->fetch();
        if (!$kamar) {
            kirim(['status' => 'error', 'pesan' => 'Kamar tidak ditemukan.'], 404);
        }
        if ($kamar['status'] === 'perawatan') {
            kirim(['status' => 'error', 'pesan' => 'Kamar sedang dalam perawatan dan tidak dapat dipesan.'], 409);
        }

        // Cek bentrok jadwal reservasi pada kamar yang sama
        if (ada_bentrok_reservasi($kamar_id, $checkin, $checkout, null)) {
            kirim(['status' => 'error', 'pesan' => 'Kamar sudah dipesan pada rentang tanggal tersebut.'], 409);
        }

        $malam       = hitung_malam($checkin, $checkout);
        $total_harga = $malam * (int) $kamar['harga_per_malam'];

        $stmt = $db->prepare(
            "INSERT INTO reservasi (user_id, kamar_id, tanggal_checkin, tanggal_checkout, total_harga, status, catatan)
             VALUES (?, ?, ?, ?, ?, 'pending', ?)"
        );
        $stmt->execute([$user_id, $kamar_id, $checkin, $checkout, $total_harga, $catatan]);
        $id_baru = (int) $db->lastInsertId();

        $detail = ambil_reservasi_detail($id_baru);
        kirim([
            'status'       => 'ok',
            'pesan'        => 'Reservasi berhasil dibuat.',
            'jumlah_malam' => $malam,
            'data'         => $detail
        ], 201);
    }

    // -----------------------------------------------------------------
    // PUT / PATCH /reservasi/{id}
    // -----------------------------------------------------------------
    if (($method === 'PUT' || $method === 'PATCH') && preg_match('#^/reservasi/(\d+)$#', $path, $cocok)) {
        $pengguna = wajib_login();
        $id       = (int) $cocok[1];

        $lama = ambil_reservasi_detail($id);
        if (!$lama) {
            kirim(['status' => 'error', 'pesan' => 'Reservasi tidak ditemukan.'], 404);
        }

        // Kepemilikan data untuk role tamu
        if ($pengguna['role'] === 'tamu' && (int) $lama['user_id'] !== (int) $pengguna['sub']) {
            kirim(['status' => 'error', 'pesan' => 'Akses ditolak: Anda hanya boleh mengubah reservasi milik Anda sendiri.'], 403);
        }

        $input       = baca_json();
        $checkin     = trim((string) ($input['tanggal_checkin'] ?? $lama['tanggal_checkin']));
        $checkout    = trim((string) ($input['tanggal_checkout'] ?? $lama['tanggal_checkout']));
        $catatan     = array_key_exists('catatan', $input) ? trim((string) $input['catatan']) : $lama['catatan'];
        $status_baru = trim((string) ($input['status'] ?? $lama['status']));

        $status_valid = ['pending', 'confirmed', 'checkin', 'checkout', 'batal'];
        if (!in_array($status_baru, $status_valid, true)) {
            kirim(['status' => 'error', 'pesan' => 'Status reservasi tidak valid (pending/confirmed/checkin/checkout/batal).'], 422);
        }

        // Tamu tidak boleh mengonfirmasi / check-in / check-out sendiri
        if ($pengguna['role'] === 'tamu' && $status_baru !== $lama['status'] && $status_baru !== 'batal') {
            kirim([
                'status' => 'error',
                'pesan'  => 'Akses ditolak: tamu hanya boleh membatalkan reservasi (status: batal), bukan mengubah ke ' . $status_baru . '.'
            ], 403);
        }

        $errors = validasi_tanggal_reservasi((int) $lama['kamar_id'], $checkin, $checkout);
        if (!empty($errors)) {
            kirim(['status' => 'error', 'pesan' => 'Validasi tanggal reservasi gagal.', 'errors' => $errors], 422);
        }

        // Cek bentrok jika tidak dibatalkan
        if ($status_baru !== 'batal' && ada_bentrok_reservasi((int) $lama['kamar_id'], $checkin, $checkout, $id)) {
            kirim(['status' => 'error', 'pesan' => 'Tanggal baru bentrok dengan reservasi lain di kamar yang sama.'], 409);
        }

        $malam       = hitung_malam($checkin, $checkout);
        $total_harga = $malam * (int) $lama['harga_per_malam'];

        $stmt = $db->prepare(
            "UPDATE reservasi
             SET tanggal_checkin = ?, tanggal_checkout = ?, total_harga = ?, status = ?, catatan = ?
             WHERE id = ?"
        );
        $stmt->execute([$checkin, $checkout, $total_harga, $status_baru, $catatan, $id]);

        $detail = ambil_reservasi_detail($id);
        kirim([
            'status' => 'ok',
            'pesan'  => 'Reservasi berhasil diperbarui.',
            'data'   => $detail
        ], 200);
    }

    // -----------------------------------------------------------------
    // DELETE /reservasi/{id}
    // -----------------------------------------------------------------
    if ($method === 'DELETE' && preg_match('#^/reservasi/(\d+)$#', $path, $cocok)) {
        $pengguna = wajib_login();
        $id       = (int) $cocok[1];

        $lama = ambil_reservasi_detail($id);
        if (!$lama) {
            kirim(['status' => 'error', 'pesan' => 'Reservasi tidak ditemukan.'], 404);
        }

        // Kepemilikan data untuk role tamu
        if ($pengguna['role'] === 'tamu' && (int) $lama['user_id'] !== (int) $pengguna['sub']) {
            kirim(['status' => 'error', 'pesan' => 'Akses ditolak: Anda hanya boleh menghapus reservasi milik Anda sendiri.'], 403);
        }

        $del = $db->prepare("DELETE FROM reservasi WHERE id = ?");
        $del->execute([$id]);

        kirim(['status' => 'ok', 'pesan' => "Reservasi #$id berhasil dihapus."], 200);
    }

    return false;
}

function ambil_reservasi_detail($id)
{
    global $db;
    $sql = "SELECT r.id, r.user_id, u.nama AS nama_tamu, u.username,
                   r.kamar_id, k.no_kamar, k.tipe AS tipe_kamar, k.harga_per_malam,
                   r.tanggal_checkin, r.tanggal_checkout, r.total_harga,
                   r.status, r.catatan, r.created_at
            FROM reservasi r
            JOIN users u ON u.id = r.user_id
            JOIN kamar k ON k.id = r.kamar_id
            WHERE r.id = ?
            LIMIT 1";
    $stmt = $db->prepare($sql);
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function validasi_tanggal_reservasi($kamar_id, $checkin, $checkout)
{
    $errors = [];
    if ($kamar_id <= 0) {
        $errors['kamar_id'] = 'kamar_id wajib diisi dengan ID kamar yang valid.';
    }
    $d1 = DateTime::createFromFormat('Y-m-d', $checkin);
    $d2 = DateTime::createFromFormat('Y-m-d', $checkout);
    if (!$d1 || $d1->format('Y-m-d') !== $checkin) {
        $errors['tanggal_checkin'] = 'Format tanggal_checkin harus YYYY-MM-DD.';
    }
    if (!$d2 || $d2->format('Y-m-d') !== $checkout) {
        $errors['tanggal_checkout'] = 'Format tanggal_checkout harus YYYY-MM-DD.';
    }
    if (empty($errors) && $d2 <= $d1) {
        $errors['tanggal_checkout'] = 'tanggal_checkout harus lebih besar dari tanggal_checkin (minimal 1 malam).';
    }
    return $errors;
}

function hitung_malam($checkin, $checkout)
{
    $d1 = new DateTime($checkin);
    $d2 = new DateTime($checkout);
    return max(1, (int) $d1->diff($d2)->days);
}

function ada_bentrok_reservasi($kamar_id, $checkin, $checkout, $kecuali_id = null)
{
    global $db;
    $sql = "SELECT COUNT(*) FROM reservasi
            WHERE kamar_id = ?
              AND status NOT IN ('batal', 'checkout')
              AND tanggal_checkin < ?
              AND tanggal_checkout > ?";
    $params = [$kamar_id, $checkout, $checkin];

    if ($kecuali_id !== null) {
        $sql .= " AND id != ?";
        $params[] = $kecuali_id;
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return ((int) $stmt->fetchColumn()) > 0;
}
