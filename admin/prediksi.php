<?php
/**
 * ====================================================================
 * prediksi.php -- FITUR PREDIKSI KUALITAS UDARA (Random Forest, ML asli)
 * Berdiri sendiri, terpisah dari monitoring.php.
 * 7 target: aqi, pm25, pm10, co, no2, so2, o3
 * Prediksi per SLOT JAM (08, 12, 17, 20, 22) x N hari ke depan.
 *
 * PERUBAHAN DARI VERSI SEBELUMNYA:
 * Sebelumnya, training & prediksi pakai Decision Tree yang ditulis
 * manual di PHP (bangunPohon, cariSplitTerbaik, dst). Sekarang bagian
 * itu digantikan model ML sungguhan -- Random Forest Regressor dari
 * scikit-learn (Python) -- dipanggil lewat prediksi_ml_helper.php.
 * Semua logika penyusunan data per slot jam, lag1/lag2, fitur, dan
 * skema tabel TIDAK berubah, supaya kompatibel dengan data yang sudah
 * ada. Yang berubah hanya "otak" training & prediksinya.
 * ====================================================================
 * Action yang tersedia:
 * - latih_model       : latih ulang Random Forest utk 7 parameter (ADMIN)
 * - jalankan_prediksi  : proyeksikan N hari x 5 slot jam ke depan (ADMIN)
 * - get_prediksi       : ambil hasil prediksi + info model tersimpan
 * - list               : daftar SEMUA lokasi dari tabel monitoring (ADMIN)
 * - list_user          : daftar lokasi yg SUDAH punya hasil prediksi,
 *                        diambil dari monitoring_prediksi (USER)
 *
 * CATATAN: tambahkan pengecekan role admin di awal masing-masing
 * 3 action di atas kalau diperlukan.
 *
 * PERUBAHAN SKEMA TABEL model_prediksi (jalankan sekali di database):
 *   ALTER TABLE model_prediksi
 *     ADD COLUMN model_path VARCHAR(255) NULL AFTER tree_json,
 *     ADD COLUMN algoritma VARCHAR(50) NOT NULL DEFAULT 'random_forest' AFTER model_path,
 *     MODIFY tree_json TEXT NULL;
 * (tree_json dibiarkan ada tapi tidak dipakai lagi, supaya data lama
 * tidak hilang / gampang rollback kalau perlu)
 * ====================================================================
 */

include __DIR__ . "/../db.php";
include __DIR__ . "/notifikasi_helper.php";
include __DIR__ . "/prediksi_ml_helper.php"; // <-- TAMBAHAN ML: helper Random Forest

header("Content-Type: application/json");

$action = $_POST["action"] ?? "";
$tzWIB  = new DateTimeZone("Asia/Jakarta");

// daftar target dipakai di latih_model & jalankan_prediksi
$TARGET_LIST = ["aqi", "pm25", "pm10", "co", "no2", "so2", "o3"];

// daftar slot jam yang dipakai utk training & prediksi
$JAM_SLOT_LIST = [8, 12, 17, 20, 22];

// toleransi pencocokan jam (menit) -- data aktual dianggap "milik"
// slot jam tertentu kalau jaraknya <= toleransi ini
$TOLERANSI_MENIT = 90;

// minimal jumlah baris slot (hari x jam) supaya training layak jalan
$MIN_SLOT_LATIH = 14;

// =====================================================
// HELPER: ambil 1 row monitoring by nama_lokasi
// =====================================================
function getMonitoringByNama($conn, $namaLokasi) {
    $namaEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $result  = mysqli_query($conn, "SELECT * FROM monitoring WHERE nama_lokasi='$namaEsc' LIMIT 1");
    return $result ? mysqli_fetch_assoc($result) : null;
}

// =====================================================
// HELPER: ambil semua baris mentah monitoring_histori (urut waktu ASC)
// =====================================================
function getRawHistoriByMonitoringId($conn, $monitoringId) {
    $idEsc = (int) $monitoringId;
    $q = mysqli_query($conn, "
        SELECT
            DATE(waktu) AS tanggal,
            (HOUR(waktu) * 60 + MINUTE(waktu)) AS menit,
            aqi, pm25, pm10, co, no2, so2, o3
        FROM monitoring_histori
        WHERE monitoring_id = $idEsc
        ORDER BY waktu ASC
    ");

    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        foreach (["aqi", "pm25", "pm10", "co", "no2", "so2", "o3"] as $kolom) {
            $r[$kolom] = (float) $r[$kolom];
        }
        $data[] = $r;
    }
    return $data;
}

// =====================================================
// HELPER: ubah baris mentah (per-reading) jadi deret per SLOT JAM.
// Untuk tiap tanggal yang punya data, dan tiap jam target di
// $jamSlotList, cari reading aktual yang paling dekat ke jam itu
// (dalam toleransi menit). Kalau ada lebih dari 1 reading yang
// sama-sama paling dekat, dirata-rata.
// Hasil: list berurutan kronologis [ { tanggal, jam, aqi, pm25, ... }, ... ]
// =====================================================
function susunDataPerSlot($rawRows, $jamSlotList, $toleransiMenit) {
    $perTanggal = [];
    foreach ($rawRows as $row) {
        $perTanggal[$row["tanggal"]][] = $row;
    }

    $hasil = [];
    foreach ($perTanggal as $tanggal => $readings) {
        foreach ($jamSlotList as $jamSlot) {
            $targetMenit = $jamSlot * 60;

            $jarakTerkecil = null;
            $kandidat = [];
            foreach ($readings as $r) {
                $jarak = abs($r["menit"] - $targetMenit);
                if ($jarakTerkecil === null || $jarak < $jarakTerkecil) {
                    $jarakTerkecil = $jarak;
                    $kandidat = [$r];
                } elseif ($jarak === $jarakTerkecil) {
                    $kandidat[] = $r;
                }
            }

            if ($jarakTerkecil === null || $jarakTerkecil > $toleransiMenit) {
                continue; // tidak ada data yang cukup dekat utk slot ini di tanggal ini
            }

            $rataRata = ["tanggal" => $tanggal, "jam" => $jamSlot];
            foreach (["aqi", "pm25", "pm10", "co", "no2", "so2", "o3"] as $kolom) {
                $sum = 0;
                foreach ($kandidat as $k) $sum += $k[$kolom];
                $rataRata[$kolom] = $sum / count($kandidat);
            }

            $hasil[] = $rataRata;
        }
    }

    usort($hasil, function ($a, $b) {
        if ($a["tanggal"] !== $b["tanggal"]) {
            return strcmp($a["tanggal"], $b["tanggal"]);
        }
        return $a["jam"] <=> $b["jam"];
    });

    return $hasil;
}

// =====================================================
// HELPER: ubah deret per-slot jadi baris-baris fitur
// (urutan_ke, hari_dalam_minggu, jam, lag1, lag2) -> target
// 1 baris = 1 slot jam. Fitur & target ini yang dikirim ke Python
// untuk dilatih oleh Random Forest.
// =====================================================
function siapkanDataLatih($dataSlot, $target) {
    $rows = [];
    $n = count($dataSlot);

    for ($i = 2; $i < $n; $i++) {
        $tanggal = new DateTime($dataSlot[$i]["tanggal"]);
        $rows[] = [
            "urutan_ke"         => $i,
            "hari_dalam_minggu" => (int) $tanggal->format("N"), // 1=Senin .. 7=Minggu
            "jam"               => $dataSlot[$i]["jam"],
            "lag1"              => $dataSlot[$i - 1][$target],
            "lag2"              => $dataSlot[$i - 2][$target],
            $target              => $dataSlot[$i][$target],
        ];
    }

    return $rows;
}

// =====================================================
// LATIH_MODEL -- kumpulkan data latih per slot jam untuk ke-7
// target, kirim ke train_predict.py (Random Forest) lewat
// panggil_ml_prediksi("train", ...), lalu simpan hasilnya
// (model_path, akurasi, mape) ke tabel model_prediksi.
// Dipanggil saat admin klik "Latih ulang".
// =====================================================
if ($action == "latih_model") {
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

    $rawRows  = getRawHistoriByMonitoringId($conn, $monitoringId);
    $dataSlot = susunDataPerSlot($rawRows, $JAM_SLOT_LIST, $TOLERANSI_MENIT);

    if (count($dataSlot) < $MIN_SLOT_LATIH) {
        echo json_encode([
            "status"  => false,
            "message" => "Data histori belum cukup untuk training per slot jam (minimal $MIN_SLOT_LATIH titik data jam-" . implode(',', $JAM_SLOT_LIST) . ", saat ini " . count($dataSlot) . " titik). Ambil histori dulu di halaman Monitoring."
        ]);
        exit;
    }

    // Susun data latih untuk ke-7 target, kirim SEKALIGUS ke Python
    // dalam satu payload supaya cuma 1x overhead start proses python.
    $targetsPayload = [];
    foreach ($TARGET_LIST as $target) {
        $targetsPayload[$target] = siapkanDataLatih($dataSlot, $target);
    }

    $hasilMl = panggil_ml_prediksi("train", [
        "monitoring_id" => $monitoringId,
        "targets"       => $targetsPayload,
    ]);

    if (!$hasilMl["status"]) {
        echo json_encode([
            "status"  => false,
            "message" => "Training ML gagal: " . ($hasilMl["message"] ?? "unknown error"),
            "raw"     => $hasilMl["raw"] ?? null,
        ]);
        exit;
    }

    $namaLokasiEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $trainedAtWib  = (new DateTime("now", $tzWIB))->format("Y-m-d H:i:s");

    $ringkasan = [];

    foreach ($TARGET_LIST as $target) {
        $r = $hasilMl["ringkasan"][$target] ?? null;

        if (!$r || !($r["status"] ?? false)) {
            $ringkasan[$target] = ["status" => false, "message" => $r["message"] ?? "gagal"];
            continue;
        }

        $modelPathEsc  = mysqli_real_escape_string($conn, $r["model_path"]);
        $akurasiEsc    = $r["akurasi"] ?? 0;
        $mapeEsc       = $r["mape"] ?? 0;
        $jumlahDataEsc = $r["jumlah_data_latih"];

        mysqli_query($conn, "
            INSERT INTO model_prediksi (
                monitoring_id, nama_lokasi, target, model_path, algoritma,
                mape, akurasi, jumlah_data_latih, status, trained_at
            ) VALUES (
                $monitoringId, '$namaLokasiEsc', '$target', '$modelPathEsc', 'random_forest',
                '$mapeEsc', '$akurasiEsc', '$jumlahDataEsc', 'aktif', '$trainedAtWib'
            )
            ON DUPLICATE KEY UPDATE
                nama_lokasi = VALUES(nama_lokasi),
                model_path = VALUES(model_path), algoritma = 'random_forest',
                mape = VALUES(mape), akurasi = VALUES(akurasi),
                jumlah_data_latih = VALUES(jumlah_data_latih),
                status = 'aktif', trained_at = VALUES(trained_at)
        ");

        $ringkasan[$target] = [
            "akurasi" => (float) $akurasiEsc,
            "mape"    => $r["mape"],
        ];
    }

    echo json_encode([
        "status"  => true,
        "message" => "Model Random Forest berhasil dilatih ulang untuk 7 parameter (per slot jam)",
        "data"    => [
            "nama_lokasi"       => $namaLokasi,
            "monitoring_id"     => $monitoringId,
            "jam_slot"          => $JAM_SLOT_LIST,
            "jumlah_data_latih" => count($dataSlot),
            "trained_at"        => $trainedAtWib,
            "ringkasan"         => (object) $ringkasan,
        ]
    ]);
    exit;
}

// =====================================================
// JALANKAN_PREDIKSI -- susun daftar slot masa depan (tanggal, jam,
// hari_dalam_minggu, urutan_ke) + lag awal dari 2 slot aktual
// terakhir, kirim ke train_predict.py (mode predict) yang melakukan
// recursive forecasting pakai model Random Forest tersimpan, lalu
// simpan hasilnya ke monitoring_prediksi.
// Dipanggil saat admin klik "Jalankan prediksi".
// =====================================================
if ($action == "jalankan_prediksi") {
    $namaLokasi         = trim($_POST["nama_lokasi"] ?? "");
    $jumlahHariPrediksi = (int) ($_POST["jumlah_hari"] ?? 7);

    if ($namaLokasi === "") {
        echo json_encode(["status" => false, "message" => "nama_lokasi tidak valid"]);
        exit;
    }
    if ($jumlahHariPrediksi < 1 || $jumlahHariPrediksi > 30) {
        $jumlahHariPrediksi = 7;
    }

    $monitoring = getMonitoringByNama($conn, $namaLokasi);
    if (!$monitoring) {
        echo json_encode(["status" => false, "message" => "Lokasi \"$namaLokasi\" belum ada di monitoring"]);
        exit;
    }
    $monitoringId  = (int) $monitoring["id"];
    $namaLokasiEsc = mysqli_real_escape_string($conn, $namaLokasi);

    $targetList = $TARGET_LIST;
    $akurasiAqi = null;

    // Pastikan semua model aktif tersedia dulu sebelum lanjut
    foreach ($targetList as $target) {
        $result = mysqli_query($conn, "SELECT * FROM model_prediksi WHERE monitoring_id = $monitoringId AND target = '$target' AND status = 'aktif' LIMIT 1");
        $model  = $result ? mysqli_fetch_assoc($result) : null;

        if (!$model) {
            echo json_encode(["status" => false, "message" => "Belum ada model aktif untuk lokasi ini ($target). Latih model dulu."]);
            exit;
        }
        if ($target === "aqi") {
            $akurasiAqi = (float) $model["akurasi"];
        }
    }

    $rawRows  = getRawHistoriByMonitoringId($conn, $monitoringId);
    $dataSlot = susunDataPerSlot($rawRows, $JAM_SLOT_LIST, $TOLERANSI_MENIT);
    $n = count($dataSlot);

    if ($n < 2) {
        echo json_encode(["status" => false, "message" => "Data histori tidak cukup untuk memulai prediksi (minimal 2 titik slot jam aktual)"]);
        exit;
    }

    // lag awal diambil dari 2 slot aktual terakhir, untuk ke-7 target sekaligus
    $lagAwal = [];
    foreach ($targetList as $target) {
        $lagAwal[$target] = [
            "lag1" => $dataSlot[$n - 1][$target],
            "lag2" => $dataSlot[$n - 2][$target],
        ];
    }

    // Susun daftar slot masa depan (tanpa menghitung prediksinya di PHP --
    // itu dikerjakan Python secara recursive)
    $slots    = [];
    $urutanKe = $n - 1; // dilanjutkan dari urutan_ke terakhir data aktual
    $slotKe   = 0;

    for ($h = 1; $h <= $jumlahHariPrediksi; $h++) {
        foreach ($JAM_SLOT_LIST as $jamSlot) {
            $urutanKe++;
            $slotKe++;

            $tanggal = new DateTime("now", $tzWIB);
            $tanggal->modify("+$h day");
            $tanggal->setTime($jamSlot, 0, 0);

            $slots[] = [
                "tanggal"           => $tanggal->format("Y-m-d H:i:s"),
                "jam"               => $jamSlot,
                "hari_dalam_minggu" => (int) $tanggal->format("N"),
                "urutan_ke"         => $urutanKe,
                "slot_ke"           => $slotKe,
            ];
        }
    }

    $hasilMl = panggil_ml_prediksi("predict", [
        "monitoring_id" => $monitoringId,
        "targets"       => $targetList,
        "slots"         => $slots,
        "lag_awal"      => $lagAwal,
        "akurasi_aqi"   => $akurasiAqi,
    ]);

    if (!$hasilMl["status"]) {
        echo json_encode([
            "status"  => false,
            "message" => "Prediksi ML gagal: " . ($hasilMl["message"] ?? "unknown error"),
            "raw"     => $hasilMl["raw"] ?? null,
        ]);
        exit;
    }

    $hasil = $hasilMl["data"];

    // Simpan hasil prediksi ke monitoring_prediksi
    foreach ($hasil as $row) {
        $tanggalEsc = mysqli_real_escape_string($conn, $row["tanggal"]);
        $aqiEsc     = mysqli_real_escape_string($conn, $row["aqi_prediksi"]);
        $pm25Esc    = mysqli_real_escape_string($conn, $row["pm25_prediksi"]);
        $pm10Esc    = mysqli_real_escape_string($conn, $row["pm10_prediksi"]);
        $coEsc      = mysqli_real_escape_string($conn, $row["co_prediksi"]);
        $no2Esc     = mysqli_real_escape_string($conn, $row["no2_prediksi"]);
        $so2Esc     = mysqli_real_escape_string($conn, $row["so2_prediksi"]);
        $o3Esc      = mysqli_real_escape_string($conn, $row["o3_prediksi"]);
        $confEsc    = mysqli_real_escape_string($conn, $row["confidence"]);

        mysqli_query($conn, "
            INSERT INTO monitoring_prediksi (
                monitoring_id, nama_lokasi, tanggal,
                aqi_prediksi, pm25_prediksi, pm10_prediksi,
                co_prediksi, no2_prediksi, so2_prediksi, o3_prediksi,
                confidence
            ) VALUES (
                $monitoringId, '$namaLokasiEsc', '$tanggalEsc',
                '$aqiEsc', '$pm25Esc', '$pm10Esc',
                '$coEsc', '$no2Esc', '$so2Esc', '$o3Esc',
                '$confEsc'
            )
            ON DUPLICATE KEY UPDATE
                nama_lokasi   = VALUES(nama_lokasi),
                aqi_prediksi  = VALUES(aqi_prediksi),
                pm25_prediksi = VALUES(pm25_prediksi),
                pm10_prediksi = VALUES(pm10_prediksi),
                co_prediksi   = VALUES(co_prediksi),
                no2_prediksi  = VALUES(no2_prediksi),
                so2_prediksi  = VALUES(so2_prediksi),
                o3_prediksi   = VALUES(o3_prediksi),
                confidence    = VALUES(confidence)
        ");
    }

    // ===== KIRIM NOTIFIKASI: prediksi selesai dijalankan =====
    $aqiTertinggi = !empty($hasil) ? max(array_column($hasil, "aqi_prediksi")) : null;

    kirim_notifikasi($conn, [
        "tipe"        => "PREDIKSI_SELESAI",
        "severity"    => "INFO",
        "judul"       => "Prediksi kualitas udara selesai - $namaLokasi",
        "pesan"       => "Prediksi kualitas udara untuk $namaLokasi berhasil dijalankan "
                        . "($jumlahHariPrediksi hari x " . count($JAM_SLOT_LIST) . " slot jam: "
                        . implode(", ", $JAM_SLOT_LIST) . "). "
                        . "Parameter yang diprediksi: " . implode(", ", $targetList) . ".",
        "nama_lokasi" => $namaLokasi,
        "sumber"      => "prediksi.php",
        "data_tambahan" => [
            "jumlah_hari"    => $jumlahHariPrediksi,
            "jam_slot"       => $JAM_SLOT_LIST,
            "monitoring_id"  => $monitoringId,
            "akurasi_aqi"    => $akurasiAqi,
            "aqi_tertinggi"  => $aqiTertinggi,
        ],
    ], 1);

    // (opsional) kalau ingin sekaligus memberi notifikasi WARNING/DANGER
    // saat hasil prediksi menunjukkan AQI tinggi, aktifkan baris berikut:
    // if ($aqiTertinggi !== null) {
    //     cek_dan_notifikasi_aqi($conn, $namaLokasi, $aqiTertinggi, "prediksi.php");
    // }

    echo json_encode([
        "status"  => true,
        "message" => "Prediksi berhasil dijalankan ($jumlahHariPrediksi hari x " . count($JAM_SLOT_LIST) . " slot jam)",
        "data"    => $hasil
    ]);
    exit;
}

// =====================================================
// GET_PREDIKSI -- ambil hasil prediksi + metadata model (dicari
// lewat monitoring_id) buat ditampilkan ulang tanpa re-run.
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

    $resultModel = mysqli_query($conn, "SELECT target, algoritma, mape, akurasi, jumlah_data_latih, status, trained_at FROM model_prediksi WHERE monitoring_id = $monitoringId");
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

    echo json_encode(["status" => true, "model" => (object) $modelPerTarget, "data" => $prediksi]);
    exit;
}

// =====================================================
// LIST -- daftar SEMUA lokasi dari tabel monitoring (ADMIN).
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
// LIST_USER -- daftar lokasi utk dropdown di sisi USER.
// =====================================================
if ($action == "list_user") {
    $q = mysqli_query($conn, "SELECT DISTINCT nama_lokasi FROM monitoring_prediksi ORDER BY nama_lokasi ASC");
    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }
    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

echo json_encode(["status" => false, "message" => "Action tidak valid"]);