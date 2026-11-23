<?php

// A session idle for longer than this is treated as logged out.
define('SESSION_IDLE_TIMEOUT', 1800);

// A user is logged in when the session holds their id.
function isLoggedIn()
{
    return isset($_SESSION['user_id']);
}

// Clear session data and expire the session cookie.
function logoutSession()
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    session_destroy();
}

// Block guests, enforce the idle timeout, and refresh name/role from the database.
function requireLogin()
{
    if (!isLoggedIn()) {
        header('Location: ' . BASE_URL . '/pages/login.php');
        exit;
    }

    $now = time();

    if (isset($_SESSION['last_activity'])
        && ($now - (int) $_SESSION['last_activity']) > SESSION_IDLE_TIMEOUT) {
        logoutSession();
        header('Location: ' . BASE_URL . '/pages/login.php?timeout=1');
        exit;
    }

    $_SESSION['last_activity'] = $now;

    global $pdo;

    try {
        $stmt = $pdo->prepare('SELECT name, role FROM users WHERE id = ?');
        $stmt->execute([(int) $_SESSION['user_id']]);
        $user = $stmt->fetch();
    } catch (PDOException $e) {
        logError($e->getMessage());
        logoutSession();
        header('Location: ' . BASE_URL . '/pages/login.php');
        exit;
    }

    if (!$user) {
        logoutSession();
        header('Location: ' . BASE_URL . '/pages/login.php');
        exit;
    }

    // Re-reading the role makes a role change take effect on the next request.
    $_SESSION['name'] = $user['name'];
    $_SESSION['role'] = $user['role'];
}

// Block users whose role does not match the page's requirement.
function requireRole($role)
{
    requireLogin();

    if (($_SESSION['role'] ?? '') !== $role) {
        header('Location: ' . BASE_URL . '/pages/dashboard.php');
        exit;
    }
}
