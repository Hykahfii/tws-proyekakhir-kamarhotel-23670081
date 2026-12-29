<?php
// =====================================================================
// server/env.php  --  Membaca file .env di folder root proyek
// Kenapa file ini dibuat?
//   - Di Docker, variabel lingkungan otomatis diisi dari docker-compose.yml.
//   - Di MAMP / XAMPP lokal, kita perlu membaca file .env secara manual
//     supaya rahasia JWT & password DB tidak pernah ditulis langsung di kode.
// =====================================================================

function muat_env($path_file)
{
    if (!file_exists($path_file)) {
        return;
    }

    $baris_list = file($path_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($baris_list as $baris) {
        $baris = trim($baris);
        // Lewati komentar (#) atau baris tanpa tanda '='
        if ($baris === '' || strpos($baris, '#') === 0 || strpos($baris, '=') === false) {
            continue;
        }

        list($kunci, $nilai) = explode('=', $baris, 2);
        $kunci = trim($kunci);
        $nilai = trim($nilai);

        // Hapus tanda kutip di awal/akhir jika ada
        $nilai = trim($nilai, "\"'");

        // Jangan menimpa environment variable yang sudah disetel sistem/Docker
        if (getenv($kunci) === false) {
            putenv("$kunci=$nilai");
            $_ENV[$kunci] = $nilai;
        }
    }
}
