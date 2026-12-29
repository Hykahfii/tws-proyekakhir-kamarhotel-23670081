<?php
// =====================================================================
// server/routes/logs.php  --  F5 Logging: GET /logs (KHUSUS ADMIN)
// Mendukung filter ?status=, ?username=, ?tipe= serta paginasi ?page=&limit=
// =====================================================================

function tangani_logs($method, $path)
{
    global $db;

    if ($method === 'GET' && $path === '/logs') {
        $pengguna = wajib_login();
        wajib_role($pengguna, ['admin']);

        $page     = max(1, (int) ($_GET['page'] ?? 1));
        $limit    = max(1, min(100, (int) ($_GET['limit'] ?? 20)));
        $offset   = ($page - 1) * $limit;
        $status   = trim((string) ($_GET['status'] ?? ''));
        $username = trim((string) ($_GET['username'] ?? ''));
        $tipe     = trim((string) ($_GET['tipe'] ?? ''));

        $where  = [];
        $params = [];

        if ($status !== '') {
            if (!ctype_digit($status)) {
                kirim(['status' => 'error', 'pesan' => 'Parameter status harus berupa kode HTTP angka (mis. 200, 401, 403).'], 400);
            }
            $where[]  = "status = ?";
            $params[] = (int) $status;
        }

        if ($username !== '') {
            $where[]  = "username LIKE ?";
            $params[] = "%$username%";
        }

        if ($tipe !== '') {
            if (!in_array($tipe, ['api', 'third_party'], true)) {
                kirim(['status' => 'error', 'pesan' => 'Parameter tipe harus api atau third_party.'], 400);
            }
            $where[]  = "tipe = ?";
            $params[] = $tipe;
        }

        $sql_where = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

        $stmt_total = $db->prepare("SELECT COUNT(*) FROM log_api $sql_where");
        $stmt_total->execute($params);
        $total = (int) $stmt_total->fetchColumn();

        $sql = "SELECT id, waktu, method, path, status, ip, username, durasi_ms, tipe, pesan
                FROM log_api
                $sql_where
                ORDER BY id DESC
                LIMIT $limit OFFSET $offset";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $daftar = $stmt->fetchAll();

        kirim([
            'status' => 'ok',
            'pesan'  => 'Riwayat log API berhasil diambil.',
            'meta'   => [
                'page'        => $page,
                'limit'       => $limit,
                'total'       => $total,
                'total_pages' => (int) ceil($total / $limit)
            ],
            'data'   => $daftar
        ], 200);
    }

    return false;
}
