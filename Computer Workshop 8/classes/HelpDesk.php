<?php
require_once __DIR__ . '/Ticket.php';
require_once __DIR__ . '/UrgentTicket.php';

class HelpDesk {
    private PDO $pdo;
    private string $cacheFile;
    private int $cacheTtl;
    private int $queryCount = 0;
    private string $lastSource = 'database';

    private const ALLOWED_STATUSES = ['open', 'in_progress', 'closed'];
    private const CACHEABLE_KEYS = ['all', 'open', 'in_progress', 'closed'];
    private const TICKET_COLUMNS = 'id, subject, description, priority, status, created_at, is_urgent, sla_hours';
    private const ORDER_BY_NEWEST = 'ORDER BY created_at DESC, id DESC';

    public function __construct(PDO $pdo, ?string $cacheFile = null, int $cacheTtl = 60) {
        $this->pdo = $pdo;
        $this->cacheFile = $cacheFile ?? (sys_get_temp_dir() . '/cw8_tickets_cache.json');
        $this->cacheTtl = max(1, $cacheTtl);
    }

    public function getQueryCount(): int {
        return $this->queryCount;
    }

    public function getLastSource(): string {
        return $this->lastSource;
    }

    public function invalidateCache(): void {
        clearstatcache(true, $this->cacheFile);
        if (is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
        }
        clearstatcache(true, $this->cacheFile);
    }

    private function query(string $sql, array $params = []): PDOStatement {
        $this->queryCount++;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function hydrateTicket(array $row): Ticket {
        if ((int)$row['is_urgent'] === 1 || $row['priority'] === 'high') {
            $slaHours = $row['sla_hours'] !== null ? (int)$row['sla_hours'] : 24;
            return new UrgentTicket(
                $row['subject'],
                $row['priority'],
                $row['status'],
                $row['description'],
                $slaHours,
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
    }

    private function readCache(string $key): ?array {
        if (!in_array($key, self::CACHEABLE_KEYS, true)) {
            return null;
        }

        clearstatcache(true, $this->cacheFile);
        $mtime = @filemtime($this->cacheFile);
        if ($mtime === false || (time() - $mtime) >= $this->cacheTtl) {
            return null;
        }

        $raw = @file_get_contents($this->cacheFile);
        if ($raw === false) {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data[$key]) || !is_array($data[$key])) {
            return null;
        }

        return $data[$key];
    }

    private function writeCache(string $key, array $rows): void {
        if (!in_array($key, self::CACHEABLE_KEYS, true)) {
            return;
        }

        clearstatcache(true, $this->cacheFile);
        $existing = [];
        $mtime = @filemtime($this->cacheFile);
        if ($mtime !== false && (time() - $mtime) < $this->cacheTtl) {
            $raw = @file_get_contents($this->cacheFile);
            $decoded = $raw !== false ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $existing = array_intersect_key($decoded, array_flip(self::CACHEABLE_KEYS));
            }
        }

        $existing[$key] = $rows;
        $encoded = json_encode($existing, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return;
        }

        $tmpFile = $this->cacheFile . '.' . uniqid('', true) . '.tmp';
        if (@file_put_contents($tmpFile, $encoded, LOCK_EX) !== false) {
            if (!@rename($tmpFile, $this->cacheFile)) {
                @unlink($tmpFile);
            } else {
                clearstatcache(true, $this->cacheFile);
            }
        }
    }

    public function addTicket(Ticket $ticket): int {
        $isUrgent = $ticket instanceof UrgentTicket ? 1 : 0;
        $sla = $ticket instanceof UrgentTicket ? $ticket->getSlaHours() : null;

        $this->query(
            'INSERT INTO tickets (description, subject, priority, status, created_at, is_urgent, sla_hours)
             VALUES (:desc, :sub, :pri, :stat, :created_at, :is_urg, :sla)',
            [
                ':desc' => $ticket->getDescription(),
                ':sub' => $ticket->getSubject(),
                ':pri' => $ticket->getPriority(),
                ':stat' => $ticket->getStatus(),
                ':created_at' => $ticket->getCreatedAt()->format('Y-m-d H:i:s'),
                ':is_urg' => $isUrgent,
                ':sla' => $sla,
            ]
        );

        $this->invalidateCache();
        return (int)$this->pdo->lastInsertId();
    }

    public function getAllTickets(): array {
        $cached = $this->readCache('all');
        if ($cached !== null) {
            $this->lastSource = 'cache';
            return array_map([$this, 'hydrateTicket'], $cached);
        }

        $rows = $this->query(
            'SELECT ' . self::TICKET_COLUMNS . ' FROM tickets ' . self::ORDER_BY_NEWEST
        )->fetchAll();

        $this->writeCache('all', $rows);
        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $rows);
    }

    public function getByStatus(string $status): array {
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            $this->lastSource = 'database';
            return [];
        }

        $cached = $this->readCache($status);
        if ($cached !== null) {
            $this->lastSource = 'cache';
            return array_map([$this, 'hydrateTicket'], $cached);
        }

        $rows = $this->query(
            'SELECT ' . self::TICKET_COLUMNS . ' FROM tickets WHERE status = :status ' . self::ORDER_BY_NEWEST,
            [':status' => $status]
        )->fetchAll();

        $this->writeCache($status, $rows);
        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $rows);
    }

    public function openTickets(): array {
        return $this->getByStatus('open');
    }

    public function closedTickets(): array {
        return $this->getByStatus('closed');
    }

    public function inProgressTickets(): array {
        return $this->getByStatus('in_progress');
    }

    public function findByPriority(string $priority): array {
        $rows = $this->query(
            'SELECT ' . self::TICKET_COLUMNS . ' FROM tickets WHERE priority = :priority ' . self::ORDER_BY_NEWEST,
            [':priority' => $priority]
        )->fetchAll();

        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $rows);
    }

    public function searchByStatus(string $query): array {
        $normalized = strtolower(trim($query));
        if ($normalized === '') {
            return $this->getAllTickets();
        }

        if (in_array($normalized, self::ALLOWED_STATUSES, true)) {
            return $this->getByStatus($normalized);
        }

        $matched = array_values(array_filter(
            self::ALLOWED_STATUSES,
            static fn(string $status): bool => str_starts_with($status, $normalized)
        ));

        if ($matched === []) {
            $this->lastSource = 'database';
            return [];
        }

        if (count($matched) === 1) {
            return $this->getByStatus($matched[0]);
        }

        $placeholders = implode(', ', array_fill(0, count($matched), '?'));
        $rows = $this->query(
            'SELECT ' . self::TICKET_COLUMNS . " FROM tickets WHERE status IN ({$placeholders}) " . self::ORDER_BY_NEWEST,
            $matched
        )->fetchAll();

        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $rows);
    }

    public function findById(int $id): ?Ticket {
        $row = $this->query(
            'SELECT ' . self::TICKET_COLUMNS . ' FROM tickets WHERE id = :id',
            [':id' => $id]
        )->fetch();

        $this->lastSource = 'database';
        return $row ? $this->hydrateTicket($row) : null;
    }

    public function updateStatus(int $id, string $status): bool {
        $stmt = $this->query(
            'UPDATE tickets SET status = :status WHERE id = :id',
            [':status' => $status, ':id' => $id]
        );
        $matched = $stmt->rowCount() > 0;
        if ($matched) {
            $this->invalidateCache();
        }
        return $matched;
    }

    public function deleteTicket(int $id): bool {
        $stmt = $this->query('DELETE FROM tickets WHERE id = :id', [':id' => $id]);
        $deleted = $stmt->rowCount() > 0;
        if ($deleted) {
            $this->invalidateCache();
        }
        return $deleted;
    }

    public function updateTicket(
        int $id,
        string $subject,
        string $description,
        string $priority,
        int $isUrgent,
        ?int $slaHours
    ): bool {
        $stmt = $this->query(
            'UPDATE tickets
             SET subject = :sub, description = :desc, priority = :pri, is_urgent = :is_urg, sla_hours = :sla
             WHERE id = :id',
            [
                ':sub' => $subject,
                ':desc' => $description,
                ':pri' => $priority,
                ':is_urg' => $isUrgent,
                ':sla' => $slaHours,
                ':id' => $id,
            ]
        );
        $matched = $stmt->rowCount() > 0;
        if ($matched) {
            $this->invalidateCache();
        }
        return $matched;
    }
}