<?php
/**
 * ============================================================
 * user/notifikasi.php
 * ------------------------------------------------------------
 * Endpoint notifikasi SISI USER. Dipanggil dari Flutter oleh
 * NotifikasiUserService dengan action: list, tandai_dibaca,
 * tandai_semua_dibaca, hapus.
 *
 * Gaya kode mengikuti admin/laporan.php: koneksi dari db.php
 * ($conn), mysqli prosedural, response "status" => "success"/"failed".
 *
 * ASUMSI:
 * - Tidak ada session PHP. id_user dikirim langsung dari Flutter
 *   di body POST setiap request (sama seperti dikirim_oleh di
 *   admin/laporan.php). Kalau proyekmu sebenarnya pakai session,
 *   tinggal ganti bagian "AMBIL ID USER" di bawah.
 * - Tabel `notifikasi` punya kolom: id, id_user, tipe, severity,
 *   judul, pesan, nama_lokasi, sumber, data_tambahan (JSON text,
 *   nullable), dibaca (0/1), created_at. Sesuaikan bila beda.
 * ============================================================
 */

header("Content-Type: application/json");
include __DIR__ . "/../db.php";

$action = $_POST['action'] ?? '';

// ---------------------------------------------
// AMBIL ID USER
// (langsung dari POST, bukan session -- lihat catatan ASUMSI)
// ---------------------------------------------
$idUser = isset($_POST['id_user']) && $_POST['id_user'] !== ''
    ? (int) $_POST['id_user']
    : null;

if (!$idUser) {
    echo json_encode([
        "status" => "failed",
        "message" => "id_user tidak valid"
    ]);
    exit;
}

// =====================================================
// ACTION: list
// Body: id_user, severity (opsional), lokasi (opsional, "semua" = semua)
// =====================================================
if ($action == "list") {
    $severity = strtoupper(trim($_POST['severity'] ?? ''));
    $lokasi   = trim($_POST['lokasi'] ?? 'semua');

    $sql = "SELECT id, tipe, severity, judul, pesan, nama_lokasi, sumber,
                   data_tambahan, dibaca, created_at
            FROM notifikasi
            WHERE id_user = ?";
    $tipeParam = "i";
    $params    = [$idUser];

    if ($severity !== '') {
        $sql       .= " AND severity = ?";
        $tipeParam .= "s";
        $params[]   = $severity;
    }

    if ($lokasi !== '' && strtolower($lokasi) !== 'semua') {
        $sql       .= " AND nama_lokasi = ?";
        $tipeParam .= "s";
        $params[]   = $lokasi;
    }

    $sql .= " ORDER BY created_at DESC";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        echo json_encode(["status" => "failed", "message" => "Query gagal disiapkan"]);
        exit;
    }
    mysqli_stmt_bind_param($stmt, $tipeParam, ...$params);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    $data            = [];
    $belumDibaca     = 0;
    $totalPeringatan = 0;

    while ($row = mysqli_fetch_assoc($result)) {
        if (!empty($row['data_tambahan'])) {
            $decoded = json_decode($row['data_tambahan'], true);
            $row['data_tambahan'] = is_array($decoded) ? $decoded : null;
        } else {
            $row['data_tambahan'] = null;
        }

        if ((string) $row['dibaca'] === '0') {
            $belumDibaca++;
        }
        if (in_array($row['severity'], ['WARNING', 'DANGER'], true)) {
            $totalPeringatan++;
        }

        $data[] = $row;
    }
    mysqli_stmt_close($stmt);

    echo json_encode([
        "status"           => "success",
        "data"             => $data,
        "belum_dibaca"     => $belumDibaca,
        "total_peringatan" => $totalPeringatan,
    ]);
    exit;
}

// =====================================================
// ACTION: tandai_dibaca
// Body: id_user, id
// =====================================================
if ($action == "tandai_dibaca") {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(["status" => "failed", "message" => "id notifikasi tidak valid"]);
        exit;
    }

    $stmt = mysqli_prepare($conn, "UPDATE notifikasi SET dibaca = 1 WHERE id = ? AND id_user = ?");
    mysqli_stmt_bind_param($stmt, "ii", $id, $idUser);
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    echo json_encode($success
        ? ["status" => "success", "message" => "Notifikasi ditandai sudah dibaca"]
        : ["status" => "failed", "message" => "Gagal menandai notifikasi"]
    );
    exit;
}

// =====================================================
// ACTION: tandai_semua_dibaca
// Body: id_user
// =====================================================
if ($action == "tandai_semua_dibaca") {
    $stmt = mysqli_prepare($conn, "UPDATE notifikasi SET dibaca = 1 WHERE id_user = ? AND dibaca = 0");
    mysqli_stmt_bind_param($stmt, "i", $idUser);
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    echo json_encode($success
        ? ["status" => "success", "message" => "Semua notifikasi ditandai sudah dibaca"]
        : ["status" => "failed", "message" => "Gagal menandai semua notifikasi"]
    );
    exit;
}

// =====================================================
// ACTION: hapus
// Body: id_user, id
// =====================================================
if ($action == "hapus") {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(["status" => "failed", "message" => "id notifikasi tidak valid"]);
        exit;
    }

    $stmt = mysqli_prepare($conn, "DELETE FROM notifikasi WHERE id = ? AND id_user = ?");
    mysqli_stmt_bind_param($stmt, "ii", $id, $idUser);
    mysqli_stmt_execute($stmt);
    $terhapus = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);

    echo json_encode($terhapus > 0
        ? ["status" => "success", "message" => "Notifikasi berhasil dihapus"]
        : ["status" => "failed", "message" => "Notifikasi tidak ditemukan atau bukan milik Anda"]
    );
    exit;
}

mysqli_close($conn);