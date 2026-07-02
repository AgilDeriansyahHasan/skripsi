<?php

include __DIR__ . "/../db.php"; //lokasi.php
include "notifikasi_helper.php"; // <-- TAMBAHAN: helper notifikasi

header("Content-Type: application/json");

$action =
$_POST["action"] ?? "";

if ($action == "cari_koordinat") {

$nama =
trim(
$_POST["nama"] ?? ""
);

if ($nama == "") {

echo json_encode([
"status"=>false,
"message"=>"Nama lokasi wajib diisi"
]);

exit;

}

$apiKey = "c77415289cf5b9d2cd3fcae53effa2d6";

$geoUrl = "https://api.openweathermap.org/geo/1.0/direct?q=" . urlencode($nama) . "&limit=5&appid=" . $apiKey;

$geoResponse = @file_get_contents($geoUrl);

if (!$geoResponse) {

echo json_encode([
"status"=>false,
"message"=>"Gagal menghubungi layanan pencarian lokasi"
]);

exit;

}

$geo = json_decode($geoResponse, true);

if (empty($geo)) {

// =====================================================
// TAMBAHAN: pencarian gagal -- dicatat sebagai notifikasi
// INFO (bukan WARNING/DANGER, karena ini cuma soal nama
// yang salah ketik, bukan masalah sistem). Anti-spam helper
// otomatis menahan kalau nama yang sama gagal berulang-ulang
// dalam waktu singkat.
// =====================================================
kirim_notifikasi($conn, [
    "tipe"        => "PENCARIAN_GAGAL",
    "severity"    => "INFO",
    "judul"       => "Pencarian lokasi tidak ditemukan",
    "pesan"       => "Pencarian untuk \"$nama\" tidak menemukan hasil. Periksa kembali penulisan nama lokasi.",
    "nama_lokasi" => $nama,
    "sumber"      => "lokasi.php (cari_koordinat)",
]);

echo json_encode([
"status"=>false,
"message"=>"Lokasi \"$nama\" tidak ditemukan"
]);

exit;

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

echo json_encode([

"status"=>true,

"data"=>$hasil

]);

exit;

}



// =====================================
// TAMBAH LOKASI
// =====================================

if ($action == "tambah") {

$nama =
trim(
$_POST["nama"] ?? ""
);

$latitude =
$_POST["latitude"] ?? "";

$longitude =
$_POST["longitude"] ?? "";

$status =
$_POST["status"] ?? "aktif";


if ($nama == "" || $latitude == "" || $longitude == "") {

echo json_encode([
"status"=>false,
"message"=>"Nama, latitude, dan longitude wajib diisi"
]);

exit;

}

if (!is_numeric($latitude) || !is_numeric($longitude)) {

echo json_encode([
"status"=>false,
"message"=>"Latitude/longitude harus berupa angka"
]);

exit;

}

if ($status != "aktif" && $status != "nonaktif") {

$status = "aktif";

}


$cekNama =
mysqli_real_escape_string(
$conn,
$nama
);

$cek =
mysqli_query(

$conn,

"SELECT id FROM lokasi WHERE nama='$cekNama'"

);

if (mysqli_num_rows($cek) > 0) {

echo json_encode([
"status"=>false,
"message"=>"Nama lokasi sudah terdaftar"
]);

exit;

}


$nama =
mysqli_real_escape_string(
$conn,
$nama
);

$latitude =
mysqli_real_escape_string(
$conn,
$latitude
);

$longitude =
mysqli_real_escape_string(
$conn,
$longitude
);


$status =
mysqli_real_escape_string(
$conn,
$status
);

mysqli_query(

$conn,

"

INSERT INTO lokasi(

nama,
latitude,
longitude,
status,
created_at

)

VALUES(

'$nama',
'$latitude',
'$longitude',
'$status',
NOW()

)

"

);

$newId =
mysqli_insert_id(
$conn
);


echo json_encode([

"status"=>true,

"message"=>"Lokasi berhasil ditambahkan",

"data"=>[

"id"=>$newId,

"nama"=>$nama,

"latitude"=>$latitude,

"longitude"=>$longitude,



"status"=>$status

]

]);

exit;

}



// =====================================
// LIST LOKASI (bisa filter search & status)
// =====================================

if ($action == "list") {

$search =
trim(
$_POST["search"] ?? ""
);

$status =
trim(
$_POST["status"] ?? ""
);

$query =
"SELECT * FROM lokasi WHERE 1=1";

if ($search != "") {

$search =
mysqli_real_escape_string(
$conn,
$search
);

$query .=
" AND nama LIKE '%$search%'";

}

if ($status == "aktif" || $status == "nonaktif") {

$status =
mysqli_real_escape_string(
$conn,
$status
);

$query .=
" AND status='$status'";

}

$query .=
" ORDER BY nama ASC";

$q =
mysqli_query(

$conn,

$query

);

$data=[];

while(
$r=
mysqli_fetch_assoc(
$q
)
){

$data[]=$r;

}

echo json_encode([

"status"=>true,

"data"=>$data

]);

exit;

}



// =====================================
// DETAIL 1 LOKASI
// =====================================

if ($action == "detail") {

$id =
$_POST["id"] ?? "";

if ($id == "") {

echo json_encode([
"status"=>false,
"message"=>"ID wajib diisi"
]);

exit;

}

$id =
mysqli_real_escape_string(
$conn,
$id
);

$q =
mysqli_query(

$conn,

"SELECT * FROM lokasi WHERE id='$id'"

);

$r =
mysqli_fetch_assoc(
$q
);

if (!$r) {

echo json_encode([
"status"=>false,
"message"=>"Lokasi tidak ditemukan"
]);

exit;

}

echo json_encode([

"status"=>true,

"data"=>$r

]);

exit;

}



// =====================================
// UPDATE LOKASI
// =====================================

if ($action == "update") {

$id =
$_POST["id"] ?? "";

if ($id == "") {

echo json_encode([
"status"=>false,
"message"=>"ID wajib diisi"
]);

exit;

}

$id =
mysqli_real_escape_string(
$conn,
$id
);


$cek =
mysqli_query(

$conn,

"SELECT * FROM lokasi WHERE id='$id'"

);

$existing =
mysqli_fetch_assoc(
$cek
);

if (!$existing) {

echo json_encode([
"status"=>false,
"message"=>"Lokasi tidak ditemukan"
]);

exit;

}


$namaInput = trim($_POST["nama"] ?? $existing["nama"]);

if ($namaInput === "") {

echo json_encode([
"status"=>false,
"message"=>"Nama lokasi tidak boleh kosong"
]);

exit;

}

$nama = $namaInput;

$latitude =
$_POST["latitude"] ?? $existing["latitude"];

if ($latitude === "" || !is_numeric($latitude)) {

echo json_encode([
"status"=>false,
"message"=>"Latitude harus berupa angka"
]);

exit;

}

$longitude =
$_POST["longitude"] ?? $existing["longitude"];

if ($longitude === "" || !is_numeric($longitude)) {

echo json_encode([
"status"=>false,
"message"=>"Longitude harus berupa angka"
]);

exit;

}

$status =
$_POST["status"] ?? $existing["status"];

if ($status != "aktif" && $status != "nonaktif") {

$status = $existing["status"];

}


$cekNamaEsc =
mysqli_real_escape_string(
$conn,
$nama
);

$cekDup =
mysqli_query(

$conn,

"SELECT id FROM lokasi WHERE nama='$cekNamaEsc' AND id != '$id'"

);

if (mysqli_num_rows($cekDup) > 0) {

echo json_encode([
"status"=>false,
"message"=>"Nama lokasi sudah dipakai oleh lokasi lain"
]);

exit;

}

$nama =
mysqli_real_escape_string(
$conn,
$nama
);

$latitude =
mysqli_real_escape_string(
$conn,
$latitude
);

$longitude =
mysqli_real_escape_string(
$conn,
$longitude
);


$status =
mysqli_real_escape_string(
$conn,
$status
);

mysqli_query(

$conn,

"

UPDATE lokasi

SET
nama='$nama',
latitude='$latitude',
longitude='$longitude',
status='$status'

WHERE
id='$id'

"

);

echo json_encode([

"status"=>true,

"message"=>"Lokasi berhasil diperbarui"

]);

exit;

}



// =====================================
// UPDATE AQI + PARAMETER (dipanggil dari pipeline OpenWeather/Validasi)
// =====================================

if ($action == "update_aqi") {

$id =
$_POST["id"] ?? "";

$aqi =
$_POST["aqi"] ?? "";

if ($id == "" || $aqi == "") {

echo json_encode([
"status"=>false,
"message"=>"ID dan AQI wajib diisi"
]);

exit;

}

$id =
mysqli_real_escape_string(
$conn,
$id
);

$aqi =
mysqli_real_escape_string(
$conn,
$aqi
);

$setParts = ["aqi='$aqi'", "update_terakhir=NOW()"];

foreach (["pm25", "pm10", "co", "no2", "so2", "o3"] as $param) {
    if (isset($_POST[$param]) && $_POST[$param] !== "") {
        $val = mysqli_real_escape_string($conn, $_POST[$param]);
        $setParts[] = "$param='$val'";
    }
}

$setClause = implode(", ", $setParts);

mysqli_query(

$conn,

"

UPDATE lokasi

SET
$setClause

WHERE
id='$id'

"

);

echo json_encode([

"status"=>true,

"message"=>"AQI lokasi berhasil diperbarui"

]);

exit;

}



// =====================================
// HAPUS LOKASI
// =====================================

if ($action == "hapus") {

$id =
$_POST["id"] ?? "";

if ($id == "") {

echo json_encode([
"status"=>false,
"message"=>"ID wajib diisi"
]);

exit;

}

$id =
mysqli_real_escape_string(
$conn,
$id
);

$cek =
mysqli_query(

$conn,

"SELECT id FROM lokasi WHERE id='$id'"

);

if (mysqli_num_rows($cek) == 0) {

echo json_encode([
"status"=>false,
"message"=>"Lokasi tidak ditemukan"
]);

exit;

}

mysqli_query(

$conn,

"DELETE FROM lokasi WHERE id='$id'"

);

echo json_encode([

"status"=>true,

"message"=>"Lokasi berhasil dihapus"

]);

exit;

}



// =====================================
// ACTION TIDAK VALID
// =====================================

echo json_encode([

"status"=>false,

"message"=>"Action tidak valid"

]);

?>