<?php

const ALLOWED_ROLES = ['user', 'support', 'admin'];
const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_WINDOW_SECONDS = 300;

function sendSecurityHeaders(bool $isHtml = false): void {
    if (headers_sent()) {
        return;
    }

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');

    if ($isHtml) {
        header(
            "Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none';"
        );
    }
}

function startSecureSession(): void {
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int)($_SERVER['SERVER_PORT'] ?? 80) === 443;

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function getCsrfToken(): string {
    return $_SESSION['csrf_token'] ?? '';
}

function verifyCsrfToken(?string $submittedToken = null): bool {
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '') {
        return false;
    }

    if ($submittedToken === null) {
        $postToken = $_POST['csrf_token'] ?? null;
        $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        $submittedToken = is_string($postToken) && $postToken !== ''
            ? $postToken
            : (is_string($headerToken) ? $headerToken : '');
    }

    if ($submittedToken === '') {
        return false;
    }

    return hash_equals($sessionToken, $submittedToken);
}

function getCurrentUser(): ?array {
    $user = $_SESSION['user'] ?? null;
    if (
        !is_array($user)
        || !isset($user['id'], $user['username'], $user['role'])
        || !is_int($user['id'])
        || !is_string($user['username'])
        || !is_string($user['role'])
        || !in_array($user['role'], ALLOWED_ROLES, true)
    ) {
        return null;
    }

    return $user;
}

function getCurrentRole(): string {
    $user = getCurrentUser();
    return $user !== null ? $user['role'] : 'guest';
}

function canManageTickets(?string $role = null): bool {
    $resolvedRole = $role ?? getCurrentRole();
    return in_array($resolvedRole, ['support', 'admin'], true);
}

function canCreateTickets(?string $role = null): bool {
    $resolvedRole = $role ?? getCurrentRole();
    return in_array($resolvedRole, ['user', 'support', 'admin'], true);
}

function requireAuthenticatedJson(): array {
    $user = getCurrentUser();
    if ($user === null) {
        http_response_code(401);
        echo json_encode(
            ['success' => false, 'error' => 'Необхідна автентифікація. Увійдіть у систему.'],
            JSON_UNESCAPED_UNICODE
        );
        exit;
    }
    return $user;
}

function requireRoleJson(array $allowedRoles, string $forbiddenMessage): array {
    $user = requireAuthenticatedJson();
    if (!in_array($user['role'], $allowedRoles, true)) {
        http_response_code(403);
        echo json_encode(
            ['success' => false, 'error' => $forbiddenMessage],
            JSON_UNESCAPED_UNICODE
        );
        exit;
    }
    return $user;
}

function ensureUsersTable(PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role ENUM('user', 'support', 'admin') NOT NULL DEFAULT 'user',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($count === 0) {
        $demoUsers = [
            ['user', getenv('DEMO_USER_PASS') ?: 'UserPass123!', 'user'],
            ['support', getenv('DEMO_SUPPORT_PASS') ?: 'SupportPass123!', 'support'],
        ];

        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO users (username, password_hash, role) VALUES (:username, :hash, :role)'
        );

        foreach ($demoUsers as [$username, $plainPassword, $role]) {
            $stmt->execute([
                ':username' => $username,
                ':hash' => password_hash($plainPassword, PASSWORD_DEFAULT),
                ':role' => $role,
            ]);
        }
    }
}

function loginUser(PDO $pdo, string $username, string $password): array {
    $now = time();
    $attempts = $_SESSION['login_attempts'] ?? [];
    if (!is_array($attempts)) {
        $attempts = [];
    }
    $attempts = array_values(array_filter(
        $attempts,
        static fn($ts): bool => is_int($ts) && ($now - $ts) < LOGIN_WINDOW_SECONDS
    ));

    if (count($attempts) >= LOGIN_MAX_ATTEMPTS) {
        $_SESSION['login_attempts'] = $attempts;
        return [
            'success' => false,
            'error' => 'Забагато невдалих спроб входу. Спробуйте пізніше.',
        ];
    }

    $normalizedUsername = trim($username);
    if ($normalizedUsername === '' || $password === '' || mb_strlen($normalizedUsername) > 50 || mb_strlen($password) > 128) {
        $attempts[] = $now;
        $_SESSION['login_attempts'] = $attempts;
        return ['success' => false, 'error' => 'Невірний логін або пароль.'];
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT id, username, password_hash, role FROM users WHERE username = :username LIMIT 1'
        );
        $stmt->execute([':username' => $normalizedUsername]);
        $row = $stmt->fetch();
    } catch (PDOException $e) {
        if ($e->getCode() === '42S02') {
            ensureUsersTable($pdo);
            $stmt = $pdo->prepare(
                'SELECT id, username, password_hash, role FROM users WHERE username = :username LIMIT 1'
            );
            $stmt->execute([':username' => $normalizedUsername]);
            $row = $stmt->fetch();
        } else {
            throw $e;
        }
    }

    if (!$row) {
        // Якщо таблиця вже існує, але порожня — ініціалізуємо демо-акаунти один раз
        $totalUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($totalUsers === 0) {
            ensureUsersTable($pdo);
            $stmt = $pdo->prepare(
                'SELECT id, username, password_hash, role FROM users WHERE username = :username LIMIT 1'
            );
            $stmt->execute([':username' => $normalizedUsername]);
            $row = $stmt->fetch();
        }
    }

    // Захист від timing-атаки при відсутності користувача
    $hashToCheck = ($row && is_string($row['password_hash']))
        ? $row['password_hash']
        : password_hash('dummy_timing_value', PASSWORD_BCRYPT);

    if (!$row || !password_verify($password, $hashToCheck) || !in_array($row['role'], ALLOWED_ROLES, true)) {
        $attempts[] = $now;
        $_SESSION['login_attempts'] = $attempts;
        return ['success' => false, 'error' => 'Невірний логін або пароль.'];
    }

    session_regenerate_id(true);
    $_SESSION['login_attempts'] = [];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['user'] = [
        'id' => (int)$row['id'],
        'username' => (string)$row['username'],
        'role' => (string)$row['role'],
    ];

    return ['success' => true, 'user' => $_SESSION['user']];
}

function logoutUser(): void {
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => (bool)$params['secure'],
                'httponly' => (bool)$params['httponly'],
                'samesite' => $params['samesite'] ?: 'Lax',
            ]
        );
    }

    session_destroy();
}