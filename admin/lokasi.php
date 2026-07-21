<?php
// Prevent PHP warnings/errors from cluttering JSON output
error_reporting(E_ALL);
ini_set('display_errors', 0);

// Clean/Start output buffer
ob_start();

include __DIR__ . "/../db.php"; // lokasi.php
include "notifikasi_helper.php"; // helper notifikasi

header("Content-Type: application/json");

// Helper function untuk response JSON bersih
function sendJsonResponse($data) {
    ob_clean(); // Hapus semua output PHP/HTML sebelumnya
    echo json_encode($data);
    exit;
}

$action = $_POST["action"] ?? "";

// =====================================
// CARI KOORDINAT (via OpenWeather Geocoding API)
// =====================================
if ($action == "cari_koordinat") {

    $nama = trim($_POST["nama"] ?? "");

    if ($nama == "") {
        sendJsonResponse([
            "status" => false,
            "message" => "Nama lokasi wajib diisi"
        ]);
    }

    $apiKey = "c77415289cf5b9d2cd3fcae53effa2d6";
    $geoUrl = "https://api.openweathermap.org/geo/1.0/direct?q=" . urlencode($nama) . "&limit=5&appid=" . $apiKey;

    $geoResponse = @file_get_contents($geoUrl);

    if (!$geoResponse) {
        sendJsonResponse([
            "status" => false,
            "message" => "Gagal menghubungi layanan pencarian lokasi"
        ]);
    }

    $geo = json_decode($geoResponse, true);

    if (empty($geo)) {
        kirim_notifikasi($conn, [
            "tipe"        => "PENCARIAN_GAGAL",
            "severity"    => "INFO",
            "judul"       => "Pencarian lokasi tidak ditemukan",
            "pesan"       => "Pencarian untuk \"$nama\" tidak menemukan hasil. Periksa kembali penulisan nama lokasi.",
            "nama_lokasi" => $nama,
            "sumber"      => "lokasi.php (cari_koordinat)",
        ]);

        sendJsonResponse([
            "status" => false,
            "message" => "Lokasi \"$nama\" tidak ditemukan"
        ]);
    }

    $hasil = [];

    foreach ($geo as $g) {
        $label = $g["name"] ?? "";

        if (!empty($g["state"])) {
            $label .= ", " . $g["state"];
        }

        if (!empty($g["country"])) {
            $label .= ", " . $g["country"];
        }

        $hasil[] = [
            "nama" => $g["name"] ?? "",
            "label" => $label,
            "latitude" => $g["lat"] ?? null,
            "longitude" => $g["lon"] ?? null,
        ];
    }

    sendJsonResponse([
        "status" => true,
        "data" => $hasil
    ]);
}

// =====================================
// TAMBAH LOKASI
// =====================================
if ($action == "tambah") {

    $nama = trim($_POST["nama"] ?? "");
    $latitude = $_POST["latitude"] ?? "";
    $longitude = $_POST["longitude"] ?? "";
    $status = $_POST["status"] ?? "aktif";

    if ($nama == "" || $latitude == "" || $longitude == "") {
        sendJsonResponse([
            "status" => false,
            "message" => "Nama, latitude, dan longitude wajib diisi"
        ]);
    }

    if (!is_numeric($latitude) || !is_numeric($longitude)) {
        sendJsonResponse([
            "status" => false,
            "message" => "Latitude/longitude harus berupa angka"
        ]);
    }

    if ($status != "aktif" && $status != "nonaktif") {
        $status = "aktif";
    }

    $cekNama = mysqli_real_escape_string($conn, $nama);
    $cek = mysqli_query($conn, "SELECT id FROM lokasi WHERE nama='$cekNama'");

    if (mysqli_num_rows($cek) > 0) {
        sendJsonResponse([
            "status" => false,
            "message" => "Nama lokasi sudah terdaftar"
        ]);
    }

    $namaEsc = mysqli_real_escape_string($conn, $nama);
    $latitudeEsc = mysqli_real_escape_string($conn, $latitude);
    $longitudeEsc = mysqli_real_escape_string($conn, $longitude);
    $statusEsc = mysqli_real_escape_string($conn, $status);

    mysqli_query($conn, "
        INSERT INTO lokasi (nama, latitude, longitude, status, created_at)
        VALUES ('$namaEsc', '$latitudeEsc', '$longitudeEsc', '$statusEsc', NOW())
    ");

    $newId = mysqli_insert_id($conn);

    sendJsonResponse([
        "status" => true,
        "message" => "Lokasi berhasil ditambahkan",
        "data" => [
            "id" => $newId,
            "nama" => $nama,
            "latitude" => $latitude,
            "longitude" => $longitude,
            "status" => $status
        ]
    ]);
}

// =====================================
// LIST LOKASI
// =====================================
if ($action == "list") {

    $search = trim($_POST["search"] ?? "");
    $status = trim($_POST["status"] ?? "");

    $query = "SELECT * FROM lokasi WHERE 1=1";

    if ($search != "") {
        $searchEsc = mysqli_real_escape_string($conn, $search);
        $query .= " AND nama LIKE '%$searchEsc%'";
    }

    if ($status == "aktif" || $status == "nonaktif") {
        $statusEsc = mysqli_real_escape_string($conn, $status);
        $query .= " AND status='$statusEsc'";
    }

    $query .= " ORDER BY nama ASC";

    $q = mysqli_query($conn, $query);

    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }

    sendJsonResponse([
        "status" => true,
        "data" => $data
    ]);
}

// =====================================
// DETAIL 1 LOKASI
// =====================================
if ($action == "detail") {

    $id = $_POST["id"] ?? "";

    if ($id == "") {
        sendJsonResponse([
            "status" => false,
            "message" => "ID wajib diisi"
        ]);
    }

    $idEsc = mysqli_real_escape_string($conn, $id);

    $q = mysqli_query($conn, "SELECT * FROM lokasi WHERE id='$idEsc'");
    $r = mysqli_fetch_assoc($q);

    if (!$r) {
        sendJsonResponse([
            "status" => false,
            "message" => "Lokasi tidak ditemukan"
        ]);
    }

    sendJsonResponse([
        "status" => true,
        "data" => $r
    ]);
}

// =====================================
// UPDATE LOKASI
// =====================================
if ($action == "update") {

    $id = $_POST["id"] ?? "";

    if ($id == "") {
        sendJsonResponse([
            "status" => false,
            "message" => "ID wajib diisi"
        ]);
    }

    $idEsc = mysqli_real_escape_string($conn, $id);

    $cek = mysqli_query($conn, "SELECT * FROM lokasi WHERE id='$idEsc'");
    $existing = mysqli_fetch_assoc($cek);

    if (!$existing) {
        sendJsonResponse([
            "status" => false,
            "message" => "Lokasi tidak ditemukan"
        ]);
    }

    $namaInput = trim($_POST["nama"] ?? $existing["nama"]);

    if ($namaInput === "") {
        sendJsonResponse([
            "status" => false,
            "message" => "Nama lokasi tidak boleh kosong"
        ]);
    }

    $nama = $namaInput;
    $latitude = $_POST["latitude"] ?? $existing["latitude"];

    if ($latitude === "" || !is_numeric($latitude)) {
        sendJsonResponse([
            "status" => false,
            "message" => "Latitude harus berupa angka"
        ]);
    }

    $longitude = $_POST["longitude"] ?? $existing["longitude"];

    if ($longitude === "" || !is_numeric($longitude)) {
        sendJsonResponse([
            "status" => false,
            "message" => "Longitude harus berupa angka"
        ]);
    }

    $status = $_POST["status"] ?? $existing["status"];

    if ($status != "aktif" && $status != "nonaktif") {
        $status = $existing["status"];
    }

    $cekNamaEsc = mysqli_real_escape_string($conn, $nama);
    $cekDup = mysqli_query($conn, "SELECT id FROM lokasi WHERE nama='$cekNamaEsc' AND id != '$idEsc'");

    if (mysqli_num_rows($cekDup) > 0) {
        sendJsonResponse([
            "status" => false,
            "message" => "Nama lokasi sudah dipakai oleh lokasi lain"
        ]);
    }

    $namaEsc = mysqli_real_escape_string($conn, $nama);
    $latitudeEsc = mysqli_real_escape_string($conn, $latitude);
    $longitudeEsc = mysqli_real_escape_string($conn, $longitude);
    $statusEsc = mysqli_real_escape_string($conn, $status);

    mysqli_query($conn, "
        UPDATE lokasi
        SET nama='$namaEsc', latitude='$latitudeEsc', longitude='$longitudeEsc', status='$statusEsc'
        WHERE id='$idEsc'
    ");

    sendJsonResponse([
        "status" => true,
        "message" => "Lokasi berhasil diperbarui"
    ]);
}

// =====================================
// UPDATE AQI + PARAMETER
// =====================================
if ($action == "update_aqi") {

    $id = $_POST["id"] ?? "";
    $aqi = $_POST["aqi"] ?? "";

    if ($id == "" || $aqi == "") {
        sendJsonResponse([
            "status" => false,
            "message" => "ID dan AQI wajib diisi"
        ]);
    }

    $idEsc = mysqli_real_escape_string($conn, $id);
    $aqiEsc = mysqli_real_escape_string($conn, $aqi);

    $setParts = ["aqi='$aqiEsc'", "update_terakhir=NOW()"];

    foreach (["pm25", "pm10", "co", "no2", "so2", "o3"] as $param) {
        if (isset($_POST[$param]) && $_POST[$param] !== "") {
            $val = mysqli_real_escape_string($conn, $_POST[$param]);
            $setParts[] = "$param='$val'";
        }
    }

    $setClause = implode(", ", $setParts);

    mysqli_query($conn, "UPDATE lokasi SET $setClause WHERE id='$idEsc'");

    sendJsonResponse([
        "status" => true,
        "message" => "AQI lokasi berhasil diperbarui"
    ]);
}

// =====================================
// AMBIL DATA TERVALIDASI
// =====================================
if ($action == "ambil_data") {

    $id = $_POST["id"] ?? "";

    if ($id == "") {
        sendJsonResponse([
            "status" => false,
            "message" => "ID lokasi wajib diisi"
        ]);
    }

    $idEsc = mysqli_real_escape_string($conn, $id);

    $lokasiResult = mysqli_query($conn, "SELECT * FROM lokasi WHERE id='$idEsc'");
    $lokasiRow = $lokasiResult ? mysqli_fetch_assoc($lokasiResult) : null;

    if (!$lokasiRow) {
        sendJsonResponse([
            "status" => false,
            "message" => "Lokasi tidak ditemukan"
        ]);
    }

    $namaLokasiEsc = mysqli_real_escape_string($conn, $lokasiRow["nama"]);

    $dataResult = mysqli_query($conn, "
        SELECT * FROM kualitas_udara
        WHERE nama_lokasi='$namaLokasiEsc' AND status='Valid'
        ORDER BY created_at DESC, id DESC
        LIMIT 1
    ");

    $dataRow = $dataResult ? mysqli_fetch_assoc($dataResult) : null;

    if (!$dataRow) {
        sendJsonResponse([
            "status" => false,
            "message" => "Belum ada data tervalidasi (status Valid) yang siap diambil untuk lokasi \"" . $lokasiRow["nama"] . "\""
        ]);
    }

    $aqi  = mysqli_real_escape_string($conn, $dataRow["aqi"]  ?? 0);
    $pm25 = mysqli_real_escape_string($conn, $dataRow["pm25"] ?? 0);
    $pm10 = mysqli_real_escape_string($conn, $dataRow["pm10"] ?? 0);
    $co   = mysqli_real_escape_string($conn, $dataRow["co"]   ?? 0);
    $no2  = mysqli_real_escape_string($conn, $dataRow["no2"]  ?? 0);
    $so2  = mysqli_real_escape_string($conn, $dataRow["so2"]  ?? 0);
    $o3   = mysqli_real_escape_string($conn, $dataRow["o3"]   ?? 0);

    mysqli_query($conn, "
        UPDATE lokasi SET
            aqi = '$aqi',
            pm25 = '$pm25',
            pm10 = '$pm10',
            co = '$co',
            no2 = '$no2',
            so2 = '$so2',
            o3 = '$o3',
            update_terakhir = NOW()
        WHERE id = '$idEsc'
    ");

    $dataId = mysqli_real_escape_string($conn, $dataRow["id"]);

    mysqli_query($conn, "UPDATE kualitas_udara SET status='Diambil' WHERE id='$dataId'");

    sendJsonResponse([
        "status" => true,
        "message" => "Data berhasil diambil dan diterapkan ke lokasi \"" . $lokasiRow["nama"] . "\"",
        "data" => [
            "aqi" => $aqi,
            "pm25" => $pm25,
            "pm10" => $pm10,
            "co" => $co,
            "no2" => $no2,
            "so2" => $so2,
            "o3" => $o3
        ]
    ]);
}

// =====================================
// HAPUS LOKASI
// =====================================
if ($action == "hapus") {

    $id = $_POST["id"] ?? "";

    if ($id == "") {
        sendJsonResponse([
            "status" => false,
            "message" => "ID wajib diisi"
        ]);
    }

    $idEsc = mysqli_real_escape_string($conn, $id);

    $cek = mysqli_query($conn, "SELECT id FROM lokasi WHERE id='$idEsc'");

    if (mysqli_num_rows($cek) == 0) {
        sendJsonResponse([
            "status" => false,
            "message" => "Lokasi tidak ditemukan"
        ]);
    }

    mysqli_query($conn, "DELETE FROM lokasi WHERE id='$idEsc'");

    sendJsonResponse([
        "status" => true,
        "message" => "Lokasi berhasil dihapus"
    ]);
}

sendJsonResponse([
    "status" => false,
    "message" => "Action tidak valid"
]);