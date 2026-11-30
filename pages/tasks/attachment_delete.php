<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$csrf_valid = verifyCsrf();
$user_id = (int) $_SESSION['user_id'];
$role = $_SESSION['role'] ?? '';
$file_id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$csrf_valid || $role !== 'member' || $file_id === false) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

try {
    // Resolve the attachment through the member's draft or current review submission.
    $stmt = $pdo->prepare(
        "SELECT f.id, f.stored_name, s.id AS submission_id, s.status AS submission_status,
                t.id AS task_id, t.project_id, t.status AS task_status
         FROM submission_files f
         JOIN submissions s ON s.id = f.submission_id
         JOIN tasks t ON t.id = s.task_id
         WHERE f.id = ?
           AND s.user_id = ?
           AND t.assigned_to = ?
           AND (
               (s.status = 'draft' AND t.status IN ('todo', 'in_progress'))
               OR (
                   s.status = 'submitted'
                   AND t.status = 'in_review'
                   AND s.id = (
                       SELECT MAX(latest.id) FROM submissions latest
                       WHERE latest.task_id = t.id AND latest.status = 'submitted'
                   )
               )
           )"
    );
    $stmt->execute([(int) $file_id, $user_id, $user_id]);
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

$access = requireProjectAccess(
    (int) $file['project_id'],
    ['member'],
    '/pages/tasks/index.php?msg=notfound'
);

if ($access !== 'member') {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "SELECT id, status FROM tasks
         WHERE id = ? AND assigned_to = ? AND status IN ('todo', 'in_progress', 'in_review')
         FOR UPDATE"
    );
    $stmt->execute([(int) $file['task_id'], $user_id]);
    $locked_task = $stmt->fetch();

    if (!$locked_task) {
        $pdo->rollBack();
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
        exit;
    }

    $stmt = $pdo->prepare(
        "SELECT f.id, f.stored_name, s.id AS submission_id, s.status AS submission_status
         FROM submission_files f
         JOIN submissions s ON s.id = f.submission_id
         WHERE f.id = ? AND s.id = ? AND s.user_id = ?
           AND (
               (s.status = 'draft' AND ? IN ('todo', 'in_progress'))
               OR (
                   s.status = 'submitted'
                   AND ? = 'in_review'
                   AND s.id = (
                       SELECT MAX(latest.id) FROM submissions latest
                       WHERE latest.task_id = s.task_id AND latest.status = 'submitted'
                   )
               )
           )
         FOR UPDATE"
    );
    $stmt->execute([
        (int) $file['id'],
        (int) $file['submission_id'],
        $user_id,
        $locked_task['status'],
        $locked_task['status'],
    ]);
    $locked_file = $stmt->fetch();

    if (!$locked_file) {
        $pdo->rollBack();
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
        exit;
    }

    $stmt = $pdo->prepare('DELETE FROM submission_files WHERE id = ? AND submission_id = ?');
    $stmt->execute([(int) $locked_file['id'], (int) $locked_file['submission_id']]);

    if ($locked_file['submission_status'] === 'draft') {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM submission_files WHERE submission_id = ?');
        $stmt->execute([(int) $locked_file['submission_id']]);

        if ((int) $stmt->fetchColumn() === 0) {
            $stmt = $pdo->prepare(
                "DELETE FROM submissions WHERE id = ? AND user_id = ? AND status = 'draft'"
            );
            $stmt->execute([(int) $locked_file['submission_id'], $user_id]);
        }
    }

    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    logError($e->getMessage());
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=db');
    exit;
}

$stored_name = basename((string) $locked_file['stored_name']);
$path = BASE_PATH . '/uploads/submissions/' . $stored_name;

if ($stored_name !== '' && is_file($path) && !unlink($path)) {
    logError('Could not remove deleted submission attachment: ' . $path);
}

header('Location: ' . BASE_URL . '/pages/tasks/view.php?id=' . (int) $file['task_id'] . '&modal=1&msg=attachment_deleted');
exit;
