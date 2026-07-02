<?php
/**
 * ====================================================================
 * logout.php -- CABUT TOKEN SAAT LOGOUT
 * Lokasi: /auth/logout.php
 * ====================================================================
 * Tanpa ini, kalau HP hilang setelah login, token lama masih tetap
 * berlaku selamanya di server meskipun Session.hapus() sudah membersihkan
 * data di HP. File ini memastikan token juga "dimatikan" di database.
 * ====================================================================
 */

include __DIR__ . "/../db.php";
include __DIR__ . "/../auth.php";

header("Content-Type: application/json");

$currentUser = requireAuth($conn); // pastikan yang logout memang pemilik token ini

$stmt = mysqli_prepare($conn, "UPDATE users SET token = NULL WHERE id = ?");
mysqli_stmt_bind_param($stmt, "i", $currentUser["id"]);
mysqli_stmt_execute($stmt);
mysqli_stmt_close($stmt);

echo json_encode(["status" => true, "message" => "Berhasil logout"]);