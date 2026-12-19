<?php
/**
 * Базова (ДО оптимізації) версія GET-ендпоінта для відтворюваного порівняння в ApacheBench
 * на тому самому наборі даних із seed.php:
 *  - без файлового кешування openTickets();
 *  - 3 окремі запити за пріоритетами, коли status не задано;
 *  - ідентичний формат JSON-відповіді (однаковий Document Length).
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

$startTime = microtime(true);
$startMemory = memory_get_usage(false);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/classes/Ticket.php';
require_once __DIR__ . '/classes/UrgentTicket.php';
require_once __DIR__ . '/lib/functions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$resource = isset($_GET['resource']) && is_string($_GET['resource']) ? $_GET['resource'] : null;

if ($resource !== 'tickets') {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Ресурс не знайдено'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Метод не дозволено.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$queryCount = 0;
$fetchRows = static function (PDO $pdo, string $sql, array $params = []) use (&$queryCount): array {
    $queryCount++;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
};

$hydrate = static function (array $row): Ticket {
    if ((int)$row['is_urgent'] === 1) {
        return new UrgentTicket(
            $row['subject'],
            $row['priority'],
            $row['status'],
            $row['description'],
            $row['sla_hours'] !== null ? (int)$row['sla_hours'] : 24,
            $row['created_at'],
            (int)$row['id']
        );
    }
    return new Ticket(
        $row['subject'],
        $row['priority'],
        $row['status'],
        $row['description'],
        $row['created_at'],
        (int)$row['id']
    );
};

try {
    $statusFilter = isset($_GET['status']) && is_string($_GET['status']) ? trim($_GET['status']) : '';
    $priorityFilter = isset($_GET['priority']) && is_string($_GET['priority']) ? trim($_GET['priority']) : '';

    if (in_array($statusFilter, ['open', 'closed', 'in_progress'], true)) {
        $rows = $fetchRows(
            $pdo,
            'SELECT * FROM tickets WHERE status = :status ORDER BY created_at DESC, id DESC',
            [':status' => $statusFilter]
        );
    } elseif ($priorityFilter !== '' && in_array($priorityFilter, ['high', 'medium', 'low'], true)) {
        $rows = $fetchRows(
            $pdo,
            'SELECT * FROM tickets WHERE priority = :priority ORDER BY created_at DESC, id DESC',
            [':priority' => $priorityFilter]
        );
    } else {
        // Як у початковому api.php: 3 окремі запити за пріоритетами + array_merge
        $rows = array_merge(
            $fetchRows($pdo, 'SELECT * FROM tickets WHERE priority = :p ORDER BY created_at DESC, id DESC', [':p' => 'high']),
            $fetchRows($pdo, 'SELECT * FROM tickets WHERE priority = :p ORDER BY created_at DESC, id DESC', [':p' => 'medium']),
            $fetchRows($pdo, 'SELECT * FROM tickets WHERE priority = :p ORDER BY created_at DESC, id DESC', [':p' => 'low'])
        );
    }

    $nowTs = time();
    $response = array_map(static function (array $row) use ($hydrate, $nowTs): array {
        $t = $hydrate($row);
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
    }, $rows);

    $timeMs = round((microtime(true) - $startTime) * 1000, 2);
    $memKb = round(max(0, memory_get_peak_usage(false) - $startMemory) / 1024, 2);
    header('X-Debug-Source: database');
    header("X-Debug-Time-ms: {$timeMs}");
    header("X-Debug-Memory-kb: {$memKb}");
    header("X-Debug-SQL-Queries: {$queryCount}");

    http_response_code(200);
    echo json_encode($response, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('API Before Error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Внутрішня помилка сервера.'], JSON_UNESCAPED_UNICODE);
}