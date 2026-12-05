<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';
requireAdmin();
require_once __DIR__ . '/config/database.php';

try {
    $database = getDatabase();
    $currentUser = $database->prepare('SELECT role FROM users WHERE id = :id LIMIT 1');
    $currentUser->execute(['id' => $_SESSION['user_id']]);
    if ($currentUser->fetchColumn() !== 'admin') {
        http_response_code(403);
        exit('Akses admin telah dicabut. Keluar lalu masuk kembali.');
    }
} catch (PDOException $exception) {
    error_log('Tilik admin access database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('Database tidak tersedia. Pastikan migrasi role akun sudah dijalankan.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $role = $_POST['role'] ?? '';
    if (!is_string($token) || !hash_equals(csrfToken(), $token)) {
        header('Location: admin.php?status=csrf');
        exit;
    }
    if (!is_int($userId) || !in_array($role, ['admin', 'user'], true)) {
        header('Location: admin.php?status=invalid');
        exit;
    }
    if ($userId === (int) $_SESSION['user_id'] && $role !== 'admin') {
        header('Location: admin.php?status=self');
        exit;
    }

    try {
        $database->beginTransaction();
        $database->query('SELECT id FROM users ORDER BY id FOR UPDATE')->fetchAll();

        $targetStatement = $database->prepare('SELECT id, role FROM users WHERE id = :id LIMIT 1');
        $targetStatement->execute(['id' => $userId]);
        $targetUser = $targetStatement->fetch();
        if (!$targetUser) {
            $database->rollBack();
            header('Location: admin.php?status=missing');
            exit;
        }

        if ($targetUser['role'] === 'admin' && $role === 'user') {
            $adminCount = (int) $database->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
            if ($adminCount <= 1) {
                $database->rollBack();
                header('Location: admin.php?status=last-admin');
                exit;
            }
        }

        $updateRole = $database->prepare('UPDATE users SET role = :role WHERE id = :id');
        $updateRole->execute(['role' => $role, 'id' => $userId]);
        $database->commit();
    } catch (PDOException $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        error_log('Tilik admin role update failed: ' . $exception->getMessage());
        header('Location: admin.php?status=database');
        exit;
    }

    header('Location: admin.php?status=updated');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Metode tidak diizinkan.');
}

$statusMessages = [
    'updated' => 'Peran akun berhasil diperbarui.',
    'csrf' => 'Sesi keamanan tidak valid. Muat ulang halaman lalu coba lagi.',
    'invalid' => 'Permintaan perubahan peran tidak valid.',
    'self' => 'Peran akun admin yang sedang digunakan tidak dapat diturunkan.',
    'last-admin' => 'Peran tidak dapat diubah karena akun ini adalah admin terakhir.',
    'missing' => 'Akun yang dipilih tidak ditemukan.',
    'database' => 'Perubahan gagal disimpan. Periksa koneksi database dan log server.',
];

try {
    $users = $database->query(
        'SELECT id, display_name, email, email_verified_at, role, province_name, regency_name, created_at
         FROM users ORDER BY created_at DESC, id DESC LIMIT 500'
    )->fetchAll();
} catch (PDOException $exception) {
    error_log('Tilik admin user list failed: ' . $exception->getMessage());
    http_response_code(503);
    exit('Daftar akun tidak dapat dimuat. Periksa koneksi database dan log server.');
}

$status = $_GET['status'] ?? '';
$message = is_string($status) ? ($statusMessages[$status] ?? '') : '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= escapeHtml(csrfToken()) ?>">
    <title>Admin — Tilik</title>
    <link rel="stylesheet" href="styles.css?v=20261203-account-roles-v1">
    <style>
        .admin-page { max-width: 1180px; margin: 48px auto; padding: 0 24px; }
        .admin-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px; }
        .admin-table-wrap { margin-top: 24px; overflow-x: auto; border: 1px solid #e1e7eb; border-radius: 11px; background: #fff; }
        .admin-table { width: 100%; border-collapse: collapse; text-align: left; }
        .admin-table th, .admin-table td { padding: 12px 14px; border-bottom: 1px solid #edf0f2; vertical-align: middle; }
        .admin-table th { color: #748187; font-size: 11px; text-transform: uppercase; }
        .admin-role-form { display: flex; gap: 8px; align-items: center; }
        .admin-role-form select, .admin-role-form button { min-height: 36px; }
        .admin-message { margin-top: 18px; color: #267c71; }
        .admin-note { color: #748187; font-size: 13px; line-height: 1.6; }
    </style>
</head>
<body>
    <main class="admin-page">
        <div class="admin-heading">
            <div>
                <p class="eyebrow">MANAJEMEN AKUN</p>
                <h1>Peran pengguna</h1>
                <p class="admin-note">Pendaftaran baru selalu menjadi pengguna. Peran akun hanya dapat diubah oleh admin.</p>
            </div>
            <a class="button button-quiet" href="app.php">Kembali ke Tilik</a>
        </div>
        <?php if ($message !== ''): ?>
            <p class="admin-message" role="status"><?= escapeHtml($message) ?></p>
        <?php endif; ?>
        <div class="admin-table-wrap">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Nama</th>
                        <th>Email</th>
                        <th>Verifikasi email</th>
                        <th>Wilayah</th>
                        <th>Dibuat</th>
                        <th>Peran</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $user): ?>
                        <tr>
                            <td><?= escapeHtml($user['display_name']) ?></td>
                            <td><?= escapeHtml($user['email']) ?></td>
                            <td><?= $user['email_verified_at'] !== null ? 'Terverifikasi' : 'Belum terverifikasi' ?></td>
                            <td><?= escapeHtml(trim($user['regency_name'] . ', ' . $user['province_name'], ', ')) ?></td>
                            <td><?= escapeHtml($user['created_at']) ?></td>
                            <td>
                                <?php if ((int) $user['id'] === (int) $_SESSION['user_id']): ?>
                                    Admin (akun Anda)
                                <?php else: ?>
                                    <form class="admin-role-form" method="post" action="admin.php">
                                        <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                                        <input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                                        <select name="role" aria-label="Peran untuk <?= escapeHtml($user['email']) ?>">
                                            <option value="user" <?= $user['role'] === 'user' ? 'selected' : '' ?>>Pengguna</option>
                                            <option value="admin" <?= $user['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
                                        </select>
                                        <button class="button button-quiet" type="submit">Simpan</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (count($users) === 500): ?>
            <p class="admin-note">Menampilkan maksimal 500 akun terbaru.</p>
        <?php endif; ?>
    </main>
</body>
</html>
