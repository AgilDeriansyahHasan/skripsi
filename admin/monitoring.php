<?php

include __DIR__ . "/../db.php";
include "notifikasi_helper.php"; // pastikan fungsi kirim_notifikasi() & cek_dan_notifikasi_aqi() ada di sini

header("Content-Type: application/json");

$action = $_POST["action"] ?? "";
$apiKey = "c77415289cf5b9d2cd3fcae53effa2d6";

$jamSampling = ["08:00", "12:00", "17:00", "20:00", "22:00"];
$tzWIB       = new DateTimeZone("Asia/Jakarta");
$tzUTC       = new DateTimeZone("UTC");

// =====================================================
// Helper: ambil 1 row monitoring by nama_lokasi
// =====================================================
function getMonitoringByNama($conn, $namaLokasi) {
    $namaEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $result  = mysqli_query($conn, "SELECT * FROM monitoring WHERE nama_lokasi='$namaEsc' LIMIT 1");
    return $result ? mysqli_fetch_assoc($result) : null;
}

// =====================================================
// Helper: ambil semua row histori 1 lokasi (JOIN ke monitoring
// supaya tiap row punya latitude/longitude/status, sesuai
// kontrak CatatanUdara.fromJson di Flutter)
// =====================================================
function getRiwayatByNama($conn, $namaLokasi) {
    $namaEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $q = mysqli_query($conn, "
        SELECT
            h.id            AS id,
            h.nama_lokasi   AS nama_lokasi,
            m.latitude      AS latitude,
            m.longitude     AS longitude,
            h.pm25          AS pm25,
            h.pm10          AS pm10,
            h.co            AS co,
            h.no2           AS no2,
            h.so2           AS so2,
            h.o3            AS o3,
            m.status        AS status,
            h.waktu         AS created_at
        FROM monitoring_histori h
        JOIN monitoring m ON m.id = h.monitoring_id
        WHERE h.nama_lokasi = '$namaEsc'
        ORDER BY h.waktu ASC
    ");

    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }
    return $data;
}

// =====================================================
// Helper: cari slot jam sampling terdekat dari sebuah waktu WIB
// (dipakai oleh action=refresh, supaya data current OpenWeather
// "menempel" ke salah satu slot 08/12/17/20/22, bukan numpuk
// dengan waktu acak)
// =====================================================
function slotTerdekat($jamSampling, DateTime $waktuWib) {
    $terbaik   = null;
    $selisihMin = PHP_INT_MAX;

    foreach ($jamSampling as $jam) {
        [$h, $m] = explode(":", $jam);
        $kandidat = clone $waktuWib;
        $kandidat->setTime((int)$h, (int)$m, 0);
        $selisih = abs($kandidat->getTimestamp() - $waktuWib->getTimestamp());
        if ($selisih < $selisihMin) {
            $selisihMin = $selisih;
            $terbaik    = $kandidat;
        }
    }
    return $terbaik;
}

// =====================================================
// Helper: simpan/update 1 baris ke monitoring_histori
// (upsert berdasarkan unique key monitoring_id + waktu)
// =====================================================
function simpanHistori($conn, $monitoringId, $namaLokasi, DateTime $waktuWib, $comp, $aqi) {
    $monitoringIdEsc = mysqli_real_escape_string($conn, $monitoringId);
    $namaLokasiEsc   = mysqli_real_escape_string($conn, $namaLokasi);
    $waktuEsc        = mysqli_real_escape_string($conn, $waktuWib->format("Y-m-d H:i:s"));
    $aqiEsc          = mysqli_real_escape_string($conn, $aqi ?? 0);
    $pm25Esc         = mysqli_real_escape_string($conn, $comp["pm2_5"] ?? 0);
    $pm10Esc         = mysqli_real_escape_string($conn, $comp["pm10"]  ?? 0);
    $coEsc           = mysqli_real_escape_string($conn, $comp["co"]    ?? 0);
    $no2Esc          = mysqli_real_escape_string($conn, $comp["no2"]   ?? 0);
    $so2Esc          = mysqli_real_escape_string($conn, $comp["so2"]   ?? 0);
    $o3Esc           = mysqli_real_escape_string($conn, $comp["o3"]    ?? 0);

    mysqli_query($conn, "
        INSERT INTO monitoring_histori (
            monitoring_id, nama_lokasi, waktu,
            aqi, pm25, pm10, co, no2, so2, o3, created_at
        ) VALUES (
            '$monitoringIdEsc', '$namaLokasiEsc', '$waktuEsc',
            '$aqiEsc', '$pm25Esc', '$pm10Esc', '$coEsc',
            '$no2Esc', '$so2Esc', '$o3Esc', NOW()
        )
        ON DUPLICATE KEY UPDATE
            aqi  = VALUES(aqi),
            pm25 = VALUES(pm25),
            pm10 = VALUES(pm10),
            co   = VALUES(co),
            no2  = VALUES(no2),
            so2  = VALUES(so2),
            o3   = VALUES(o3)
    ");
}

// =====================================================
// LIST -- daftar lokasi (dropdown). Sumber: tabel monitoring
// =====================================================
if ($action == "list") {
    $q = mysqli_query($conn, "SELECT * FROM monitoring ORDER BY nama_lokasi ASC");
    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }
    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

// =====================================================
// LIST_RIWAYAT -- ambil histori tersimpan untuk 1 lokasi (dari DB saja)
// =====================================================
if ($action == "list_riwayat") {
    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");

    if ($namaLokasi === "") {
        echo json_encode(["status" => false, "message" => "nama_lokasi tidak valid"]);
        exit;
    }

    $data = getRiwayatByNama($conn, $namaLokasi);
    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

// =====================================================
// AMBIL_HISTORIS -- fetch 14 hari (2 minggu) dari OpenWeather
// History API, simpan ke monitoring_histori, lalu balikan hasil
// gabungan dari DB.
//
// PERUBAHAN: sebelumnya 7 hari, sekarang 14 hari (2 minggu), supaya
// data historis yang terkumpul lebih memadai untuk training model
// prediksi (butuh tiap hari-dalam-minggu terwakili lebih dari 1x).
// =====================================================
if ($action == "ambil_historis") {
    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");

    if ($namaLokasi === "") {
        echo json_encode(["status" => false, "message" => "nama_lokasi tidak valid"]);
        exit;
    }

    $monitoring = getMonitoringByNama($conn, $namaLokasi);

    if (!$monitoring) {
        echo json_encode(["status" => false, "message" => "Lokasi \"$namaLokasi\" belum ada di monitoring. Validasi data dulu di halaman Validasi."]);
        exit;
    }

    $lat = $monitoring["latitude"];
    $lon = $monitoring["longitude"];

    // Fallback geocoding kalau lat/lon kosong
    if (empty($lat) || empty($lon)) {
        $geoUrl = "https://api.openweathermap.org/geo/1.0/direct?q="
            . urlencode($namaLokasi) . "&limit=1&appid=" . $apiKey;
        $geoResponse = @file_get_contents($geoUrl);

        if (!$geoResponse) {
            echo json_encode(["status" => false, "message" => "Gagal mengambil koordinat lokasi"]);
            exit;
        }

        $geo = json_decode($geoResponse, true);
        if (empty($geo)) {
            echo json_encode(["status" => false, "message" => "Lokasi tidak ditemukan di geocoding API"]);
            exit;
        }

        $lat = $geo[0]["lat"];
        $lon = $geo[0]["lon"];

        $latEsc = mysqli_real_escape_string($conn, $lat);
        $lonEsc = mysqli_real_escape_string($conn, $lon);
        mysqli_query($conn, "UPDATE monitoring SET latitude='$latEsc', longitude='$lonEsc' WHERE id='{$monitoring['id']}'");
    }

    $jumlahHari      = 14; // <-- PERUBAHAN: dari 7 jadi 14 hari (2 minggu)
    $targetWaktuList = [];

    for ($h = $jumlahHari; $h >= 1; $h--) {
        foreach ($jamSampling as $jam) {
            $tanggal = new DateTime("now", $tzWIB);
            $tanggal->modify("-$h day");
            [$jamH, $jamM] = explode(":", $jam);
            $tanggal->setTime((int)$jamH, (int)$jamM, 0);

            $utcClone = clone $tanggal;
            $utcClone->setTimezone($tzUTC);

            $targetWaktuList[] = [
                "wib"    => clone $tanggal,
                "utc_ts" => $utcClone->getTimestamp(),
            ];
        }
    }

    $utcTimestamps = array_column($targetWaktuList, "utc_ts");
    $rangeStart    = min($utcTimestamps) - 3600;
    $rangeEnd      = max($utcTimestamps) + 3600;

    $historyUrl = "https://api.openweathermap.org/data/2.5/air_pollution/history"
        . "?lat=$lat&lon=$lon&start=$rangeStart&end=$rangeEnd&appid=$apiKey";

    $response = @file_get_contents($historyUrl);

    if (!$response) {
        echo json_encode(["status" => false, "message" => "Gagal menghubungi API histori OpenWeather"]);
        exit;
    }

    $data = json_decode($response, true);

    if (!isset($data["list"]) || empty($data["list"])) {
        echo json_encode(["status" => false, "message" => "Data histori kosong dari API"]);
        exit;
    }

    $apiByTs = [];
    foreach ($data["list"] as $item) {
        $apiByTs[$item["dt"]] = $item;
    }

    $tersimpan    = 0;
    $aqiTertinggi = 0; // dipakai untuk notifikasi AQI setelah loop selesai

    foreach ($targetWaktuList as $target) {
        $targetTs        = $target["utc_ts"];
        $itemTerdekat    = null;
        $selisihTerkecil = PHP_INT_MAX;

        foreach ($apiByTs as $ts => $item) {
            $selisih = abs($ts - $targetTs);
            if ($selisih < $selisihTerkecil && $selisih <= 3600) {
                $selisihTerkecil = $selisih;
                $itemTerdekat    = $item;
            }
        }

        if (!$itemTerdekat) continue;

        $comp = $itemTerdekat["components"];
        $aqi  = $itemTerdekat["main"]["aqi"] ?? 0;
        $aqiTertinggi = max($aqiTertinggi, (int) $aqi);

        simpanHistori($conn, $monitoring["id"], $namaLokasi, $target["wib"], $comp, $aqi);
        $tersimpan++;
    }

    if ($tersimpan === 0) {
        echo json_encode(["status" => false, "message" => "Tidak ada data histori yang cocok dengan slot waktu sampling"]);
        exit;
    }

    // ===== NOTIFIKASI: histori berhasil diambil =====
    kirim_notifikasi($conn, [
        "tipe"        => "HISTORIS_DIAMBIL",
        "severity"    => "INFO",
        "judul"       => "Histori kualitas udara diperbarui",
        "pesan"       => "Data histori 14 hari (2 minggu) untuk $namaLokasi berhasil diambil ($tersimpan slot).",
        "nama_lokasi" => $namaLokasi,
        "sumber"      => "monitoring.php - ambil_historis",
        "data_tambahan" => ["jumlah_hari" => $jumlahHari, "jumlah_slot" => $tersimpan, "aqi_tertinggi" => $aqiTertinggi],
    ], 1); // anti-spam 1 jam, karena aksi ini biasanya dipicu manual dari halaman lokasi

    // ===== NOTIFIKASI: cek kalau AQI tertinggi selama 14 hari masuk kategori buruk =====
    cek_dan_notifikasi_aqi($conn, $namaLokasi, $aqiTertinggi, "monitoring.php - ambil_historis");

    $hasil = getRiwayatByNama($conn, $namaLokasi);
    echo json_encode(["status" => true, "message" => "Histori berhasil diambil ($tersimpan slot dari $jumlahHari hari)", "data" => $hasil]);
    exit;
}

// =====================================================
// REFRESH -- fetch data TERKINI (current) dari OpenWeather,
// tempelkan ke slot jam sampling terdekat hari ini, simpan ke
// monitoring_histori, dan sinkronkan snapshot di tabel monitoring.
// Dibatasi cooldown 10 menit biar ga spam API.
// =====================================================
if ($action == "refresh") {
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

    // Cooldown: kalau updated_at kurang dari 10 menit lalu, skip hit API
    $updatedAt = $monitoring["updated_at"] ?? null;
    if ($updatedAt) {
        $selisihMenit = (time() - strtotime($updatedAt)) / 60;
        if ($selisihMenit < 10) {
            $hasil = getRiwayatByNama($conn, $namaLokasi);
            echo json_encode([
                "status"  => true,
                "skipped" => true,
                "message" => "Data masih baru (diperbarui " . round($selisihMenit) . " menit lalu), belum perlu refresh",
                "data"    => $hasil,
            ]);
            exit;
        }
    }

    $lat = $monitoring["latitude"];
    $lon = $monitoring["longitude"];

    if (empty($lat) || empty($lon)) {
        echo json_encode(["status" => false, "message" => "Koordinat lokasi belum tersedia"]);
        exit;
    }

    $airUrl = "https://api.openweathermap.org/data/2.5/air_pollution?lat=$lat&lon=$lon&appid=$apiKey";
    $response = @file_get_contents($airUrl);

    if (!$response) {
        echo json_encode(["status" => false, "message" => "Gagal menghubungi API kualitas udara"]);
        exit;
    }

    $data = json_decode($response, true);

    if (!isset($data["list"][0])) {
        echo json_encode(["status" => false, "message" => "Data kosong dari API"]);
        exit;
    }

    $air  = $data["list"][0];
    $comp = $air["components"];
    $aqi  = $air["main"]["aqi"] ?? 0;

    // Simpan ke slot jam sampling terdekat hari ini
    $sekarangWib = new DateTime("now", $tzWIB);
    $slot        = slotTerdekat($jamSampling, $sekarangWib);
    simpanHistori($conn, $monitoring["id"], $namaLokasi, $slot, $comp, $aqi);

    // Sinkronkan snapshot terkini di tabel monitoring
    $aqiEsc  = mysqli_real_escape_string($conn, $aqi);
    $pm25Esc = mysqli_real_escape_string($conn, $comp["pm2_5"] ?? 0);
    $pm10Esc = mysqli_real_escape_string($conn, $comp["pm10"]  ?? 0);
    $coEsc   = mysqli_real_escape_string($conn, $comp["co"]    ?? 0);
    $no2Esc  = mysqli_real_escape_string($conn, $comp["no2"]   ?? 0);
    $so2Esc  = mysqli_real_escape_string($conn, $comp["so2"]   ?? 0);
    $o3Esc   = mysqli_real_escape_string($conn, $comp["o3"]    ?? 0);

    mysqli_query($conn, "
        UPDATE monitoring SET
            aqi = '$aqiEsc', pm25='$pm25Esc', pm10='$pm10Esc',
            co='$coEsc', no2='$no2Esc', so2='$so2Esc', o3='$o3Esc',
            updated_at = NOW()
        WHERE id = '{$monitoring['id']}'
    ");

    // ===== NOTIFIKASI: data terkini berhasil diperbarui =====
    kirim_notifikasi($conn, [
        "tipe"        => "DATA_TERKINI_DIPERBARUI",
        "severity"    => "INFO",
        "judul"       => "Data kualitas udara terkini diperbarui",
        "pesan"       => "Data terkini untuk $namaLokasi berhasil diperbarui (AQI: $aqi).",
        "nama_lokasi" => $namaLokasi,
        "sumber"      => "monitoring.php - refresh",
        "data_tambahan" => ["aqi" => $aqi],
    ], 1); // anti-spam 1 jam, supaya tidak numpuk meski refresh dipanggil tiap 10 menit

    // ===== NOTIFIKASI: cek kalau AQI terkini masuk kategori buruk =====
    cek_dan_notifikasi_aqi($conn, $namaLokasi, $aqi, "monitoring.php - refresh");

    $hasil = getRiwayatByNama($conn, $namaLokasi);
    echo json_encode([
        "status"  => true,
        "skipped" => false,
        "message" => "Data terkini berhasil diperbarui",
        "data"    => $hasil,
    ]);
    exit;
}

echo json_encode(["status" => false, "message" => "Action tidak valid"]);