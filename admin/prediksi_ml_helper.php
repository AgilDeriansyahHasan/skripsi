<?php
/**
 * prediksi_ml_helper.php
 * Helper untuk memanggil ml_prediksi/train_predict.py (Random Forest
 * Regressor, scikit-learn) dari prediksi.php lewat shell_exec.
 *
 * Payload dikirim lewat FILE SEMENTARA (bukan argv langsung), supaya
 * tidak kena batas panjang command line (data historis bisa banyak
 * baris x 7 target) dan lebih aman dari shell injection.
 */

function panggil_ml_prediksi(string $mode, array $payload): array {
    $payload["mode"] = $mode;

    $tmpFile = tempnam(sys_get_temp_dir(), "prediksi_ml_");
    file_put_contents($tmpFile, json_encode($payload));

    // Sesuaikan path python kalau perlu, mis. "/usr/bin/python3"
    $pythonBin  = "C:\\Users\\agild\\AppData\\Local\\Programs\\Python\\Python313\\python.exe";
    $scriptPath = __DIR__ . "/../ml/train_predict.py";

    $cmd = escapeshellcmd($pythonBin) . " " . escapeshellarg($scriptPath) . " " . escapeshellarg($tmpFile);
    $output = shell_exec($cmd . " 2>&1");

    @unlink($tmpFile);

    $hasil = json_decode($output, true);

    if (!is_array($hasil) || !isset($hasil["status"])) {
        return [
            "status"  => false,
            "message" => "Gagal menjalankan proses ML prediksi",
            "raw"     => $output,
        ];
    }

    return $hasil;
}