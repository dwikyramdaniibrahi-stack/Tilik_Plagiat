-- Jalankan satu kali pada database Tilik lama yang belum memiliki kolom wilayah.
USE tilik_plagiasi;

ALTER TABLE users
    ADD COLUMN province_code CHAR(2) NOT NULL DEFAULT '',
    ADD COLUMN province_name VARCHAR(100) NOT NULL DEFAULT '',
    ADD COLUMN regency_code CHAR(5) NOT NULL DEFAULT '',
    ADD COLUMN regency_name VARCHAR(100) NOT NULL DEFAULT '';
