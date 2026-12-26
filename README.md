# ☕ KopiTime POS

Sistem *Point of Sale* (POS) adaptif untuk kedai kopi dengan estimasi waktu tunggu berbasis *Machine Learning* (**Laravel 13 + Livewire 4 + FastAPI + Scikit-Learn**), sinkronisasi cuaca otomatis, dan cetak ganda struk termal `58mm`.

---

## 🏗️ Arsitektur Monorepo

| Direktori | Stack Teknologi | Port | Panduan Detail |
| :--- | :--- | :---: | :--- |
| **`pos-app/`** | PHP 8.3+, Laravel 13, Livewire 4, Alpine.js, Tailwind CSS v4 | `8000` | [pos-app/README.md](pos-app/README.md) |
| **`ml-service/`** | Python 3.12, FastAPI, Pydantic v2, Scikit-Learn `1.6.1` | `8001` | [ml-service/README.md](ml-service/README.md) |

---

## 🚀 Cara Menjalankan Proyek (Lokal)

Buka dua jendela terminal terpisah:

### Terminal 1 — Jalankan Layanan ML (`ml-service`)
```bash
cd ml-service
uv run uvicorn main:app --host 127.0.0.1 --port 8001 --reload
```
*(Detail instalasi awal dan konfigurasi `.env` ada di [ml-service/README.md](ml-service/README.md)).*

### Terminal 2 — Jalankan Aplikasi Kasir (`pos-app`)
```bash
cd pos-app
php artisan serve --host=127.0.0.1 --port=8000
```
Buka **`http://127.0.0`** di browser. *(Detail instalasi awal dan konfigurasi `.env` ada di [pos-app/README.md](pos-app/README.md)).*

---

## 🧪 Cara Menjalankan Pengujian

* **Tes Laravel (`pos-app`):**
  ```bash
  cd pos-app && php artisan test
  ```
* **Tes Layanan ML (`ml-service`):**
  ```bash
  cd ml-service && uv run pytest -v
  ```
