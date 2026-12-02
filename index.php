<?php

require_once __DIR__ . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

// Send visitors directly to the useful destination instead of showing a redundant welcome page.
$destination = isLoggedIn() ? '/pages/dashboard.php' : '/pages/login.php';
header('Location: ' . BASE_URL . $destination);
exit;
