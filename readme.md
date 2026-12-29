# Proyek Akhir Teknologi Web Service — Aplikasi Reservasi Hotel

- **Nama Mahasiswa**: AL FATH MAULANA KAHFI
- **NIM**: 23670081
- **Objek UTS (Resource Utama)**: Kamar Hotel (`/kamar`)
- **Resource Kedua (Berelasi)**: Reservasi (`/reservasi` — foreign key ke `users.id` dan `kamar.id`)
- **Teknologi**: PHP 8 + MySQL/MariaDB + PDO + JWT (HS256) + OpenAPI 3 (Swagger UI) + Docker Compose

## Ringkasan Fitur (F1–F8 + Bonus Docker)
- **F1 Pendaftaran (`POST /auth/register`)**: Validasi nama, username (4–30 huruf/angka), format email, password ≥ 8 karakter, hash `password_hash()`, tolak duplikat (`409`), role otomatis `tamu`, respons `201` tanpa password.
- **F2 Jenis Akun & Kepemilikan Data**: 3 role (`admin`, `resepsionis`, `tamu`), endpoint admin `GET /users` & `PATCH /users/{id}/role`, penolakan `403`, serta pembatasan kepemilikan data pada `/reservasi` bagi `tamu`.
- **F3 Login & Token JWT**: `POST /auth/login` menghasilkan JWT (`sub`, `username`, `role`, `iat`, `exp` ≤ 1 jam), `GET /auth/me`, pesan gagal login seragam (`401`), rate limit login (`429`), serta rahasia JWT & database dibaca dari `.env`.
- **F4 CRUD Relasi**: CRUD penuh `/kamar` dan `/reservasi` dengan prepared statement, paginasi (`?page=&limit=`), pencarian (`?q=`), pengurutan (`?sort=`), validasi tanggal, hitung total harga otomatis, dan cek bentrok jadwal (`409`).
- **F5 Logging**: Setiap request dan panggilan API pihak ketiga tercatat di tabel `log_api` lengkap dengan `durasi_ms` (tanpa mencatat password/token). Endpoint `GET /logs` khusus `admin` dengan filter `?status=`, `?username=`, `?tipe=`, dan paginasi.
- **F6 API Pihak Ketiga**: Integrasi 2 API publik via PHP cURL dengan timeout ≤ 5 detik, cache lokal, fallback otomatis / `503`, dan atribusi sumber.
- **F7 Dokumentasi & Pengujian**: `docs/openapi.yaml` (OpenAPI 3.0.3) tampil di Swagger UI (`/docs/`) + koleksi Postman 39 request (`postman/Proyek_Akhir_TWS_Hotel_23670081.postman_collection.json`) yang lulus Collection Runner.
- **F8 Client Web Responsif**: Antarmuka web di `client/` dengan daftar, login, penyimpanan token di `sessionStorage`, menu dinamis sesuai 3 role, tampilan API pihak ketiga, dan halaman log admin.
- **Bonus Docker**: Dapat dijalankan dengan satu perintah `docker compose up -d --build`.

## Cara Menjalankan

### Opsi A — Menggunakan Docker Compose (Disarankan / Bonus +3)
1. Pastikan **Docker Desktop** sudah berjalan.
2. Masuk ke folder proyek dan salin `.env.example` menjadi `.env`:
   ```bash
   cd proyek-akhir-23670081
   cp .env.example .env
   ```
3. Jalankan seluruh layanan (MariaDB, PHP-Apache API, dan phpMyAdmin):
   ```bash
   docker compose up -d --build
   ```
4. Akses aplikasi:
   - **API Server**: `http://localhost:8080/`
   - **Client Web**: `http://localhost:8080/client/`
   - **Swagger UI**: `http://localhost:8080/docs/`
   - **phpMyAdmin**: `http://localhost:8081/` (Server: `db`, User: `hotel_user`, Pass: `hotel_pass_23670081`)
5. Untuk menghentikan: `docker compose down` (atau `docker compose down -v` untuk reset database dari awal).

### Opsi B — Menggunakan MAMP / XAMPP Lokal
1. Salin folder `proyek-akhir-23670081` ke direktori `htdocs` (mis. `/Applications/MAMP/htdocs/tws/proyek-akhir-23670081`).
2. Salin `.env.example` menjadi `.env` lalu sesuaikan `DB_PORT`, `DB_USER`, dan `DB_PASS` (default sudah disetel untuk MAMP macOS: port `3306`, user `root`, pass `root`).
3. Import `database/hotel_db.sql` melalui phpMyAdmin.
4. Akses:
   - **API Server**: `http://localhost/tws/proyek-akhir-23670081/server/`
   - **Client Web**: `http://localhost/tws/proyek-akhir-23670081/client/`
   - **Swagger UI**: `http://localhost/tws/proyek-akhir-23670081/docs/`

## Akun Uji Awal
| Role | Username | Password | Hak Akses Utama |
| :--- | :--- | :--- | :--- |
| `admin` | `admin` | `Admin123!` | Akses penuh (kamar, semua reservasi, kelola user & role, log API) |
| `resepsionis` | `resepsionis` | `Resep123!` | Tambah/ubah kamar, lihat & ubah status semua reservasi |
| `tamu` | `tamu1` | `Tamu1234!` | Lihat kamar/kurs, cek hari libur, kelola reservasi milik sendiri |

## Matriks Akses
| Endpoint | `admin` | `resepsionis` | `tamu` |
| :--- | :---: | :---: | :---: |
| `GET /`, `POST /auth/register`, `POST /auth/login` | Publik | Publik | Publik |
| `GET /auth/me` | Ya | Ya | Ya |
| `GET /users`, `PATCH /users/{id}/role` | Ya | Ditolak (`403`) | Ditolak (`403`) |
| `GET /kamar`, `GET /kamar/{id}`, `GET /kamar/{id}/kurs` | Ya | Ya | Ya |
| `POST /kamar`, `PUT /kamar/{id}` | Ya | Ya | Ditolak (`403`) |
| `DELETE /kamar/{id}` | Ya | Ditolak (`403`) | Ditolak (`403`) |
| `GET /reservasi`, `GET /reservasi/{id}` | Semua data | Semua data | Milik sendiri saja (`403` jika milik orang lain) |
| `POST /reservasi` | Ya | Ya | Ya (otomatis atas nama sendiri) |
| `PUT / PATCH /reservasi/{id}` | Semua data & status | Semua data & status | Milik sendiri saja (hanya ubah jadwal/catatan atau `batal`) |
| `DELETE /reservasi/{id}` | Semua data | Semua data | Milik sendiri saja (`403` jika milik orang lain) |
| `GET /reservasi/cek-libur` | Ya | Ya | Ya |
| `GET /logs` | Ya | Ditolak (`403`) | Ditolak (`403`) |

## API Pihak Ketiga (F6)
1. **ExchangeRate-API Open Access** (`https://www.exchangerate-api.com`)
   - Endpoint aplikasi: `GET /kamar/{id}/kurs`
   - Endpoint eksternal: `https://open.er-api.com/v6/latest/IDR` (gratis, tanpa API key)
   - Pengolahan: Mengonversi harga kamar per malam (IDR) ke USD, EUR, SGD, dan MYR, dicache 1 jam di `server/cache/kurs_idr.json` untuk mematuhi batas pemakaian dan menjadi cadangan (*fallback*) saat jaringan terputus.
   - Atribusi: *Rates By Exchange Rate API* (dicantumkan di respons JSON, footer Client Web, dan README ini).
2. **Nager.Date Public Holiday API** (`https://date.nager.at`)
   - Endpoint aplikasi: `GET /reservasi/cek-libur?tanggal=YYYY-MM-DD`
   - Endpoint eksternal: `https://date.nager.at/api/v3/PublicHolidays/{tahun}/ID` (gratis, tanpa API key)
   - Pengolahan: Mengecek apakah tanggal *check-in* jatuh pada hari libur nasional Indonesia atau akhir pekan untuk menampilkan rekomendasi tarif (*High Season* vs *Reguler*), dicache 24 jam per tahun.

## Pengujian Otomatis (Postman)
Import file `postman/Proyek_Akhir_TWS_Hotel_23670081.postman_collection.json` ke Postman, pilih **No Environment**, sesuaikan variabel koleksi `baseUrl` (`http://localhost/tws/proyek-akhir-23670081/server` untuk MAMP atau `http://localhost:8080` untuk Docker), lalu jalankan **Collection Runner** (39 request / 48 assertions).

## Pernyataan Penggunaan AI
Dalam pengerjaan proyek akhir ini, saya menggunakan bantuan asisten AI (Gemini) sebagai rekan diskusi untuk merancang arsitektur relasi database, menyusun kerangka kode PHP/HTML/OpenAPI/Docker, membuat koleksi pengujian Postman, serta membantu *debugging* pesan error. Seluruh kode, database, endpoint API, antarmuka web, dan pengujian Postman telah saya jalankan, verifikasi, dan pelajari sendiri alurnya di lingkungan lokal agar siap didemonstrasikan dan dimodifikasi secara langsung saat evaluasi.
