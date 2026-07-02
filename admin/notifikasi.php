<?php

include __DIR__ . "/../db.php"; //notifikasi.php

header("Content-Type: application/json");

$action = $_POST["action"] ?? ($_GET["action"] ?? "");

// =========================================================
// LIST NOTIFIKASI (bisa filter belum_dibaca, tipe, severity)
// =========================================================
if ($action == "list") {

    $hanyaBelumDibaca = ($_POST["belum_dibaca"] ?? "") === "1";
    $tipe     = trim($_POST["tipe"] ?? "");
    $severity = trim($_POST["severity"] ?? "");

    $query = "SELECT * FROM notifikasi WHERE 1=1";

    if ($hanyaBelumDibaca) {
        $query .= " AND dibaca = 0";
    }

    if ($tipe !== "") {
        $tipeEsc = mysqli_real_escape_string($conn, $tipe);
        $query .= " AND tipe = '$tipeEsc'";
    }

    if (in_array($severity, ["INFO", "WARNING", "DANGER"])) {
        $query .= " AND severity = '$severity'";
    }

    $query .= " ORDER BY created_at DESC LIMIT 100";

    $q = mysqli_query($conn, $query);
    $data = [];
    while ($r = mysqli_fetch_assoc($q)) {
        // decode data_tambahan supaya Flutter terima objek, bukan string JSON mentah
        $r["data_tambahan"] = $r["data_tambahan"] ? json_decode($r["data_tambahan"], true) : null;
        $data[] = $r;
    }

    echo json_encode(["status" => true, "data" => $data]);
    exit;
}

// =========================================================
// HITUNG JUMLAH BELUM DIBACA (untuk badge angka di ikon lonceng)
// =========================================================
if ($action == "jumlah_belum_dibaca") {
    $q = mysqli_query($conn, "SELECT COUNT(*) AS jumlah FROM notifikasi WHERE dibaca = 0");
    $r = mysqli_fetch_assoc($q);

    echo json_encode(["status" => true, "jumlah" => (int) $r["jumlah"]]);
    exit;
}

// =========================================================
// TANDAI 1 NOTIFIKASI SUDAH DIBACA
// =========================================================
if ($action == "tandai_dibaca") {
    $id = $_POST["id"] ?? "";

    if ($id === "") {
        echo json_encode(["status" => false, "message" => "ID tidak valid"]);
        exit;
    }

    $idEsc = mysqli_real_escape_string($conn, $id);
    mysqli_query($conn, "UPDATE notifikasi SET dibaca = 1 WHERE id = '$idEsc'");

    echo json_encode(["status" => true, "message" => "Notifikasi ditandai sudah dibaca"]);
    exit;
}

// =========================================================
// TANDAI SEMUA SUDAH DIBACA
// =========================================================
if ($action == "tandai_semua_dibaca") {
    mysqli_query($conn, "UPDATE notifikasi SET dibaca = 1 WHERE dibaca = 0");

    echo json_encode(["status" => true, "message" => "Semua notifikasi ditandai sudah dibaca"]);
    exit;
}

// =========================================================
// HAPUS 1 NOTIFIKASI
// =========================================================
if ($action == "hapus") {
    $id = $_POST["id"] ?? "";

    if ($id === "") {
        echo json_encode(["status" => false, "message" => "ID tidak valid"]);
        exit;
    }

    $idEsc = mysqli_real_escape_string($conn, $id);
    $result = mysqli_query($conn, "DELETE FROM notifikasi WHERE id = '$idEsc'");

    if ($result && mysqli_affected_rows($conn) > 0) {
        echo json_encode(["status" => true, "message" => "Notifikasi berhasil dihapus"]);
    } else {
        echo json_encode(["status" => false, "message" => "Notifikasi tidak ditemukan"]);
    }
    exit;
}

// =========================================================
// HAPUS SEMUA NOTIFIKASI YANG SUDAH DIBACA (bersih-bersih)
// =========================================================
if ($action == "hapus_yang_dibaca") {
    mysqli_query($conn, "DELETE FROM notifikasi WHERE dibaca = 1");

    echo json_encode(["status" => true, "message" => "Notifikasi yang sudah dibaca berhasil dihapus"]);
    exit;
}

echo json_encode(["status" => false, "message" => "Action tidak valid"]);
?>