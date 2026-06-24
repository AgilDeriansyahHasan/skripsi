<?php

include "db.php"; //monitoring.php
include "notifikasi_helper.php"; // <-- TAMBAHAN: helper notifikasi

header("Content-Type: application/json");

$action = $_POST["action"] ?? ($_GET["action"] ?? "");

// =========================================================
// LIST SEMUA DATA MONITORING
// =========================================================
if ($action == "list") {
    $q = mysqli_query($conn, "SELECT * FROM monitoring ORDER BY id DESC");
    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }
    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

// =========================================================
// DETAIL 1 DATA MONITORING
// =========================================================
if ($action == "detail") {
    $id = $_POST["id"] ?? ($_GET["id"] ?? "");

    if ($id === "") {
        echo json_encode(["status" => false, "message" => "ID tidak valid"]);
        exit;
    }

    $idEsc = mysqli_real_escape_string($conn, $id);
    $q = mysqli_query($conn, "SELECT * FROM monitoring WHERE id='$idEsc' LIMIT 1");
    $row = $q ? mysqli_fetch_assoc($q) : null;

    if ($row) {
        echo json_encode(["status" => true, "data" => $row]);
    } else {
        echo json_encode(["status" => false, "message" => "Data tidak ditemukan"]);
    }
    exit;
}

// =========================================================
// TAMBAH DATA MONITORING MANUAL (opsional, biasanya otomatis dari sync)
// =========================================================
if ($action == "create") {
    $nama = trim($_POST["nama_lokasi"] ?? "");
    $lat  = $_POST["latitude"] ?? 0;
    $lon  = $_POST["longitude"] ?? 0;

    if ($nama === "") {
        echo json_encode(["status" => false, "message" => "Nama lokasi wajib diisi"]);
        exit;
    }

    $namaEsc = mysqli_real_escape_string($conn, $nama);
    $latEsc  = mysqli_real_escape_string($conn, $lat);
    $lonEsc  = mysqli_real_escape_string($conn, $lon);

    $cek = mysqli_query($conn, "SELECT id FROM monitoring WHERE nama_lokasi='$namaEsc' LIMIT 1");
    if ($cek && mysqli_num_rows($cek) > 0) {
        echo json_encode(["status" => false, "message" => "Lokasi sudah ada di monitoring"]);
        exit;
    }

    mysqli_query($conn, "
        INSERT INTO monitoring (nama_lokasi, latitude, longitude, status, created_at, updated_at)
        VALUES ('$namaEsc', '$latEsc', '$lonEsc', 'AKTIF', NOW(), NOW())
    ");

    echo json_encode(["status" => true, "message" => "Data monitoring berhasil ditambahkan", "id" => mysqli_insert_id($conn)]);
    exit;
}

// =========================================================
// UPDATE STATUS MONITORING (AKTIF / NONAKTIF)
// =========================================================
if ($action == "update_status") {
    $id     = $_POST["id"] ?? "";
    $status = $_POST["status"] ?? "AKTIF";

    if ($id === "") {
        echo json_encode(["status" => false, "message" => "ID tidak valid"]);
        exit;
    }

    $idEsc     = mysqli_real_escape_string($conn, $id);
    $statusEsc = mysqli_real_escape_string($conn, $status);

    // Ambil nama lokasi dulu sebelum update -- dipakai untuk notifikasi
    $cekLama = mysqli_query($conn, "SELECT nama_lokasi, status FROM monitoring WHERE id='$idEsc' LIMIT 1");
    $dataLama = $cekLama ? mysqli_fetch_assoc($cekLama) : null;

    mysqli_query($conn, "UPDATE monitoring SET status='$statusEsc', updated_at=NOW() WHERE id='$idEsc'");

    // =====================================================
    // TAMBAHAN: kalau status berubah JADI nonaktif (bukan tetap
    // nonaktif), berarti ada sensor/lokasi yang baru saja berhenti
    // dipantau -- admin perlu tahu, soalnya ini bisa berarti datanya
    // berhenti masuk tanpa disadari.
    // =====================================================
    if ($dataLama && $statusEsc === "NONAKTIF" && $dataLama["status"] !== "NONAKTIF") {
        kirim_notifikasi($conn, [
            "tipe"        => "MONITORING_NONAKTIF",
            "severity"    => "WARNING",
            "judul"       => "Monitoring dinonaktifkan",
            "pesan"       => "Pemantauan untuk \"{$dataLama['nama_lokasi']}\" telah dinonaktifkan. Data dari lokasi ini tidak akan diperbarui sampai diaktifkan kembali.",
            "nama_lokasi" => $dataLama["nama_lokasi"],
            "sumber"      => "monitoring.php",
        ]);
    }

    echo json_encode(["status" => true, "message" => "Status monitoring berhasil diubah"]);
    exit;
}

// =========================================================
// HAPUS DATA MONITORING
// =========================================================
if ($action == "delete") {
    $id = $_POST["id"] ?? "";

    if ($id === "") {
        echo json_encode(["status" => false, "message" => "ID tidak valid"]);
        exit;
    }

    $idEsc = mysqli_real_escape_string($conn, $id);

    mysqli_query($conn, "UPDATE kualitas_udara SET monitoring_id=NULL WHERE monitoring_id='$idEsc'");

    $result = mysqli_query($conn, "DELETE FROM monitoring WHERE id='$idEsc'");

    if ($result && mysqli_affected_rows($conn) > 0) {
        echo json_encode(["status" => true, "message" => "Data monitoring berhasil dihapus"]);
    } else {
        echo json_encode(["status" => false, "message" => "Data tidak ditemukan atau gagal dihapus"]);
    }
    exit;
}

echo json_encode(["status" => false, "message" => "Action tidak valid"]);
?>