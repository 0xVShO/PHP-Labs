<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/classes/HelpDesk.php';

$seedCount = 0;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--seed=')) {
        $seedCount = (int)substr($arg, 7);
    }
}

if ($seedCount > 0) {
    $statuses = ['open', 'in_progress', 'closed'];
    $priorities = ['low', 'medium', 'high'];
    $stmt = $pdo->prepare(
        "INSERT INTO tickets (subject, description, priority, status, is_urgent, sla_hours)
         VALUES (:sub, :desc, :pri, :stat, :urg, :sla)"
    );

    $pdo->beginTransaction();
    for ($i = 1; $i <= $seedCount; $i++) {
        $priority = $priorities[$i % 3];
        $status = $statuses[$i % 3];
        $isUrgent = ($priority === 'high') ? 1 : 0;
        $stmt->execute([
            ':sub' => "Тестовий тікет #{$i}",
            ':desc' => "Детальний тестовий опис проблеми для навантажувального тесту №{$i}.",
            ':pri' => $priority,
            ':stat' => $status,
            ':urg' => $isUrgent,
            ':sla' => $isUrgent ? 24 : null,
        ]);
    }
    $pdo->commit();
    echo "Додано {$seedCount} тестових тікетів.\n\n";
}

$benchCache = sys_get_temp_dir() . '/cw7_bench_open_tickets.json';
$manager = new HelpDesk($pdo, $benchCache, 60);

// ДО: N+1 запити
$manager->resetQueryCount();
$t0 = microtime(true);
$naiveTickets = $manager->openTicketsNaiveNPlus1();
$tNaive = round((microtime(true) - $t0) * 1000, 2);
$qNaive = $manager->getQueryCount();

// ПІСЛЯ: 1 JOIN-запит (холодний кеш)
$manager->invalidateOpenTicketsCache();
$manager->resetQueryCount();
$t0 = microtime(true);
$joinTickets = $manager->openTickets();
$tJoin = round((microtime(true) - $t0) * 1000, 2);
$qJoin = $manager->getQueryCount();
$srcJoin = $manager->getLastSource();

// ПІСЛЯ: openTickets() з кешу (теплий кеш)
$manager->resetQueryCount();
$t0 = microtime(true);
$cachedTickets = $manager->openTickets();
$tCache = round((microtime(true) - $t0) * 1000, 2);
$qCache = $manager->getQueryCount();
$srcCache = $manager->getLastSource();

$manager->invalidateOpenTicketsCache();

echo "| Варіант | Кількість тікетів | SQL-запитів | Джерело | Час (мс) |\n";
echo "|---|---:|---:|---|---:|\n";
echo "| ДО (N+1) | " . count($naiveTickets) . " | {$qNaive} | database | {$tNaive} |\n";
echo "| ПІСЛЯ (JOIN + індекси, холодний кеш) | " . count($joinTickets) . " | {$qJoin} | {$srcJoin} | {$tJoin} |\n";
echo "| ПІСЛЯ (`openTickets()` з кешу) | " . count($cachedTickets) . " | {$qCache} | {$srcCache} | {$tCache} |\n";