<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

session_start();
$startTime = microtime(true);
$startMemory = memory_get_peak_usage(true);
$sqlQueryCount = 0;

function executeQuery(PDO $pdo, string $sql, array $params = []): PDOStatement {
    global $sqlQueryCount;
    $sqlQueryCount++;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function ticketExists(PDO $pdo, int $id): bool {
    $stmt = executeQuery($pdo, "SELECT 1 FROM tickets WHERE id = :id", [':id' => $id]);
    return (bool)$stmt->fetchColumn();
}

function requireStatusChangePermission(): void {
    $role = $_SESSION['role'] ?? null;
    if (!is_string($role) || !in_array($role, ['support', 'admin'], true)) {
        http_response_code(403);
        echo json_encode(
            ['success' => false, 'error' => 'Відмовлено в доступі: недостатньо прав для зміни статусу тікета.'],
            JSON_UNESCAPED_UNICODE
        );
        exit;
    }
}

require_once './db.php';
require_once './lib/functions.php';
require_once './classes/Ticket.php';
require_once './classes/UrgentTicket.php';
require_once './classes/HelpDesk.php';

function sendDebugHeaders(string $source): void {
    global $startTime, $startMemory, $sqlQueryCount;
    $timeMs = round((microtime(true) - $startTime) * 1000, 2);
    $memKb = round((memory_get_peak_usage(true) - $startMemory) / 1024, 2);
    header("X-Debug-Source: $source");
    header("X-Debug-Time-ms: $timeMs");
    header("X-Debug-Memory-kb: $memKb");
    header("X-Debug-SQL-Queries: $sqlQueryCount");
}

$method = $_SERVER['REQUEST_METHOD'];
$resource = $_GET['resource'] ?? null;
$rawId = $_GET['id'] ?? $_POST['ticket_id'] ?? null;
$action = $_GET['action'] ?? $_POST['action'] ?? null;

if ($resource !== 'tickets') {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Ресурс не знайдено.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($rawId !== null && !is_scalar($rawId)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Некоректний ID.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action !== null && !is_string($action)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Некоректний параметр action.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$id = $rawId;
$cacheFile = sys_get_temp_dir() . '/cw8_cache_tickets.json';
$cacheTTL = 60;

try {
    if ($method === 'GET') {
        if ($id !== null && $id !== '') {
            $ticketId = (int)$id;
            if ($ticketId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Некоректний ID.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $stmt = executeQuery(
                $pdo,
                "SELECT id, subject, description, priority, sla_hours, status, created_at FROM tickets WHERE id = :id",
                [':id' => $ticketId]
            );
            $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

            sendDebugHeaders('database');
            if ($ticket) {
                echo json_encode($ticket, JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
            }
        } else {
            $statusFilter = $_GET['status'] ?? '';

            if (!is_string($statusFilter) || mb_strlen($statusFilter) > 50) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Некоректний параметр status.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $cacheKey = $statusFilter !== '' ? $statusFilter : 'all';

            if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTTL) {
                $rawCache = @file_get_contents($cacheFile);
                $cacheData = $rawCache !== false ? json_decode($rawCache, true) : null;
                if (is_array($cacheData) && isset($cacheData[$cacheKey])) {
                    sendDebugHeaders('cache');
                    http_response_code(200);
                    echo json_encode($cacheData[$cacheKey], JSON_UNESCAPED_UNICODE);
                    exit;
                }
            }

            $sql = "SELECT t.*, pc.priority_count 
                    FROM tickets t
                    LEFT JOIN (
                        SELECT priority, COUNT(*) AS priority_count 
                        FROM tickets 
                        GROUP BY priority
                    ) pc ON t.priority = pc.priority";

            $params = [];
            if ($statusFilter !== '') {
                $sql .= " WHERE t.status = :status";
                $params[':status'] = $statusFilter;
            }
            $sql .= " ORDER BY t.id DESC";

            $stmt = executeQuery($pdo, $sql, $params);
            $ticketsRaw = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $response = array_map(function (array $row): array {
                $isUrgent = ($row['priority'] === 'high');
                $isOverdue = false;
                if ($isUrgent && !empty($row['sla_hours'])) {
                    $createdAt = new DateTime($row['created_at']);
                    $limit = clone $createdAt;
                    $limit->modify("+{$row['sla_hours']} hours");
                    $isOverdue = (new DateTime()) > $limit;
                }
                return [
                    'id' => (int)$row['id'],
                    'subject' => $row['subject'],
                    'priority' => $row['priority'],
                    'status' => $row['status'],
                    'description' => $row['description'],
                    'is_urgent' => $isUrgent,
                    'sla_hours' => $row['sla_hours'] !== null ? (int)$row['sla_hours'] : null,
                    'created_at' => $row['created_at'],
                    'is_overdue' => $isOverdue,
                    'priority_count' => $row['priority_count'] !== null ? (int)$row['priority_count'] : null,
                ];
            }, $ticketsRaw);

            $existingCache = is_file($cacheFile) ? json_decode((string)@file_get_contents($cacheFile), true) : [];
            if (!is_array($existingCache)) {
                $existingCache = [];
            }
            $existingCache[$cacheKey] = $response;
            @file_put_contents($cacheFile, json_encode($existingCache, JSON_UNESCAPED_UNICODE), LOCK_EX);

            sendDebugHeaders('database');
            http_response_code(200);
            echo json_encode($response, JSON_UNESCAPED_UNICODE);
        }
    } elseif ($method === 'POST') {
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!is_string($submittedToken) || $submittedToken === '' || !hash_equals($_SESSION['csrf_token'] ?? '', $submittedToken)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Відмовлено в доступі: недійсний CSRF-токен.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'close') {
            requireStatusChangePermission();

            $ticketId = (int)$id;
            if ($ticketId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Некоректний ID.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if (!ticketExists($pdo, $ticketId)) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            executeQuery($pdo, "UPDATE tickets SET status = 'closed' WHERE id = :id", [':id' => $ticketId]);
            if (is_file($cacheFile)) {
                @unlink($cacheFile);
            }

            http_response_code(200);
            echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'update_status') {
            requireStatusChangePermission();

            $ticketId = (int)$id;
            $newStatus = $_POST['status'] ?? '';

            if ($ticketId <= 0 || !is_string($newStatus) || !in_array($newStatus, ['open', 'in_progress', 'closed'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Некоректні дані.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if (!ticketExists($pdo, $ticketId)) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            executeQuery($pdo, "UPDATE tickets SET status = :status WHERE id = :id", [':status' => $newStatus, ':id' => $ticketId]);
            if (is_file($cacheFile)) {
                @unlink($cacheFile);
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

            // Зберігаємо сирі дані в БД; екранування виконується при виводі в HTML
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

            if (!ticketExists($pdo, $ticketId)) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            executeQuery(
                $pdo,
                "UPDATE tickets SET subject = :sub, description = :desc, priority = :pri, is_urgent = :is_urg, sla_hours = :sla WHERE id = :id",
                [
                    ':sub' => $subject,
                    ':desc' => $description,
                    ':pri' => $priority,
                    ':is_urg' => $isUrgent,
                    ':sla' => $sla,
                    ':id' => $ticketId
                ]
            );
            if (is_file($cacheFile)) {
                @unlink($cacheFile);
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

            $stmt = executeQuery($pdo, "DELETE FROM tickets WHERE id = :id", [':id' => $ticketId]);
            if ($stmt->rowCount() === 0) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Тікет не знайдено.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if (is_file($cacheFile)) {
                @unlink($cacheFile);
            }

            http_response_code(200);
            echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
        } elseif ($action === null || $action === '') {
            $manager = new HelpDesk($pdo);

            $subjectRaw = $_POST['subject'] ?? '';
            $descriptionRaw = $_POST['description'] ?? '';
            $priorityRaw = $_POST['priority'] ?? '';

            if (!is_string($subjectRaw) || !is_string($descriptionRaw) || !is_string($priorityRaw)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'errors' => ['Некоректний формат даних.']], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // Зберігаємо сирі дані в БД; екранування виконується при виводі в HTML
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
            if (is_file($cacheFile)) {
                @unlink($cacheFile);
            }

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
    error_log("Критична помилка API: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Внутрішня помилка сервера. Спробуйте пізніше. Деталі записані в лог.'], JSON_UNESCAPED_UNICODE);
}