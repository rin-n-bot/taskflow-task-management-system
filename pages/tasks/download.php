<?php

// Serves submission files from the protected uploads/submissions directory after verifying access.
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$role = $_SESSION['role'] ?? '';
$raw_id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($raw_id === false) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

$sql = 'SELECT f.stored_name, f.original_name, f.mime_type, f.file_size,
               t.project_id, t.assigned_to
        FROM submission_files f
        JOIN submissions s ON s.id = f.submission_id
        JOIN tasks t ON t.id = s.task_id
        WHERE f.id = ?';
$params = [(int) $raw_id];

if ($role === 'manager') {
    $sql .= " AND s.status = 'submitted' AND EXISTS (
        SELECT 1 FROM project_members pm
        WHERE pm.project_id = t.project_id AND pm.user_id = ? AND pm.project_role = 'manager'
    )";
    $params[] = $user_id;
} elseif ($role === 'member') {
    $sql .= " AND t.assigned_to = ?
              AND (s.status = 'submitted' OR (s.status = 'draft' AND s.user_id = ?))";
    $params[] = $user_id;
    $params[] = $user_id;
} elseif ($role !== 'admin') {
    header('Location: ' . BASE_URL . '/pages/dashboard.php?msg=forbidden');
    exit;
} else {
    $sql .= " AND s.status = 'submitted'";
}

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $file = $stmt->fetch();
} catch (PDOException $e) {
    logError($e->getMessage());
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=db');
    exit;
}

if (!$file) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

$access = requireProjectAccess((int) $file['project_id'], [], '/pages/tasks/index.php?msg=notfound');

if ($access === 'member' && (int) $file['assigned_to'] !== $user_id) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

$stored_name = basename((string) $file['stored_name']);
$path = BASE_PATH . '/uploads/submissions/' . $stored_name;

if ($stored_name === '' || !is_file($path)) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=download_failed');
    exit;
}

$download_name = basename((string) $file['original_name']);
$download_name = preg_replace('/[\x00-\x1F\x7F"\\\\]/u', '', $download_name);

if ($download_name === '' || $download_name === null) {
    $download_name = 'download';
}

$mime_type = (string) ($file['mime_type'] ?? 'application/octet-stream');
if ($mime_type === '') {
    $mime_type = 'application/octet-stream';
}

$file_size = filesize($path);

header('Content-Type: ' . $mime_type);
header('Content-Disposition: attachment; filename="download"; filename*=UTF-8\'\'' . rawurlencode($download_name));
header('X-Content-Type-Options: nosniff');

if ($file_size !== false) {
    header('Content-Length: ' . $file_size);
}

readfile($path);
exit;