<?php
// =====================================================================
// server/routes/kamar.php  --  F4 CRUD Resource Utama: /kamar
// Hak akses:
//   - GET /kamar, GET /kamar/{id}     : admin, resepsionis, tamu
//   - POST /kamar, PUT /kamar/{id}    : admin, resepsionis
//   - DELETE /kamar/{id}              : admin saja
// =====================================================================

function tangani_kamar($method, $path)
{
    global $db;

    // -----------------------------------------------------------------
    // GET /kamar  (mendukung ?page=, ?limit=, ?q=, ?status=, ?sort=)
    // -----------------------------------------------------------------
    if ($method === 'GET' && $path === '/kamar') {
        wajib_login();

        $page   = max(1, (int) ($_GET['page'] ?? 1));
        $limit  = max(1, min(50, (int) ($_GET['limit'] ?? 10)));
        $offset = ($page - 1) * $limit;
        $q      = trim($_GET['q'] ?? '');
        $status = trim($_GET['status'] ?? '');
        $sort   = trim($_GET['sort'] ?? 'no_kamar');

        // Whitelist kolom sort agar aman dari SQL Injection
        $arah = 'ASC';
        if (strpos($sort, '-') === 0) {
            $arah = 'DESC';
            $sort = substr($sort, 1);
        } elseif (strtolower($_GET['order'] ?? '') === 'desc') {
            $arah = 'DESC';
        }

        $kolom_valid = ['id', 'no_kamar', 'tipe', 'harga_per_malam', 'kapasitas', 'status', 'created_at'];
        if (!in_array($sort, $kolom_valid, true)) {
            $sort = 'no_kamar';
        }

        $where  = [];
        $params = [];

        if ($q !== '') {
            $where[]  = "(no_kamar LIKE ? OR tipe LIKE ? OR status LIKE ?)";
            $like     = "%$q%";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if ($status !== '') {
            if (!in_array($status, ['tersedia', 'terisi', 'perawatan'], true)) {
                kirim(['status' => 'error', 'pesan' => 'Filter status kamar tidak valid (tersedia/terisi/perawatan).'], 400);
            }
            $where[]  = "status = ?";
            $params[] = $status;
        }

        $sql_where = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

        $stmt_total = $db->prepare("SELECT COUNT(*) FROM kamar $sql_where");
        $stmt_total->execute($params);
        $total = (int) $stmt_total->fetchColumn();

        $sql = "SELECT id, no_kamar, tipe, harga_per_malam, kapasitas, status, created_at
                FROM kamar
                $sql_where
                ORDER BY $sort $arah
                LIMIT $limit OFFSET $offset";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $daftar = $stmt->fetchAll();

        kirim([
            'status' => 'ok',
            'pesan'  => 'Daftar kamar berhasil diambil.',
            'meta'   => [
                'page'        => $page,
                'limit'       => $limit,
                'total'       => $total,
                'total_pages' => (int) ceil($total / $limit),
                'sort'        => ($arah === 'DESC' ? '-' : '') . $sort,
                'q'           => $q
            ],
            'data'   => $daftar
        ], 200);
    }

    // -----------------------------------------------------------------
    // GET /kamar/{id}
    // -----------------------------------------------------------------
    if ($method === 'GET' && preg_match('#^/kamar/(\d+)$#', $path, $cocok)) {
        wajib_login();
        $id = (int) $cocok[1];

        $stmt = $db->prepare("SELECT id, no_kamar, tipe, harga_per_malam, kapasitas, status, created_at FROM kamar WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $kamar = $stmt->fetch();

        if (!$kamar) {
            kirim(['status' => 'error', 'pesan' => 'Kamar tidak ditemukan.'], 404);
        }

        kirim(['status' => 'ok', 'pesan' => 'Detail kamar berhasil diambil.', 'data' => $kamar], 200);
    }

    // -----------------------------------------------------------------
    // POST /kamar  (admin & resepsionis)
    // -----------------------------------------------------------------
    if ($method === 'POST' && $path === '/kamar') {
        $pengguna = wajib_login();
        wajib_role($pengguna, ['admin', 'resepsionis']);

        $input           = baca_json();
        $no_kamar        = trim((string) ($input['no_kamar'] ?? ''));
        $tipe            = trim((string) ($input['tipe'] ?? ''));
        $harga_per_malam = $input['harga_per_malam'] ?? null;
        $kapasitas       = $input['kapasitas'] ?? 2;
        $status          = trim((string) ($input['status'] ?? 'tersedia'));

        $errors = validasi_kamar($no_kamar, $tipe, $harga_per_malam, $kapasitas, $status);
        if (!empty($errors)) {
            kirim(['status' => 'error', 'pesan' => 'Validasi data kamar gagal.', 'errors' => $errors], 422);
        }

        // Cek nomor kamar duplikat -> 409
        $cek = $db->prepare("SELECT id FROM kamar WHERE no_kamar = ? LIMIT 1");
        $cek->execute([$no_kamar]);
        if ($cek->fetch()) {
            kirim(['status' => 'error', 'pesan' => "Nomor kamar $no_kamar sudah digunakan."], 409);
        }

        $stmt = $db->prepare(
            "INSERT INTO kamar (no_kamar, tipe, harga_per_malam, kapasitas, status) VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([$no_kamar, $tipe, (int) $harga_per_malam, (int) $kapasitas, $status]);
        $id_baru = (int) $db->lastInsertId();

        kirim([
            'status' => 'ok',
            'pesan'  => 'Kamar baru berhasil ditambahkan.',
            'data'   => [
                'id'              => $id_baru,
                'no_kamar'        => $no_kamar,
                'tipe'            => $tipe,
                'harga_per_malam' => (int) $harga_per_malam,
                'kapasitas'       => (int) $kapasitas,
                'status'          => $status
            ]
        ], 201);
    }

    // -----------------------------------------------------------------
    // PUT /kamar/{id}  (admin & resepsionis)
    // -----------------------------------------------------------------
    if ($method === 'PUT' && preg_match('#^/kamar/(\d+)$#', $path, $cocok)) {
        $pengguna = wajib_login();
        wajib_role($pengguna, ['admin', 'resepsionis']);
        $id = (int) $cocok[1];

        $cek_ada = $db->prepare("SELECT * FROM kamar WHERE id = ? LIMIT 1");
        $cek_ada->execute([$id]);
        $lama = $cek_ada->fetch();
        if (!$lama) {
            kirim(['status' => 'error', 'pesan' => 'Kamar tidak ditemukan.'], 404);
        }

        $input           = baca_json();
        $no_kamar        = trim((string) ($input['no_kamar'] ?? $lama['no_kamar']));
        $tipe            = trim((string) ($input['tipe'] ?? $lama['tipe']));
        $harga_per_malam = $input['harga_per_malam'] ?? $lama['harga_per_malam'];
        $kapasitas       = $input['kapasitas'] ?? $lama['kapasitas'];
        $status          = trim((string) ($input['status'] ?? $lama['status']));

        $errors = validasi_kamar($no_kamar, $tipe, $harga_per_malam, $kapasitas, $status);
        if (!empty($errors)) {
            kirim(['status' => 'error', 'pesan' => 'Validasi perubahan kamar gagal.', 'errors' => $errors], 422);
        }

        // Cek nomor kamar duplikat milik kamar lain -> 409
        $cek_dup = $db->prepare("SELECT id FROM kamar WHERE no_kamar = ? AND id != ? LIMIT 1");
        $cek_dup->execute([$no_kamar, $id]);
        if ($cek_dup->fetch()) {
            kirim(['status' => 'error', 'pesan' => "Nomor kamar $no_kamar sudah dipakai kamar lain."], 409);
        }

        $stmt = $db->prepare(
            "UPDATE kamar SET no_kamar = ?, tipe = ?, harga_per_malam = ?, kapasitas = ?, status = ? WHERE id = ?"
        );
        $stmt->execute([$no_kamar, $tipe, (int) $harga_per_malam, (int) $kapasitas, $status, $id]);

        kirim([
            'status' => 'ok',
            'pesan'  => 'Data kamar berhasil diperbarui.',
            'data'   => [
                'id'              => $id,
                'no_kamar'        => $no_kamar,
                'tipe'            => $tipe,
                'harga_per_malam' => (int) $harga_per_malam,
                'kapasitas'       => (int) $kapasitas,
                'status'          => $status
            ]
        ], 200);
    }

    // -----------------------------------------------------------------
    // DELETE /kamar/{id}  (KHUSUS ADMIN)
    // -----------------------------------------------------------------
    if ($method === 'DELETE' && preg_match('#^/kamar/(\d+)$#', $path, $cocok)) {
        $pengguna = wajib_login();
        wajib_role($pengguna, ['admin']);
        $id = (int) $cocok[1];

        $cek = $db->prepare("SELECT id, no_kamar FROM kamar WHERE id = ? LIMIT 1");
        $cek->execute([$id]);
        $kamar = $cek->fetch();
        if (!$kamar) {
            kirim(['status' => 'error', 'pesan' => 'Kamar tidak ditemukan.'], 404);
        }

        // Cek apakah masih direferensikan di tabel reservasi
        $cek_ref = $db->prepare("SELECT COUNT(*) FROM reservasi WHERE kamar_id = ?");
        $cek_ref->execute([$id]);
        if ((int) $cek_ref->fetchColumn() > 0) {
            kirim([
                'status' => 'error',
                'pesan'  => 'Kamar tidak dapat dihapus karena masih memiliki data reservasi terkait.'
            ], 409);
        }

        $del = $db->prepare("DELETE FROM kamar WHERE id = ?");
        $del->execute([$id]);

        kirim(['status' => 'ok', 'pesan' => "Kamar {$kamar['no_kamar']} berhasil dihapus."], 200);
    }

    return false;
}

function validasi_kamar($no_kamar, $tipe, $harga, $kapasitas, $status)
{
    $errors = [];
    if ($no_kamar === '' || strlen($no_kamar) > 10) {
        $errors['no_kamar'] = 'Nomor kamar wajib diisi (maks 10 karakter).';
    }
    if ($tipe === '' || strlen($tipe) > 50) {
        $errors['tipe'] = 'Tipe kamar wajib diisi (maks 50 karakter).';
    }
    if (!is_numeric($harga) || (int) $harga <= 0) {
        $errors['harga_per_malam'] = 'Harga per malam harus angka lebih dari 0.';
    }
    if (!is_numeric($kapasitas) || (int) $kapasitas < 1 || (int) $kapasitas > 20) {
        $errors['kapasitas'] = 'Kapasitas harus antara 1 sampai 20 orang.';
    }
    if (!in_array($status, ['tersedia', 'terisi', 'perawatan'], true)) {
        $errors['status'] = 'Status kamar harus salah satu: tersedia, terisi, perawatan.';
    }
    return $errors;
}
