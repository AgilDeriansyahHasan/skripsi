<?php
/**
 * ====================================================================
 * auth.php -- HELPER OTORISASI BERBASIS TOKEN
 * Lokasi: /auth.php  (atau sesuaikan, lalu include di endpoint yang butuh login)
 * ====================================================================
 * Kenapa ini dibuat:
 * Sebelumnya endpoint seperti user_profile.php mempercayai "user_id"
 * yang dikirim langsung oleh client (dari $_POST). Ini bahaya (IDOR):
 * siapa pun bisa kirim user_id orang lain dan mengubah/melihat data
 * akun tersebut, tanpa perlu tahu password sama sekali.
 *
 * Solusinya: identitas user TIDAK BOLEH datang dari input yang bisa
 * diubah client. Identitas harus diturunkan dari TOKEN LOGIN yang
 * hanya diketahui pemilik akun, dan divalidasi ke database di server.
 *
 * Alur pemakaian:
 * 1. Saat login berhasil (di login.php), generate token acak,
 *    simpan ke kolom users.token, kirim balik ke client.
 * 2. Client (Flutter) menyimpan token itu (secure storage / shared
 *    preferences) dan mengirimkannya di HTTP header setiap request:
 *       Authorization: Bearer <token>
 * 3. Endpoint yang butuh login memanggil requireAuth($conn) di baris
 *    paling atas. Fungsi ini akan:
 *       - Ambil token dari header Authorization
 *       - Cari user dengan token itu di DB
 *       - Kalau valid, kembalikan data user (termasuk id)
 *       - Kalau tidak valid, langsung hentikan request dengan 401
 * ====================================================================
 */

function requireAuth($conn) {
    $headers = [];

    // Ambil header Authorization dengan cara yang kompatibel di berbagai
    // konfigurasi server (Apache kadang butuh getallheaders(), kadang
    // harus dari $_SERVER).
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
    }

    $authHeader = $headers['Authorization']
        ?? $headers['authorization']
        ?? $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if (!$authHeader || stripos($authHeader, 'Bearer ') !== 0) {
        http_response_code(401);
        echo json_encode(["status" => false, "message" => "Token tidak ditemukan, silakan login ulang"]);
        exit;
    }

    $token = trim(substr($authHeader, 7)); // buang prefix "Bearer "

    if ($token === "") {
        http_response_code(401);
        echo json_encode(["status" => false, "message" => "Token kosong, silakan login ulang"]);
        exit;
    }

    // Prepared statement -- token datang dari input luar, wajib di-bind, bukan digabung string.
    $stmt = mysqli_prepare($conn, "SELECT id, nama, email, foto FROM users WHERE token = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "s", $token);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $user   = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$user) {
        http_response_code(401);
        echo json_encode(["status" => false, "message" => "Sesi tidak valid atau sudah berakhir, silakan login ulang"]);
        exit;
    }

    // $user["id"] inilah satu-satunya sumber kebenaran identitas user,
    // BUKAN $_POST["user_id"].
    return $user;
}