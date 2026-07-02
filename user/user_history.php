<?php
/**
 * ====================================================================
 * user_history.php -- HISTORI KUALITAS UDARA (sisi USER)
 * Lokasi file: /user/user_history.php
 * Read-only. Tidak ada action ambil_historis / refresh /
 * export ke laporan di sini -- itu murni wewenang admin.
 * ====================================================================
 * Action yang tersedia:
 * - list_lokasi  : daftar lokasi yang punya data histori
 *                  (diambil dari monitoring_histori, bukan monitoring)
 * - get_histori  : ambil data histori per lokasi, bisa difilter
 *                  tanggal_mulai dan tanggal_selesai (opsional)
 * ====================================================================
 */

// db.php ada di ROOT project, file ini ada di dalam folder user/
include __DIR__ . "/../db.php";

header("Content-Type: application/json");

$action = $_POST["action"] ?? "";
$tzWIB  = new DateTimeZone("Asia/Jakarta");

// =====================================================
// HELPER: ambil monitoring_id dari nama_lokasi
// =====================================================
function getMonitoringByNama($conn, $namaLokasi) {
    $namaEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $result  = mysqli_query($conn, "SELECT * FROM monitoring WHERE nama_lokasi='$namaEsc' LIMIT 1");
    return $result ? mysqli_fetch_assoc($result) : null;
}

// =====================================================
// LIST_LOKASI -- daftar lokasi yang SUDAH punya data
// histori di monitoring_histori, supaya user tidak bisa
// memilih lokasi yang hasilnya pasti kosong.
// =====================================================
if ($action == "list_lokasi") {
    $q = mysqli_query($conn, "
        SELECT DISTINCT m.nama_lokasi
        FROM monitoring_histori mh
        JOIN monitoring m ON m.id = mh.monitoring_id
        ORDER BY m.nama_lokasi ASC
    ");
    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = ["nama_lokasi" => $r["nama_lokasi"]];
    }
    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

// =====================================================
// GET_HISTORI -- ambil data histori per lokasi.
// Parameter POST:
//   nama_lokasi    : wajib
//   tanggal_mulai  : opsional (format Y-m-d), default 7 hari lalu
//   tanggal_selesai: opsional (format Y-m-d), default hari ini
//
// Response mengembalikan:
//   data    : list baris histori (waktu, aqi, pm25, pm10, co, no2, so2, o3)
//   ringkasan: { aqi_rata, aqi_tertinggi, aqi_terendah, kondisi_dominan }
// =====================================================
if ($action == "get_histori") {
    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");

    if ($namaLokasi === "") {
        echo json_encode(["status" => false, "message" => "nama_lokasi tidak valid"]);
        exit;
    }

    $monitoring = getMonitoringByNama($conn, $namaLokasi);
    if (!$monitoring) {
        echo json_encode(["status" => false, "message" => "Lokasi \"$namaLokasi\" tidak ditemukan"]);
        exit;
    }
    $monitoringId = (int) $monitoring["id"];

    // Rentang tanggal -- default 7 hari ke belakang dari hari ini (WIB)
    $sekarang       = new DateTime("now", $tzWIB);
    $defaultMulai   = (clone $sekarang)->modify("-6 days")->format("Y-m-d");
    $defaultSelesai = $sekarang->format("Y-m-d");

    $tanggalMulai   = trim($_POST["tanggal_mulai"]   ?? $defaultMulai);
    $tanggalSelesai = trim($_POST["tanggal_selesai"] ?? $defaultSelesai);

    // Validasi format tanggal sederhana
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalMulai))   $tanggalMulai   = $defaultMulai;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalSelesai)) $tanggalSelesai = $defaultSelesai;

    $mulaiEsc   = mysqli_real_escape_string($conn, $tanggalMulai   . " 00:00:00");
    $selesaiEsc = mysqli_real_escape_string($conn, $tanggalSelesai . " 23:59:59");

    $q = mysqli_query($conn, "
        SELECT
            mh.id,
            mh.waktu,
            mh.aqi,
            mh.pm25,
            mh.pm10,
            mh.co,
            mh.no2,
            mh.so2,
            mh.o3
        FROM monitoring_histori mh
        WHERE mh.monitoring_id = $monitoringId
          AND mh.waktu BETWEEN '$mulaiEsc' AND '$selesaiEsc'
        ORDER BY mh.waktu ASC
    ");

    $rows = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $rows[] = [
            "id"    => $r["id"],
            "waktu" => $r["waktu"],
            "aqi"   => (float) $r["aqi"],
            "pm25"  => (float) $r["pm25"],
            "pm10"  => (float) $r["pm10"],
            "co"    => (float) $r["co"],
            "no2"   => (float) $r["no2"],
            "so2"   => (float) $r["so2"],
            "o3"    => (float) $r["o3"],
        ];
    }

    if (empty($rows)) {
        echo json_encode([
            "status"    => true,
            "data"      => [],
            "ringkasan" => null,
            "message"   => "Tidak ada data pada rentang tanggal ini",
        ]);
        exit;
    }

    // Hitung ringkasan statistik
    $aqiValues  = array_column($rows, "aqi");
    $aqiRata    = round(array_sum($aqiValues) / count($aqiValues), 1);
    $aqiMax     = max($aqiValues);
    $aqiMin     = min($aqiValues);

    // Kondisi dominan: hitung frekuensi kategori lalu ambil yang terbanyak
    function kategoriAqi($aqi) {
        if ($aqi <= 50)  return "Baik";
        if ($aqi <= 100) return "Sedang";
        if ($aqi <= 150) return "Tidak sehat (SG)";
        if ($aqi <= 200) return "Tidak sehat";
        if ($aqi <= 300) return "Sangat tidak sehat";
        return "Berbahaya";
    }

    $frekuensi = [];
    foreach ($aqiValues as $aqi) {
        $kat = kategoriAqi((float)$aqi);
        $frekuensi[$kat] = ($frekuensi[$kat] ?? 0) + 1;
    }
    arsort($frekuensi);
    $kondisiDominan = array_key_first($frekuensi);

    echo json_encode([
        "status" => true,
        "data"   => $rows,
        "ringkasan" => [
            "aqi_rata"        => $aqiRata,
            "aqi_tertinggi"   => $aqiMax,
            "aqi_terendah"    => $aqiMin,
            "kondisi_dominan" => $kondisiDominan,
            "jumlah_data"     => count($rows),
        ],
    ]);
    exit;
}

echo json_encode(["status" => false, "message" => "Action tidak valid"]);