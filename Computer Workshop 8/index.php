<?php
ini_set('display_errors', '0');

require_once __DIR__ . '/auth.php';
sendSecurityHeaders(true);
startSecureSession();
require_once __DIR__ . '/db.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $authAction = $_POST['auth_action'] ?? '';

    if (!verifyCsrfToken()) {
        $_SESSION['auth_error'] = 'Недійсний CSRF-токен. Оновіть сторінку та спробуйте ще раз.';
        header('Location: index.php');
        exit;
    }

    if ($authAction === 'login') {
        $username = is_string($_POST['username'] ?? null) ? $_POST['username'] : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

        try {
            $result = loginUser($pdo, $username, $password);
            if (!$result['success']) {
                $_SESSION['auth_error'] = $result['error'];
            }
        } catch (Throwable $e) {
            error_log('Auth Error: ' . $e->getMessage());
            $_SESSION['auth_error'] = 'Помилка автентифікації. Спробуйте пізніше.';
        }

        header('Location: index.php');
        exit;
    }

    if ($authAction === 'logout') {
        logoutUser();
        header('Location: index.php');
        exit;
    }
}

$authError = null;
if (isset($_SESSION['auth_error']) && is_string($_SESSION['auth_error'])) {
    $authError = $_SESSION['auth_error'];
    unset($_SESSION['auth_error']);
}

$currentUser = getCurrentUser();
$currentRole = getCurrentRole();
$isAuthenticated = $currentUser !== null;
$canManage = canManageTickets($currentRole);
$canCreate = canCreateTickets($currentRole);
$csrfToken = getCsrfToken();

$roleLabel = match ($currentRole) {
    'admin' => 'Адміністратор (admin)',
    'support' => 'Оператор підтримки (support)',
    'user' => 'Користувач (user)',
    default => 'Гість (не автентифіковано)',
};
?>
<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="user-role" content="<?= htmlspecialchars($currentRole, ENT_QUOTES, 'UTF-8') ?>">
    <title>Система тікетів Helpdesk</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <div class="container">
        <h1>Helpdesk: Тікети підтримки</h1>

        <div class="stats-block" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
            <?php if ($isAuthenticated): ?>
                <div>
                    <strong>Користувач:</strong>
                    <span><?= htmlspecialchars($currentUser['username'], ENT_QUOTES, 'UTF-8') ?></span>
                    |
                    <strong>Роль:</strong>
                    <span><?= htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php if (!$canManage): ?>
                        <span style="color: #e74c3c; font-size: 0.9em;">— дозволено лише перегляд і створення тікетів (редагування/видалення/зміна статусу заборонені: 403)</span>
                    <?php endif; ?>
                </div>
                <form method="POST" action="index.php" style="margin: 0;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="auth_action" value="logout">
                    <button type="submit">Вийти</button>
                </form>
            <?php else: ?>
                <div style="width: 100%;">
                    <p style="margin: 0 0 8px 0;">
                        <strong>Статус:</strong> <?= htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8') ?>
                        <span style="color: #666; font-size: 0.9em;">— доступ лише для перегляду. Увійдіть для роботи з тікетами.</span>
                    </p>
                    <?php if ($authError !== null): ?>
                        <p class="error-msg" style="margin: 0 0 8px 0;"><?= htmlspecialchars($authError, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                    <form method="POST" action="index.php" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin: 0;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="auth_action" value="login">
                        <input type="text" name="username" required maxlength="50" autocomplete="username" placeholder="Логін">
                        <input type="password" name="password" required maxlength="128" autocomplete="current-password" placeholder="Пароль">
                        <button type="submit">Увійти</button>
                    </form>
                    <p style="margin: 8px 0 0 0; font-size: 0.85em; color: #666;">
                        Демо-акаунти для тестування: <code>user</code> / <code>UserPass123!</code> (роль user) або <code>support</code> / <code>SupportPass123!</code> (роль support).
                    </p>
                </div>
            <?php endif; ?>
        </div>

        <div class="stats-block">
            <h3>Статистика системи:</h3>
            <p>Відкритих тікетів: <strong id="stat-open">0</strong></p>
            <p>В роботі: <strong id="stat-progress">0</strong></p>
            <p>Закритих тікетів: <strong id="stat-closed">0</strong></p>
        </div>

        <h2>Список тікетів:</h2>

        <input type="text" id="status-search" placeholder="Пошук за статусом (наприклад: open, in_progress, closed)..." style="width: 100%; padding: 10px; margin-bottom: 20px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box;">

        <div id="results" class="tickets-grid"></div>

        <?php if ($canCreate): ?>
            <button id="showFormBtn" type="button">+</button>

            <div class="ticket-form-container" style="display: none;">
                <p id="success-msg" class="success-msg" style="display: none;"></p>
                <p id="js-error-msg" class="error-msg js-error-msg"></p>

                <form id="addTicketForm">
                    <input type="hidden" name="ticket_id" id="ticket_id" value="">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

                    <label for="subject">Тема тікета:</label>
                    <input type="text" id="subject" name="subject" required minlength="3" maxlength="255" placeholder="Введіть тему тікету">

                    <label for="description">Опис проблеми:</label>
                    <textarea id="description" name="description" required minlength="15" maxlength="500" placeholder="Детально опишіть суть проблеми (від 15 до 500 символів)..."></textarea>

                    <label for="priority">Пріоритет:</label>
                    <select id="priority" name="priority">
                        <option value="low">Низький</option>
                        <option value="medium" selected>Середній</option>
                        <option value="high">Високий</option>
                    </select>

                    <label for="sla_hours">Час на вирішення (SLA у годинах, для термінових):</label>
                    <input type="number" id="sla_hours" name="sla_hours" min="1" max="72" value="24">

                    <div class="form-actions">
                        <button type="submit">Створити тікет</button>
                        <button type="button" id="closeFormBtn">Скасувати</button>
                    </div>
                </form>
            </div>
        <?php endif; ?>
    </div>
    <script src="script.js"></script>
</body>
</html>