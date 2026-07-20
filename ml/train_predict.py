#!/usr/bin/env python3
"""
train_predict.py
Model ML sungguhan (Random Forest Regressor, scikit-learn) untuk prediksi
kualitas udara per slot jam -- menggantikan Decision Tree buatan tangan
yang sebelumnya ditulis langsung di PHP (prediksi.php: bangunPohon dkk).

Fitur, target, cara susun data per slot jam, lag1/lag2, dan cara hitung
akurasi (MAPE, backtest 80/20 berurutan waktu) SENGAJA dibuat sama persis
seperti versi PHP sebelumnya, supaya hasilnya bisa dibandingkan apple-to-apple.

Dipanggil dari PHP (prediksi_ml_helper.php) lewat shell_exec. Payload
dikirim lewat FILE SEMENTARA (bukan argv langsung), supaya tidak kena
batas panjang command line dan lebih aman dari shell injection.

Cara pakai:
    python3 train_predict.py /path/ke/payload.json

payload.json wajib punya field "mode": "train" atau "predict".

MODE "train" -- payload:
{
  "mode": "train",
  "monitoring_id": 12,
  "targets": {
    "aqi":  [ {"urutan_ke":.., "hari_dalam_minggu":.., "jam":.., "lag1":.., "lag2":.., "aqi":..}, ... ],
    "pm25": [ ... ],
    ... (7 target: aqi, pm25, pm10, co, no2, so2, o3)
  }
}
Output (stdout):
{"status": true, "ringkasan": {"aqi": {"status":true,"model_path":"...","akurasi":82.3,"mape":17.7,"jumlah_data_latih":45}, ...}}

MODE "predict" -- payload:
{
  "mode": "predict",
  "monitoring_id": 12,
  "targets": ["aqi","pm25","pm10","co","no2","so2","o3"],
  "slots": [ {"tanggal":"2026-07-15 08:00:00","jam":8,"hari_dalam_minggu":3,"urutan_ke":45,"slot_ke":1}, ... ],
  "lag_awal": { "aqi": {"lag1":.., "lag2":..}, "pm25": {...}, ... },
  "akurasi_aqi": 82.3
}
Output (stdout):
{"status": true, "data": [ {"tanggal":..,"jam":..,"aqi_prediksi":..,"pm25_prediksi":..,...,"confidence":..}, ... ]}

Butuh: pip install scikit-learn pandas numpy joblib
"""

import sys
import os
import json
import numpy as np
import pandas as pd
from sklearn.ensemble import RandomForestRegressor
import joblib

FITUR = ["urutan_ke", "hari_dalam_minggu", "jam", "lag1", "lag2"]
MODEL_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), "models")
os.makedirs(MODEL_DIR, exist_ok=True)


def path_model(monitoring_id, target):
    return os.path.join(MODEL_DIR, f"{monitoring_id}_{target}.pkl")


def hitung_mape(y_true, y_pred):
    y_true = np.array(y_true, dtype=float)
    y_pred = np.array(y_pred, dtype=float)
    mask = y_true != 0
    if not mask.any():
        return None
    return float(np.mean(np.abs((y_true[mask] - y_pred[mask]) / y_true[mask])) * 100)


def mode_train(payload):
    monitoring_id = payload["monitoring_id"]
    targets = payload["targets"]

    ringkasan = {}

    for target, rows in targets.items():
        df = pd.DataFrame(rows)

        if len(df) < 8:
            ringkasan[target] = {
                "status": False,
                "message": f"Data terlalu sedikit untuk target '{target}' ({len(df)} baris)",
            }
            continue

        X = df[FITUR].values
        y = df[target].values

        # Backtest 80/20 BERURUTAN WAKTU (bukan diacak) -- sama seperti versi PHP,
        # supaya evaluasi mencerminkan forecasting sungguhan (bukan interpolasi).
        n = len(df)
        n_test = max(1, int(round(n * 0.2)))
        n_train = n - n_test

        mape = None
        akurasi = None

        if n_train >= 4:
            model_bt = RandomForestRegressor(n_estimators=200, max_depth=8, random_state=42)
            model_bt.fit(X[:n_train], y[:n_train])
            pred_test = model_bt.predict(X[n_train:])
            mape = hitung_mape(y[n_train:], pred_test)
            if mape is not None:
                akurasi = round(max(0, 100 - mape), 2)

        # Model final dilatih dari SEMUA data historis (dipakai untuk deployment nyata)
        model_final = RandomForestRegressor(n_estimators=200, max_depth=8, random_state=42)
        model_final.fit(X, y)

        mp = path_model(monitoring_id, target)
        joblib.dump(model_final, mp)

        ringkasan[target] = {
            "status": True,
            "model_path": mp,
            "akurasi": akurasi,
            "mape": round(mape, 2) if mape is not None else None,
            "jumlah_data_latih": n,
        }

    print(json.dumps({"status": True, "ringkasan": ringkasan}))


def mode_predict(payload):
    monitoring_id = payload["monitoring_id"]
    targets = payload["targets"]
    slots = payload["slots"]
    lag = {t: dict(payload["lag_awal"][t]) for t in targets}
    akurasi_aqi = payload.get("akurasi_aqi") or 70

    modelnya = {}
    for target in targets:
        mp = path_model(monitoring_id, target)
        if not os.path.exists(mp):
            print(json.dumps({"status": False, "message": f"Model untuk target '{target}' belum ada, latih dulu."}))
            return
        modelnya[target] = joblib.load(mp)

    hasil = []
    for slot in slots:
        prediksi_slot = {}
        for target in targets:
            x = np.array([[
                slot["urutan_ke"],
                slot["hari_dalam_minggu"],
                slot["jam"],
                lag[target]["lag1"],
                lag[target]["lag2"],
            ]])
            pred = float(max(0, modelnya[target].predict(x)[0]))
            prediksi_slot[target] = round(pred, 4)

            # geser lag buat slot berikutnya (recursive forecasting, sama seperti versi PHP)
            lag[target]["lag2"] = lag[target]["lag1"]
            lag[target]["lag1"] = pred

        confidence = max(40, akurasi_aqi - (slot["slot_ke"] * 1.5))

        hasil.append({
            "tanggal": slot["tanggal"],
            "jam": slot["jam"],
            "aqi_prediksi": round(prediksi_slot["aqi"], 1),
            "pm25_prediksi": prediksi_slot["pm25"],
            "pm10_prediksi": prediksi_slot["pm10"],
            "co_prediksi": prediksi_slot["co"],
            "no2_prediksi": prediksi_slot["no2"],
            "so2_prediksi": prediksi_slot["so2"],
            "o3_prediksi": prediksi_slot["o3"],
            "confidence": round(confidence, 1),
        })

    print(json.dumps({"status": True, "data": hasil}))


def main():
    if len(sys.argv) < 2:
        print(json.dumps({"status": False, "message": "Path payload tidak diberikan"}))
        sys.exit(1)

    payload_path = sys.argv[1]
    with open(payload_path, "r") as f:
        payload = json.load(f)

    mode = payload.get("mode")

    if mode == "train":
        mode_train(payload)
    elif mode == "predict":
        mode_predict(payload)
    else:
        print(json.dumps({"status": False, "message": f"Mode '{mode}' tidak dikenal"}))


if __name__ == "__main__":
    main()