<?php
/**
 * ====================================================================
 * user_profile.php -- PROFIL USER (VERSI DIPERBAIKI)
 * Lokasi: /user/user_profile.php
 * ====================================================================
 * Perubahan dari versi sebelumnya:
 * 1. user_id TIDAK LAGI diambil dari $_POST. Identitas user sekarang
 *    ditentukan dari token login lewat requireAuth() di auth.php.
 *    Ini menutup celah IDOR (orang lain tidak bisa lagi mengedit
 *    profil/foto/password akun orang lain hanya dengan menebak id).
 * 2. Semua query pakai prepared statement (mysqli_prepare + bind_param)
 *    alih-alih string SQL yang digabung manual.
 * 3. Upload foto sekarang divalidasi isi filenya (getimagesize), bukan
 *    cuma ekstensi nama file -- supaya file bukan-gambar yang di-rename
 *    jadi .jpg tidak lolos.
 *
 * Action:
 * - get_profile    : ambil data profil user yang sedang login
 * - update_profile : update nama, email, password (opsional)
 * - upload_foto    : upload/ganti foto profil (multipart/form-data)
 * ====================================================================
 */

include __DIR__ . "/../db.php";
include __DIR__ . "/../auth.php"; // sesuaikan path sesuai lokasi auth.php kamu

header("Content-Type: application/json");

$action = $_POST["action"] ?? "";

// =====================================================
// HELPER: respons error singkat
// =====================================================
function gagal($msg) {
    echo json_encode(["status" => false, "message" => $msg]);
    exit;
}

// Semua action di bawah butuh login. Ini akan otomatis menghentikan
// request dengan 401 kalau token tidak ada / tidak valid.
$currentUser = requireAuth($conn);
$userId      = (int) $currentUser["id"];

// =====================================================
// GET_PROFILE
// Tidak butuh parameter apa pun lagi -- user_id diambil dari token.
// =====================================================
if ($action == "get_profile") {
    $stmt = mysqli_prepare($conn, "SELECT id, nama, email, foto, created_at FROM users WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $userId);
    mysqli_stmt_execute($stmt);
    $r = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$r) gagal("User tidak ditemukan");

    $baseUrl = (isset($_SERVER["HTTPS"]) ? "https" : "http") . "://" . $_SERVER["HTTP_HOST"];
    $r["foto_url"] = $r["foto"] ? $baseUrl . "/uploads/foto_profil/" . $r["foto"] : null;

    echo json_encode(["status" => true, "data" => $r]);
    exit;
}

// =====================================================
// UPDATE_PROFILE
// Parameter POST: nama, email, password (opsional),
//                 password_lama (wajib kalau ganti password)
// user_id TIDAK dikirim -- diambil dari token.
// =====================================================
if ($action == "update_profile") {
    $nama      = trim($_POST["nama"]  ?? "");
    $email     = trim($_POST["email"] ?? "");
    $passLama  = $_POST["password_lama"] ?? "";
    $passBaru  = $_POST["password_baru"] ?? "";

    if ($nama === "")  gagal("Nama tidak boleh kosong");
    if ($email === "") gagal("Email tidak boleh kosong");
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) gagal("Format email tidak valid");

    // Ambil data lengkap user yang login (butuh kolom password untuk verifikasi)
    $stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $userId);
    mysqli_stmt_execute($stmt);
    $user = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);
    if (!$user) gagal("User tidak ditemukan");

    // Cek email tidak dipakai user lain
    $stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ? AND id != ?");
    mysqli_stmt_bind_param($stmt, "si", $email, $userId);
    mysqli_stmt_execute($stmt);
    if (mysqli_stmt_get_result($stmt)->num_rows > 0) gagal("Email sudah dipakai akun lain");
    mysqli_stmt_close($stmt);

    $passBaruHash = null;
    if ($passBaru !== "") {
        if ($passLama === "") gagal("Masukkan password lama untuk mengganti password");
        if (!password_verify($passLama, $user["password"])) gagal("Password lama salah");
        if (strlen($passBaru) < 6) gagal("Password baru minimal 6 karakter");
        $passBaruHash = password_hash($passBaru, PASSWORD_DEFAULT);
    }

    if ($passBaruHash !== null) {
        $stmt = mysqli_prepare($conn, "UPDATE users SET nama = ?, email = ?, password = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "sssi", $nama, $email, $passBaruHash, $userId);
    } else {
        $stmt = mysqli_prepare($conn, "UPDATE users SET nama = ?, email = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "ssi", $nama, $email, $userId);
    }
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    echo json_encode(["status" => true, "message" => "Profil berhasil diperbarui"]);
    exit;
}

// =====================================================
// UPLOAD_FOTO
// Pakai $_FILES["foto"] (multipart/form-data)
// user_id diambil dari token, bukan dari POST.
// =====================================================
if ($action == "upload_foto") {
    if (!isset($_FILES["foto"]) || $_FILES["foto"]["error"] !== UPLOAD_ERR_OK) {
        gagal("File foto tidak valid atau tidak dikirim");
    }

    $file     = $_FILES["foto"];
    $ekstensi = strtolower(pathinfo($file["name"], PATHINFO_EXTENSION));
    $allowed  = ["jpg", "jpeg", "png", "webp"];

    if (!in_array($ekstensi, $allowed)) gagal("Format foto harus JPG, PNG, atau WEBP");
    if ($file["size"] > 2 * 1024 * 1024) gagal("Ukuran foto maksimal 2 MB");

    // Validasi ISI file, bukan cuma nama/ekstensinya -- getimagesize()
    // akan gagal (return false) kalau file bukan gambar asli meski
    // namanya di-rename jadi .jpg/.png.
    $imgInfo = @getimagesize($file["tmp_name"]);
    if ($imgInfo === false) {
        gagal("File yang diunggah bukan gambar yang valid");
    }
    $allowedMime = ["image/jpeg", "image/png", "image/webp"];
    if (!in_array($imgInfo['mime'], $allowedMime)) {
        gagal("Format gambar tidak didukung");
    }

    $uploadDir = __DIR__ . "/../uploads/foto_profil/";
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

    // Hapus foto lama kalau ada
    $stmt = mysqli_prepare($conn, "SELECT foto FROM users WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $userId);
    mysqli_stmt_execute($stmt);
    $rLama = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if ($rLama && $rLama["foto"]) {
        $pathLama = $uploadDir . $rLama["foto"];
        if (file_exists($pathLama)) unlink($pathLama);
    }

    // Nama file unik -- tetap aman karena $userId berasal dari token, bukan input bebas
    $namaFile = "user_{$userId}_" . time() . "." . $ekstensi;
    $pathBaru = $uploadDir . $namaFile;

    if (!move_uploaded_file($file["tmp_name"], $pathBaru)) {
        gagal("Gagal menyimpan foto, cek permission folder uploads/");
    }

    $stmt = mysqli_prepare($conn, "UPDATE users SET foto = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "si", $namaFile, $userId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    $baseUrl = (isset($_SERVER["HTTPS"]) ? "https" : "http") . "://" . $_SERVER["HTTP_HOST"];
    $fotoUrl = $baseUrl . "/uploads/foto_profil/" . $namaFile;

    echo json_encode([
        "status"    => true,
        "message"   => "Foto profil berhasil diperbarui",
        "foto_url"  => $fotoUrl,
        "nama_file" => $namaFile,
    ]);
    exit;
}

gagal("Action tidak valid");