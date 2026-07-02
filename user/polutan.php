<?php

include __DIR__ . "/../db.php";

header("Content-Type: application/json");

$action = $_POST["action"] ?? "";

// =====================================================
// SEARCH -- cari daftar kota berdasarkan keyword
// dari tabel monitoring (nama_lokasi)
// =====================================================
if ($action == "search") {
    $keyword = trim($_POST["keyword"] ?? "");

    if ($keyword === "") {
        // Kalau keyword kosong, kembalikan semua lokasi
        $q = mysqli_query($conn, "
            SELECT id, nama_lokasi, latitude, longitude, status
            FROM monitoring
            ORDER BY nama_lokasi ASC
            LIMIT 30
        ");
    } else {
        $keywordEsc = mysqli_real_escape_string($conn, $keyword);
        $q = mysqli_query($conn, "
            SELECT id, nama_lokasi, latitude, longitude, status
            FROM monitoring
            WHERE nama_lokasi LIKE '%$keywordEsc%'
            ORDER BY nama_lokasi ASC
            LIMIT 20
        ");
    }

    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }

    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

// =====================================================
// GET_POLUTAN -- ambil data polutan terkini untuk 1 lokasi
// dari tabel monitoring (snapshot terakhir)
// =====================================================
if ($action == "get_polutan") {
    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");

    if ($namaLokasi === "") {
        echo json_encode(["status" => false, "message" => "nama_lokasi tidak boleh kosong"]);
        exit;
    }

    $namaEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $q = mysqli_query($conn, "
        SELECT
            id,
            nama_lokasi,
            latitude,
            longitude,
            aqi,
            pm25,
            pm10,
            co,
            no2,
            so2,
            o3,
            status,
            updated_at
        FROM monitoring
        WHERE nama_lokasi = '$namaEsc'
        LIMIT 1
    ");

    if (!$q || mysqli_num_rows($q) === 0) {
        echo json_encode(["status" => false, "message" => "Lokasi tidak ditemukan"]);
        exit;
    }

    $data = mysqli_fetch_assoc($q);
    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

echo json_encode(["status" => false, "message" => "Action tidak valid"]);