# Порівняння роботи ДО і ПІСЛЯ оптимізації

### Відтворюваний набір даних (`seed.php`)

Для обох замірів (ДО і ПІСЛЯ) використовується чиста схема з `tickets.sql` (з базовим індексом `idx_status`) та один детермінований скрипт `seed.php` (`TRUNCATE TABLE tickets`, фіксований `seed=202607`, UTC):

```powershell
$db = docker ps --filter "ancestor=mysql:8.0" --format "{{.Names}}" | Select-Object -First 1
docker exec -i $db mysql -uroot -proot_password php_workshop_db -e "DROP TABLE IF EXISTS tickets;"
Get-Content -Raw "..\tickets.sql" | docker exec -i $db mysql -uroot -proot_password php_workshop_db
docker exec -it phpprojects-php-server-1 php "/var/www/html/Computer Workshop 7/seed.php"
```

Результат генерації даних:
```text
Таблицю tickets очищено та заповнено детерміновано (seed=202607, всього=10000):
  Статуси:    open=800, in_progress=1200, closed=8000
  Пріоритети: high=1000, medium=3000, low=6000
```

---

<details>
<summary>Код початкової версії <code>api.php</code> :</summary>

```php
<?php
/* 
 * API Контракт: Система тікетів служби підтримки (Варіант 19)
 * Базовий URL: api.php
 * Ресурс: tickets (поля: id, subject, priority, status)
 * 
 * === GET-запити (Отримання даних) ===
 * 
 * 1. Отримати список тікетів
 *    URL: api.php?resource=tickets
 *    Додаткові параметри: &status=open|closed|in_progress
 * 
 * 2. Отримати один тікет за ID
 *    URL: api.php?resource=tickets&id={N}
 * 
 * === POST-запити (Модифікація даних) ===
 * 
 * 3. Створити новий тікет
 *    URL: api.php?resource=tickets
 *    Параметри: subject, description, priority, sla_hours (без параметра action)
 * 
 * 4. Закрити тікет
 *    URL: api.php?resource=tickets
 *    Параметри: action=close, ticket_id={N}
 * 
 * 5. Оновити статус тікета
 *    URL: api.php?resource=tickets
 *    Параметри: action=update_status, ticket_id={N}, status=open|in_progress|closed
 * 
 * 6. Редагувати існуючий тікет
 *    URL: api.php?resource=tickets
 *    Параметри: action=update, ticket_id, subject, description, priority, sla_hours
 * 
 * 7. Видалити тікет
 *    URL: api.php?resource=tickets
 *    Параметри: action=delete, ticket_id={N}
 */

require_once './db.php';
require_once './lib/functions.php';
require_once './classes/Ticket.php';
require_once './classes/UrgentTicket.php';
require_once './classes/HelpDesk.php';

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'];
$resource = $_GET['resource'] ?? null;
$id = $_GET['id'] ?? $_POST['ticket_id'] ?? null;
$action = $_GET['action'] ?? $_POST['action'] ?? null;

if ($resource !== 'tickets') {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Ресурс не знайдено']);
    exit;
}

if ($method === 'GET') {
    if ($id) {
        $id = (int)$id;
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Некоректний ID.']);
            exit;
        }
        try {
            $stmt = $pdo->prepare("SELECT id, subject, description, priority, sla_hours FROM tickets WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($ticket) {
                echo json_encode($ticket);
            } else {
                http_response_code(404);
                echo json_encode(['error' => 'Тікет не знайдено.']);
            }
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Помилка БД: ' . $e->getMessage()]);
        }
    } else {
        try {
            $manager = new HelpDesk($pdo);
            $statusFilter = $_GET['status'] ?? '';
            
            if ($statusFilter === 'open') {
                $tickets = $manager->openTickets();
            } elseif ($statusFilter === 'closed') {
                $tickets = $manager->closedTickets();
            } elseif ($statusFilter === 'in_progress') {
                $tickets = $manager->inProgressTickets();
            } else {
                $tickets = array_merge(
                    $manager->findByPriority('high'),
                    $manager->findByPriority('medium'),
                    $manager->findByPriority('low')
                );
            }

            $response = array_map(function($t) {
                return [
                    'id' => $t->getId(),
                    'subject' => $t->getSubject(),
                    'priority' => $t->getPriority(),
                    'status' => $t->getStatus(),
                    'description' => $t->getDescription(),
                    'is_urgent' => method_exists($t, 'getSlaHours'),
                    'sla_hours' => method_exists($t, 'getSlaHours') ? $t->getSlaHours() : null,
                    'created_at' => $t->getCreatedAt()->format('Y-m-d H:i:s'),
                    'is_overdue' => function_exists('isOverdue') ? isOverdue($t) : false
                ];
            }, $tickets);

            http_response_code(200);
            echo json_encode($response, JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Помилка сервера: ' . $e->getMessage()]);
        }
    }
} elseif ($method === 'POST') {
    if ($action === 'close') {
        $ticketId = (int)$id;
        if ($ticketId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Некоректні дані.']);
            exit;
        }
        try {
            $stmt = $pdo->prepare("UPDATE tickets SET status = 'closed' WHERE id = :id");
            $stmt->execute([':id' => $ticketId]);
            http_response_code(200);
            echo json_encode(['success' => true]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    } elseif ($action === 'update_status') {
        $ticketId = (int)$id;
        $newStatus = $_POST['status'] ?? '';

        if ($ticketId <= 0 || !in_array($newStatus, ['open', 'in_progress', 'closed'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Некоректні дані.']);
            exit;
        }
        try {
            $stmt = $pdo->prepare("UPDATE tickets SET status = :status WHERE id = :id");
            $stmt->execute([':status' => $newStatus, ':id' => $ticketId]);
            http_response_code(200);
            echo json_encode(['success' => true]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    } elseif ($action === 'update') {
        $ticketId = (int)$id;
        $subject = trim($_POST['subject'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $priority = $_POST['priority'] ?? '';
        $slaHours = (int)($_POST['sla_hours'] ?? 24);
        $isUrgent = ($priority === 'high') ? 1 : 0;
        $sla = ($priority === 'high') ? $slaHours : null;

        $errors = [];
        if ($ticketId <= 0) $errors[] = "Помилка ідентифікації тікета.";
        if (mb_strlen($subject) < 3) $errors[] = "Назва має містити не менше 3 символів.";
        if (mb_strlen($description) < 15) $errors[] = "Опис має містити не менше 15 символів.";

        if (!empty($errors)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'errors' => $errors]);
            exit;
        }
        try {
            $stmt = $pdo->prepare("UPDATE tickets SET subject = :sub, description = :desc, priority = :pri, is_urgent = :is_urg, sla_hours = :sla WHERE id = :id");
            $stmt->execute([
                ':sub' => $subject,
                ':desc' => $description,
                ':pri' => $priority,
                ':is_urg' => $isUrgent,
                ':sla' => $sla,
                ':id' => $ticketId
            ]);
            http_response_code(200);
            echo json_encode(['success' => true]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    } elseif ($action === 'delete') {
        $ticketId = (int)$id;

        if ($ticketId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Некоректний ID тікета.']);
            exit;
        }
        try {
            $stmt = $pdo->prepare("DELETE FROM tickets WHERE id = :id");
            $stmt->execute([':id' => $ticketId]);
            http_response_code(200);
            echo json_encode(['success' => true]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    } else {
        $manager = new HelpDesk($pdo);
        $subject = $_POST['subject'] ?? '';
        $description = $_POST['description'] ?? '';
        $priority = $_POST['priority'] ?? '';
        $slaHours = (int)($_POST['sla_hours'] ?? 24);

        $errors = [];

        if (mb_strlen(trim($subject)) < 3) {
            $errors[] = "Назва має містити не менше 3 символів.";
        }
        if (mb_strlen($description) < 15) {
            $errors[] = "Опис має містити не менше 15 символів.";
        }
        if (!in_array($priority, ['high', 'medium', 'low'])) {
            $errors[] = "Недопустимий рівень пріоритету.";
        }
        if (!empty($errors)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'errors' => $errors]);
            exit;
        }
        try {
            if ($priority === 'high') {
                $ticket = new UrgentTicket($subject, $priority, 'open', $description, $slaHours, 'now');
            } else {
                $ticket = new Ticket($subject, $priority, 'open', $description, 'now');
            }
            $manager->addTicket($ticket);
            http_response_code(201);
            echo json_encode(['success' => true, 'message' => 'Тікет успішно створено!']);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }
} else {
    http_response_code(405);
    echo json_encode(['error' => 'Метод не дозволено.']);
}
```
</details>

---

Команда для тестування ДО оптимізації (набір даних із `seed.php`: 10 000 тікетів, 800 відкритих, `status=open`, схема `tickets.sql` з `idx_status`, без нових композитних індексів та без кешування):
```bash
docker exec -it phpprojects-php-server-1 ab -n 200 -c 20 "http://localhost/Computer%20Workshop%207/api_before.php?resource=tickets&status=open"
```

Результати виконання команди тестування ДО оптимізації:

```bash
This is ApacheBench, Version 2.3 <$Revision: 1934973 $>
Copyright 1996 Adam Twiss, Zeus Technology Ltd, [http://www.zeustech.net/](http://www.zeustech.net/)
Licensed to The Apache Software Foundation, [http://www.apache.org/](http://www.apache.org/)

Benchmarking localhost (be patient)
Completed 100 requests
Completed 200 requests
Finished 200 requests


Server Software:        Apache/2.4.68
Server Hostname:        localhost
Server Port:            80

Document Path:          /Computer%20Workshop%207/api_before.php?resource=tickets&status=open
Document Length:        279125 bytes

Concurrency Level:      20
Time taken for tests:   0.519 seconds
Complete requests:      200
Failed requests:        0
Total transferred:      55881211 bytes
HTML transferred:       55825000 bytes
Requests per second:    385.57 [#/sec] (mean)
Time per request:       51.871 [ms] (mean)
Time per request:       2.594 [ms] (mean, across all concurrent requests)
Transfer rate:          105206.78 [Kbytes/sec] received

Connection Times (ms)
              min  mean[+/-sd] median   max
Connect:        0    0   0.1      0       1
Processing:    32   47  13.0     41     102
Waiting:       31   46  13.0     41     101
Total:         32   47  13.1     42     102

Percentage of the requests served within a certain time (ms)
  50%     42
  66%     46
  75%     49
  80%     53
  90%     65
  95%     77
  98%     93
  99%    101
 100%    102 (longest request)
```

---

<details>
<summary>Код оптимізованої версії <code>api.php</code> :</summary>

```php
<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

$startTime = microtime(true);
$startMemory = memory_get_usage(false);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/classes/Ticket.php';
require_once __DIR__ . '/classes/UrgentTicket.php';
require_once __DIR__ . '/classes/HelpDesk.php';
require_once __DIR__ . '/lib/functions.php';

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
$rawId = $_POST['ticket_id'] ?? $_POST['id'] ?? $_GET['id'] ?? null;
$rawAction = $_POST['action'] ?? $_GET['action'] ?? null;
$action = is_string($rawAction) ? $rawAction : null;

if ($resource !== 'tickets') {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Ресурс не знайдено'], JSON_UNESCAPED_UNICODE);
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

        $statusFilter = isset($_GET['status']) && is_string($_GET['status']) ? trim($_GET['status']) : '';
        $priorityFilter = isset($_GET['priority']) && is_string($_GET['priority']) ? trim($_GET['priority']) : '';

        if ($statusFilter === 'open') {
            // Кешується виключно openTickets()
            $tickets = $manager->openTickets();
        } elseif ($statusFilter === 'closed') {
            $tickets = $manager->closedTickets();
        } elseif ($statusFilter === 'in_progress') {
            $tickets = $manager->inProgressTickets();
        } elseif ($statusFilter !== '') {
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
        if ($rawAction !== null && !is_string($rawAction)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Некоректний формат параметра action.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'close') {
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
    error_log('API Error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Внутрішня помилка сервера. Спробуйте пізніше.'], JSON_UNESCAPED_UNICODE);
}
```
</details>

---

Команда для тестування ПІСЛЯ оптимізації (той самий набір із 10 000 тікетів / 800 відкритих, після застосування `indexes.sql` і з файловим кешуванням `HelpDesk::openTickets()`):
```bash
docker exec -it phpprojects-php-server-1 ab -n 200 -c 20 "http://localhost/Computer%20Workshop%207/api.php?resource=tickets&status=open"
```

Результати виконання команди тестування для нової версії `api.php` (ПІСЛЯ оптимізації):
```bash
This is ApacheBench, Version 2.3 <$Revision: 1934973 $>
Copyright 1996 Adam Twiss, Zeus Technology Ltd, [http://www.zeustech.net/](http://www.zeustech.net/)
Licensed to The Apache Software Foundation, [http://www.apache.org/](http://www.apache.org/)

Benchmarking localhost (be patient)
Completed 100 requests
Completed 200 requests
Finished 200 requests


Server Software:        Apache/2.4.68
Server Hostname:        localhost
Server Port:            80

Document Path:          /Computer%20Workshop%207/api.php?resource=tickets&status=open
Document Length:        279125 bytes

Concurrency Level:      20
Time taken for tests:   0.390 seconds
Complete requests:      200
Failed requests:        0
Total transferred:      55880585 bytes
HTML transferred:       55825000 bytes
Requests per second:    512.33 [#/sec] (mean)
Time per request:       39.037 [ms] (mean)
Time per request:       1.952 [ms] (mean, across all concurrent requests)
Transfer rate:          139792.72 [Kbytes/sec] received

Connection Times (ms)
              min  mean[+/-sd] median   max
Connect:        0    0   0.2      0       1
Processing:    13   35   5.0     36      48
Waiting:       12   35   5.1     35      47
Total:         14   35   4.9     36      48

Percentage of the requests served within a certain time (ms)
  50%     36
  66%     37
  75%     38
  80%     39
  90%     41
  95%     42
  98%     44
  99%     46
 100%     48 (longest request)
```

---

### Аудит SQL-запитів та кешування (`benchmark.php`)

У початковому `api.php` класичної проблеми N+1 не було (робота ведеться з однією таблицею `tickets` без підзапитів у циклі), проте були надлишкові звернення до БД:
- при запиті всіх тікетів (`GET api.php?resource=tickets`) виконувались **3 окремі запити** (`findByPriority('high'|'medium'|'low')`) замість **1** (`getAllTickets()`);
- при запиті `status=open` кожне звернення виконувало SQL-запит до БД (після кешування `HelpDesk::openTickets()` повторні звернення виконують **0** SQL-запитів).

Команда для тестування (`benchmark.php`):
```bash
docker exec -it phpprojects-php-server-1 php "/var/www/html/Computer Workshop 7/benchmark.php"
```

Результати заміру кількості SQL-запитів та часу виконання:

| Сценарій | Кількість тікетів | SQL-запитів | Джерело | Час (мс) |
|---|---:|---:|---|---:|
| Усі тікети ДО (`findByPriority` × 3) | 10000 | 3 | database | 57.67 |
| Усі тікети ПІСЛЯ (`getAllTickets()`) | 10000 | 1 | database | 65.07 |
| `openTickets()` (холодний кеш + індекс) | 800 | 1 | database | 15.83 |
| `openTickets()` (теплий кеш) | 800 | 0 | cache | 4.61 |
| `findByPriority('high')` (без кешу + індекс) | 1000 | 1 | database | 11.34 |

*Примітка: `getAllTickets()` скорочує кількість SQL-запитів із 3 до 1, але на 10 000 рядках виконує `Using filesort` (65.07 мс проти 57.67 мс у `findByPriority` × 3, що вже читає впорядкований індекс `idx_tickets_priority_created_at`). Для цільового кешованого методу `openTickets()` (800 тікетів) кеш зменшив кількість SQL-запитів із 1 до 0, а час виконання — у **3.43×** (з 15.83 мс до 4.61 мс).*

Перевірка HTTP-заголовків (`X-Debug-*`):
```bash
# 1. GET api.php?resource=tickets&status=open (холодний кеш)
X-Debug-Source: database
X-Debug-Time-ms: 24.4
X-Debug-Memory-kb: 1528.89
X-Debug-SQL-Queries: 1

# 2. GET api.php?resource=tickets&status=open (теплий кеш)
X-Debug-Source: cache
X-Debug-Time-ms: 6.43
X-Debug-Memory-kb: 1528.96
X-Debug-SQL-Queries: 0

# 3. GET api.php?resource=tickets&status=closed (без кешування, 8000 записів)
X-Debug-Source: database
X-Debug-Time-ms: 70.72
X-Debug-Memory-kb: 14233.85
X-Debug-SQL-Queries: 1
```

---

### Індекси БД (`indexes.sql`) та `EXPLAIN` до і після

Команда виконання:
```powershell
$db = docker ps --filter "ancestor=mysql:8.0" --format "{{.Names}}" | Select-Object -First 1
Get-Content -Raw ".\indexes.sql" | docker exec -i $db mysql -uroot -proot_password --table
```

Індекси таблиці `tickets` ДО виконання `indexes.sql` (базова схема з `tickets.sql`, індекс `idx_status` вже існує):
```text
+---------+------------+------------+--------------+-------------+-----------+-------------+----------+--------+------+------------+---------+---------------+---------+------------+
| Table   | Non_unique | Key_name   | Seq_in_index | Column_name | Collation | Cardinality | Sub_part | Packed | Null | Index_type | Comment | Index_comment | Visible | Expression |
+---------+------------+------------+--------------+-------------+-----------+-------------+----------+--------+------+------------+---------+---------------+---------+------------+
| tickets |          0 | PRIMARY    |            1 | id          | A         |        9942 |     NULL |   NULL |      | BTREE      |         |               | YES     | NULL       |
| tickets |          1 | idx_status |            1 | status      | A         |           3 |     NULL |   NULL |      | BTREE      |         |               | YES     | NULL       |
+---------+------------+------------+--------------+-------------+-----------+-------------+----------+--------+------+------------+---------+---------------+---------+------------+
```

`EXPLAIN` ДО створення нових індексів (для `status = 'open'` використовується `idx_status` із `Using filesort`; для `priority = 'high'` — повне сканування `ALL` на 9 942 рядках із `Using filesort`):
```text
+----+-------------+---------+------------+------+---------------+------------+---------+-------+------+----------+---------------------------------------+
| id | select_type | table   | partitions | type | possible_keys | key        | key_len | ref   | rows | filtered | Extra                                 |
+----+-------------+---------+------------+------+---------------+------------+---------+-------+------+----------+---------------------------------------+
|  1 | SIMPLE      | tickets | NULL       | ref  | idx_status    | idx_status | 1       | const |  800 |   100.00 | Using index condition; Using filesort |
+----+-------------+---------+------------+------+---------------+------------+---------+-------+------+----------+---------------------------------------+
+----+-------------+---------+------------+------+---------------+------+---------+------+------+----------+-----------------------------+
| id | select_type | table   | partitions | type | possible_keys | key  | key_len | ref  | rows | filtered | Extra                       |
+----+-------------+---------+------------+------+---------------+------+---------+------+------+----------+-----------------------------+
|  1 | SIMPLE      | tickets | NULL       | ALL  | NULL          | NULL | NULL    | NULL | 9942 |    33.33 | Using where; Using filesort |
+----+-------------+---------+------------+------+---------------+------+---------+------+------+----------+-----------------------------+
```

`EXPLAIN` ПІСЛЯ створення композитних індексів `idx_tickets_status_created_at (status, created_at, id)` та `idx_tickets_priority_created_at (priority, created_at, id)` (`Using filesort` і повне сканування `ALL` повністю усунуто, оптимізатор обирає обидва нові індекси через `Backward index scan`):
```text
+----+-------------+---------+------------+------+------------------------------------------+-------------------------------+---------+-------+------+----------+----------------------------------+
| id | select_type | table   | partitions | type | possible_keys                            | key                           | key_len | ref   | rows | filtered | Extra                            |
+----+-------------+---------+------------+------+------------------------------------------+-------------------------------+---------+-------+------+----------+----------------------------------+
|  1 | SIMPLE      | tickets | NULL       | ref  | idx_status,idx_tickets_status_created_at | idx_tickets_status_created_at | 1       | const |  800 |   100.00 | Using where; Backward index scan |
+----+-------------+---------+------------+------+------------------------------------------+-------------------------------+---------+-------+------+----------+----------------------------------+
+----+-------------+---------+------------+------+---------------------------------+---------------------------------+---------+-------+------+----------+----------------------------------+
| id | select_type | table   | partitions | type | possible_keys                   | key                             | key_len | ref   | rows | filtered | Extra                            |
+----+-------------+---------+------------+------+---------------------------------+---------------------------------+---------+-------+------+----------+----------------------------------+
|  1 | SIMPLE      | tickets | NULL       | ref  | idx_tickets_priority_created_at | idx_tickets_priority_created_at | 1       | const | 1000 |   100.00 | Using where; Backward index scan |
+----+-------------+---------+------------+------+---------------------------------+---------------------------------+---------+-------+------+----------+----------------------------------+
```

---

- Час / RPS до (`Document Length: 279125 bytes`, 800 відкритих із 10 000): **385.57 req/s**, **51.871 ms** (p95: **77 ms**, max: **102 ms**)
- Час / RPS після (`Document Length: 279125 bytes`, 800 відкритих із 10 000): **512.33 req/s**, **39.037 ms** (p95: **42 ms**, max: **48 ms**)

### Висновок:
Проведені заміри на єдиному відтворюваному наборі даних із `seed.php` (10 000 тікетів, 800 відкритих, `Document Length: 279125 bytes`) підтвердили ефективність оптимізації: додавання композитних індексів `idx_tickets_status_created_at` та `idx_tickets_priority_created_at` (зі збереженням базового `idx_status` із `tickets.sql`) повністю усунуло `Using filesort` і повне сканування `ALL` (9 942 → 1 000 рядків) у планах `EXPLAIN`, файлове кешування `HelpDesk::openTickets()` скоротило кількість SQL-запитів при повторних зверненнях з **1 до 0** та прискорило відповідь API на одиночному запиті у **3.79×** (з **24.4 мс** до **6.43 мс** за `X-Debug-Time-ms`), а під навантаженням ApacheBench (`-n 200 -c 20`) пропускна здатність зросла на **32.9%** — з **385.57** до **512.33 req/s** (середній час відповіді знизився на **24.7%**, з **51.871 мс** до **39.037 мс**, а пікова затримка — у **2.1×**, зі 102 мс до 48 мс).