<?php
/**
 * ====================================================================
 * user_prediksi.php -- FITUR PREDIKSI KUALITAS UDARA (sisi USER)
 * Lokasi file: /user/user_prediksi.php
 * Read-only untuk data prediksi. Tidak ada logic training Decision
 * Tree di sini -- itu murni tugas admin (lihat /admin/prediksi.php).
 * ====================================================================
 * Action yang tersedia:
 * - get_prediksi   : ambil hasil prediksi (per slot jam) + info akurasi
 *                    model utk 1 lokasi tertentu
 * - list_user      : daftar lokasi yang SUDAH punya hasil prediksi
 *                    (dropdown pemilih lokasi di sisi user)
 * - cek_favorit    : cek apakah lokasi (by nama) sudah difavoritkan
 *                    user yang sedang login (tabel favorit_prediksi)
 * - toggle_favorit : tambah/hapus favorit lokasi (by nama) untuk
 *                    user yang sedang login (tabel favorit_prediksi)
 *
 * TAMBAHAN: fitur favorit khusus Prediksi (mirip halaman Peta/Histori
 * secara tampilan, tapi datanya SENGAJA DIPISAH). Disimpan di tabel
 * baru `favorit_prediksi` (lihat migration_favorit_prediksi.sql),
 * dikunci ke `monitoring_id` -- BUKAN ke tabel `lokasi`/`favorit_lokasi`
 * (Peta) maupun `favorit_histori` (Histori). Jadi masing-masing
 * halaman punya data favoritnya sendiri-sendiri, tidak saling
 * bergantung satu sama lain.
 *
 * get_prediksi dan list_user hanya MEMBACA dari tabel monitoring,
 * monitoring_prediksi, dan model_prediksi -- tidak pernah menulis.
 * ====================================================================
 */

session_start();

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
// HELPER: ambil & validasi user_id yang sedang login.
// Sama seperti di user/user_peta.php & user/user_history.php --
// session dulu, fallback ke $_POST['user_id'] selama session belum
// dipastikan jalan penuh di sisi client.
// =====================================================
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

// =====================================================
// CEK_FAVORIT -- cek status favorit sebuah lokasi (by nama)
// untuk user yang sedang login. Dipanggil saat halaman
// prediksi dibuka / lokasi dipilih, supaya ikon hati langsung
// menampilkan status yang benar.
//
// Tabel yang dipakai: `favorit_prediksi` (terpisah dari
// favorit_lokasi di Peta maupun favorit_histori di Histori).
//
// Parameter POST:
//   nama_lokasi : wajib
//   user_id     : wajib (fallback kalau session belum aktif)
//
// Response:
//   monitoring_id : id di tabel `monitoring`
//   is_favorit    : true/false
// =====================================================
if ($action == "cek_favorit") {

    $userId = ambilUserId($conn);

    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");
    if ($namaLokasi === "") {
        echo json_encode(["status" => false, "message" => "nama_lokasi tidak valid"]);
        exit;
    }

    $monitoring = getMonitoringByNama($conn, $namaLokasi);
    if (!$monitoring) {
        echo json_encode([
            "status" => true,
            "monitoring_id" => null,
            "is_favorit" => false
        ]);
        exit;
    }
    $monitoringId = (int) $monitoring["id"];

    $cek = mysqli_query(
        $conn,
        "SELECT id FROM favorit_prediksi WHERE user_id='$userId' AND monitoring_id='$monitoringId'"
    );

    echo json_encode([
        "status" => true,
        "monitoring_id" => $monitoringId,
        "is_favorit" => mysqli_num_rows($cek) > 0
    ]);

    exit;
}

// =====================================================
// TOGGLE_FAVORIT -- tambah/hapus favorit lokasi (by nama)
// untuk user yang sedang login.
//
// Tabel yang dipakai: `favorit_prediksi` (terpisah dari
// favorit_lokasi di Peta maupun favorit_histori di Histori).
//
// Parameter POST:
//   nama_lokasi : wajib
//   user_id     : wajib (fallback kalau session belum aktif)
//
// Response:
//   is_favorit : status BARU setelah toggle (true/false)
// =====================================================
if ($action == "toggle_favorit") {

    $userId = ambilUserId($conn);

    $namaLokasi = trim($_POST["nama_lokasi"] ?? "");
    if ($namaLokasi === "") {
        echo json_encode(["status" => false, "message" => "nama_lokasi tidak valid"]);
        exit;
    }

    $monitoring = getMonitoringByNama($conn, $namaLokasi);
    if (!$monitoring) {
        echo json_encode([
            "status" => false,
            "message" => "Lokasi \"$namaLokasi\" tidak ditemukan"
        ]);
        exit;
    }
    $monitoringId = (int) $monitoring["id"];

    $cek = mysqli_query(
        $conn,
        "SELECT id FROM favorit_prediksi WHERE user_id='$userId' AND monitoring_id='$monitoringId'"
    );

    if (mysqli_num_rows($cek) > 0) {
        mysqli_query(
            $conn,
            "DELETE FROM favorit_prediksi WHERE user_id='$userId' AND monitoring_id='$monitoringId'"
        );
        echo json_encode([
            "status" => true,
            "is_favorit" => false,
            "message" => "Lokasi dihapus dari favorit"
        ]);
        exit;
    }

    mysqli_query(
        $conn,
        "INSERT INTO favorit_prediksi (user_id, monitoring_id, created_at) VALUES ('$userId', '$monitoringId', NOW())"
    );

    echo json_encode([
        "status" => true,
        "is_favorit" => true,
        "message" => "Lokasi ditambahkan ke favorit"
    ]);

    exit;
}

// =====================================================
// FAVORIT_LIST -- daftar SEMUA lokasi yang difavoritkan user
// khusus dari halaman Prediksi (tabel favorit_prediksi). Dipakai
// di halaman "Tersimpan" untuk menampilkan daftar favorit per
// kategori.
//
// Parameter POST:
//   user_id : wajib (fallback kalau session belum aktif)
//
// Response:
//   data : list { monitoring_id, nama_lokasi }
// =====================================================
if ($action == "favorit_list") {

    $userId = ambilUserId($conn);

    $q = mysqli_query($conn, "
        SELECT m.id AS monitoring_id, m.nama_lokasi
        FROM favorit_prediksi fp
        JOIN monitoring m ON m.id = fp.monitoring_id
        WHERE fp.user_id = '$userId'
        ORDER BY m.nama_lokasi ASC
    ");

    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $data[] = $r;
    }

    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

echo json_encode(["status" => false, "message" => "Action tidak valid"]);