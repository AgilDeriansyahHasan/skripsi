<?php //laporan.php
// Satu file untuk semua kebutuhan fitur Laporan, dibedakan lewat
// parameter "action" (sama seperti pola di users.php).
//
// action = kirim                    -> kirim kategori ke laporan (tombol "Export")
// action = get                      -> ambil semua item laporan yang aktif
// action = detail_user              -> detail mingguan kategori "user"
// action = detail_lokasi            -> daftar semua lokasi + status aktif/nonaktif
// action = detail_kualitas_udara    -> ringkasan 7 hari histori 1 lokasi
// action = detail_kualitas_udara_jam-> breakdown per jam, 1 lokasi + 1 tanggal
// action = detail_prediksi          -> ringkasan 7 hari proyeksi 1 lokasi
// action = detail_prediksi_jam      -> breakdown per slot jam proyeksi
// action = detail_validasi          -> detail 1 baris data kualitas_udara
//                                       (sumber halaman Validasi)

header("Content-Type: application/json");
include __DIR__ . "/../db.php";

$action = $_POST['action'] ?? '';

// Helper: kategori AQI skala OpenWeather (1-5), dipakai untuk data
// dari tabel lokasi & monitoring_histori.
function kategoriAqiOpenWeather($aqi) {
    $labelAqi = [
        1 => "Baik",
        2 => "Cukup baik",
        3 => "Sedang",
        4 => "Buruk",
        5 => "Sangat buruk",
    ];
    return $labelAqi[$aqi] ?? "Tidak diketahui";
}

// Helper: kategori AQI skala US-EPA (0-500), dipakai khusus untuk
// data dari monitoring_prediksi -- BEDA dari skala OpenWeather (1-5)
// yang dipakai monitoring_histori (lihat detail_kualitas_udara di atas).
function kategoriAqiUsEpa($aqi) {
    if ($aqi <= 50)  return "Baik";
    if ($aqi <= 100) return "Sedang";
    if ($aqi <= 150) return "Tidak sehat (SG)";
    if ($aqi <= 200) return "Tidak sehat";
    if ($aqi <= 300) return "Sangat tidak sehat";
    return "Berbahaya";
}

// =====================================================
// ACTION: kirim
// Body: kategori, ringkasan (opsional), dikirim_oleh (opsional)
// =====================================================
if ($action == "kirim") {
    $kategoriValid = ['user', 'kualitas_udara', 'prediksi', 'notifikasi', 'lokasi', 'validasi'];

    $kategori = $_POST['kategori'] ?? '';
    $ringkasan = $_POST['ringkasan'] ?? null;
    $dikirimOleh = isset($_POST['dikirim_oleh']) && $_POST['dikirim_oleh'] !== ''
        ? (int) $_POST['dikirim_oleh']
        : null;

    if (!in_array($kategori, $kategoriValid)) {
        echo json_encode([
            "status" => "failed",
            "message" => "Kategori tidak valid"
        ]);
        exit;
    }

    // Nonaktifkan baris aktif lama dulu (kalau ada), supaya tidak
    // bentrok dengan unique constraint kunci_jika_aktif.
    //
    // Untuk "kualitas_udara", "prediksi", DAN "validasi": ringkasan
    // menyimpan identitas spesifik (nama lokasi, atau "nama_lokasi#id"
    // untuk validasi), jadi hanya baris dengan KATEGORI + RINGKASAN yang
    // sama yang dinonaktifkan -- entri lain dengan kategori sama boleh
    // tetap aktif bersamaan.
    //
    // Untuk kategori lain ("user", "lokasi", dst): tetap perilaku lama,
    // hanya boleh 1 baris aktif per kategori, ringkasan diabaikan saat cek.
    if ($kategori === "kualitas_udara" || $kategori === "prediksi" || $kategori === "validasi") {
        $stmt = mysqli_prepare($conn, "UPDATE laporan_items SET status = 'dibatalkan' WHERE kategori = ? AND ringkasan = ? AND status = 'aktif'");
        mysqli_stmt_bind_param($stmt, "ss", $kategori, $ringkasan);
    } else {
        $stmt = mysqli_prepare($conn, "UPDATE laporan_items SET status = 'dibatalkan' WHERE kategori = ? AND status = 'aktif'");
        mysqli_stmt_bind_param($stmt, "s", $kategori);
    }
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    // insert baris baru sebagai aktif
    $stmt = mysqli_prepare(
        $conn,
        "INSERT INTO laporan_items (kategori, dikirim_oleh, ringkasan) VALUES (?, ?, ?)"
    );
    mysqli_stmt_bind_param($stmt, "sis", $kategori, $dikirimOleh, $ringkasan);
    $success = mysqli_stmt_execute($stmt);

    echo json_encode($success
        ? ["status" => "success", "message" => "Data berhasil dikirim ke laporan"]
        : ["status" => "failed", "message" => "Gagal mengirim ke laporan"]
    );

    mysqli_stmt_close($stmt);
}

// =====================================================
// ACTION: get
// Mengambil semua item laporan yang masih aktif
// =====================================================
if ($action == "get") {
    $result = mysqli_query($conn, "
        SELECT 
            li.id,
            li.kategori,
            li.ringkasan,
            li.dikirim_at,
            u.username AS dikirim_oleh
        FROM laporan_items li
        LEFT JOIN users u ON u.id = li.dikirim_oleh
        WHERE li.status = 'aktif'
        ORDER BY li.dikirim_at DESC
    ");

    $data = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $data[] = $row;
    }

    echo json_encode([
        "status" => "success",
        "data" => $data
    ]);
}

// =====================================================
// ACTION: detail_user
// Detail mingguan kategori "user": user baru daftar
// + user yang jadi admin dalam 7 hari terakhir
// =====================================================
if ($action == "detail_user") {
    $userBaru = [];
    $result = mysqli_query($conn, "
        SELECT username, email, created_at
        FROM users
        WHERE created_at >= NOW() - INTERVAL 7 DAY
        ORDER BY created_at DESC
    ");
    while ($row = mysqli_fetch_assoc($result)) {
        $userBaru[] = $row;
    }

    $jadiAdmin = [];
    $result = mysqli_query($conn, "
        SELECT username, email, role_updated_at
        FROM users
        WHERE role = 'admin'
          AND role_updated_at IS NOT NULL
          AND role_updated_at >= NOW() - INTERVAL 7 DAY
        ORDER BY role_updated_at DESC
    ");
    while ($row = mysqli_fetch_assoc($result)) {
        $jadiAdmin[] = $row;
    }

    echo json_encode([
        "status" => "success",
        "periode" => "7 hari terakhir",
        "user_baru" => $userBaru,
        "jadi_admin" => $jadiAdmin
    ]);
}

// =====================================================
// ACTION: detail_lokasi
// Daftar semua lokasi beserta status aktif/nonaktif dan kategori
// kualitas udara terakhirnya (skala OpenWeather 1-5, sama seperti
// detail_kualitas_udara). "Tidak sehat" dihitung dari lokasi AKTIF
// dengan AQI >= 4 (Buruk / Sangat buruk).
// =====================================================
if ($action == "detail_lokasi") {
    $result = mysqli_query($conn, "
        SELECT id, nama, status, aqi, pm25, pm10, co, no2, so2, o3, update_terakhir
        FROM lokasi
        ORDER BY nama ASC
    ");

    $daftar = [];
    $jumlahAktif = 0;
    $jumlahNonaktif = 0;
    $jumlahTidakSehat = 0;

    while ($row = mysqli_fetch_assoc($result)) {
        $status = $row["status"] ?? "nonaktif";
        $aqi = $row["aqi"] !== null ? (int) $row["aqi"] : null;
        $kategori = $aqi !== null ? kategoriAqiOpenWeather($aqi) : null;

        if ($status === "aktif") {
            $jumlahAktif++;
            if ($aqi !== null && $aqi >= 4) {
                $jumlahTidakSehat++;
            }
        } else {
            $jumlahNonaktif++;
        }

        $daftar[] = [
            "id"              => $row["id"],
            "nama"            => $row["nama"],
            "status"          => $status,
            "aqi"             => $aqi,
            "kategori"        => $kategori,
            "pm25"            => $row["pm25"] !== null ? (float) $row["pm25"] : null,
            "pm10"            => $row["pm10"] !== null ? (float) $row["pm10"] : null,
            "co"              => $row["co"] !== null ? (float) $row["co"] : null,
            "no2"             => $row["no2"] !== null ? (float) $row["no2"] : null,
            "so2"             => $row["so2"] !== null ? (float) $row["so2"] : null,
            "o3"              => $row["o3"] !== null ? (float) $row["o3"] : null,
            "update_terakhir" => $row["update_terakhir"],
        ];
    }

    echo json_encode([
        "status"      => "success",
        "periode"     => "Saat ini",
        "total"       => count($daftar),
        "aktif"       => $jumlahAktif,
        "nonaktif"    => $jumlahNonaktif,
        "tidak_sehat" => $jumlahTidakSehat,
        "lokasi"      => $daftar
    ]);
}

// =====================================================
// ACTION: detail_kualitas_udara
// Ringkasan 7 hari terakhir untuk 1 lokasi: tanggal, AQI
// rata-rata harian (skala OpenWeather 1-5), dan kategorinya.
// Body: nama_lokasi
// =====================================================
if ($action == "detail_kualitas_udara") {
    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");

    if ($namaLokasi === "") {
        echo json_encode(["status" => "failed", "message" => "nama_lokasi tidak valid"]);
        exit;
    }

    $namaEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $result = mysqli_query($conn, "
        SELECT
            DATE(waktu) AS tanggal,
            ROUND(AVG(aqi)) AS aqi_rata
        FROM monitoring_histori
        WHERE nama_lokasi = '$namaEsc'
          AND waktu >= NOW() - INTERVAL 7 DAY
        GROUP BY DATE(waktu)
        ORDER BY tanggal ASC
    ");

    $harian = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $aqi = (int) $row["aqi_rata"];
        $harian[] = [
            "tanggal"  => $row["tanggal"],
            "aqi"      => $aqi,
            "kategori" => kategoriAqiOpenWeather($aqi),
        ];
    }

    if (empty($harian)) {
        echo json_encode([
            "status" => "success",
            "nama_lokasi" => $namaLokasi,
            "periode" => "7 hari terakhir",
            "harian" => [],
            "message" => "Belum ada data histori untuk lokasi ini dalam 7 hari terakhir"
        ]);
        exit;
    }

    echo json_encode([
        "status" => "success",
        "nama_lokasi" => $namaLokasi,
        "periode" => "7 hari terakhir",
        "harian" => $harian
    ]);
}

// =====================================================
// ACTION: detail_kualitas_udara_jam
// Breakdown per-jam (slot 08/12/17/20/22) untuk 1 lokasi
// pada 1 tanggal tertentu.
// Body: nama_lokasi, tanggal (format Y-m-d)
// =====================================================
if ($action == "detail_kualitas_udara_jam") {
    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");
    $tanggal = trim($_POST["tanggal"] ?? "");

    if ($namaLokasi === "" || $tanggal === "") {
        echo json_encode(["status" => "failed", "message" => "nama_lokasi atau tanggal tidak valid"]);
        exit;
    }

    $namaEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $tanggalEsc = mysqli_real_escape_string($conn, $tanggal);

    $result = mysqli_query($conn, "
        SELECT waktu, aqi, pm25, pm10, co, no2, so2, o3
        FROM monitoring_histori
        WHERE nama_lokasi = '$namaEsc'
          AND DATE(waktu) = '$tanggalEsc'
        ORDER BY waktu ASC
    ");

    $jamJam = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $aqi = (int) $row["aqi"];
        $jamJam[] = [
            "waktu"    => $row["waktu"],
            "aqi"      => $aqi,
            "kategori" => kategoriAqiOpenWeather($aqi),
            "pm25"     => (float) $row["pm25"],
            "pm10"     => (float) $row["pm10"],
            "co"       => (float) $row["co"],
            "no2"      => (float) $row["no2"],
            "so2"      => (float) $row["so2"],
            "o3"       => (float) $row["o3"],
        ];
    }

    echo json_encode([
        "status" => "success",
        "nama_lokasi" => $namaLokasi,
        "tanggal" => $tanggal,
        "jam_jam" => $jamJam
    ]);
}

// =====================================================
// ACTION: detail_prediksi
// Ringkasan proyeksi 7 hari ke depan untuk 1 lokasi: tanggal,
// AQI rata-rata harian (skala US-EPA 0-500, dari monitoring_prediksi
// yang berisi banyak slot jam per hari), dan kategorinya.
// Body: nama_lokasi
// =====================================================
if ($action == "detail_prediksi") {
    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");

    if ($namaLokasi === "") {
        echo json_encode(["status" => "failed", "message" => "nama_lokasi tidak valid"]);
        exit;
    }

    $namaEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $result = mysqli_query($conn, "
        SELECT
            DATE(tanggal) AS tanggal,
            ROUND(AVG(aqi_prediksi)) AS aqi_rata
        FROM monitoring_prediksi
        WHERE nama_lokasi = '$namaEsc'
          AND tanggal >= NOW()
        GROUP BY DATE(tanggal)
        ORDER BY tanggal ASC
    ");

    $harian = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $aqi = (int) $row["aqi_rata"];
        $harian[] = [
            "tanggal"  => $row["tanggal"],
            "aqi"      => $aqi,
            "kategori" => kategoriAqiUsEpa($aqi),
        ];
    }

    if (empty($harian)) {
        echo json_encode([
            "status" => "success",
            "nama_lokasi" => $namaLokasi,
            "periode" => "7 hari ke depan",
            "harian" => [],
            "message" => "Belum ada hasil prediksi untuk lokasi ini. Jalankan prediksi dulu di halaman Prediksi."
        ]);
        exit;
    }

    echo json_encode([
        "status" => "success",
        "nama_lokasi" => $namaLokasi,
        "periode" => "7 hari ke depan",
        "harian" => $harian
    ]);
}

// =====================================================
// ACTION: detail_prediksi_jam
// Breakdown per-slot-jam untuk 1 lokasi pada 1 tanggal proyeksi.
// Body: nama_lokasi, tanggal (format Y-m-d)
// =====================================================
if ($action == "detail_prediksi_jam") {
    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");
    $tanggal = trim($_POST["tanggal"] ?? "");

    if ($namaLokasi === "" || $tanggal === "") {
        echo json_encode(["status" => "failed", "message" => "nama_lokasi atau tanggal tidak valid"]);
        exit;
    }

    $namaEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $tanggalEsc = mysqli_real_escape_string($conn, $tanggal);

    $result = mysqli_query($conn, "
        SELECT tanggal, aqi_prediksi, pm25_prediksi, pm10_prediksi,
               co_prediksi, no2_prediksi, so2_prediksi, o3_prediksi, confidence
        FROM monitoring_prediksi
        WHERE nama_lokasi = '$namaEsc'
          AND DATE(tanggal) = '$tanggalEsc'
        ORDER BY tanggal ASC
    ");

    $jamJam = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $aqi = (int) round((float) $row["aqi_prediksi"]);
        $jamJam[] = [
            "waktu"      => $row["tanggal"],
            "aqi"        => $aqi,
            "kategori"   => kategoriAqiUsEpa($aqi),
            "pm25"       => (float) $row["pm25_prediksi"],
            "pm10"       => (float) $row["pm10_prediksi"],
            "co"         => (float) $row["co_prediksi"],
            "no2"        => (float) $row["no2_prediksi"],
            "so2"        => (float) $row["so2_prediksi"],
            "o3"         => (float) $row["o3_prediksi"],
            "confidence" => (float) $row["confidence"],
        ];
    }

    echo json_encode([
        "status" => "success",
        "nama_lokasi" => $namaLokasi,
        "tanggal" => $tanggal,
        "jam_jam" => $jamJam
    ]);
}

// =====================================================
// ACTION: detail_validasi
// Detail 1 baris data dari tabel kualitas_udara (sumber halaman
// Validasi), plus ringkasan validasi otomatis yang dihitung ulang
// di sisi server (kelengkapan, tipe data, rentang nilai).
// Body: id (id baris di tabel kualitas_udara)
// =====================================================
if ($action == "detail_validasi") {
    $id = trim($_POST["id"] ?? "");

    if ($id === "") {
        echo json_encode(["status" => "failed", "message" => "id tidak valid"]);
        exit;
    }

    $idEsc = mysqli_real_escape_string($conn, $id);
    $result = mysqli_query($conn, "SELECT * FROM kualitas_udara WHERE id = '$idEsc' LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;

    if (!$row) {
        echo json_encode(["status" => "failed", "message" => "Data validasi tidak ditemukan (mungkin sudah dihapus)"]);
        exit;
    }

    // validasi otomatis -- mengikuti aturan yang sama dengan
    // AdminValidasiDataPage di Flutter (_kelengkapanOk, _tipeDataOk,
    // _rentangOk), supaya laporan konsisten dengan yang dilihat admin
    $kolomWajib = ["pm25", "pm10", "co", "no2", "so2", "o3", "nama_lokasi"];
    $kelengkapanOk = true;
    foreach ($kolomWajib as $k) {
        if ($row[$k] === null || $row[$k] === "") {
            $kelengkapanOk = false;
            break;
        }
    }

    $tipeDataOk = true;
    foreach (["pm25", "pm10", "co", "no2", "so2", "o3"] as $k) {
        if (!is_numeric($row[$k])) {
            $tipeDataOk = false;
            break;
        }
    }

    $pm25 = (float) $row["pm25"];
    $pm10 = (float) $row["pm10"];
    $rentangOk = $pm25 >= 0 && $pm25 <= 500 && $pm10 >= 0 && $pm10 <= 600;

    $lolosValidasi = $kelengkapanOk && $tipeDataOk && $rentangOk;

    // status asli dari kolom `status` tabel kualitas_udara, dipakai
    // langsung tanpa normalisasi -- ditampilkan apa adanya ke admin
    $status = $row["status"] ?? "Pending";

    echo json_encode([
        "status" => "success",
        "data" => [
            "id"             => $row["id"],
            "nama_lokasi"    => $row["nama_lokasi"],
            "created_at"     => $row["created_at"],
            "status_validasi"=> $status,
            "aqi"            => (int) ($row["aqi"] ?? 0),
            "pm25"           => $pm25,
            "pm10"           => $pm10,
            "co"             => (float) $row["co"],
            "no2"            => (float) $row["no2"],
            "so2"            => (float) $row["so2"],
            "o3"             => (float) $row["o3"],
            "lolos_validasi" => $lolosValidasi,
            "kelengkapan_ok" => $kelengkapanOk,
            "tipe_data_ok"   => $tipeDataOk,
            "rentang_ok"     => $rentangOk,
        ]
    ]);
}

mysqli_close($conn);