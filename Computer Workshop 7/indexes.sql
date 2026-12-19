USE php_workshop_db;

-- 1. Існуючі індекси з tickets.sql (idx_status вже присутній)
SHOW INDEX FROM tickets;

-- 2. EXPLAIN ДО додавання нових індексів (відтворюється напряму на схемі з tickets.sql)
-- Запит A: вибірка відкритих тікетів, відсортованих за датою створення (idx_status + Using filesort)
EXPLAIN
SELECT id, subject, description, priority, status, created_at, is_urgent, sla_hours
FROM tickets
WHERE status = 'open'
ORDER BY created_at DESC, id DESC;

-- Запит B: вибірка термінових тікетів за пріоритетом (повне сканування ALL + Using filesort)
EXPLAIN
SELECT id, subject, description, priority, status, created_at, is_urgent, sla_hours
FROM tickets
WHERE priority = 'high'
ORDER BY created_at DESC, id DESC;

-- 3. Композитні індекси (idx_status з tickets.sql залишається недоторканим)
-- Усуває Using filesort для фільтрації за статусом + сортування за (created_at, id)
CREATE INDEX idx_tickets_status_created_at ON tickets (status, created_at, id);

-- Усуває повне сканування (ALL) та Using filesort для фільтрації за пріоритетом + сортування за (created_at, id)
CREATE INDEX idx_tickets_priority_created_at ON tickets (priority, created_at, id);

ANALYZE TABLE tickets;

-- 4. EXPLAIN ПІСЛЯ створення індексів
-- Запит A: key = idx_tickets_status_created_at, Extra = Backward index scan (без Using filesort)
EXPLAIN
SELECT id, subject, description, priority, status, created_at, is_urgent, sla_hours
FROM tickets
WHERE status = 'open'
ORDER BY created_at DESC, id DESC;

-- Запит B: type = ref, key = idx_tickets_priority_created_at, Extra = Backward index scan (без ALL і Using filesort)
EXPLAIN
SELECT id, subject, description, priority, status, created_at, is_urgent, sla_hours
FROM tickets
WHERE priority = 'high'
ORDER BY created_at DESC, id DESC;