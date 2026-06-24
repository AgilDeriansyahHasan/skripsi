<?php

header("Content-Type: application/json");

include "db.php";

// ambil data POST
$email = $_POST['email'] ?? '';
$password = $_POST['password'] ?? '';

// validasi kosong
if (
    empty($email) ||
    empty($password)
) {

    echo json_encode([
        "status" => "failed",
        "message" => "Email atau password kosong"
    ]);

    exit;
}

// query login
$query = mysqli_query(
    $conn,
    "SELECT * FROM users
    WHERE email='$email'
    AND password='$password'"
);

// ambil data
$data = mysqli_fetch_assoc($query);

// cek login
if ($data) {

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

?>