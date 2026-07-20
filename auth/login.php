<?php

header("Content-Type: application/json");

include __DIR__ . "/../db.php";

$email    = $_POST['email'] ?? '';
$password = $_POST['password'] ?? '';

if (empty($email) || empty($password)) {
    echo json_encode([
        "status"  => "failed",
        "message" => "Email atau password kosong"
    ]);
    exit;
}

$stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE email = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, "s", $email);
mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);
$data   = mysqli_fetch_assoc($result);

$loginSuccess = false;

if ($data) {
    $storedPassword = $data['password'];
    $isHashed       = str_starts_with($storedPassword, '$2y$');

    if ($isHashed) {
        $loginSuccess = password_verify($password, $storedPassword);
    } else {
        $loginSuccess = ($password === $storedPassword);
        if ($loginSuccess) {
            $newHash      = password_hash($password, PASSWORD_DEFAULT);
            $updateStmt   = mysqli_prepare($conn, "UPDATE users SET password = ? WHERE id = ?");
            mysqli_stmt_bind_param($updateStmt, "si", $newHash, $data['id']);
            mysqli_stmt_execute($updateStmt);
            mysqli_stmt_close($updateStmt);
        }
    }
}

if ($loginSuccess) {
    // Bangun foto_url jika ada
    $baseUrl = "http://192.168.1.6/pureair_api";
    $fotoUrl = !empty($data['foto'])
        ? $baseUrl . "/uploads/foto_profil/" . $data['foto']
        : null;

    echo json_encode([
        "status"   => "success",
        "id"       => (int) $data['id'],
        "role"     => $data['role'],
        "username" => $data['username'],
        "email"    => $data['email'],
        "foto_url" => $fotoUrl,          // ← tambahan
    ]);
} else {
    echo json_encode([
        "status"  => "failed",
        "message" => "Email atau password salah"
    ]);
}

mysqli_stmt_close($stmt);
mysqli_close($conn);
?>