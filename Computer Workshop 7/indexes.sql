USE php_workshop_db;

EXPLAIN
SELECT t.*, pc.priority_count
FROM tickets t
LEFT JOIN (
    SELECT priority, COUNT(*) AS priority_count
    FROM tickets
    GROUP BY priority
) pc ON t.priority = pc.priority
WHERE t.status = 'open'
ORDER BY t.id DESC;

EXPLAIN
SELECT * FROM tickets WHERE priority = 'high' ORDER BY id DESC;

-- Композитний індекс для фільтрації за статусом та сортування за id (усуває filesort)
CREATE INDEX idx_tickets_status_id ON tickets (status, id);

-- Індекс для швидкої агрегації GROUP BY priority (covering index) та фільтрації за пріоритетом
CREATE INDEX idx_tickets_priority ON tickets (priority);

ANALYZE TABLE tickets;

EXPLAIN
SELECT t.*, pc.priority_count
FROM tickets t
LEFT JOIN (
    SELECT priority, COUNT(*) AS priority_count
    FROM tickets
    GROUP BY priority
) pc ON t.priority = pc.priority
WHERE t.status = 'open'
ORDER BY t.id DESC;

EXPLAIN
SELECT * FROM tickets WHERE priority = 'high' ORDER BY id DESC;