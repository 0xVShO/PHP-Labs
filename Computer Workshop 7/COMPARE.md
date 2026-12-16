# Порівняння роботи ДО і ПІСЛЯ оптимізації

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

Команда для тестування (на однаковому наборі даних — 105 відкритих тікетів, `status=open`):
```bash
docker exec -it phpprojects-php-server-1 ab -n 200 -c 20 "http://localhost/Computer%20Workshop%207/api.php?resource=tickets&status=open"
```

Результати виконання команди тестування для початкової версії `api.php` (ДО оптимізації):

```bash
This is ApacheBench, Version 2.3 <$Revision: 1934973 $>
Copyright 1996 Adam Twiss, Zeus Technology Ltd, http://www.zeustech.net/
Licensed to The Apache Software Foundation, http://www.apache.org/

Benchmarking localhost (be patient)
Completed 100 requests
Completed 200 requests
Finished 200 requests


Server Software:        Apache/2.4.68
Server Hostname:        localhost
Server Port:            80

Document Path:          /Computer%20Workshop%207/api.php?resource=tickets&status=open
Document Length:        34881 bytes

Concurrency Level:      20
Time taken for tests:   0.630 seconds
Complete requests:      200
Failed requests:        0
Total transferred:      7030780 bytes
HTML transferred:       6976200 bytes
Requests per second:    317.38 [#/sec] (mean)
Time per request:       63.015 [ms] (mean)
Time per request:       3.151 [ms] (mean, across all concurrent requests)
Transfer rate:          10895.81 [Kbytes/sec] received

Connection Times (ms)
              min  mean[+/-sd] median   max
Connect:        0    0   0.4      0       2
Processing:    29   46  15.1     41     155
Waiting:       29   46  15.0     41     151
Total:         29   47  15.3     42     155

Percentage of the requests served within a certain time (ms)
  50%     42
  66%     50
  75%     53
  80%     55
  90%     59
  95%     79
  98%     97
  99%     98
 100%    155 (longest request)
```

---

<details>
<summary>Код оптимізованої версії <code>api.php</code> :</summary>

```php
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
```
</details>

---

Результати виконання команди тестування для нової версії `api.php` (ПІСЛЯ оптимізації, той самий набір із 105 відкритих тікетів):
```bash
This is ApacheBench, Version 2.3 <$Revision: 1934973 $>
Copyright 1996 Adam Twiss, Zeus Technology Ltd, http://www.zeustech.net/
Licensed to The Apache Software Foundation, http://www.apache.org/

Benchmarking localhost (be patient)
Completed 100 requests
Completed 200 requests
Finished 200 requests


Server Software:        Apache/2.4.68
Server Hostname:        localhost
Server Port:            80

Document Path:          /Computer%20Workshop%207/api.php?resource=tickets&status=open
Document Length:        34881 bytes

Concurrency Level:      20
Time taken for tests:   0.224 seconds
Complete requests:      200
Failed requests:        0
Total transferred:      7030581 bytes
HTML transferred:       6976200 bytes
Requests per second:    893.40 [#/sec] (mean)
Time per request:       22.387 [ms] (mean)
Time per request:       1.119 [ms] (mean, across all concurrent requests)
Transfer rate:          30669.38 [Kbytes/sec] received

Connection Times (ms)
              min  mean[+/-sd] median   max
Connect:        0    0   0.3      0       1
Processing:     9   16   4.6     15      61
Waiting:        7   15   4.6     15      59
Total:         10   16   4.6     15      61

Percentage of the requests served within a certain time (ms)
  50%     15
  66%     16
  75%     18
  80%     19
  90%     20
  95%     22
  98%     24
  99%     32
 100%     61 (longest request)
```

---

### Підтвердження усунення N+1 (лічильник SQL-запитів на однакових даних)

Команда для тестування (`benchmark.php`):
```bash
docker exec -it phpprojects-php-server-1 php "/var/www/html/Computer Workshop 7/benchmark.php" --seed=300
```

Результати заміру кількості SQL-запитів та часу виконання:

| Варіант | Кількість тікетів | SQL-запитів | Джерело | Час (мс) |
|---|---:|---:|---|---:|
| ДО (N+1) | 105 | 106 | database | 38.51 |
| ПІСЛЯ (JOIN + індекси, холодний кеш) | 105 | 1 | database | 6.08 |
| ПІСЛЯ (`openTickets()` з кешу) | 105 | 0 | cache | 0.32 |

Перевірка HTTP-заголовків (`X-Debug-SQL-Queries` та `X-Debug-Source`):
```bash
# 1. GET api.php?resource=tickets&status=open (холодний кеш)
X-Debug-Source: database
X-Debug-Time-ms: 22.07
X-Debug-Memory-kb: 0
X-Debug-SQL-Queries: 1

# 2. GET api.php?resource=tickets&status=open (теплий кеш)
X-Debug-Source: cache
X-Debug-Time-ms: 2.08
X-Debug-Memory-kb: 0
X-Debug-SQL-Queries: 0

# 3. GET api.php?resource=tickets&status=closed (без кешування)
X-Debug-Source: database
X-Debug-Time-ms: 25.42
X-Debug-Memory-kb: 0
X-Debug-SQL-Queries: 1
```

---

### Індекси БД (`indexes.sql`) та `EXPLAIN` до і після

Команда виконання:
```powershell
$db = docker ps --filter "ancestor=mysql:8.0" --format "{{.Names}}" | Select-Object -First 1
Get-Content -Raw ".\Computer Workshop 7\indexes.sql" | docker exec -i $db mysql -uroot -proot_password --table
```

`EXPLAIN` ДО створення індексів:
```text
+----+-------------+------------+------------+-------+---------------+-------------+---------+----------------------------+------+----------+----------------------------------+
| id | select_type | table      | partitions | type  | possible_keys | key         | key_len | ref                        | rows | filtered | Extra                            |
+----+-------------+------------+------------+-------+---------------+-------------+---------+----------------------------+------+----------+----------------------------------+
|  1 | PRIMARY     | t          | NULL       | index | NULL          | PRIMARY     | 4       | NULL                       |  305 |    33.33 | Using where; Backward index scan |
|  1 | PRIMARY     | <derived2> | NULL       | ref   | <auto_key0>   | <auto_key0> | 1       | php_workshop_db.t.priority |   10 |   100.00 | NULL                             |
|  2 | DERIVED     | tickets    | NULL       | ALL   | NULL          | NULL        | NULL    | NULL                       |  305 |   100.00 | Using temporary                  |
+----+-------------+------------+------------+-------+---------------+-------------+---------+----------------------------+------+----------+----------------------------------+
+----+-------------+---------+------------+-------+---------------+---------+---------+------+------+----------+----------------------------------+
| id | select_type | table   | partitions | type  | possible_keys | key     | key_len | ref  | rows | filtered | Extra                            |
+----+-------------+---------+------------+-------+---------------+---------+---------+------+------+----------+----------------------------------+
|  1 | SIMPLE      | tickets | NULL       | index | NULL          | PRIMARY | 4       | NULL |  305 |    33.33 | Using where; Backward index scan |
+----+-------------+---------+------------+-------+---------------+---------+---------+------+------+----------+----------------------------------+
```

`EXPLAIN` ПІСЛЯ створення індексів (`idx_tickets_status_id` та `idx_tickets_priority`):
```text
+----+-------------+------------+------------+-------+-----------------------+-----------------------+---------+----------------------------+------+----------+----------------------------------+
| id | select_type | table      | partitions | type  | possible_keys         | key                   | key_len | ref                        | rows | filtered | Extra                            |
+----+-------------+------------+------------+-------+-----------------------+-----------------------+---------+----------------------------+------+----------+----------------------------------+
|  1 | PRIMARY     | t          | NULL       | ref   | idx_tickets_status_id | idx_tickets_status_id | 1       | const                      |  105 |   100.00 | Using where; Backward index scan |
|  1 | PRIMARY     | <derived2> | NULL       | ref   | <auto_key0>           | <auto_key0>           | 1       | php_workshop_db.t.priority |   10 |   100.00 | NULL                             |
|  2 | DERIVED     | tickets    | NULL       | index | idx_tickets_priority  | idx_tickets_priority  | 1       | NULL                       |  305 |   100.00 | Using index                      |
+----+-------------+------------+------------+-------+-----------------------+-----------------------+---------+----------------------------+------+----------+----------------------------------+
+----+-------------+---------+------------+------+----------------------+----------------------+---------+-------+------+----------+----------------------------------+
| id | select_type | table   | partitions | type | possible_keys        | key                  | key_len | ref   | rows | filtered | Extra                            |
+----+-------------+---------+------------+------+----------------------+----------------------+---------+-------+------+----------+----------------------------------+
|  1 | SIMPLE      | tickets | NULL       | ref  | idx_tickets_priority | idx_tickets_priority | 1       | const |  100 |   100.00 | Using where; Backward index scan |
+----+-------------+---------+------------+------+----------------------+----------------------+---------+-------+------+----------+----------------------------------+
```

---

- Час / RPS до (`Document Length: 34881 bytes`): **317.38 req/s**, **~63.015 ms**
- Час / RPS після (`Document Length: 34881 bytes`): **893.40 req/s**, **~22.387 ms**

### Висновок: 
Проведені заміри на однаковому наборі даних (105 відкритих тікетів, `Document Length: 34881 bytes`) підтвердили ефективність оптимізації: усунення проблеми N+1 через `LEFT JOIN` скоротило кількість SQL-запитів зі **106 до 1** (час вибірки знизився з 38.51 мс до 6.08 мс), додавання композитного індексу `idx_tickets_status_id` та покриваючого індексу `idx_tickets_priority` усунуло повне сканування (`ALL` + `Using temporary`) в `EXPLAIN`, а кешування виключно `HelpDesk::openTickets()` звело запити до БД при повторних зверненнях до **0** і збільшило пропускну здатність API під навантаженням у **2.8×** (з **317.38** до **893.40 req/s**).