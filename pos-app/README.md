# KopiTime POS — Aplikasi Kasir (`pos-app`)

Aplikasi web POS dan manajemen antrean kedai kopi berbasis **Laravel 13**, **Livewire 4**, **Alpine.js**, dan **Tailwind CSS v4**.

---

## ⚙️ Prasyarat & Konfigurasi

1. **Instalasi Dependensi:**
   ```bash
   composer install
   npm install && npm run build
   ```

2. **Konfigurasi Environment:**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   Sesuaikan variabel integrasi berikut pada `.env` (pastikan `ML_SERVICE_TOKEN` sama dengan `INTERNAL_TOKEN` pada `ml-service/.env`):
   ```env
   APP_TIMEZONE=Asia/Jakarta

   ML_SERVICE_URL=http://127.0.0.1:8001
   ML_SERVICE_TOKEN=ubah-dengan-token-rahasia-lokal
   ML_SERVICE_TIMEOUT_MS=500

   WEATHER_API_URL=https://open-meteo.com
   SHOP_LATITUDE=-7.7470
   SHOP_LONGITUDE=110.4225
   ```

3. **Inisialisasi Database:**
   Secara default menggunakan SQLite (`database/database.sqlite`).
   ```bash
   php artisan migrate --seed
   ```
   Membuat 5 tabel inti (`shift_settings`, `daily_queue_counters`, `menus`, `orders`, `order_items`) dan mengisi katalog awal via `MenuSeeder`.

4. **Menjalankan Server Lokal:**
   ```bash
   php artisan serve --host=127.0.0.1 --port=8000
   ```
   Buka `http://127.0.0`.

---

## 📂 Struktur Arsitektur Kode

* `app/Actions/` — *Single-purpose Action Classes*:
  * `CreatePosOrderAction.php`: Validasi harga/ketersediaan menu, kalkulasi waktu & kepadatan antrean, serta generasi nomor antrean atomik.
  * `PredictPrepTimeAction.php`: Klien HTTP `500 ms` menuju `ml-service` beserta rumus *fallback* deterministik.
  * `SyncWeatherAction.php`: Pengambilan data cuaca Open-Meteo dengan `Cache::lock` (TTL 30 menit).
* `app/Enums/` — *Backed Enums* (`OrderStatus`, `OrderChannel`).
* `resources/views/livewire/pos/cashier-terminal.blade.php` — Komponen antarmuka kasir *split-screen*, modal pembayaran, dan template cetak termal `58mm` (`#thermal-receipt`).

---

## 🧪 Pengujian

```bash
php artisan test --filter=PosCheckoutTest
```
