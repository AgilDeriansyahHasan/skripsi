<?php
/**
 * notifikasi_helper.php
 * =====================================================
 * Helper untuk membuat notifikasi dari file lain (validasi.php,
 * monitoring.php, lokasi.php) tanpa perlu HTTP request terpisah.
 *
 * Cara pakai (di file lain, setelah include "db.php"):
 *
 *   include "notifikasi_helper.php";
 *
 *   kirim_notifikasi($conn, [
 *       "tipe"        => "AQI_TINGGI",
 *       "severity"    => "DANGER",
 *       "judul"       => "AQI tinggi di Jakarta",
 *       "pesan"       => "AQI Jakarta mencapai 168 (Tidak Sehat).",
 *       "nama_lokasi" => "Jakarta",
 *       "sumber"      => "validasi.php",
 *       "data_tambahan" => ["aqi" => 168],
 *   ]);
 * =====================================================
 */

/**
 * Insert notifikasi baru, dengan anti-spam:
 * kalau notifikasi dengan tipe + nama_lokasi yang sama sudah dibuat
 * dalam $jamAntiSpam jam terakhir dan BELUM dibaca, tidak usah insert
 * lagi -- supaya tidak banjir notifikasi yang sama berulang-ulang
 * (misal AQI tinggi tiap jam dari cron job yang sama).
 */
function kirim_notifikasi($conn, $data, $jamAntiSpam = 6)
{
    $tipe        = $data["tipe"] ?? "INFO";
    $severity    = $data["severity"] ?? "INFO";
    $judul       = $data["judul"] ?? "";
    $pesan       = $data["pesan"] ?? "";
    $namaLokasi  = $data["nama_lokasi"] ?? null;
    $sumber      = $data["sumber"] ?? null;
    $dataTambahan = isset($data["data_tambahan"]) ? json_encode($data["data_tambahan"]) : null;

    if ($judul === "" || $pesan === "") {
        return false; // data wajib tidak lengkap, jangan insert notifikasi kosong
    }

    // ===== ANTI-SPAM CHECK =====
    if ($namaLokasi !== null) {
        $tipeEsc  = mysqli_real_escape_string($conn, $tipe);
        $lokasiEsc = mysqli_real_escape_string($conn, $namaLokasi);

        $cek = mysqli_query($conn, "
            SELECT id FROM notifikasi
            WHERE tipe = '$tipeEsc'
            AND nama_lokasi = '$lokasiEsc'
            AND dibaca = 0
            AND created_at >= DATE_SUB(NOW(), INTERVAL $jamAntiSpam HOUR)
            LIMIT 1
        ");

        if ($cek && mysqli_num_rows($cek) > 0) {
            return false; // sudah ada notifikasi sejenis yang masih "segar", skip
        }
    }

    // ===== INSERT =====
    $stmt = mysqli_prepare($conn, "
        INSERT INTO notifikasi
            (tipe, severity, judul, pesan, nama_lokasi, sumber, data_tambahan, created_at)
        VALUES
            (?, ?, ?, ?, ?, ?, ?, NOW())
    ");

    mysqli_stmt_bind_param(
        $stmt,
        "sssssss",
        $tipe,
        $severity,
        $judul,
        $pesan,
        $namaLokasi,
        $sumber,
        $dataTambahan
    );

    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    return $ok;
}

/**
 * Helper khusus: cek AQI dan kirim notifikasi kalau levelnya
 * masuk kategori "Tidak Sehat" (>150) atau lebih parah.
 * Dipanggil dari validasi.php di dua tempat: saat fetch (action=get)
 * dan saat data dikonfirmasi valid (action=update).
 */
function cek_dan_notifikasi_aqi($conn, $namaLokasi, $aqi, $sumber)
{
    $aqi = (int) $aqi;

    if ($aqi <= 150) {
        return; // masih di bawah ambang "Tidak Sehat", tidak perlu notifikasi
    }

    if ($aqi <= 200) {
        $kategori = "Tidak Sehat";
        $severity = "WARNING";
    } elseif ($aqi <= 300) {
        $kategori = "Sangat Tidak Sehat";
        $severity = "DANGER";
    } else {
        $kategori = "Berbahaya";
        $severity = "DANGER";
    }

    kirim_notifikasi($conn, [
        "tipe"        => "AQI_TINGGI",
        "severity"    => $severity,
        "judul"       => "AQI tinggi di $namaLokasi",
        "pesan"       => "AQI di $namaLokasi mencapai $aqi ($kategori). Disarankan kelompok sensitif menghindari aktivitas luar ruangan.",
        "nama_lokasi" => $namaLokasi,
        "sumber"      => $sumber,
        "data_tambahan" => ["aqi" => $aqi, "kategori" => $kategori],
    ]);
}