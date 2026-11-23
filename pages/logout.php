<?php

require_once dirname(__DIR__) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

logoutSession();

header('Location: ' . BASE_URL . '/pages/login.php');
exit;
