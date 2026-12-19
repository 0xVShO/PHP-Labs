<?php
ini_set('display_errors', '0');

require_once __DIR__ . '/auth.php';
sendSecurityHeaders(false);
header('Content-Type: application/json; charset=utf-8');
startSecureSession();

$startTime = microtime(true);
$startMemory = memory_get_usage(false);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/functions.php';
require_once __DIR__ . '/classes/Ticket.php';
require_once __DIR__ . '/classes/UrgentTicket.php';
require_once __DIR__ . '/classes/HelpDesk.php';

function sendDebugHeaders(string $source, int $sqlQueryCount): void {
    global $startTime, $startMemory;
    $timeMs = round((microtime(true) - $startTime) * 1000, 2);
    $peakDelta = max(0, memory_get_peak_usage(false) - $startMemory);
    $memKb = round($peakDelta / 1024, 2);

    header("X-Debug-Source: {$source}");
    header("X-Debug-Time-ms: {$timeMs}");
    header("X-Debug-Memory-kb: {$memKb}");
    header("X-Debug-SQL-Queries: {$sqlQueryCount}");
}

function parsePositiveInt(mixed $value): int {
    if (!is_scalar($value)) {
        return 0;
    }
    $filtered = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $filtered === false ? 0 : (int)$filtered;
}

function validateTicketInput(array $post): array {
    $subjectRaw = $post['subject'] ?? '';
    $descriptionRaw = $post['description'] ?? '';
    $priorityRaw = $post['priority'] ?? '';
    $slaRaw = $post['sla_hours'] ?? null;

    if (!is_string($subjectRaw) || !is_string($descriptionRaw) || !is_string($priorityRaw)) {
        return ['errors' => ['Некоректний формат даних.']];
    }

    // Зберігаємо сирі дані в БД; екранування виконується при виводі в HTML
    $subject = trim($subjectRaw);
    $description = trim($descriptionRaw);
    $priority = $priorityRaw;

    $errors = [];
    if (mb_strlen($subject) < 3 || mb_strlen($subject) > 255) {
        $errors[] = 'Назва має бути від 3 до 255 символів.';
    }
    if (mb_strlen($description) < 15 || mb_strlen($description) > 500) {
        $errors[] = 'Опис має бути від 15 до 500 символів.';
    }
    if (!in_array($priority, ['high', 'medium', 'low'], true)) {
        $errors[] = 'Недопустимий рівень пріоритету.';
    }

    $slaHours = null;
    if ($priority === 'high') {
        if ($slaRaw === null || $slaRaw === '') {
            $slaHours = 24;
        } elseif (!is_scalar($slaRaw)) {
            $errors[] = 'SLA має бути цілим числом від 1 до 72 годин.';
        } else {
            $parsedSla = filter_var($slaRaw, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 72],
            ]);
            if ($parsedSla === false) {
                $errors[] = 'SLA має бути в межах від 1 до 72 годин.';
            } else {
                $slaHours = (int)$parsedSla;
            }
        }
    }

    return [
        'errors' => $errors,
        'subject' => $subject,
        'description' => $description,
        'priority' => $priority,
        'sla_hours' => $slaHours,
        'is_urgent' => $priority === 'high' ? 1 : 0,
    ];
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$resource = isset($_GET['resource']) && is_string($_GET['resource']) ? $_GET['resource'] : null;

if ($resource !== 'tickets') {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Ресурс не знайдено.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$nowTs = time();
$formatTicket = static function (Ticket $t) use ($nowTs): array {
    return [
        'id' => $t->getId(),
        'subject' => $t->getSubject(),
        'priority' => $t->getPriority(),
        'status' => $t->getStatus(),
        'description' => $t->getDescription(),
        'is_urgent' => $t instanceof UrgentTicket,
        'sla_hours' => $t instanceof UrgentTicket ? $t->getSlaHours() : null,
        'created_at' => $t->getCreatedAt()->format('Y-m-d H:i:s'),
        'is_overdue' => isOverdue($t, $nowTs),
    ];
};

try {
    $manager = new HelpDesk($pdo);

    if ($method === 'GET') {
        if (array_key_exists('id', $_GET)) {
            $ticketId = parsePositiveInt($_GET['id']);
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
            exit;
        }

        $statusFilter = $_GET['status'] ?? '';
        if (!is_string($statusFilter) || mb_strlen($statusFilter) > 50) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Некоректний параметр status.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $priorityFilter = $_GET['priority'] ?? '';
        if (!is_string($priorityFilter) || mb_strlen($priorityFilter) > 20) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Некоректний параметр priority.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $statusFilter = trim($statusFilter);
        $priorityFilter = trim($priorityFilter);

        if ($statusFilter !== '') {
            $tickets = $manager->searchByStatus($statusFilter);
        } elseif ($priorityFilter !== '') {
            if (!in_array($priorityFilter, ['high', 'medium', 'low'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Недопустимий рівень пріоритету.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $tickets = $manager->findByPriority($priorityFilter);
        } else {
            $tickets = $manager->getAllTickets();
        }

        $response = array_map($formatTicket, $tickets);
        sendDebugHeaders($manager->getLastSource(), $manager->getQueryCount());
        http_response_code(200);
        echo json_encode($response, JSON_UNESCAPED_UNICODE);
    } elseif ($method === 'POST') {
        if (!verifyCsrfToken()) {
            http_response_code(403);
            echo json_encode(
                ['success' => false, 'error' => 'Відмовлено в доступі: недійсний CSRF-токен.'],
                JSON_UNESCAPED_UNICODE
            );
            exit;
        }

        // Усі POST-операції вимагають автентифікації (гість отримує 401)
        requireAuthenticatedJson();

        // Для POST беремо action і ticket_id виключно з тіла запиту (захист від підміни через query string)
        $rawAction = $_POST['action'] ?? null;
        if ($rawAction !== null && !is_string($rawAction)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Некоректний параметр action.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $action = $rawAction;
        $rawId = $_POST['ticket_id'] ?? null;

        if ($action === 'close') {
            requireRoleJson(
                ['support', 'admin'],
                'Відмовлено в доступі: закривати тікети можуть лише оператори підтримки.'
            );

            $ticketId = parsePositiveInt($rawId);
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
            requireRoleJson(
                ['support', 'admin'],
                'Відмовлено в доступі: змінювати статус тікета можуть лише оператори підтримки.'
            );

            $ticketId = parsePositiveInt($rawId);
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
            requireRoleJson(
                ['support', 'admin'],
                'Відмовлено в доступі: редагувати тікети можуть лише оператори підтримки.'
            );

            $ticketId = parsePositiveInt($rawId);
            $validated = validateTicketInput($_POST);
            $errors = $validated['errors'];

            if ($ticketId <= 0) {
                array_unshift($errors, 'Помилка ідентифікації тікета.');
            }

            if (!empty($errors)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'errors' => $errors], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if (!$manager->updateTicket(
                $ticketId,
                $validated['subject'],
                $validated['description'],
                $validated['priority'],
                $validated['is_urgent'],
                $validated['sla_hours']
            )) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            http_response_code(200);
            echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'delete') {
            requireRoleJson(
                ['support', 'admin'],
                'Відмовлено в доступі: видаляти тікети можуть лише оператори підтримки.'
            );

            $ticketId = parsePositiveInt($rawId);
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
            requireRoleJson(
                ['user', 'support', 'admin'],
                'Відмовлено в доступі: недостатньо прав для створення тікета.'
            );

            $validated = validateTicketInput($_POST);
            if (!empty($validated['errors'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'errors' => $validated['errors']], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if ($validated['priority'] === 'high') {
                $ticket = new UrgentTicket(
                    $validated['subject'],
                    $validated['priority'],
                    'open',
                    $validated['description'],
                    $validated['sla_hours'],
                    'now'
                );
            } else {
                $ticket = new Ticket(
                    $validated['subject'],
                    $validated['priority'],
                    'open',
                    $validated['description'],
                    'now'
                );
            }

            $createdId = $manager->addTicket($ticket);

            http_response_code(201);
            echo json_encode(
                ['success' => true, 'id' => $createdId, 'message' => 'Тікет успішно створено!'],
                JSON_UNESCAPED_UNICODE
            );
        } else {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Невідома дія.'], JSON_UNESCAPED_UNICODE);
        }
    } else {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Метод не дозволено.'], JSON_UNESCAPED_UNICODE);
    }
} catch (Throwable $e) {
    error_log('Критична помилка API: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(
        ['success' => false, 'error' => 'Внутрішня помилка сервера. Спробуйте пізніше. Деталі записані в лог.'],
        JSON_UNESCAPED_UNICODE
    );
}