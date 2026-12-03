<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respondWithError(int $status, string $message): void
{
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    respondWithError(405, 'Metode permintaan tidak didukung.');
}

$provinceCode = $_GET['province'] ?? null;
if ($provinceCode !== null) {
    if (!is_string($provinceCode) || !preg_match('/^\d{2}$/', $provinceCode)) {
        respondWithError(400, 'Kode provinsi tidak valid.');
    }
    $apiUrl = 'https://wilayah.id/api/regencies/' . rawurlencode($provinceCode) . '.json';
} elseif (($_GET['type'] ?? '') === 'provinces') {
    $apiUrl = 'https://wilayah.id/api/provinces.json';
} else {
    respondWithError(400, 'Jenis wilayah tidak valid.');
}

if (!function_exists('curl_init')) {
    error_log('Tilik regions API error: PHP cURL extension is not enabled.');
    respondWithError(502, 'Layanan wilayah belum tersedia di server.');
}

$body = false;
$status = 0;
$curlError = '';
for ($attempt = 0; $attempt < 2; $attempt++) {
    $curl = curl_init($apiUrl);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'Tilik/1.0',
    ]);

    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);

    if (is_string($body) && $status === 200) {
        break;
    }

    if ($attempt === 0) {
        usleep(250000);
    }
}

if (!is_string($body) || $status !== 200) {
    error_log('Tilik regions API error: HTTP ' . $status . ' ' . $curlError);
    respondWithError(502, 'Data wilayah gagal dimuat dari Wilayah.id.');
}

$payload = json_decode($body, true);
if (
    !is_array($payload) ||
    !isset($payload['data']) ||
    !is_array($payload['data']) ||
    $payload['data'] === []
) {
    error_log('Tilik regions API error: invalid response payload.');
    respondWithError(502, 'Format data wilayah dari Wilayah.id tidak valid.');
}

echo $body;
