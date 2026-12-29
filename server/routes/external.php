<?php
// =====================================================================
// server/routes/external.php  --  F6 Integrasi API Pihak Ketiga (PHP cURL)
// 1) GET /kamar/{id}/kurs
//    Sumber: ExchangeRate-API Open Access (https://www.exchangerate-api.com)
//    Fungsi: Konversi harga kamar per malam (IDR) ke USD, EUR, SGD, MYR.
//    Cache : 1 jam (3600 detik) agar patuh syarat pemakaian & jadi fallback.
//
// 2) GET /reservasi/cek-libur?tanggal=YYYY-MM-DD
//    Sumber: Nager.Date Public Holiday API (https://date.nager.at)
//    Fungsi: Cek apakah tanggal check-in termasuk hari libur nasional ID
//            untuk informasi High Season / Reguler.
//    Cache : 24 jam (86400 detik) per tahun.
// =====================================================================

function panggil_api_luar($url, $nama_layanan)
{
    global $db, $username_log, $external_timeout;

    $mulai = microtime(true);

    if (!function_exists('curl_init')) {
        catat_log_pihak_ketiga($url, 503, 0, "Ekstensi cURL PHP tidak aktif saat memanggil $nama_layanan");
        return ['ok' => false, 'http_code' => 503, 'error' => 'Ekstensi cURL PHP tidak tersedia', 'data' => null];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => min(3, $external_timeout),
        CURLOPT_TIMEOUT        => $external_timeout, // Wajib <= 5 detik (F6)
        CURLOPT_USERAGENT      => 'ProyekAkhirTWS-Hotel-23670081/1.0',
        CURLOPT_HTTPHEADER     => ['Accept: application/json']
    ]);

    $body      = curl_exec($ch);
    $curl_err  = curl_error($ch);
    $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $durasi_ms = (int) round((microtime(true) - $mulai) * 1000);

    if ($body === false || $http_code < 200 || $http_code >= 300) {
        $alasan = $curl_err !== '' ? $curl_err : "HTTP $http_code";
        catat_log_pihak_ketiga($url, $http_code ?: 503, $durasi_ms, "Gagal $nama_layanan: $alasan");
        return ['ok' => false, 'http_code' => $http_code ?: 503, 'error' => $alasan, 'data' => null];
    }

    $json = json_decode($body, true);
    if (!is_array($json)) {
        catat_log_pihak_ketiga($url, 502, $durasi_ms, "Respons JSON tidak valid dari $nama_layanan");
        return ['ok' => false, 'http_code' => 502, 'error' => 'Respons JSON tidak valid', 'data' => null];
    }

    catat_log_pihak_ketiga($url, $http_code, $durasi_ms, "Berhasil memanggil $nama_layanan");
    return ['ok' => true, 'http_code' => $http_code, 'error' => null, 'data' => $json];
}

function catat_log_pihak_ketiga($url, $status, $durasi_ms, $pesan)
{
    global $db, $username_log;
    try {
        $stmt = $db->prepare(
            "INSERT INTO log_api (waktu, method, path, status, ip, username, durasi_ms, tipe, pesan)
             VALUES (?, 'GET', ?, ?, ?, ?, ?, 'third_party', ?)"
        );
        $stmt->execute([
            date('Y-m-d H:i:s'),
            substr($url, 0, 255),
            (int) $status,
            $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            $username_log,
            (int) $durasi_ms,
            substr($pesan, 0, 255)
        ]);
    } catch (PDOException $e) {
        // Abaikan jika gagal log agar tidak memutus alur utama
    }
}

function baca_cache($nama_file, $max_umur_detik)
{
    $path = __DIR__ . '/../cache/' . $nama_file;
    if (!file_exists($path)) {
        return ['segar' => false, 'data' => null, 'waktu' => null];
    }
    $isi = json_decode(file_get_contents($path), true);
    if (!is_array($isi) || !isset($isi['saved_at'], $isi['payload'])) {
        return ['segar' => false, 'data' => null, 'waktu' => null];
    }
    $umur = time() - (int) $isi['saved_at'];
    return [
        'segar' => ($umur <= $max_umur_detik),
        'data'  => $isi['payload'],
        'waktu' => date('Y-m-d H:i:s', (int) $isi['saved_at'])
    ];
}

function simpan_cache($nama_file, $payload)
{
    $dir = __DIR__ . '/../cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $path = $dir . '/' . $nama_file;
    @file_put_contents($path, json_encode([
        'saved_at' => time(),
        'payload'  => $payload
    ], JSON_PRETTY_PRINT));
}

function tangani_external($method, $path)
{
    global $db, $exchange_rate_url, $nager_date_url;

    // -----------------------------------------------------------------
    // 1. GET /kamar/{id}/kurs  (ExchangeRate-API Open Access)
    // -----------------------------------------------------------------
    if ($method === 'GET' && preg_match('#^/kamar/(\d+)/kurs$#', $path, $cocok)) {
        wajib_login();
        $id_kamar = (int) $cocok[1];

        $stmt = $db->prepare("SELECT id, no_kamar, tipe, harga_per_malam, kapasitas, status FROM kamar WHERE id = ? LIMIT 1");
        $stmt->execute([$id_kamar]);
        $kamar = $stmt->fetch();
        if (!$kamar) {
            kirim(['status' => 'error', 'pesan' => 'Kamar tidak ditemukan.'], 404);
        }

        $paksa_refresh = (($_GET['refresh'] ?? '') === '1');
        $cache         = baca_cache('kurs_idr.json', 3600); // Cache 1 jam
        $dari_cache    = false;
        $mode_fallback = false;
        $catatan       = 'Data kurs langsung dari ExchangeRate-API.';
        $data_kurs     = null;

        if (!$paksa_refresh && $cache['segar']) {
            $data_kurs  = $cache['data'];
            $dari_cache = true;
            $catatan    = 'Menggunakan cache kurs lokal (berlaku 1 jam agar hemat kuota API).';
        } else {
            $hasil = panggil_api_luar($exchange_rate_url, 'ExchangeRate-API');
            if ($hasil['ok'] && isset($hasil['data']['rates'])) {
                $data_kurs = [
                    'time_last_update_utc' => $hasil['data']['time_last_update_utc'] ?? null,
                    'rates' => [
                        'USD' => $hasil['data']['rates']['USD'] ?? null,
                        'EUR' => $hasil['data']['rates']['EUR'] ?? null,
                        'SGD' => $hasil['data']['rates']['SGD'] ?? null,
                        'MYR' => $hasil['data']['rates']['MYR'] ?? null
                    ]
                ];
                simpan_cache('kurs_idr.json', $data_kurs);
            } elseif ($cache['data'] !== null) {
                // Fallback ke cache lama jika API luar gagal/offline
                $data_kurs     = $cache['data'];
                $dari_cache    = true;
                $mode_fallback = true;
                $catatan       = 'API kurs sedang tidak dapat dijangkau; menampilkan data cache terakhir (' . $cache['waktu'] . ').';
            } else {
                // Jika gagal total & belum ada cache sama sekali -> 503 rapi
                kirim([
                    'status' => 'error',
                    'pesan'  => 'Layanan kurs pihak ketiga sedang tidak tersedia dan belum ada cache cadangan. Coba lagi beberapa saat.',
                    'sumber' => 'Rates By Exchange Rate API (https://www.exchangerate-api.com)'
                ], 503);
            }
        }

        $harga_idr = (int) $kamar['harga_per_malam'];
        $rates     = $data_kurs['rates'];
        $konversi  = [];
        foreach (['USD', 'EUR', 'SGD', 'MYR'] as $kode) {
            if (!empty($rates[$kode])) {
                $konversi[$kode] = round($harga_idr * (float) $rates[$kode], 2);
            }
        }

        kirim([
            'status'        => 'ok',
            'pesan'         => 'Estimasi harga kamar dalam mata uang asing berhasil dihitung.',
            'sumber'        => 'Rates By Exchange Rate API (https://www.exchangerate-api.com)',
            'dari_cache'    => $dari_cache,
            'mode_fallback' => $mode_fallback,
            'catatan'       => $catatan,
            'data'          => [
                'kamar' => [
                    'id'              => (int) $kamar['id'],
                    'no_kamar'        => $kamar['no_kamar'],
                    'tipe'            => $kamar['tipe'],
                    'harga_idr'       => $harga_idr
                ],
                'estimasi_harga'       => $konversi,
                'kurs_terakhir_update' => $data_kurs['time_last_update_utc'] ?? null
            ]
        ], 200);
    }

    // -----------------------------------------------------------------
    // 2. GET /reservasi/cek-libur?tanggal=YYYY-MM-DD  (Nager.Date API)
    // -----------------------------------------------------------------
    if ($method === 'GET' && $path === '/reservasi/cek-libur') {
        wajib_login();

        $tanggal = trim((string) ($_GET['tanggal'] ?? date('Y-m-d')));
        $dt      = DateTime::createFromFormat('Y-m-d', $tanggal);
        if (!$dt || $dt->format('Y-m-d') !== $tanggal) {
            kirim(['status' => 'error', 'pesan' => 'Parameter tanggal tidak valid. Gunakan format YYYY-MM-DD (mis. 2026-08-17).'], 422);
        }

        $tahun         = $dt->format('Y');
        $nama_cache    = "libur_{$tahun}_ID.json";
        $paksa_refresh = (($_GET['refresh'] ?? '') === '1');
        $cache         = baca_cache($nama_cache, 86400); // Cache 24 jam
        $dari_cache    = false;
        $mode_fallback = false;
        $catatan       = 'Data hari libur nasional langsung dari Nager.Date API.';
        $daftar_libur  = null;

        if (!$paksa_refresh && $cache['segar']) {
            $daftar_libur = $cache['data'];
            $dari_cache   = true;
            $catatan      = 'Menggunakan cache hari libur nasional Indonesia tahun ' . $tahun . '.';
        } else {
            $url   = rtrim($nager_date_url, '/') . "/$tahun/ID";
            $hasil = panggil_api_luar($url, 'Nager.Date');
            if ($hasil['ok'] && is_array($hasil['data'])) {
                $daftar_libur = $hasil['data'];
                simpan_cache($nama_cache, $daftar_libur);
            } elseif ($cache['data'] !== null) {
                $daftar_libur  = $cache['data'];
                $dari_cache    = true;
                $mode_fallback = true;
                $catatan       = 'API Nager.Date tidak dapat dijangkau; menampilkan data cache terakhir (' . $cache['waktu'] . ').';
            } else {
                kirim([
                    'status' => 'error',
                    'pesan'  => 'Layanan cek hari libur nasional (Nager.Date) sedang tidak tersedia. Coba lagi nanti.',
                    'sumber' => 'Nager.Date Public Holiday API (https://date.nager.at)'
                ], 503);
            }
        }

        // Olah data: cari apakah tanggal tersebut hari libur nasional + daftar libur bulan yang sama
        $libur_cocok  = null;
        $bulan_target = $dt->format('Y-m');
        $libur_bulan  = [];

        foreach ($daftar_libur as $item) {
            if (($item['date'] ?? '') === $tanggal) {
                $libur_cocok = [
                    'tanggal'    => $item['date'],
                    'nama_lokal' => $item['localName'] ?? $item['name'] ?? '',
                    'nama_en'    => $item['name'] ?? ''
                ];
            }
            if (strpos((string) ($item['date'] ?? ''), $bulan_target) === 0) {
                $libur_bulan[] = [
                    'tanggal'    => $item['date'],
                    'nama_lokal' => $item['localName'] ?? $item['name'] ?? ''
                ];
            }
        }

        $apakah_libur = ($libur_cocok !== null);
        $hari_angka   = (int) $dt->format('N'); // 6=Sabtu, 7=Minggu
        $akhir_pekan  = ($hari_angka >= 6);

        $kategori_tarif = ($apakah_libur || $akhir_pekan)
            ? 'High Season (Hari Libur / Akhir Pekan)'
            : 'Reguler (Hari Kerja)';

        kirim([
            'status'        => 'ok',
            'pesan'         => 'Pengecekan hari libur nasional berhasil.',
            'sumber'        => 'Nager.Date Public Holiday API (https://date.nager.at)',
            'dari_cache'    => $dari_cache,
            'mode_fallback' => $mode_fallback,
            'catatan'       => $catatan,
            'data'          => [
                'tanggal'                  => $tanggal,
                'apakah_hari_libur'        => $apakah_libur,
                'apakah_akhir_pekan'       => $akhir_pekan,
                'detail_libur'             => $libur_cocok,
                'rekomendasi_tarif'        => $kategori_tarif,
                'libur_nasional_bulan_ini' => $libur_bulan
            ]
        ], 200);
    }
    
    return false;
}
