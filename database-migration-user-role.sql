-- Jalankan satu kali pada database Tilik yang sudah memiliki tabel users.
USE tilik_plagiasi;

ALTER TABLE users
    ADD COLUMN role ENUM('user', 'admin') NOT NULL DEFAULT 'user'
    AFTER password_hash;

-- Setelah migrasi, tetapkan admin pertama secara manual menggunakan email akun:
-- UPDATE users SET role = 'admin' WHERE email = 'admin@example.com';
