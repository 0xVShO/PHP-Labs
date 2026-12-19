# Перевірка безпеки застосунку

## 1. Захист від SQL-ін'єкцій
* **Вразливість:** Можливість маніпуляції SQL-запитом через параметр фільтра за статусом або передача масиву `status[]`, що спричиняє PHP Warning із розкриттям шляху файлу.
* **Payload для перевірки:** `api.php?resource=tickets&status=open' OR '1'='1` та `api.php?resource=tickets&status[]=open`
* **Виправлення:** У `db.php` увімкнено справжні серверні підготовлені запити (`PDO::ATTR_EMULATE_PREPARES => false`). В архітектурі всього застосунку відсутня пряма конкатенація рядків із `$_GET`/`$_POST`. Тип і довжина параметрів (`status`, `priority`, `id`) суворо перевіряються перед виконанням запиту (передача масиву повертає `400 Bad Request` без попереджень PHP), а `HelpDesk::searchByStatus()` зіставляє вхідний префікс лише зі списком допустимих статусів (`open`, `in_progress`, `closed`), тож ін'єкційний рядок повертає порожній масив `[]` і не потрапляє в кеш:

```php
// Код із api.php:
$statusFilter = $_GET['status'] ?? '';
if (!is_string($statusFilter) || mb_strlen($statusFilter) > 50) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Некоректний параметр status.'], JSON_UNESCAPED_UNICODE);
    exit;
}
```

## 2. Захист від XSS-атаки
* **Вразливість:** Можливість виконання стороннього JavaScript-коду через неекрановані поля тікета, а також подвійне екранування (`&amp;`, `&lt;`) при попередньому кодуванні даних на записі в БД.
* **Payload для перевірки:** `<script>alert("Hello XSS")</script>` та спецсимволи `&`, `<`, `>` у темі/описі.
* **Виправлення:** На сервері виконується `trim()` і валідація довжини (`subject` 3–255 символів, `description` 15–500 символів), у БД зберігаються первинні значення без спотворення символів. Екранування виконується виключно при виводі: у PHP-шаблонах через `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`, у DOM через `escapeHtml()` у `script.js`. Додатково прибрано всі inline-обробники `onclick`/`onchange` (замінено делегуванням подій) та додано заголовок `Content-Security-Policy` із `script-src 'self'`:

```javascript
// Код із script.js:
const safeSubject = escapeHtml(ticket.subject);
const safeDescription = escapeHtml(ticket.description).replace(/\n/g, '<br>');
```

## 3. Автентифікація, захист від CSRF та розмежування прав доступу (RBAC)
* **Вразливості (до виправлення):**
  1. Роль `user`/`support` можна було підмінити без автентифікації через GET-параметр `?set_role=support`, а за замовчуванням видавалася роль `support`.
  2. Дії `update` та `delete` у `api.php` не перевіряли роль користувача та були доступні ролі `user`.
  3. Можливість виконати підроблений міжсайтовий `POST`-запит (CSRF).
* **Виправлення (`auth.php`, `index.php`, `api.php`):**
  * Повністю видалено перемикання ролей через GET (`set_role`). Неавтентифікований відвідувач має роль `guest` (лише перегляд).
  * Реалізовано автентифікацію через `POST`-форму з перевіркою CSRF-токена, таблицею `users` (паролі зберігаються як bcrypt-хеші через `password_hash()` і перевіряються через `password_verify()`), обмеженням невдалих спроб входу (5 спроб за 5 хвилин), захистом від timing-атаки та викликом `session_regenerate_id(true)` при вході (захист від Session Fixation).
  * Для сесійних cookie встановлено `HttpOnly`, `SameSite=Lax`, `session.use_strict_mode=1`, `session.use_only_cookies=1`.
  * Для всіх `POST`-операцій в `api.php` параметри `action` і `ticket_id` беруться виключно з `$_POST`, обов'язково перевіряється CSRF-токен через `hash_equals()`, автентифікація (`401 Unauthorized` для гостя) та роль (`403 Forbidden` при недостатніх правах):

```php
// Код із api.php:
if (!verifyCsrfToken()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Відмовлено в доступі: недійсний CSRF-токен.'], JSON_UNESCAPED_UNICODE);
    exit;
}

requireAuthenticatedJson(); // 401 для guest

// Для close, update_status, update, delete:
requireRoleJson(
    ['support', 'admin'],
    'Відмовлено в доступі: недостатньо прав для виконання цієї дії.'
);
```

| Дія (`POST api.php?resource=tickets`) | `guest` | `user` | `support` / `admin` |
|---|---|---|---|
| Створення тікета (без `action`) | `401` | Дозволено (`201`) | Дозволено (`201`) |
| Редагування (`action=update`) | `401` | `403` | Дозволено (`200`) |
| Видалення (`action=delete`) | `401` | `403` | Дозволено (`200`) |
| Зміна статусу (`action=update_status`) | `401` | `403` | Дозволено (`200`) |
| Закриття (`action=close`) | `401` | `403` | Дозволено (`200`) |

* **Демо-акаунти для перевірки:** `user` / `UserPass123!` (роль `user`) та `support` / `SupportPass123!` (роль `support`) створюються автоматично при першому вході з хешуванням через `password_hash(..., PASSWORD_DEFAULT)`.
* **Payload для перевірки:**
  1. `GET index.php?set_role=support` — ігнорується, роль не змінюється.
  2. `POST api.php?resource=tickets` без `csrf_token` — повертає `403 Forbidden`.
  3. `POST api.php?resource=tickets` з валідним `csrf_token` без входу (`guest`) — повертає `401 Unauthorized`.
  4. `POST api.php?resource=tickets` з роллю `user` та `action=update` / `action=delete` / `action=update_status` / `action=close` — повертає `403 Forbidden`.

## 4. Захист небезпечних дій (Видалення)
Видалення тікета виконується суворо через `POST`-запит із перевіркою CSRF-токена, автентифікації та ролі `support`/`admin` на сервері. На клієнті кнопка видалення прихована для `user`/`guest` та додатково запитує явне підтвердження користувача через `confirm()` перед відправкою запиту.

## 5. Обробка помилок та HTTP-заголовки безпеки
Увімкнено `ini_set('display_errors', '0')`, підключення до БД у `db.php` обгорнуто в `try...catch (PDOException)` зі статусом `503`, а весь `api.php` — у глобальний `try...catch (Throwable)` зі статусом `500` і записом деталей в `error_log()` без розкриття шляхів файлів. Додано заголовки безпеки `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: same-origin` та `Content-Security-Policy`.