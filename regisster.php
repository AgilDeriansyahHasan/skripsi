<?php

header("Content-Type: application/json");
include "db.php";

$username = $_POST['username'] ?? '';
$email = $_POST['email'] ?? '';
$password = $_POST['password'] ?? '';

$role = "user";

// =====================
// VALIDASI DASAR
// =====================
if ($username == "" || $email == "" || $password == "") {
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
// CEK DUPLICATE EMAIL
// =====================
$checkEmail = mysqli_query($conn, "SELECT * FROM users WHERE email='$email'");
if (mysqli_num_rows($checkEmail) > 0) {
    echo json_encode([
        "status" => "failed",
        "message" => "Email sudah terdaftar"
    ]);
    exit;
}

// =====================
// CEK DUPLICATE USERNAME
// =====================
$checkUsername = mysqli_query($conn, "SELECT * FROM users WHERE username='$username'");
if (mysqli_num_rows($checkUsername) > 0) {
    echo json_encode([
        "status" => "failed",
        "message" => "Username sudah dipakai"
    ]);
    exit;
}

// =====================
// HASH PASSWORD
// =====================
$hashedPassword = password_hash($password, PASSWORD_DEFAULT);

// =====================
// INSERT USER
// =====================
$query = mysqli_query($conn,
    "INSERT INTO users(username,email,password,role)
     VALUES('$username','$email','$hashedPassword','$role')"
);

if ($query) {
    echo json_encode([
        "status" => "success",
        "message" => "Register berhasil"
    ]);
} else {
    echo json_encode([
        "status" => "failed",
        "message" => "Register gagal"
    ]);
}