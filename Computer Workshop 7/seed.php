<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/classes/HelpDesk.php';

date_default_timezone_set('UTC');

$total = 10000;
$seed = 202607;

foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--count=')) {
        $val = (int)substr($arg, 8);
        if ($val > 0) {
            $total = $val;
        }
    } elseif (str_starts_with($arg, '--seed=')) {
        $seed = (int)substr($arg, 7);
    }
}

mt_srand($seed);

$pdo->exec('TRUNCATE TABLE tickets');

$baseTimestamp = strtotime('2026-01-01 00:00:00');
$maxOffsetSeconds = 300 * 86400; // діапазон ~10 місяців (детерміновано, не корелює з id)
$slaPool = [4, 8, 12, 24, 48];

$batchSize = 500;
$counts = [
    'open' => 0,
    'in_progress' => 0,
    'closed' => 0,
    'high' => 0,
    'medium' => 0,
    'low' => 0,
];

$pdo->beginTransaction();

try {
    $placeholders = [];
    $params = [];

    $flush = static function () use ($pdo, &$placeholders, &$params): void {
        if ($placeholders === []) {
            return;
        }
        $sql = 'INSERT INTO tickets (subject, description, priority, status, created_at, is_urgent, sla_hours) VALUES '
            . implode(', ', $placeholders);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $placeholders = [];
        $params = [];
    };

    for ($i = 1; $i <= $total; $i++) {
        // Реалістичний розподіл статусів: 8% open, 12% in_progress, 80% closed
        $sMod = $i % 100;
        if ($sMod < 8) {
            $status = 'open';
        } elseif ($sMod < 20) {
            $status = 'in_progress';
        } else {
            $status = 'closed';
        }

        // Незалежний розподіл пріоритетів: 10% high, 30% medium, 60% low
        $pMod = ($i * 7) % 10;
        if ($pMod === 0) {
            $priority = 'high';
        } elseif ($pMod <= 3) {
            $priority = 'medium';
        } else {
            $priority = 'low';
        }

        $isUrgent = $priority === 'high' ? 1 : 0;
        $slaHours = $isUrgent ? $slaPool[$i % count($slaPool)] : null;
        $createdAt = date('Y-m-d H:i:s', $baseTimestamp + mt_rand(0, $maxOffsetSeconds));

        $counts[$status]++;
        $counts[$priority]++;

        $placeholders[] = '(?, ?, ?, ?, ?, ?, ?)';
        $params[] = "Тестовий тікет #{$i}";
        $params[] = "Детальний тестовий опис проблеми для відтворюваного навантажувального тесту №{$i}.";
        $params[] = $priority;
        $params[] = $status;
        $params[] = $createdAt;
        $params[] = $isUrgent;
        $params[] = $slaHours;

        if (count($placeholders) >= $batchSize) {
            $flush();
        }
    }

    $flush();
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Помилка seed: " . $e->getMessage() . PHP_EOL);
    exit(1);
}

$pdo->exec('ANALYZE TABLE tickets');

$manager = new HelpDesk($pdo);
$manager->invalidateOpenTicketsCache();

echo "Таблицю tickets очищено та заповнено детерміновано (seed={$seed}, всього={$total}):\n";
echo "  Статуси:    open={$counts['open']}, in_progress={$counts['in_progress']}, closed={$counts['closed']}\n";
echo "  Пріоритети: high={$counts['high']}, medium={$counts['medium']}, low={$counts['low']}\n";