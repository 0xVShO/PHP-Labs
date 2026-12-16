<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

$startTime = microtime(true);
$startMemory = memory_get_peak_usage(true);

require_once './db.php';
require_once './lib/functions.php';
require_once './classes/Ticket.php';
require_once './classes/UrgentTicket.php';
require_once './classes/HelpDesk.php';

function sendDebugHeaders(string $source, int $sqlQueryCount): void {
    global $startTime, $startMemory;
    $timeMs = round((microtime(true) - $startTime) * 1000, 2);
    $memKb = round((memory_get_peak_usage(true) - $startMemory) / 1024, 2);
    header("X-Debug-Source: $source");
    header("X-Debug-Time-ms: $timeMs");
    header("X-Debug-Memory-kb: $memKb");
    header("X-Debug-SQL-Queries: $sqlQueryCount");
}

$method = $_SERVER['REQUEST_METHOD'];
$resource = $_GET['resource'] ?? null;
$id = $_GET['id'] ?? $_POST['ticket_id'] ?? null;
$action = $_GET['action'] ?? $_POST['action'] ?? null;

if ($resource !== 'tickets') {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Ресурс не знайдено'], JSON_UNESCAPED_UNICODE);
    exit;
}

$formatTicket = function (Ticket $t): array {
    return [
        'id' => $t->getId(),
        'subject' => $t->getSubject(),
        'priority' => $t->getPriority(),
        'status' => $t->getStatus(),
        'description' => $t->getDescription(),
        'is_urgent' => $t instanceof UrgentTicket,
        'sla_hours' => $t instanceof UrgentTicket ? $t->getSlaHours() : null,
        'created_at' => $t->getCreatedAt()->format('Y-m-d H:i:s'),
        'is_overdue' => function_exists('isOverdue') ? isOverdue($t) : false,
        'priority_count' => $t->getPriorityCount(),
    ];
};

try {
    $manager = new HelpDesk($pdo);

    if ($method === 'GET') {
        if (isset($_GET['id'])) {
            $ticketId = (int)$_GET['id'];
            if ($ticketId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Некоректний ID.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $ticket = $manager->findById($ticketId);
            sendDebugHeaders($manager->getLastSource(), $manager->getQueryCount());

            if ($ticket) {
                http_response_code(200);
                echo json_encode($formatTicket($ticket), JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
            }
        } else {
            $statusFilter = $_GET['status'] ?? '';

            if ($statusFilter === 'open') {
                // Кешується виключно openTickets()
                $tickets = $manager->openTickets();
            } elseif ($statusFilter === 'closed') {
                $tickets = $manager->closedTickets();
            } elseif ($statusFilter === 'in_progress') {
                $tickets = $manager->inProgressTickets();
            } elseif (is_string($statusFilter) && $statusFilter !== '') {
                $tickets = $manager->searchByStatus($statusFilter);
            } else {
                $tickets = $manager->getAllTickets();
            }

            $response = array_map($formatTicket, $tickets);

            sendDebugHeaders($manager->getLastSource(), $manager->getQueryCount());
            http_response_code(200);
            echo json_encode($response, JSON_UNESCAPED_UNICODE);
        }
    } elseif ($method === 'POST') {
        if ($action === 'close') {
            $ticketId = (int)$id;
            if ($ticketId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Некоректний ID.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if (!$manager->updateStatus($ticketId, 'closed')) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            http_response_code(200);
            echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'update_status') {
            $ticketId = (int)$id;
            $newStatus = $_POST['status'] ?? '';

            if ($ticketId <= 0 || !is_string($newStatus) || !in_array($newStatus, ['open', 'in_progress', 'closed'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Некоректні дані.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if (!$manager->updateStatus($ticketId, $newStatus)) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            http_response_code(200);
            echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'update') {
            $ticketId = (int)$id;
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
            if ($ticketId <= 0) $errors[] = "Помилка ідентифікації тікета.";
            if (mb_strlen($subject) < 3 || mb_strlen($subject) > 255) $errors[] = "Назва має бути від 3 до 255 символів.";
            if (mb_strlen($description) < 15 || mb_strlen($description) > 500) $errors[] = "Опис має бути від 15 до 500 символів.";
            if (!in_array($priority, ['high', 'medium', 'low'], true)) $errors[] = "Недопустимий рівень пріоритету.";
            if ($priority === 'high' && ($slaHours < 1 || $slaHours > 72)) $errors[] = "SLA має бути в межах від 1 до 72 годин.";

            if (!empty($errors)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'errors' => $errors], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if (!$manager->updateTicket($ticketId, $subject, $description, $priority, $isUrgent, $sla)) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            http_response_code(200);
            echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'delete') {
            $ticketId = (int)$id;
            if ($ticketId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Некоректний ID тікета.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if (!$manager->deleteTicket($ticketId)) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            http_response_code(200);
            echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
        } elseif ($action === null || $action === '') {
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

            $errors = [];
            if (mb_strlen($subject) < 3 || mb_strlen($subject) > 255) $errors[] = "Назва має бути від 3 до 255 символів.";
            if (mb_strlen($description) < 15 || mb_strlen($description) > 500) $errors[] = "Опис має бути від 15 до 500 символів.";
            if (!in_array($priority, ['high', 'medium', 'low'], true)) $errors[] = "Недопустимий рівень пріоритету.";
            if ($priority === 'high' && ($slaHours < 1 || $slaHours > 72)) $errors[] = "SLA має бути в межах від 1 до 72 годин.";

            if (!empty($errors)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'errors' => $errors], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if ($priority === 'high') {
                $ticket = new UrgentTicket($subject, $priority, 'open', $description, $slaHours, 'now');
            } else {
                $ticket = new Ticket($subject, $priority, 'open', $description, 'now');
            }

            $manager->addTicket($ticket);

            http_response_code(201);
            echo json_encode(['success' => true, 'message' => 'Тікет успішно створено!'], JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Невідома дія.'], JSON_UNESCAPED_UNICODE);
        }
    } else {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Метод не дозволено.'], JSON_UNESCAPED_UNICODE);
    }
} catch (Throwable $e) {
    error_log("API Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Внутрішня помилка сервера. Спробуйте пізніше.'], JSON_UNESCAPED_UNICODE);
}