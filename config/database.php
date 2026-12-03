<?php
function getDatabase(): PDO
{
    $host = getenv('TILIK_DB_HOST') ?: '127.0.0.1';
    $port = getenv('TILIK_DB_PORT') ?: '3306';
    $databaseName = getenv('TILIK_DB_NAME') ?: 'tilik_plagiasi';
    $username = getenv('TILIK_DB_USER') ?: 'root';
    $password = getenv('TILIK_DB_PASSWORD');
    $password = $password === false ? '' : $password;

    $database = new PDO(
        "mysql:host={$host};port={$port};dbname={$databaseName};charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    return $database;
}
