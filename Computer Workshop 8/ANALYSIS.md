# Перевірка безпеки застосунку

## 1. Захист від SQL-ін'єкцій
* Вразливість: Можливість маніпуляції SQL-запитом через параметр фільтра за статусом або передача масиву `status[]`, що спричиняє PHP Warning із розкриттям шляху файлу.
* Payload для перевірки: `api.php?resource=tickets&status=open' OR '1'='1` та `api.php?resource=tickets&status[]=open`
* Виправлення: В архітектурі всього застосунку та у файлі `api.php` **відсутня** пряма конкатенація рядків із `$_GET`/`$_POST`. Для всіх звернень до БД застосовуються підготовлені запити PDO, а тип параметра `status` перевіряється перед формуванням запиту (при передачі масиву повертається статус 400 без PHP Warning):

```php
// Код із api.php:
if (!is_string($statusFilter) || mb_strlen($statusFilter) > 50) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Некоректний параметр status.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$sql .= " WHERE t.status = :status";
$params[':status'] = $statusFilter;
$stmt = executeQuery($pdo, $sql, $params);
```

## 2. Захист від XSS-атаки
* Вразливість: Можливість інтегрування стороннього JavaScript-коду через поля без екранування, а також подвійне екранування (`&amp;`, `&lt;`) при попередньому кодуванні на сервері та повторному на клієнті.
* Payload для перевірки: `<script>alert("Hello XSS")</script>` та спецсимволи `&`, `<`, `>` у темі/описі.
* Виправлення: На сервері дані проходять очищення пробілів (`trim()`) та валідацію довжини (`subject` від 3 до 255 символів, `description` від 15 до 500 символів) і зберігаються в БД у первинному вигляді без спотворення символів. Екранування виконується виключно при виводі в DOM на клієнті через `escapeHtml()` у `script.js` (та через `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` у PHP-шаблонах):

```javascript
// Код із script.js:
let safeSubject = escapeHtml(ticket.subject);
let safeDescription = escapeHtml(ticket.description).replace(/\n/g, '<br>');
```

# 3. Захист від CSRF та перевірка прав доступу
* Вразливість: Можливість закрити або змінити статус тікета з іншого сайту через підроблений POST-запит або від імені користувача без відповідних прав.
* Payload для перевірки: Відправка POST-запиту до `api.php?resource=tickets` із параметром `action=update_status` в обхід UI без дійсного токена або з роллю `user`.
* Виправлення: Згенеровано `csrf_token` у сесії (в `index.php`), який передається в meta-тезі та перевіряється на сервері через `hash_equals()`. Додатково для дій `update_status` та `close` перевіряється роль користувача в сесії (`support` або `admin`) — за відсутності прав повертається `403 Forbidden`:

```php
// Код із api.php:
$submittedToken = $_POST['csrf_token'] ?? '';
if (!is_string($submittedToken) || $submittedToken === '' || !hash_equals($_SESSION['csrf_token'] ?? '', $submittedToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Відмовлено в доступі: недійсний CSRF-токен.'], JSON_UNESCAPED_UNICODE);
    exit;
}

requireStatusChangePermission(); // Перевірка $_SESSION['role'] (support / admin), інакше 403
```

## 4. Захист небезпечних дій (Видалення)
Видалення тікета працює суворо через POST-запит з передачею CSRF-токена та запитує явне підтвердження користувача перед викликом через `confirm()` у JavaScript.

## 5. Обробка помилок
Увімкнено `ini_set('display_errors', '0')`, підключення до БД у `db.php` обгорнуто в `try...catch (PDOException)` зі статусом `503`, а всі звернення до API обгорнуті в глобальний блок `try...catch (Throwable $e)`. Деталі помилок пишуться в системний лог через `error_log()`, а користувачеві повертається безпечне JSON-повідомлення `{"success": false, "error": "Внутрішня помилка сервера..."}` зі статусом 500 без розкриття шляхів файлів.