-- =====================================================================
-- database/hotel_db.sql  --  Database Proyek Akhir: Aplikasi Reservasi Hotel
-- Mahasiswa : AL FATH MAULANA KAHFI (23670081)
-- Cara pakai: phpMyAdmin -> tab Import -> pilih file ini -> Go
-- =====================================================================

CREATE DATABASE IF NOT EXISTS hotel_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE hotel_db;

-- Hapus tabel lama dengan urutan yang aman terhadap foreign key
DROP TABLE IF EXISTS reservasi;
DROP TABLE IF EXISTS log_api;
DROP TABLE IF EXISTS kamar;
DROP TABLE IF EXISTS users;

-- ---------------------------------------------------------------------
-- TABEL 1: users (F1 Pendaftaran, F2 3 Role, F3 Login JWT)
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  nama          VARCHAR(100) NOT NULL,
  username      VARCHAR(30)  NOT NULL UNIQUE,
  email         VARCHAR(120) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('admin', 'resepsionis', 'tamu') NOT NULL DEFAULT 'tamu',
  created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- ---------------------------------------------------------------------
-- TABEL 2: kamar (Objek UTS /kamar — 5 kolom utama)
-- ---------------------------------------------------------------------
CREATE TABLE kamar (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  no_kamar        VARCHAR(10)  NOT NULL UNIQUE,
  tipe            VARCHAR(50)  NOT NULL,
  harga_per_malam INT          NOT NULL,
  kapasitas       INT          NOT NULL DEFAULT 2,
  status          ENUM('tersedia', 'terisi', 'perawatan') NOT NULL DEFAULT 'tersedia',
  created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- ---------------------------------------------------------------------
-- TABEL 3: reservasi (Resource kedua /reservasi — berelasi ke users & kamar)
-- ---------------------------------------------------------------------
CREATE TABLE reservasi (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  user_id          INT          NOT NULL,
  kamar_id         INT          NOT NULL,
  tanggal_checkin  DATE         NOT NULL,
  tanggal_checkout DATE         NOT NULL,
  total_harga      INT          NOT NULL,
  status           ENUM('pending', 'confirmed', 'checkin', 'checkout', 'batal') NOT NULL DEFAULT 'pending',
  catatan          VARCHAR(255) NULL,
  created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_reservasi_user  FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_reservasi_kamar FOREIGN KEY (kamar_id) REFERENCES kamar(id) ON DELETE RESTRICT
);

-- ---------------------------------------------------------------------
-- TABEL 4: log_api (F5 Logging setiap request + durasi_ms + API pihak ketiga)
-- ---------------------------------------------------------------------
CREATE TABLE log_api (
  id        INT AUTO_INCREMENT PRIMARY KEY,
  waktu     DATETIME     NOT NULL,
  method    VARCHAR(10)  NOT NULL,
  path      VARCHAR(255) NOT NULL,
  status    INT          NOT NULL,
  ip        VARCHAR(45)  NOT NULL,
  username  VARCHAR(50)  NULL,
  durasi_ms INT          NOT NULL DEFAULT 0,
  tipe      VARCHAR(20)  NOT NULL DEFAULT 'api',
  pesan     VARCHAR(255) NULL,
  INDEX idx_log_waktu_ip (waktu, ip),
  INDEX idx_log_status (status),
  INDEX idx_log_username (username)
);

-- ---------------------------------------------------------------------
-- DATA AWAL (SEED DATA)
-- Akun uji tiap role (password asli hanya untuk pengujian/README):
--   1. admin       / Admin123!  (role: admin)
--   2. resepsionis / Resep123!  (role: resepsionis)
--   3. tamu1       / Tamu1234!  (role: tamu)
-- ---------------------------------------------------------------------
INSERT INTO users (nama, username, email, password_hash, role) VALUES
  ('Al Fath Maulana Kahfi', 'admin',       'admin@hotelkahfi.id',       '$2y$10$.QklXLLBLvNt7OTTkcp24OfFy6ShhxxAxyMBlvHkd/bUJwcGrMFQm', 'admin'),
  ('Siti Resepsionis',      'resepsionis', 'resepsionis@hotelkahfi.id', '$2y$10$dsZBErP/u5oM0tGd3TZDjOm34c5/VPdeo39pD.jUURq4juF1NgvuG', 'resepsionis'),
  ('Budi Santoso',          'tamu1',       'budi.tamu@email.com',       '$2y$10$4Z9EGxfZV/Rs5SCbAEy7g.6bEJMGQ8ehRYnaNoPYw1gHQIKkREJYS',  'tamu');

INSERT INTO kamar (no_kamar, tipe, harga_per_malam, kapasitas, status) VALUES
  ('101', 'Standard',           450000,  2, 'tersedia'),
  ('102', 'Standard',           450000,  2, 'tersedia'),
  ('201', 'Deluxe',             750000,  2, 'tersedia'),
  ('202', 'Deluxe',             800000,  3, 'terisi'),
  ('301', 'Suite',             1350000,  4, 'tersedia'),
  ('302', 'Presidential Suite', 2500000, 4, 'tersedia');

INSERT INTO reservasi (user_id, kamar_id, tanggal_checkin, tanggal_checkout, total_harga, status, catatan) VALUES
  (3, 1, '2026-12-28', '2026-12-30',  900000, 'confirmed', 'Minta kamar lantai rendah'),
  (3, 3, '2027-01-10', '2027-01-12', 1500000, 'pending',   'Check-in sore jam 16.00');
