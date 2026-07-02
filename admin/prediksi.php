<?php
/**
 * ====================================================================
 * prediksi.php -- FITUR PREDIKSI KUALITAS UDARA (Decision Tree)
 * Berdiri sendiri, terpisah dari monitoring.php.
 * 7 target: aqi, pm25, pm10, co, no2, so2, o3
 * Prediksi per SLOT JAM (08, 12, 17, 20, 22) x N hari ke depan.
 * Kolom `tanggal` di monitoring_prediksi adalah DATETIME, jadi jam
 * disimpan langsung di situ (mis. 2026-07-04 08:00:00) -- tidak
 * perlu kolom jam terpisah.
 * ====================================================================
 * Action yang tersedia:
 * - latih_model       : latih ulang Decision Tree utk 7 parameter (ADMIN)
 * - jalankan_prediksi  : proyeksikan N hari x 5 slot jam ke depan (ADMIN)
 * - get_prediksi       : ambil hasil prediksi + info model tersimpan
 * - list               : daftar SEMUA lokasi dari tabel monitoring (ADMIN)
 * - list_user          : daftar lokasi yg SUDAH punya hasil prediksi,
 *                        diambil dari monitoring_prediksi (USER)
 *
 * CATATAN: tambahkan pengecekan role admin di awal masing-masing
 * 3 action di atas kalau diperlukan.
 * ====================================================================
 */

include __DIR__ . "/../db.php";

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
// 1 baris = 1 slot jam (bukan 1 hari lagi).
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
// HELPER: variance sekumpulan angka (kriteria split Decision
// Tree regresi -- split terbaik = variance gabungan kiri+kanan
// paling kecil / variance reduction terbesar)
// =====================================================
function hitungVarian($values) {
    $n = count($values);
    if ($n === 0) return 0;

    $mean  = array_sum($values) / $n;
    $sumSq = 0;
    foreach ($values as $v) {
        $sumSq += ($v - $mean) ** 2;
    }
    return $sumSq / $n;
}

// =====================================================
// HELPER: cari kombinasi (fitur, threshold) terbaik untuk
// memecah node (standar CART untuk fitur numerik).
// =====================================================
function cariSplitTerbaik($data, $fiturList, $target) {
    $n = count($data);
    $terbaik = null;
    $varianTerbaik = INF;

    foreach ($fiturList as $fitur) {
        $nilaiUnik = array_values(array_unique(array_column($data, $fitur)));
        sort($nilaiUnik);

        for ($i = 0; $i < count($nilaiUnik) - 1; $i++) {
            $threshold = ($nilaiUnik[$i] + $nilaiUnik[$i + 1]) / 2;

            $kiri  = [];
            $kanan = [];
            foreach ($data as $row) {
                if ($row[$fitur] <= $threshold) {
                    $kiri[] = $row[$target];
                } else {
                    $kanan[] = $row[$target];
                }
            }

            if (empty($kiri) || empty($kanan)) continue;

            $varianGabungan = (count($kiri) / $n) * hitungVarian($kiri)
                            + (count($kanan) / $n) * hitungVarian($kanan);

            if ($varianGabungan < $varianTerbaik) {
                $varianTerbaik = $varianGabungan;
                $terbaik = ["fitur" => $fitur, "threshold" => $threshold];
            }
        }
    }

    return $terbaik;
}

// =====================================================
// HELPER: bangun Decision Tree regresi secara rekursif.
// =====================================================
function bangunPohon($data, $fiturList, $target, $depth = 0, $maxDepth = 4, $minSamplesSplit = 4) {
    $nilaiTarget = array_column($data, $target);
    $rataRata    = array_sum($nilaiTarget) / count($nilaiTarget);

    if ($depth >= $maxDepth || count($data) < $minSamplesSplit || hitungVarian($nilaiTarget) < 0.0001) {
        return ["tipe" => "daun", "nilai" => round($rataRata, 4)];
    }

    $split = cariSplitTerbaik($data, $fiturList, $target);
    if (!$split) {
        return ["tipe" => "daun", "nilai" => round($rataRata, 4)];
    }

    $kiriData  = [];
    $kananData = [];
    foreach ($data as $row) {
        if ($row[$split["fitur"]] <= $split["threshold"]) {
            $kiriData[] = $row;
        } else {
            $kananData[] = $row;
        }
    }

    return [
        "tipe"      => "cabang",
        "fitur"     => $split["fitur"],
        "threshold" => $split["threshold"],
        "kiri"      => bangunPohon($kiriData, $fiturList, $target, $depth + 1, $maxDepth, $minSamplesSplit),
        "kanan"     => bangunPohon($kananData, $fiturList, $target, $depth + 1, $maxDepth, $minSamplesSplit),
    ];
}

// =====================================================
// HELPER: telusuri pohon untuk memprediksi 1 baris fitur ($x)
// =====================================================
function prediksiPohon($node, $x) {
    if ($node["tipe"] === "daun") {
        return $node["nilai"];
    }
    if ($x[$node["fitur"]] <= $node["threshold"]) {
        return prediksiPohon($node["kiri"], $x);
    } else {
        return prediksiPohon($node["kanan"], $x);
    }
}

// =====================================================
// HELPER: hitung MAPE pakai backtest.
// =====================================================
function hitungMapePohon($rows, $fiturList, $target, $maxDepth, $minSamplesSplit) {
    $n = count($rows);
    $jumlahTest = max(1, (int) round($n * 0.2));

    if ($n - $jumlahTest < $minSamplesSplit) return null;

    $train = array_slice($rows, 0, $n - $jumlahTest);
    $test  = array_slice($rows, $n - $jumlahTest);

    $pohon = bangunPohon($train, $fiturList, $target, 0, $maxDepth, $minSamplesSplit);

    $errorPersen = [];
    foreach ($test as $row) {
        $prediksi = prediksiPohon($pohon, $row);
        $aktual   = $row[$target];
        if ($aktual != 0) {
            $errorPersen[] = abs($aktual - $prediksi) / abs($aktual) * 100;
        }
    }

    if (empty($errorPersen)) return null;
    return array_sum($errorPersen) / count($errorPersen);
}


// =====================================================
// LATIH_MODEL -- bangun ulang Decision Tree untuk ke-7 target
// dari histori terbaru (dicari lewat monitoring_id), disusun per
// SLOT JAM dulu, lalu simpan ke model_prediksi.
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

    $fiturList       = ["urutan_ke", "hari_dalam_minggu", "jam", "lag1", "lag2"];
    $maxDepth        = 4;
    $minSamplesSplit = 4;

    $namaLokasiEsc = mysqli_real_escape_string($conn, $namaLokasi);
    $trainedAtWib  = (new DateTime("now", $tzWIB))->format("Y-m-d H:i:s");

    $ringkasan = [];

    foreach ($TARGET_LIST as $target) {
        $rows = siapkanDataLatih($dataSlot, $target);

        $mape    = hitungMapePohon($rows, $fiturList, $target, $maxDepth, $minSamplesSplit);
        $akurasi = $mape !== null ? round(max(0, 100 - $mape), 2) : null;

        $pohon = bangunPohon($rows, $fiturList, $target, 0, $maxDepth, $minSamplesSplit);

        $treeJsonEsc   = mysqli_real_escape_string($conn, json_encode($pohon));
        $akurasiEsc    = $akurasi ?? 0;
        $mapeEsc       = $mape ?? 0;
        $jumlahDataEsc = count($rows);

        mysqli_query($conn, "
            INSERT INTO model_prediksi (
                monitoring_id, nama_lokasi, target, tree_json, max_depth, min_samples_split,
                mape, akurasi, jumlah_data_latih, status, trained_at
            ) VALUES (
                $monitoringId, '$namaLokasiEsc', '$target', '$treeJsonEsc', $maxDepth, $minSamplesSplit,
                '$mapeEsc', '$akurasiEsc', '$jumlahDataEsc', 'aktif', '$trainedAtWib'
            )
            ON DUPLICATE KEY UPDATE
                nama_lokasi = VALUES(nama_lokasi),
                tree_json = VALUES(tree_json),
                mape = VALUES(mape), akurasi = VALUES(akurasi),
                jumlah_data_latih = VALUES(jumlah_data_latih),
                status = 'aktif', trained_at = VALUES(trained_at)
        ");

        $ringkasan[$target] = [
            "akurasi" => (float) $akurasiEsc,
            "mape"    => $mape !== null ? round($mape, 2) : null,
        ];
    }

    echo json_encode([
        "status"  => true,
        "message" => "Model Decision Tree berhasil dilatih ulang untuk 7 parameter (per slot jam)",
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
// JALANKAN_PREDIKSI -- pakai pohon tersimpan (dicari lewat
// monitoring_id) untuk memproyeksikan N hari x slot jam ke depan
// secara recursive, simpan ke monitoring_prediksi.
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

    $targetList     = $TARGET_LIST;
    $pohonPerTarget = [];
    $akurasiAqi     = null;

    foreach ($targetList as $target) {
        $result = mysqli_query($conn, "SELECT * FROM model_prediksi WHERE monitoring_id = $monitoringId AND target = '$target' AND status = 'aktif' LIMIT 1");
        $model  = $result ? mysqli_fetch_assoc($result) : null;

        if (!$model) {
            echo json_encode(["status" => false, "message" => "Belum ada model aktif untuk lokasi ini ($target). Latih model dulu."]);
            exit;
        }

        $pohonPerTarget[$target] = json_decode($model["tree_json"], true);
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
    $lag = [];
    foreach ($targetList as $target) {
        $lag[$target] = [
            "lag1" => $dataSlot[$n - 1][$target],
            "lag2" => $dataSlot[$n - 2][$target],
        ];
    }

    $hasil    = [];
    $urutanKe = $n - 1; // dilanjutkan dari urutan_ke terakhir data aktual
    $slotKe   = 0;      // index slot ke berapa sejak prediksi dimulai (buat confidence)

    for ($h = 1; $h <= $jumlahHariPrediksi; $h++) {
        foreach ($JAM_SLOT_LIST as $jamSlot) {
            $urutanKe++;
            $slotKe++;

            $tanggal = new DateTime("now", $tzWIB);
            $tanggal->modify("+$h day");
            $tanggal->setTime($jamSlot, 0, 0);

            $tanggalStr      = $tanggal->format("Y-m-d H:i:s");
            $hariDalamMinggu = (int) $tanggal->format("N");

            $prediksiSlotIni = [];

            foreach ($targetList as $target) {
                $fitur = [
                    "urutan_ke"         => $urutanKe,
                    "hari_dalam_minggu" => $hariDalamMinggu,
                    "jam"               => $jamSlot,
                    "lag1"              => $lag[$target]["lag1"],
                    "lag2"              => $lag[$target]["lag2"],
                ];

                $nilaiPrediksi = max(0, prediksiPohon($pohonPerTarget[$target], $fitur));
                $prediksiSlotIni[$target] = round($nilaiPrediksi, 4);

                // geser lag buat slot berikutnya (recursive forecasting)
                $lag[$target]["lag2"] = $lag[$target]["lag1"];
                $lag[$target]["lag1"] = $nilaiPrediksi;
            }

            // confidence turun per slot (bukan per hari lagi), berdasarkan akurasi model AQI
            $confidence = max(40, ($akurasiAqi ?? 70) - ($slotKe * 1.5));
            $confEsc    = round($confidence, 1);

            $aqiEsc  = round($prediksiSlotIni["aqi"], 1);
            $pm25Esc = $prediksiSlotIni["pm25"];
            $pm10Esc = $prediksiSlotIni["pm10"];
            $coEsc   = $prediksiSlotIni["co"];
            $no2Esc  = $prediksiSlotIni["no2"];
            $so2Esc  = $prediksiSlotIni["so2"];
            $o3Esc   = $prediksiSlotIni["o3"];

            mysqli_query($conn, "
                INSERT INTO monitoring_prediksi (
                    monitoring_id, nama_lokasi, tanggal,
                    aqi_prediksi, pm25_prediksi, pm10_prediksi,
                    co_prediksi, no2_prediksi, so2_prediksi, o3_prediksi,
                    confidence
                ) VALUES (
                    $monitoringId, '$namaLokasiEsc', '$tanggalStr',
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

            $hasil[] = [
                "tanggal"       => $tanggalStr,
                "jam"           => $jamSlot,
                "aqi_prediksi"  => $aqiEsc,
                "pm25_prediksi" => $pm25Esc,
                "pm10_prediksi" => $pm10Esc,
                "co_prediksi"   => $coEsc,
                "no2_prediksi"  => $no2Esc,
                "so2_prediksi"  => $so2Esc,
                "o3_prediksi"   => $o3Esc,
                "confidence"    => $confEsc,
            ];
        }
    }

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

    $resultModel = mysqli_query($conn, "SELECT target, mape, akurasi, jumlah_data_latih, status, trained_at FROM model_prediksi WHERE monitoring_id = $monitoringId");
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
// Dipakai di sisi admin (mis. utk dropdown latih_model /
// jalankan_prediksi), karena admin perlu bisa memilih lokasi
// yang BELUM punya model/prediksi sama sekali juga.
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
// Hanya lokasi yang SUDAH punya hasil prediksi (ada baris
// di monitoring_prediksi), supaya user tidak bisa memilih
// lokasi yang hasilnya pasti kosong.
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