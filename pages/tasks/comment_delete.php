<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$user_id = (int) $_SESSION['user_id'];

// Deleting a comment only happens through the confirmation form (POST).
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php');
    exit;
}

if (!verifyCsrf()) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=csrf');
    exit;
}

$id = (int) ($_POST['id'] ?? 0);

if ($id <= 0) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

$task_id = 0;
$is_modal_return = sanitize($_POST['return'] ?? '') === 'modal';

try {
    $stmt = $pdo->prepare(
        "SELECT c.task_id, c.user_id, commenter.role AS commenter_role,
                t.project_id, t.assigned_to,
                CASE
                    WHEN viewer.role = 'admin' THEN 'admin'
                    WHEN pm.project_role = 'manager' THEN 'manager'
                    WHEN pm.project_role = 'member' AND t.assigned_to = viewer.id THEN 'member'
                    ELSE NULL
                END AS access_role
         FROM comments c
         JOIN tasks t ON t.id = c.task_id
         JOIN users commenter ON commenter.id = c.user_id
         JOIN users viewer ON viewer.id = ?
         LEFT JOIN project_members pm
            ON pm.project_id = t.project_id AND pm.user_id = viewer.id
         WHERE c.id = ?
           AND (
                viewer.role = 'admin'
                OR pm.project_role = 'manager'
                OR (pm.project_role = 'member' AND t.assigned_to = viewer.id)
           )"
    );
    $stmt->execute([$user_id, $id]);
    $comment = $stmt->fetch();

    if (!$comment) {
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
        exit;
    }

    $task_id = (int) $comment['task_id'];
    $view_url = BASE_URL . '/pages/tasks/view.php?id=' . $task_id
        . ($is_modal_return ? '&modal=1' : '');
    $access = $comment['access_role'];

    // Managers cannot delete admin comments; members may delete only their own.
    $allowed = $access === 'admin'
        || ($access === 'manager'
            && ((int) $comment['user_id'] === $user_id || $comment['commenter_role'] === 'member'))
        || ($access === 'member' && (int) $comment['user_id'] === $user_id);

    if (!$allowed) {
        header('Location: ' . $view_url . '&msg=forbidden');
        exit;
    }

    $stmt = $pdo->prepare('DELETE FROM comments WHERE id = ?');
    $stmt->execute([$id]);

    header('Location: ' . $view_url . '&msg=comment_deleted');
    exit;
} catch (PDOException $e) {
    logError($e->getMessage());

    if ($task_id > 0) {
        $view_url = BASE_URL . '/pages/tasks/view.php?id=' . $task_id
            . ($is_modal_return ? '&modal=1' : '');
        header('Location: ' . $view_url . '&msg=db');
    } else {
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=db');
    }

    exit;
}
