<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

require_once '../db.php';
require_once '../classes/HelpDesk.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Метод не дозволено.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$ticketId = (int)($_POST['ticket_id'] ?? 0);

if ($ticketId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Некоректний ID тікета.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $manager = new HelpDesk($pdo);
    $deleted = $manager->deleteTicket($ticketId);

    if (!$deleted) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log("Delete Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Помилка сервера під час видалення.'], JSON_UNESCAPED_UNICODE);
}