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

$id = (int)($_POST['ticket_id'] ?? 0);
$subjectRaw = $_POST['subject'] ?? '';
$descriptionRaw = $_POST['description'] ?? '';
$priorityRaw = $_POST['priority'] ?? '';

if (!is_string($subjectRaw) || !is_string($descriptionRaw) || !is_string($priorityRaw)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'errors' => ['Некоректний формат даних.']], JSON_UNESCAPED_UNICODE);
    exit;
}

$subject = trim($subjectRaw);
$description = trim($descriptionRaw);
$priority = $priorityRaw;
$slaHours = isset($_POST['sla_hours']) ? (int)$_POST['sla_hours'] : 24;
$isUrgent = ($priority === 'high') ? 1 : 0;
$sla = ($priority === 'high') ? $slaHours : null;

$errors = [];
if ($id <= 0) $errors[] = "Помилка ідентифікації тікета.";
if (mb_strlen($subject) < 3 || mb_strlen($subject) > 255) $errors[] = "Назва має бути від 3 до 255 символів.";
if (mb_strlen($description) < 15 || mb_strlen($description) > 500) $errors[] = "Опис має бути від 15 до 500 символів.";
if (!in_array($priority, ['high', 'medium', 'low'], true)) $errors[] = "Недопустимий рівень пріоритету.";
if ($priority === 'high' && ($slaHours < 1 || $slaHours > 72)) $errors[] = "SLA має бути в межах від 1 до 72 годин.";

if (!empty($errors)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'errors' => $errors], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $manager = new HelpDesk($pdo);
    $updated = $manager->updateTicket($id, $subject, $description, $priority, $isUrgent, $sla);

    if (!$updated) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log("Update Ticket Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Помилка сервера під час оновлення.'], JSON_UNESCAPED_UNICODE);
}