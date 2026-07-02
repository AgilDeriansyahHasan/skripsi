<?php

include __DIR__ . "/../db.php"; //validasi.php
include "notifikasi_helper.php"; // <-- TAMBAHAN: helper notifikasi
header("Content-Type: application/json");

$action = $_POST["action"] ?? "";

if ($action == "get") {

    $lokasi = trim($_POST["lokasi"] ?? "Jakarta");
    $apiKey = "c77415289cf5b9d2cd3fcae53effa2d6";

    $geoUrl = "https://api.openweathermap.org/geo/1.0/direct?q=" . urlencode($lokasi) . "&limit=1&appid=" . $apiKey;
    $geoResponse = @file_get_contents($geoUrl);

    if (!$geoResponse) {
        echo json_encode(["status" => false, "message" => "Gagal mengambil lokasi"]);
        exit;
    }

    $geo = json_decode($geoResponse, true);

    if (empty($geo)) {
        echo json_encode(["status" => false, "message" => "Lokasi tidak ditemukan"]);
        exit;
    }

    $namaLokasi = $geo[0]["name"];
    $lat = $geo[0]["lat"];
    $lon = $geo[0]["lon"];

    $airUrl = "https://api.openweathermap.org/data/2.5/air_pollution?lat=$lat&lon=$lon&appid=$apiKey";
    $response = @file_get_contents($airUrl);

    if (!$response) {
        echo json_encode(["status" => false, "message" => "Gagal mengambil kualitas udara"]);
        exit;
    }

    $data = json_decode($response, true);

    if (!isset($data["list"][0])) {
        echo json_encode(["status" => false, "message" => "Data kosong"]);
        exit;
    }

    $air  = $data["list"][0];
    $comp = $air["components"];

    $pm25 = $comp["pm2_5"] ?? 0;
    $pm10 = $comp["pm10"]  ?? 0;
    $co   = $comp["co"]    ?? 0;
    $no2  = $comp["no2"]   ?? 0;
    $so2  = $comp["so2"]   ?? 0;
    $o3   = $comp["o3"]    ?? 0;
    $aqi  = $air["main"]["aqi"] ?? 0;

    $status = "REVIEW";

    $namaLokasi = mysqli_real_escape_string($conn, $namaLokasi);

    mysqli_query($conn, "
        INSERT INTO kualitas_udara (
            nama_lokasi, latitude, longitude,
            pm25, pm10, co, no2, so2, o3,
            aqi,
            status, created_at
        ) VALUES (
            '$namaLokasi', '$lat', '$lon',
            '$pm25', '$pm10', '$co', '$no2', '$so2', '$o3',
            '$aqi',
            '$status', NOW()
        )
    ");

    // =====================================================
    // TAMBAHAN: cek AQI -- kalau sudah masuk kategori "Tidak Sehat"
    // ke atas, kasih notifikasi SEKARANG juga, jangan tunggu admin
    // sempat membuka halaman Validasi. Severity dan teks pesan
    // ditentukan otomatis oleh fungsi helper.
    // =====================================================
    cek_dan_notifikasi_aqi($conn, $namaLokasi, $aqi, "validasi.php");

    echo json_encode([
        "status"   => true,
        "lokasi"   => $namaLokasi,
        "latitude" => $lat,
        "longitude"=> $lon,
        "waktu"    => date("d M Y H:i"),
        "validasi" => $status,
        "aqi"      => $aqi,
        "data"     => [
            "pm25" => $pm25,
            "pm10" => $pm10,
            "co"   => $co,
            "no2"  => $no2,
            "so2"  => $so2,
            "o3"   => $o3,
        ]
    ]);
    exit;
}

// LIST
if ($action == "list") {
    $q = mysqli_query($conn, "SELECT * FROM kualitas_udara ORDER BY id DESC");
    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }
    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

// UPDATE STATUS
if ($action == "update") {
    $id     = $_POST["id"]     ?? "";
    $status = $_POST["status"] ?? "REVIEW";

    if ($id === "") {
        echo json_encode(["status" => false, "message" => "ID tidak valid"]);
        exit;
    }

    $idEsc     = mysqli_real_escape_string($conn, $id);
    $statusEsc = mysqli_real_escape_string($conn, $status);

    mysqli_query($conn, "UPDATE kualitas_udara SET status='$statusEsc' WHERE id='$idEsc'");

    // =====================================================
    // SINKRONISASI OTOMATIS KE TABEL `monitoring` DAN `lokasi`
    // (logika asli kamu, tidak diubah -- cuma ditambah notifikasi
    // di titik-titik penting, ditandai komentar TAMBAHAN)
    // =====================================================
    $syncInfo = null;

    if ($status === "Valid") {
        $rowResult = mysqli_query($conn, "SELECT * FROM kualitas_udara WHERE id='$idEsc' LIMIT 1");
        $row = $rowResult ? mysqli_fetch_assoc($rowResult) : null;

        if ($row) {
            $namaLokasi   = mysqli_real_escape_string($conn, $row["nama_lokasi"] ?? "");
            $latitude     = mysqli_real_escape_string($conn, $row["latitude"]    ?? 0);
            $longitude    = mysqli_real_escape_string($conn, $row["longitude"]   ?? 0);
            $aqi          = mysqli_real_escape_string($conn, $row["aqi"]  ?? 0);
            $pm25         = mysqli_real_escape_string($conn, $row["pm25"] ?? 0);
            $pm10         = mysqli_real_escape_string($conn, $row["pm10"] ?? 0);
            $co           = mysqli_real_escape_string($conn, $row["co"]   ?? 0);
            $no2          = mysqli_real_escape_string($conn, $row["no2"]  ?? 0);
            $so2          = mysqli_real_escape_string($conn, $row["so2"]  ?? 0);
            $o3           = mysqli_real_escape_string($conn, $row["o3"]   ?? 0);
            $monitoringId = $row["monitoring_id"] ?? null;

            // =====================================================
            // TAMBAHAN: data ini sekarang TERKONFIRMASI valid oleh admin.
            // Kalau AQI-nya tinggi, ini lebih penting dari notifikasi
            // mentah di action=get -- kasih notifikasi konfirmasi.
            // =====================================================
            cek_dan_notifikasi_aqi($conn, $namaLokasi, $aqi, "validasi.php (terkonfirmasi)");

            // -----------------------------------------------
            // 1) SYNC KE TABEL monitoring
            // -----------------------------------------------
            $syncMonitoring = null;

            if (!empty($monitoringId)) {
                $monitoringIdEsc = mysqli_real_escape_string($conn, $monitoringId);

                mysqli_query($conn, "
                    UPDATE monitoring SET
                        aqi        = '$aqi',
                        pm25       = '$pm25',
                        pm10       = '$pm10',
                        co         = '$co',
                        no2        = '$no2',
                        so2        = '$so2',
                        o3         = '$o3',
                        updated_at = NOW()
                    WHERE id = '$monitoringIdEsc'
                ");

                $syncMonitoring = [
                    "synced"  => true,
                    "message" => "Data berhasil diperbarui di monitoring \"$namaLokasi\"",
                ];

            } else {
                $cekResult = mysqli_query($conn, "SELECT id FROM monitoring WHERE nama_lokasi='$namaLokasi' LIMIT 1");

                if ($cekResult && mysqli_num_rows($cekResult) > 0) {
                    $existing = mysqli_fetch_assoc($cekResult);
                    $monitoringIdBaru = $existing["id"];

                    mysqli_query($conn, "
                        UPDATE monitoring SET
                            aqi        = '$aqi',
                            pm25       = '$pm25',
                            pm10       = '$pm10',
                            co         = '$co',
                            no2        = '$no2',
                            so2        = '$so2',
                            o3         = '$o3',
                            updated_at = NOW()
                        WHERE id = '$monitoringIdBaru'
                    ");

                    mysqli_query($conn, "
                        UPDATE kualitas_udara SET monitoring_id = '$monitoringIdBaru'
                        WHERE id = '$idEsc'
                    ");

                    $syncMonitoring = [
                        "synced"  => true,
                        "message" => "Lokasi \"$namaLokasi\" sudah ada, data berhasil dihubungkan & diperbarui di monitoring",
                    ];

                } else {
                    mysqli_query($conn, "
                        INSERT INTO monitoring (
                            nama_lokasi, latitude, longitude,
                            aqi, pm25, pm10, co, no2, so2, o3,
                            status, created_at, updated_at
                        ) VALUES (
                            '$namaLokasi', '$latitude', '$longitude',
                            '$aqi', '$pm25', '$pm10', '$co', '$no2', '$so2', '$o3',
                            'AKTIF', NOW(), NOW()
                        )
                    ");

                    $monitoringIdBaru = mysqli_insert_id($conn);

                    mysqli_query($conn, "
                        UPDATE kualitas_udara SET monitoring_id = '$monitoringIdBaru'
                        WHERE id = '$idEsc'
                    ");

                    $syncMonitoring = [
                        "synced"  => true,
                        "message" => "Lokasi baru \"$namaLokasi\" berhasil dibuat di monitoring",
                    ];

                    // =====================================================
                    // TAMBAHAN: sistem otomatis membuat entri monitoring baru
                    // tanpa campur tangan admin -- ini perlu sepengetahuan admin,
                    // bukan cuma diam-diam jalan di balik layar.
                    // =====================================================
                    kirim_notifikasi($conn, [
                        "tipe"        => "LOKASI_BARU",
                        "severity"    => "INFO",
                        "judul"       => "Lokasi baru ditambahkan ke monitoring",
                        "pesan"       => "Sistem otomatis membuat entri monitoring baru untuk \"$namaLokasi\" karena belum pernah ada sebelumnya.",
                        "nama_lokasi" => $namaLokasi,
                        "sumber"      => "validasi.php -> monitoring",
                        "data_tambahan" => ["monitoring_id" => $monitoringIdBaru],
                    ]);

                    // =====================================================
                    // CATATAN: blok "ambil histori otomatis" yang ada di versi
                    // sebelumnya DIHAPUS karena memakai variabel $hasilHistori
                    // yang tidak pernah didefinisikan (fungsi pemanggilnya
                    // tidak ada / sudah dihapus). Itu menyebabkan PHP
                    // "Warning: Undefined variable $hasilHistori" tercetak
                    // sebagai HTML SEBELUM json_encode(), sehingga response
                    // ke Flutter jadi "<br />..." dan gagal di-parse
                    // (FormatException: Unexpected character at character 1).
                    //
                    // Kalau nanti mau menambahkan fitur ambil histori
                    // otomatis untuk lokasi baru, buat dulu fungsinya
                    // (misal di notifikasi_helper.php atau file baru), baru
                    // panggil di sini dan simpan hasilnya ke variabel
                    // sebelum dipakai. Contoh aman:
                    //
                    //   if (function_exists('ambil_historis_lokasi')) {
                    //       $hasilHistori = ambil_historis_lokasi(
                    //           $conn, $namaLokasi, $lat, $lon, $apiKey
                    //       );
                    //       if (($hasilHistori["status"] ?? false) !== true) {
                    //           kirim_notifikasi($conn, [
                    //               "tipe"     => "HISTORIS_GAGAL",
                    //               "severity" => "INFO",
                    //               "judul"    => "Histori awal gagal diambil otomatis",
                    //               "pesan"    => "Lokasi \"$namaLokasi\" sudah dibuat di monitoring, tapi histori 7 hari belum berhasil diambil otomatis. Bisa diambil manual lewat tombol histori di Flutter.",
                    //               "nama_lokasi" => $namaLokasi,
                    //               "sumber"      => "validasi.php -> ambil_historis_lokasi",
                    //           ]);
                    //       }
                    //   }
                    // =====================================================
                }
            }

            // -----------------------------------------------
            // 2) SYNC KE TABEL lokasi
            // -----------------------------------------------
            $syncLokasi = null;

            $cekLokasi = mysqli_query($conn, "SELECT id FROM lokasi WHERE nama='$namaLokasi' LIMIT 1");

            if ($cekLokasi && mysqli_num_rows($cekLokasi) > 0) {
                mysqli_query($conn, "
                    UPDATE lokasi SET
                        aqi             = '$aqi',
                        pm25            = '$pm25',
                        pm10            = '$pm10',
                        co              = '$co',
                        no2             = '$no2',
                        so2             = '$so2',
                        o3              = '$o3',
                        update_terakhir = NOW()
                    WHERE nama = '$namaLokasi'
                ");

                $syncLokasi = [
                    "synced"  => true,
                    "message" => "Data berhasil disinkronkan ke lokasi \"$namaLokasi\"",
                ];
            } else {
                $syncLokasi = [
                    "synced"  => false,
                    "message" => "Nama lokasi \"$namaLokasi\" belum tersedia di halaman Lokasi",
                ];

                // =====================================================
                // TAMBAHAN: sync gagal karena lokasi belum terdaftar.
                // Ini perlu diketahui admin supaya lokasi itu didaftarkan
                // manual -- kalau tidak, data ini akan terus gagal sync
                // setiap kali divalidasi.
                // =====================================================
                kirim_notifikasi($conn, [
                    "tipe"        => "SYNC_GAGAL",
                    "severity"    => "INFO",
                    "judul"       => "Lokasi belum terdaftar di halaman Lokasi",
                    "pesan"       => "Data \"$namaLokasi\" sudah divalidasi tapi belum bisa disinkronkan karena lokasi ini belum ada di halaman Lokasi. Tambahkan lokasi ini secara manual.",
                    "nama_lokasi" => $namaLokasi,
                    "sumber"      => "validasi.php -> lokasi",
                ]);
            }

            $syncInfo = [
                "monitoring" => $syncMonitoring,
                "lokasi"     => $syncLokasi,
            ];
        }
    }

    $response = ["status" => true, "message" => "Status berhasil diubah"];
    if ($syncInfo !== null) {
        $response["sync"] = $syncInfo;
    }

    echo json_encode($response);
    exit;
}

// HAPUS DATA
if ($action == "delete") {
    $id = $_POST["id"] ?? "";

    if ($id === "") {
        echo json_encode(["status" => false, "message" => "ID tidak valid"]);
        exit;
    }

    $id = mysqli_real_escape_string($conn, $id);

    $result = mysqli_query($conn, "DELETE FROM kualitas_udara WHERE id='$id'");

    if ($result && mysqli_affected_rows($conn) > 0) {
        echo json_encode(["status" => true, "message" => "Data berhasil dihapus"]);
    } else {
        echo json_encode(["status" => false, "message" => "Data tidak ditemukan atau gagal dihapus"]);
    }
    exit;
}

echo json_encode(["status" => false, "message" => "Action tidak valid"]);
?>