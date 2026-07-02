<?php

session_start();

include __DIR__ . "/../db.php"; // user/user_peta.php -> naik satu folder ke root PUREAIR_API

header("Content-Type: application/json");

// =====================================================================
// user/user_peta.php
// Endpoint KHUSUS untuk aplikasi sisi user (bukan admin).
//
// Sengaja dipisah dari admin/lokasi.php supaya:
// - Tidak ada action tambah/update/hapus/update_aqi yang ter-expose
// - User biasa tidak bisa mengubah data master lokasi/AQI sama sekali
// - Lebih mudah diaudit: file ini murni "read + favorit", tidak lebih
//
// Action yang tersedia di sini:
//   - list            : daftar lokasi aktif (bisa search)
//   - detail          : detail 1 lokasi (harus aktif)
//   - nearest         : lokasi-lokasi terdekat dari koordinat user
//   - favorit_tambah  : tandai lokasi sebagai favorit
//   - favorit_hapus   : hapus tanda favorit
//   - favorit_list    : daftar lokasi favorit milik user
// =====================================================================

$action = $_POST["action"] ?? "";

/**
 * Helper kecil: ambil & validasi user_id yang sedang login.
 *
 * Diasumsikan auth/login.php menyimpan user_id ke $_SESSION saat
 * login berhasil (mis. $_SESSION['user_id'] = $row['id']).
 * Kalau belum ada, sebagai fallback masih menerima user_id dari
 * POST -- tapi sebaiknya dihapus setelah session auth aktif penuh,
 * supaya user tidak bisa mengaku-aku jadi user lain.
 */
function ambilUserId($conn)
{
    $userId = $_SESSION["user_id"] ?? ($_POST["user_id"] ?? "");
    if ($userId == "" || !is_numeric($userId)) {
        echo json_encode([
            "status" => false,
            "message" => "User tidak valid / belum login"
        ]);
        exit;
    }
    return mysqli_real_escape_string($conn, $userId);
}

// =====================================
// LIST LOKASI (hanya yang aktif)
// =====================================

if ($action == "list") {

    $search = trim($_POST["search"] ?? "");

    $query = "SELECT id, nama, latitude, longitude, status, aqi,
                     pm25, pm10, co, no2, so2, o3, update_terakhir
              FROM lokasi
              WHERE status = 'aktif'";

    if ($search != "") {
        $search = mysqli_real_escape_string($conn, $search);
        $query .= " AND nama LIKE '%$search%'";
    }

    $query .= " ORDER BY nama ASC";

    $q = mysqli_query($conn, $query);

    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }

    echo json_encode([
        "status" => true,
        "data" => $data
    ]);

    exit;
}

// =====================================
// DETAIL 1 LOKASI (hanya yang aktif)
// =====================================

if ($action == "detail") {

    $id = $_POST["id"] ?? "";

    if ($id == "") {
        echo json_encode([
            "status" => false,
            "message" => "ID wajib diisi"
        ]);
        exit;
    }

    $id = mysqli_real_escape_string($conn, $id);

    $q = mysqli_query(
        $conn,
        "SELECT id, nama, latitude, longitude, status, aqi,
                pm25, pm10, co, no2, so2, o3, update_terakhir
         FROM lokasi
         WHERE id='$id' AND status='aktif'"
    );

    $r = mysqli_fetch_assoc($q);

    if (!$r) {
        echo json_encode([
            "status" => false,
            "message" => "Lokasi tidak ditemukan"
        ]);
        exit;
    }

    echo json_encode([
        "status" => true,
        "data" => $r
    ]);

    exit;
}

// =====================================
// LOKASI TERDEKAT (dari koordinat user)
// =====================================

if ($action == "nearest") {

    $lat = $_POST["latitude"] ?? "";
    $lon = $_POST["longitude"] ?? "";
    $limit = $_POST["limit"] ?? 5;

    if ($lat == "" || $lon == "" || !is_numeric($lat) || !is_numeric($lon)) {
        echo json_encode([
            "status" => false,
            "message" => "Koordinat user tidak valid"
        ]);
        exit;
    }

    if (!is_numeric($limit) || $limit < 1 || $limit > 20) {
        $limit = 5;
    }

    $lat = mysqli_real_escape_string($conn, $lat);
    $lon = mysqli_real_escape_string($conn, $lon);
    $limit = (int) $limit;

    // Rumus Haversine langsung di query -- jarak dalam kilometer
    $query = "
        SELECT id, nama, latitude, longitude, status, aqi,
               pm25, pm10, co, no2, so2, o3, update_terakhir,
               (6371 * acos(
                    cos(radians($lat)) * cos(radians(latitude)) *
                    cos(radians(longitude) - radians($lon)) +
                    sin(radians($lat)) * sin(radians(latitude))
               )) AS jarak_km
        FROM lokasi
        WHERE status = 'aktif'
        ORDER BY jarak_km ASC
        LIMIT $limit
    ";

    $q = mysqli_query($conn, $query);

    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $r["jarak_km"] = round((float) $r["jarak_km"], 2);
        $data[] = $r;
    }

    echo json_encode([
        "status" => true,
        "data" => $data
    ]);

    exit;
}

// =====================================
// TAMBAH FAVORIT
// =====================================

if ($action == "favorit_tambah") {

    $userId = ambilUserId($conn);

    $lokasiId = $_POST["lokasi_id"] ?? "";

    if ($lokasiId == "") {
        echo json_encode([
            "status" => false,
            "message" => "ID lokasi wajib diisi"
        ]);
        exit;
    }

    $lokasiId = mysqli_real_escape_string($conn, $lokasiId);

    $cekLokasi = mysqli_query(
        $conn,
        "SELECT id FROM lokasi WHERE id='$lokasiId' AND status='aktif'"
    );

    if (mysqli_num_rows($cekLokasi) == 0) {
        echo json_encode([
            "status" => false,
            "message" => "Lokasi tidak ditemukan"
        ]);
        exit;
    }

    $cekFavorit = mysqli_query(
        $conn,
        "SELECT id FROM favorit_lokasi WHERE user_id='$userId' AND lokasi_id='$lokasiId'"
    );

    if (mysqli_num_rows($cekFavorit) > 0) {
        echo json_encode([
            "status" => true,
            "message" => "Lokasi sudah ada di favorit"
        ]);
        exit;
    }

    mysqli_query(
        $conn,
        "INSERT INTO favorit_lokasi (user_id, lokasi_id, created_at)
         VALUES ('$userId', '$lokasiId', NOW())"
    );

    echo json_encode([
        "status" => true,
        "message" => "Lokasi ditambahkan ke favorit"
    ]);

    exit;
}

// =====================================
// HAPUS FAVORIT
// =====================================

if ($action == "favorit_hapus") {

    $userId = ambilUserId($conn);

    $lokasiId = $_POST["lokasi_id"] ?? "";

    if ($lokasiId == "") {
        echo json_encode([
            "status" => false,
            "message" => "ID lokasi wajib diisi"
        ]);
        exit;
    }

    $lokasiId = mysqli_real_escape_string($conn, $lokasiId);

    mysqli_query(
        $conn,
        "DELETE FROM favorit_lokasi WHERE user_id='$userId' AND lokasi_id='$lokasiId'"
    );

    echo json_encode([
        "status" => true,
        "message" => "Lokasi dihapus dari favorit"
    ]);

    exit;
}

// =====================================
// LIST FAVORIT MILIK USER
// =====================================

if ($action == "favorit_list") {

    $userId = ambilUserId($conn);

    $query = "
        SELECT l.id, l.nama, l.latitude, l.longitude, l.status, l.aqi,
               l.pm25, l.pm10, l.co, l.no2, l.so2, l.o3, l.update_terakhir
        FROM favorit_lokasi f
        JOIN lokasi l ON l.id = f.lokasi_id
        WHERE f.user_id = '$userId' AND l.status = 'aktif'
        ORDER BY l.nama ASC
    ";

    $q = mysqli_query($conn, $query);

    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }

    echo json_encode([
        "status" => true,
        "data" => $data
    ]);

    exit;
}

// =====================================
// ACTION TIDAK VALID
// =====================================

echo json_encode([
    "status" => false,
    "message" => "Action tidak valid"
]);