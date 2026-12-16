<?php
require_once 'Ticket.php';
require_once 'UrgentTicket.php';

class HelpDesk {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    private function ticketExists(int $id): bool {
        $stmt = $this->pdo->prepare("SELECT 1 FROM tickets WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return (bool)$stmt->fetchColumn();
    }

    private function hydrateTicket(array $row): Ticket {
        if ((int)$row['is_urgent'] === 1) {
            return new UrgentTicket(
                $row['subject'],
                $row['priority'],
                $row['status'],
                $row['description'],
                (int)$row['sla_hours'],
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

    public function addTicket(Ticket $ticket): void {
        $isUrgent = $ticket instanceof UrgentTicket ? 1 : 0;
        $sla = $ticket instanceof UrgentTicket ? $ticket->getSlaHours() : null;

        $stmt = $this->pdo->prepare("INSERT INTO tickets (description, subject, priority, status, created_at, is_urgent, sla_hours) VALUES (:desc, :sub, :pri, :stat, :created_at, :is_urg, :sla)");
        $stmt->execute([
            ':desc' => $ticket->getDescription(),
            ':sub' => $ticket->getSubject(),
            ':pri' => $ticket->getPriority(),
            ':stat' => $ticket->getStatus(),
            ':created_at' => $ticket->getCreatedAt()->format('Y-m-d H:i:s'),
            ':is_urg' => $isUrgent,
            ':sla' => $sla
        ]);
    }

    public function findByPriority(string $priority): array {
        $stmt = $this->pdo->prepare("SELECT * FROM tickets WHERE priority = :priority");
        $stmt->execute(['priority' => $priority]);
        $rows = $stmt->fetchAll();

        return array_map([$this, 'hydrateTicket'], $rows);
    }

    public function openTickets(): array {
        $stmt = $this->pdo->prepare("SELECT * FROM tickets WHERE status = :status");
        $stmt->execute(['status' => 'open']);
        $rows = $stmt->fetchAll();

        return array_map([$this, 'hydrateTicket'], $rows);
    }

    public function closedTickets(): array {
        $stmt = $this->pdo->prepare("SELECT * FROM tickets WHERE status = :status");
        $stmt->execute(['status' => 'closed']);
        $rows = $stmt->fetchAll();

        return array_map([$this, 'hydrateTicket'], $rows);
    }

    public function inProgressTickets(): array {
        $stmt = $this->pdo->prepare("SELECT * FROM tickets WHERE status = :status");
        $stmt->execute(['status' => 'in_progress']);
        $rows = $stmt->fetchAll();

        return array_map([$this, 'hydrateTicket'], $rows);
    }

    public function searchByStatus(string $query): array {
        $stmt = $this->pdo->prepare("SELECT * FROM tickets WHERE status LIKE :query");
        $stmt->execute(['query' => $query . '%']);
        $rows = $stmt->fetchAll();

        return array_map([$this, 'hydrateTicket'], $rows);
    }

    public function updateStatus(int $id, string $status): bool {
        if (!$this->ticketExists($id)) {
            return false;
        }

        $stmt = $this->pdo->prepare("UPDATE tickets SET status = :status WHERE id = :id");
        $stmt->execute([':status' => $status, ':id' => $id]);
        return true;
    }

    public function deleteTicket(int $id): bool {
        $stmt = $this->pdo->prepare("DELETE FROM tickets WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function updateTicket(int $id, string $subject, string $description, string $priority, int $isUrgent, ?int $slaHours): bool {
        if (!$this->ticketExists($id)) {
            return false;
        }

        $stmt = $this->pdo->prepare("UPDATE tickets SET subject = :sub, description = :desc, priority = :pri, is_urgent = :is_urg, sla_hours = :sla WHERE id = :id");
        $stmt->execute([
            ':sub' => $subject,
            ':desc' => $description,
            ':pri' => $priority,
            ':is_urg' => $isUrgent,
            ':sla' => $slaHours,
            ':id' => $id
        ]);
        return true;
    }

    public function findById(int $id): ?Ticket {
        $stmt = $this->pdo->prepare("SELECT * FROM tickets WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrateTicket($row) : null;
    }

    public function getTicketById(int $id): ?array {
        $stmt = $this->pdo->prepare("SELECT id, subject, description, priority, status, created_at, is_urgent, sla_hours FROM tickets WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

        return $ticket ?: null;
    }
}