<?php
// =====================================================================
// server/jwt.php  --  Pembuatan dan verifikasi JSON Web Token (HS256)
// Struktur JWT: HEADER . PAYLOAD . SIGNATURE
// Payload berisi: sub (id user), username, role, iat, exp (maks 1 jam)
// =====================================================================

function base64url_encode($teks)
{
    return rtrim(strtr(base64_encode($teks), '+/', '-_'), '=');
}

function base64url_decode($teks)
{
    return base64_decode(strtr($teks, '-_', '+/'));
}

function buat_token($payload, $rahasia, $detik = 3600)
{
    $sekarang = time();
    $payload['iat'] = $sekarang;
    $payload['exp'] = $sekarang + $detik;

    $header       = base64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $isi          = base64url_encode(json_encode($payload));
    $tanda_tangan = base64url_encode(hash_hmac('sha256', "$header.$isi", $rahasia, true));

    return "$header.$isi.$tanda_tangan";
}

function cek_token($token, $rahasia)
{
    $bagian = explode('.', $token);
    if (count($bagian) !== 3) {
        return null;
    }

    list($header, $isi, $tanda_tangan) = $bagian;

    // Selalu verifikasi dengan HS256 (mencegah manipulasi header "alg: none")
    $seharusnya = base64url_encode(hash_hmac('sha256', "$header.$isi", $rahasia, true));
    if (!hash_equals($seharusnya, $tanda_tangan)) {
        return null;
    }

    $payload = json_decode(base64url_decode($isi), true);
    if (!is_array($payload)) {
        return null;
    }

    if (!isset($payload['exp']) || $payload['exp'] < time()) {
        return null; // Token sudah kedaluwarsa
    }

    return $payload;
}
