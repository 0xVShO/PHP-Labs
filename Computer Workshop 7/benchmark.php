<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/classes/HelpDesk.php';

if (in_array('--reseed', $argv ?? [], true)) {
    require __DIR__ . '/seed.php';
    echo "\n";
}

$benchCache = sys_get_temp_dir() . '/cw7_bench_open_tickets.json';
$manager = new HelpDesk($pdo, $benchCache, 60);

// 1. Усі тікети ДО (як у початковому api.php: 3 запити за пріоритетами + array_merge)
$manager->resetQueryCount();
$t0 = microtime(true);
$legacyAll = array_merge(
    $manager->findByPriority('high'),
    $manager->findByPriority('medium'),
    $manager->findByPriority('low')
);
$tLegacyAll = round((microtime(true) - $t0) * 1000, 2);
$qLegacyAll = $manager->getQueryCount();

// 2. Усі тікети ПІСЛЯ (1 запит getAllTickets())
$manager->resetQueryCount();
$t0 = microtime(true);
$optAll = $manager->getAllTickets();
$tOptAll = round((microtime(true) - $t0) * 1000, 2);
$qOptAll = $manager->getQueryCount();

// 3. Відкриті тікети: холодний кеш (1 SQL-запит з індексом idx_tickets_status_created_at)
$manager->invalidateOpenTicketsCache();
$manager->resetQueryCount();
$t0 = microtime(true);
$openCold = $manager->openTickets();
$tOpenCold = round((microtime(true) - $t0) * 1000, 2);
$qOpenCold = $manager->getQueryCount();
$srcOpenCold = $manager->getLastSource();

// 4. Відкриті тікети: теплий кеш (0 SQL-запитів)
$manager->resetQueryCount();
$t0 = microtime(true);
$openWarm = $manager->openTickets();
$tOpenWarm = round((microtime(true) - $t0) * 1000, 2);
$qOpenWarm = $manager->getQueryCount();
$srcOpenWarm = $manager->getLastSource();

// 5. Тікети високого пріоритету (без кешування, з індексом idx_tickets_priority_created_at)
$manager->resetQueryCount();
$t0 = microtime(true);
$highTickets = $manager->findByPriority('high');
$tHigh = round((microtime(true) - $t0) * 1000, 2);
$qHigh = $manager->getQueryCount();
$srcHigh = $manager->getLastSource();

$manager->invalidateOpenTicketsCache();

echo "| Сценарій | Кількість тікетів | SQL-запитів | Джерело | Час (мс) |\n";
echo "|---|---:|---:|---|---:|\n";
echo '| Усі тікети ДО (`findByPriority` × 3) | ' . count($legacyAll) . " | {$qLegacyAll} | database | {$tLegacyAll} |\n";
echo '| Усі тікети ПІСЛЯ (`getAllTickets()`) | ' . count($optAll) . " | {$qOptAll} | database | {$tOptAll} |\n";
echo '| `openTickets()` (холодний кеш + індекс) | ' . count($openCold) . " | {$qOpenCold} | {$srcOpenCold} | {$tOpenCold} |\n";
echo '| `openTickets()` (теплий кеш) | ' . count($openWarm) . " | {$qOpenWarm} | {$srcOpenWarm} | {$tOpenWarm} |\n";
echo '| `findByPriority(\'high\')` (без кешу + індекс) | ' . count($highTickets) . " | {$qHigh} | {$srcHigh} | {$tHigh} |\n";