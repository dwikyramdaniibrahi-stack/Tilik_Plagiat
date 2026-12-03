<?php
require_once __DIR__ . '/includes/session.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

echo json_encode([
    'authenticated' => isset($_SESSION['user_id']) && is_int($_SESSION['user_id']),
    'csrfToken' => csrfToken(),
], JSON_UNESCAPED_UNICODE);
