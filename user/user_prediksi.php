<?php
/**
 * ====================================================================
 * user_prediksi.php -- FITUR PREDIKSI KUALITAS UDARA (sisi USER)
 * Lokasi file: /user/user_prediksi.php
 * Read-only. Tidak ada logic training Decision Tree di sini --
 * itu murni tugas admin (lihat /admin/prediksi.php).
 * ====================================================================
 * Action yang tersedia:
 * - get_prediksi : ambil hasil prediksi (per slot jam) + info akurasi
 *                  model utk 1 lokasi tertentu
 * - list_user    : daftar lokasi yang SUDAH punya hasil prediksi
 *                  (dropdown pemilih lokasi di sisi user)
 *
 * Kedua action ini hanya MEMBACA dari tabel monitoring,
 * monitoring_prediksi, dan model_prediksi -- tidak pernah menulis.
 * ====================================================================
 */

// db.php ada di ROOT project (sejajar dengan folder admin/auth/user),
// sedangkan file ini ada di dalam folder user/, jadi naik 1 level dulu.
include __DIR__ . "/../db.php";

header("Content-Type: application/json");

$action = $_POST["action"] ?? "";
$tzWIB  = new DateTimeZone("Asia/Jakarta");

// =====================================================
// HELPER: ambil 1 row monitoring by nama_lokasi
// =====================================================
function getMonitoringByNama($conn, $namaLokasi) {
    $namaEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $result  = mysqli_query($conn, "SELECT * FROM monitoring WHERE nama_lokasi='$namaEsc' LIMIT 1");
    return $result ? mysqli_fetch_assoc($result) : null;
}

// =====================================================
// GET_PREDIKSI -- ambil hasil prediksi + metadata model (dicari
// lewat monitoring_id) buat ditampilkan ke user.
// Sama persis logicnya dengan get_prediksi di admin/prediksi.php,
// supaya hasil yang dilihat user identik dengan yang dilihat admin.
// =====================================================
if ($action == "get_prediksi") {
    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");

    if ($namaLokasi === "") {
        echo json_encode(["status" => false, "message" => "nama_lokasi tidak valid"]);
        exit;
    }

    $monitoring = getMonitoringByNama($conn, $namaLokasi);
    if (!$monitoring) {
        echo json_encode(["status" => false, "message" => "Lokasi \"$namaLokasi\" belum ada di monitoring"]);
        exit;
    }
    $monitoringId = (int) $monitoring["id"];

    $resultModel = mysqli_query($conn, "
        SELECT target, mape, akurasi, jumlah_data_latih, status, trained_at
        FROM model_prediksi
        WHERE monitoring_id = $monitoringId
    ");
    $modelPerTarget = [];
    while ($r = mysqli_fetch_assoc($resultModel)) {
        $modelPerTarget[$r["target"]] = $r;
    }

    // tanggal sekarang (WIB) dipakai sebagai batas bawah, supaya slot
    // jam hari ini yang sudah lewat tidak ditampilkan ulang
    $sekarangWib = (new DateTime("now", $tzWIB))->format("Y-m-d H:i:s");

    $resultPrediksi = mysqli_query($conn, "
        SELECT * FROM monitoring_prediksi
        WHERE monitoring_id = $monitoringId AND tanggal >= '$sekarangWib'
        ORDER BY tanggal ASC
    ");

    $prediksi = [];
    while ($r = mysqli_fetch_assoc($resultPrediksi)) {
        $prediksi[] = $r;
    }

    echo json_encode([
        "status" => true,
        "model"  => (object) $modelPerTarget,
        "data"   => $prediksi,
    ]);
    exit;
}

// =====================================================
// LIST_USER -- daftar lokasi utk dropdown di sisi USER.
// Hanya lokasi yang SUDAH punya hasil prediksi (ada baris
// di monitoring_prediksi), supaya user tidak bisa memilih
// lokasi yang hasilnya pasti kosong.
// =====================================================
if ($action == "list_user") {
    $q = mysqli_query($conn, "
        SELECT DISTINCT nama_lokasi
        FROM monitoring_prediksi
        ORDER BY nama_lokasi ASC
    ");
    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }
    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

echo json_encode(["status" => false, "message" => "Action tidak valid"]);