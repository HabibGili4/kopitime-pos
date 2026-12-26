# KopiTime POS — Layanan Prediksi Waktu Tunggu (`ISS-001` / `ISS-002`)

Layanan mikro berbasis FastAPI untuk memprediksi waktu penyajian pesanan (`scikit-learn==1.6.1`).

## Cara Menjalankan Server
```bash
uv run uvicorn main:app --host 0.0.0.0 --port 8001
```

## Drop-In Model ML (`ISS-001`)
Letakkan file `kopitime_prep_model.joblib` ke dalam folder `ml-service/models/` lalu *restart* Uvicorn. Jika file belum tersedia, endpoint `/predict-prep-time` otomatis berjalan dalam mode `stub_v0` (`10.0` menit).
