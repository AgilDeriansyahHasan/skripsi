<?php
/**
 * ====================================================================
 * user_profile.php -- PROFIL USER
 * ====================================================================
 */

include __DIR__ . "/../db.php";

header("Content-Type: application/json");

$action = $_POST["action"] ?? "";

function gagal($msg) {
    echo json_encode(["status" => false, "message" => $msg]);
    exit;
}

if (!isset($_POST["user_id"]) || !is_numeric($_POST["user_id"])) {
    gagal("user_id tidak valid");
}
$userId = (int) $_POST["user_id"];

$baseUrl = "http://192.168.1.6/pureair_api";

// =====================================================
// GET_PROFILE
// =====================================================
if ($action == "get_profile") {
    $stmt = mysqli_prepare($conn, "SELECT id, username, email, foto, role FROM users WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $userId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $id, $username, $email, $foto, $role);

    if (mysqli_stmt_fetch($stmt)) {  // ← hanya SATU if, bukan dua
        $fotoUrl = $foto ? $baseUrl . "/uploads/foto_profil/" . $foto : null;

        $r = [
            "id"       => $id,
            "username" => $username,
            "email"    => $email,
            "foto_url" => $fotoUrl,
            "role"     => $role
        ];

        mysqli_stmt_close($stmt);
        echo json_encode(["status" => true, "data" => $r]);
    } else {
        mysqli_stmt_close($stmt);
        gagal("User tidak ditemukan di database");
    }
    exit;
}

// =====================================================
// UPDATE_PROFILE
// =====================================================
if ($action == "update_profile") {
    $username = trim($_POST["username"] ?? "");
    $email    = trim($_POST["email"] ?? "");
    $passLama = $_POST["password_lama"] ?? "";
    $passBaru = $_POST["password_baru"] ?? "";

    if ($username === "") gagal("Username tidak boleh kosong");
    if ($email === "")    gagal("Email tidak boleh kosong");
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) gagal("Format email tidak valid");

    $stmt = mysqli_prepare($conn, "SELECT password FROM users WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $userId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $currentPasswordHash);

    if (!mysqli_stmt_fetch($stmt)) {
        mysqli_stmt_close($stmt);
        gagal("User tidak ditemukan");
    }
    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE (username = ? OR email = ?) AND id != ?");
    mysqli_stmt_bind_param($stmt, "ssi", $username, $email, $userId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_store_result($stmt);
    if (mysqli_stmt_num_rows($stmt) > 0) {
        mysqli_stmt_close($stmt);
        gagal("Username atau email sudah dipakai akun lain");
    }
    mysqli_stmt_close($stmt);

    $passBaruHash = null;
    if ($passBaru !== "") {
        if ($passLama === "") gagal("Masukkan password lama untuk mengganti password");
        if (!password_verify($passLama, $currentPasswordHash)) gagal("Password lama salah");
        if (strlen($passBaru) < 6) gagal("Password baru minimal 6 karakter");
        $passBaruHash = password_hash($passBaru, PASSWORD_BCRYPT);
    }

    if ($passBaruHash !== null) {
        $stmt = mysqli_prepare($conn, "UPDATE users SET username = ?, email = ?, password = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "sssi", $username, $email, $passBaruHash, $userId);
    } else {
        $stmt = mysqli_prepare($conn, "UPDATE users SET username = ?, email = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "ssi", $username, $email, $userId);
    }

    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    echo json_encode(["status" => true, "message" => "Profil berhasil diperbarui"]);
    exit;
}

// =====================================================
// UPLOAD_FOTO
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

    $imgInfo = @getimagesize($file["tmp_name"]);
    if ($imgInfo === false) gagal("File yang diunggah bukan gambar yang valid");

    $uploadDir = __DIR__ . "/../uploads/foto_profil/";
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

    $stmt = mysqli_prepare($conn, "SELECT foto FROM users WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $userId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $fotoLama);
    mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);

    if ($fotoLama) {
        $pathLama = $uploadDir . $fotoLama;
        if (file_exists($pathLama)) unlink($pathLama);
    }

    $namaFile = "user_{$userId}_" . time() . "." . $ekstensi;
    $pathBaru = $uploadDir . $namaFile;

    if (!move_uploaded_file($file["tmp_name"], $pathBaru)) {
        gagal("Gagal menyimpan foto, cek permission folder!");
    }

    $stmt = mysqli_prepare($conn, "UPDATE users SET foto = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "si", $namaFile, $userId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    $fotoUrl = $baseUrl . "/uploads/foto_profil/" . $namaFile;  // ← pakai $namaFile bukan $foto

    echo json_encode([
        "status"    => true,
        "message"   => "Foto profil berhasil diperbarui",
        "foto_url"  => $fotoUrl,
        "nama_file" => $namaFile,
    ]);
    exit;
}

gagal("Action tidak valid");