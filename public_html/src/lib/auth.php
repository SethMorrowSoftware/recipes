<?php
// public_html/src/lib/auth.php
// Session-based auth for the single-user app. Schema carries user_id FKs so
// the same helpers will keep working when multi-user is enabled later.

declare(strict_types=1);

require_once __DIR__ . '/db.php';

function auth_login(string $email, string $password): bool {
    $stmt = db()->prepare('SELECT id, password_hash, display_name FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $row = $stmt->fetch();
    if (!$row || !password_verify($password, $row['password_hash'])) {
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['user_id']      = (int)$row['id'];
    $_SESSION['display_name'] = $row['display_name'];
    return true;
}

function auth_logout(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function current_user_id(): ?int {
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

function is_logged_in(): bool {
    return current_user_id() !== null;
}

function require_login(): int {
    $uid = current_user_id();
    if ($uid === null) {
        // API routes must keep the JSON envelope contract even when the session
        // has expired. Redirecting to /login here would make fetch() follow the
        // 302, receive the login HTML as 200, and the client would treat the
        // write as a success — silently losing data. Answer 401 JSON instead.
        $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        if (function_exists('app_base_path')) {
            $base = app_base_path();
            if ($base !== '' && str_starts_with($reqPath, $base)) {
                $reqPath = substr($reqPath, strlen($base)) ?: '/';
            }
        }
        if (str_starts_with('/' . ltrim($reqPath, '/'), '/api/')) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'unauthorized']);
            exit;
        }
        $next = $_SERVER['REQUEST_URI'] ?? '/';
        header('Location: ' . url_for('/login') . '?next=' . urlencode($next));
        exit;
    }
    return $uid;
}
