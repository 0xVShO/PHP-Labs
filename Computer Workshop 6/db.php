<?php
ini_set('display_errors', '0');

$dsn = 'mysql:host=db;dbname=php_workshop_db;charset=utf8mb4';

try {
    $pdo = new PDO($dsn, 'root', 'root_password', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    error_log('DB Connection Error: ' . $e->getMessage());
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