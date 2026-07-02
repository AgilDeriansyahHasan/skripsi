<?php //users.php
include __DIR__ . "/../db.php";

$action = $_POST['action'] ?? '';

if ($action == "get") {
    $result = mysqli_query($conn, "SELECT * FROM users");
    $data = [];

    while ($row = mysqli_fetch_assoc($result)) {
        $data[] = $row;
    }

    echo json_encode($data);
}

if ($action == "delete") {
    $id = $_POST['id'];

    mysqli_query($conn, "DELETE FROM users WHERE id='$id'");

    echo json_encode(["status" => "success"]);
}

if ($action == "update") {
    $id = $_POST['id'];
    $username = $_POST['username'];
    $email = $_POST['email'];
    $role = $_POST['role'];

    // cek role lama dulu, supaya role_updated_at hanya
    // ikut berubah kalau role-nya BENAR-BENAR beda dari sebelumnya
    $cek = mysqli_query($conn, "SELECT role FROM users WHERE id='$id'");
    $userLama = mysqli_fetch_assoc($cek);
    $roleBerubah = $userLama && $userLama['role'] !== $role;

    if ($roleBerubah) {
        mysqli_query($conn, "
            UPDATE users 
            SET username='$username', email='$email', role='$role', role_updated_at=NOW()
            WHERE id='$id'
        ");
    } else {
        mysqli_query($conn, "
            UPDATE users 
            SET username='$username', email='$email', role='$role'
            WHERE id='$id'
        ");
    }

    echo json_encode(["status" => "updated"]);
}
?>