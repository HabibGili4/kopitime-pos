# KopiTime POS — Layanan Prediksi ML (`ml-service`)

Microservice inferensi waktu persiapan pesanan berbasis **FastAPI**, **Pydantic v2**, dan **Scikit-Learn `1.6.1`**.

---

## ⚙️ Prasyarat & Konfigurasi

1. **Instalasi Dependensi:**
   ```bash
   uv sync
   ```

2. **Konfigurasi Environment:**
   ```bash
   cp .env.example .env
   ```
   Pastikan variabel berikut terisi di `.env`:
   ```env
   INTERNAL_TOKEN=ubah-dengan-token-rahasia-lokal
   MODEL_PATH=models/kopitime_prep_model.joblib
   ```

3. **Menjalankan Server Lokal:**
   ```bash
   uv run uvicorn main:app --host 127.0.0.1 --port 8001 --reload
   ```

---

## 📦 Manajemen Model (`.joblib`)

* Letakkan artefak model hasil pelatihan Scikit-Learn `1.6.1` di `ml-service/models/kopitime_prep_model.joblib`.
* Jika file model tidak ditemukan saat *startup*, layanan secara otomatis berjalan dalam mode **`stub_v0`** (mengembalikan estimasi heuristik tanpa menyebabkan *error*).

---

## 🔌 Kontrak API Utama

* **`GET /health`**: Memeriksa status layanan dan versi model yang aktif (`stub_v0` atau nama file model).
* **`POST /predict`**: Menghitung estimasi `base_prep_time_min`. Membutuhkan *header* `X-Internal-Token` yang sesuai dengan `INTERNAL_TOKEN`.

---

## 🧪 Pengujian

```bash
uv run pytest -v
```
