<?php

// Central bootstrap: paths, session, and the single PDO connection.

date_default_timezone_set('Asia/Manila');
ini_set('display_errors', '0');

define('BASE_PATH', dirname(__DIR__));

// Detect local XAMPP vs. live InfinityFree hosting.
$host_name = $_SERVER['HTTP_HOST'] ?? 'localhost';
$is_local = ($host_name === 'localhost' || $host_name === '127.0.0.1');

if ($is_local) {
    define('BASE_URL', '/TaskFlow');
    $db_host = 'localhost';
    $db_name = 'taskflow';
    $db_user = 'root';
    $db_pass = '';
} else {
    define('BASE_URL', '');
    $db_host = 'sql106.infinityfree.com';
    $db_name = 'if0_43609656_taskflow';
    $db_user = 'if0_43609656';
    $db_pass = 'tfadmin123';
}

require_once BASE_PATH . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    // A dedicated name avoids collisions with the old app-wide PHPSESSID cookie.
    session_name('TASKFLOWSESSID');
    session_set_cookie_params([
        // Cover the entire Task Flow app path on both localhost and root domain.
        'path' => BASE_URL !== '' ? BASE_URL : '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

try {
    $pdo = new PDO(
        "mysql:host=$db_host;dbname=$db_name;charset=utf8mb4",
        $db_user,
        $db_pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    logError($e->getMessage());
    die('Something went wrong. Please try again.');
}