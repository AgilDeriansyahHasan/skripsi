<?php

header("Content-Type: application/json");

include __DIR__ . "/../db.php";

// ambil data POST
$email = $_POST['email'] ?? '';
$password = $_POST['password'] ?? '';

// validasi kosong
if (empty($email) || empty($password)) {
    echo json_encode([
        "status" => "failed",
        "message" => "Email atau password kosong"
    ]);
    exit;
}

// ambil user berdasarkan email (prepared statement, aman dari SQL injection)
$stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE email = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, "s", $email);
mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);
$data = mysqli_fetch_assoc($result);

$loginSuccess = false;

if ($data) {
    $storedPassword = $data['password'];

    // cek apakah password di DB sudah berupa bcrypt hash atau belum
    // hash bcrypt PHP selalu diawali "$2y$"
    $isHashed = str_starts_with($storedPassword, '$2y$');

    if ($isHashed) {
        // sudah hash -> cek normal
        $loginSuccess = password_verify($password, $storedPassword);
    } else {
        // masih plaintext (data lama) -> cek langsung
        $loginSuccess = ($password === $storedPassword);

        // kalau cocok, langsung migrasi ke hash biar ke depannya aman
        if ($loginSuccess) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);

            $updateStmt = mysqli_prepare($conn, "UPDATE users SET password = ? WHERE id = ?");
            mysqli_stmt_bind_param($updateStmt, "si", $newHash, $data['id']);
            mysqli_stmt_execute($updateStmt);
            mysqli_stmt_close($updateStmt);
        }
    }
}

if ($loginSuccess) {
    echo json_encode([
        "status" => "success",
        "role" => $data['role'],
        "username" => $data['username'],
        "email" => $data['email']
    ]);
} else {
    echo json_encode([
        "status" => "failed",
        "message" => "Email atau password salah"
    ]);
}

mysqli_stmt_close($stmt);
mysqli_close($conn);

?>