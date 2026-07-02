<?php

header("Content-Type: application/json");
include "/../db.php";

$username = trim($_POST['username'] ?? '');
$email    = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';

$role = "user";

// =====================
// VALIDASI DASAR
// =====================
if ($username === "" || $email === "" || $password === "") {
    echo json_encode([
        "status" => "failed",
        "message" => "Semua field harus diisi"
    ]);
    exit;
}

// =====================
// VALIDASI EMAIL @gmail.com
// =====================
if (!str_ends_with($email, "@gmail.com")) {
    echo json_encode([
        "status" => "failed",
        "message" => "Email harus menggunakan @gmail.com"
    ]);
    exit;
}

// =====================
// VALIDASI PASSWORD MIN 8
// =====================
if (strlen($password) < 8) {
    echo json_encode([
        "status" => "failed",
        "message" => "Password minimal 8 karakter"
    ]);
    exit;
}

// =====================
// CEK DUPLICATE EMAIL / USERNAME (pakai prepared statement, anti SQL Injection)
// =====================
$stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ? OR username = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, "ss", $email, $username);
mysqli_stmt_execute($stmt);
mysqli_stmt_store_result($stmt);

if (mysqli_stmt_num_rows($stmt) > 0) {
    echo json_encode([
        "status" => "failed",
        "message" => "Email atau username sudah dipakai"
    ]);
    mysqli_stmt_close($stmt);
    exit;
}
mysqli_stmt_close($stmt);

// =====================
// HASH PASSWORD (jangan pernah simpan password polos!)
// =====================
$hashedPassword = password_hash($password, PASSWORD_DEFAULT);

// =====================
// INSERT USER KE TABEL `users` (pakai prepared statement)
// =====================
$stmt = mysqli_prepare(
    $conn,
    "INSERT INTO users (username, email, password, role, created_at) VALUES (?, ?, ?, ?, NOW())"
);
mysqli_stmt_bind_param($stmt, "ssss", $username, $email, $hashedPassword, $role);
$success = mysqli_stmt_execute($stmt);

if ($success) {
    echo json_encode([
        "status"  => "success",
        "message" => "Register berhasil"
    ]);
} else {
    echo json_encode([
        "status"  => "failed",
        "message" => "Register gagal, coba lagi"
    ]);
}

mysqli_stmt_close($stmt);
mysqli_close($conn);