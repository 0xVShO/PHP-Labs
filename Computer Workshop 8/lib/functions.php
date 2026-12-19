<?php

function formatStatus(string $status): string {
    return match ($status) {
        'open' => '<span style="color: green; font-weight: bold;">Відкритий</span>',
        'closed' => '<span style="color: gray;">Закритий</span>',
        'in_progress' => '<span style="color: orange; font-weight: bold;">В роботі</span>',
        default => '<span>Невідомо</span>',
    };
}

function isOverdue(Ticket $ticket, ?int $nowTimestamp = null): bool {
    if (!($ticket instanceof UrgentTicket)) {
        return false;
    }

    if ($ticket->getStatus() === 'closed') {
        return false;
    }

    $now = $nowTimestamp ?? time();
    $hoursPassed = ($now - $ticket->getCreatedAt()->getTimestamp()) / 3600;

    return $hoursPassed > $ticket->getSlaHours();
}