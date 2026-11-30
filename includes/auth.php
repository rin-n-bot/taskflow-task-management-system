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
        $stmt = $pdo->prepare('SELECT name, role, avatar FROM users WHERE id = ?');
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
    $_SESSION['avatar'] = $user['avatar'];
}

// Block users whose role does not match the page's requirement.
function requireRole($role)
{
    requireLogin();

    $allowed_roles = is_array($role) ? $role : [$role];

    if (!in_array($_SESSION['role'] ?? '', $allowed_roles, true)) {
        header('Location: ' . BASE_URL . '/pages/dashboard.php?msg=forbidden');
        exit;
    }
}

// Return 'admin', 'manager', 'member', or null for this project.
function getProjectAccess($project_id, $user_id)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare(
            'SELECT u.role AS global_role, pm.project_role
             FROM projects p
             JOIN users u ON u.id = ?
             LEFT JOIN project_members pm ON pm.project_id = p.id AND pm.user_id = u.id
             WHERE p.id = ?'
        );
        $stmt->execute([(int) $user_id, (int) $project_id]);
        $row = $stmt->fetch();
    } catch (PDOException $e) {
        logError($e->getMessage());
        return null;
    }

    if (!$row) {
        return null;
    }

    if ($row['global_role'] === 'admin') {
        return 'admin';
    }

    if ($row['project_role'] === 'manager') {
        return 'manager';
    }

    if ($row['project_role'] === 'member') {
        return 'member';
    }

    return null;
}

// Require access to a project; optionally restrict to specific access levels.
function requireProjectAccess($project_id, $allowed_roles = [], $not_found_path = '/pages/dashboard.php?msg=notfound')
{
    requireLogin();

    $access = getProjectAccess((int) $project_id, (int) $_SESSION['user_id']);

    if ($access === null || (!empty($allowed_roles) && !in_array($access, $allowed_roles, true))) {
        header('Location: ' . BASE_URL . $not_found_path);
        exit;
    }

    return $access;
}
