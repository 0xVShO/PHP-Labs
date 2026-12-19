<?php
ini_set('display_errors', '0');

$host = getenv('DB_HOST') ?: 'db';
$dbName = getenv('DB_NAME') ?: 'php_workshop_db';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: 'root_password';

$dsn = "mysql:host={$host};dbname={$dbName};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_FOUND_ROWS => true,
    ]);
} catch (PDOException $e) {
    error_log('DB Connection Error: ' . $e->getMessage());

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Помилка підключення до бази даних: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }

    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    http_response_code(503);
    echo json_encode(
        ['success' => false, 'error' => 'Помилка підключення до бази даних. Спробуйте пізніше.'],
        JSON_UNESCAPED_UNICODE
    );
    exit;
}