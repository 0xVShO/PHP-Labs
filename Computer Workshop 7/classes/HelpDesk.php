<?php
require_once 'Ticket.php';
require_once 'UrgentTicket.php';

class HelpDesk {
    private PDO $pdo;
    private string $cacheFile;
    private int $cacheTtl;
    private int $queryCount = 0;
    private string $lastSource = 'database';

    private const BASE_SELECT_WITH_COUNT = "
        SELECT t.*, pc.priority_count
        FROM tickets t
        LEFT JOIN (
            SELECT priority, COUNT(*) AS priority_count
            FROM tickets
            GROUP BY priority
        ) pc ON t.priority = pc.priority
    ";

    public function __construct(PDO $pdo, ?string $cacheFile = null, int $cacheTtl = 60) {
        $this->pdo = $pdo;
        $this->cacheFile =$cacheFile ?? (sys_get_temp_dir() . '/cw7_open_tickets_cache.json');
        $this->cacheTtl = $cacheTtl;
    }

    public function getQueryCount(): int {
        return $this->queryCount;
    }

    public function resetQueryCount(): void {
        $this->queryCount = 0;
    }

    public function getLastSource(): string {
        return $this->lastSource;
    }

    public function invalidateOpenTicketsCache(): void {
        if (is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
        }
    }

    private function query(string $sql, array $params = []): PDOStatement {
        $this->queryCount++;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function ticketExists(int $id): bool {
        $stmt = $this->query("SELECT 1 FROM tickets WHERE id = :id", [':id' => $id]);
        return (bool)$stmt->fetchColumn();
    }

    private function hydrateTicket(array $row): Ticket {
        $priorityCount = isset($row['priority_count']) ? (int)$row['priority_count'] : null;

        if ((int)$row['is_urgent'] === 1) {
            return new UrgentTicket(
                $row['subject'],
                $row['priority'],
                $row['status'],
                $row['description'],
                (int)$row['sla_hours'],
                $row['created_at'],
                (int)$row['id'],
                $priorityCount
            );
        }

        return new Ticket(
            $row['subject'],
            $row['priority'],
            $row['status'],
            $row['description'],
            $row['created_at'],
            (int)$row['id'],
            $priorityCount
        );
    }

    public function addTicket(Ticket $ticket): void {
        $isUrgent = $ticket instanceof UrgentTicket ? 1 : 0;
        $sla = $ticket instanceof UrgentTicket ? $ticket->getSlaHours() : null;

        $this->query(
            "INSERT INTO tickets (description, subject, priority, status, created_at, is_urgent, sla_hours)
             VALUES (:desc, :sub, :pri, :stat, :created_at, :is_urg, :sla)",
            [
                ':desc' => $ticket->getDescription(),
                ':sub' => $ticket->getSubject(),
                ':pri' => $ticket->getPriority(),
                ':stat' => $ticket->getStatus(),
                ':created_at' => $ticket->getCreatedAt()->format('Y-m-d H:i:s'),
                ':is_urg' => $isUrgent,
                ':sla' => $sla
            ]
        );

        $this->invalidateOpenTicketsCache();
    }

    /**
     * Повертає відкриті тікети з файловим кешуванням (TTL = 60 сек).
     */
    public function openTickets(): array {
        if (is_file($this->cacheFile) && (time() - filemtime($this->cacheFile)) < $this->cacheTtl) {
            $raw = @file_get_contents($this->cacheFile);
            if ($raw !== false) {
                $rows = json_decode($raw, true);
                if (is_array($rows)) {
                    $this->lastSource = 'cache';
                    return array_map([$this, 'hydrateTicket'], $rows);
                }
            }
        }

        $stmt = $this->query(
            self::BASE_SELECT_WITH_COUNT . " WHERE t.status = :status ORDER BY t.id DESC",
            [':status' => 'open']
        );
        $rows = $stmt->fetchAll();

        $tmpFile = $this->cacheFile . '.' . uniqid('', true) . '.tmp';
        if (@file_put_contents($tmpFile, json_encode($rows, JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
            @rename($tmpFile, $this->cacheFile);
        }

        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $rows);
    }

    /**
     * Неоптимізована версія (N+1) виключно для замірів у benchmark.php.
     */
    public function openTicketsNaiveNPlus1(): array {
        $stmt = $this->query("SELECT * FROM tickets WHERE status = :status ORDER BY id DESC", [':status' => 'open']);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $cntStmt = $this->query(
                "SELECT COUNT(*) FROM tickets WHERE priority = :priority",
                [':priority' => $row['priority']]
            );
            $row['priority_count'] = (int)$cntStmt->fetchColumn();
        }
        unset($row);

        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $rows);
    }

    public function closedTickets(): array {
        $stmt = $this->query(
            self::BASE_SELECT_WITH_COUNT . " WHERE t.status = :status ORDER BY t.id DESC",
            [':status' => 'closed']
        );
        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $stmt->fetchAll());
    }

    public function inProgressTickets(): array {
        $stmt = $this->query(
            self::BASE_SELECT_WITH_COUNT . " WHERE t.status = :status ORDER BY t.id DESC",
            [':status' => 'in_progress']
        );
        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $stmt->fetchAll());
    }

    public function getAllTickets(): array {
        $stmt = $this->query(self::BASE_SELECT_WITH_COUNT . " ORDER BY t.id DESC");
        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $stmt->fetchAll());
    }

    public function findByPriority(string $priority): array {
        $stmt = $this->query(
            self::BASE_SELECT_WITH_COUNT . " WHERE t.priority = :priority ORDER BY t.id DESC",
            [':priority' => $priority]
        );
        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $stmt->fetchAll());
    }

    public function searchByStatus(string $query): array {
        $stmt = $this->query(
            self::BASE_SELECT_WITH_COUNT . " WHERE t.status LIKE :query ORDER BY t.id DESC",
            [':query' => $query . '%']
        );
        $this->lastSource = 'database';
        return array_map([$this, 'hydrateTicket'], $stmt->fetchAll());
    }

    public function findById(int $id): ?Ticket {
        $stmt = $this->query("SELECT * FROM tickets WHERE id = :id", [':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->lastSource = 'database';
        return $row ? $this->hydrateTicket($row) : null;
    }

    public function updateStatus(int $id, string $status): bool {
        if (!$this->ticketExists($id)) {
            return false;
        }

        $this->query("UPDATE tickets SET status = :status WHERE id = :id", [':status' => $status, ':id' => $id]);
        $this->invalidateOpenTicketsCache();
        return true;
    }

    public function deleteTicket(int $id): bool {
        $stmt = $this->query("DELETE FROM tickets WHERE id = :id", [':id' => $id]);
        $deleted = $stmt->rowCount() > 0;
        if ($deleted) {
            $this->invalidateOpenTicketsCache();
        }
        return $deleted;
    }

    public function updateTicket(int $id, string $subject, string $description, string $priority, int $isUrgent, ?int $slaHours): bool {
        if (!$this->ticketExists($id)) {
            return false;
        }

        $this->query(
            "UPDATE tickets SET subject = :sub, description = :desc, priority = :pri, is_urgent = :is_urg, sla_hours = :sla WHERE id = :id",
            [
                ':sub' => $subject,
                ':desc' => $description,
                ':pri' => $priority,
                ':is_urg' => $isUrgent,
                ':sla' => $slaHours,
                ':id' => $id
            ]
        );
        $this->invalidateOpenTicketsCache();
        return true;
    }
}