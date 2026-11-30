<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
    header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=csrf');
    exit;
}

$project_filter = filter_var(
    $_POST['project_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($project_filter === false) {
    header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=notfound');
    exit;
}

$project_id = (int) $project_filter;
$project_return_url = BASE_URL . '/pages/projects/view.php?id=' . $project_id;
$action = sanitize($_POST['action'] ?? '');
$user_role = $_SESSION['role'] ?? '';
$is_admin = $user_role === 'admin';
$allowed_access = $is_admin ? ['admin'] : ['manager'];
requireProjectAccess($project_id, $allowed_access, '/pages/projects/index.php?msg=notfound');

if (($action === 'complete' && !in_array($user_role, ['admin', 'manager'], true))
    || ($action === 'reopen' && $user_role !== 'admin')
    || !in_array($action, ['complete', 'reopen'], true)) {
    header('Location: ' . $project_return_url . '&msg=forbidden');
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare('SELECT status FROM projects WHERE id = ? FOR UPDATE');
    $stmt->execute([$project_id]);
    $project = $stmt->fetch();

    if (!$project) {
        $pdo->rollBack();
        header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=notfound');
        exit;
    }

    if ($action === 'complete') {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS task_total,
                    SUM(CASE WHEN status <> 'done' THEN 1 ELSE 0 END) AS unfinished_total
             FROM tasks WHERE project_id = ?"
        );
        $stmt->execute([$project_id]);
        $task_counts = $stmt->fetch();

        if ((int) $task_counts['task_total'] === 0) {
            $pdo->rollBack();
            header('Location: ' . $project_return_url . '&msg=no_tasks');
            exit;
        }

        // Managers may confirm a close-out; Admin completion keeps the all-tasks-done precondition.
        if ($is_admin && (int) $task_counts['unfinished_total'] > 0) {
            $pdo->rollBack();
            header('Location: ' . $project_return_url . '&msg=tasks_remaining');
            exit;
        }

        if (!$is_admin
            && (int) $task_counts['unfinished_total'] > 0
            && ($_POST['confirm_unfinished'] ?? '') !== '1') {
            $pdo->rollBack();
            header('Location: ' . $project_return_url . '&msg=confirm_required');
            exit;
        }

        $stmt = $pdo->prepare(
            "UPDATE projects SET status = 'completed'
             WHERE id = ? AND status = 'active'"
        );
        $stmt->execute([$project_id]);
        $notice = 'completed';
    } else {
        $stmt = $pdo->prepare(
            "UPDATE projects SET status = 'active'
             WHERE id = ? AND status = 'completed'"
        );
        $stmt->execute([$project_id]);
        $notice = 'reopened';
    }

    if ($stmt->rowCount() !== 1) {
        $pdo->rollBack();
        header('Location: ' . $project_return_url . '&msg=status_unchanged');
        exit;
    }

    if ($is_admin) {
        $audit_action = $action === 'complete' ? 'project_complete' : 'project_reopen';

        if (!recordAdminOverride(
            $pdo,
            (int) $_SESSION['user_id'],
            $audit_action,
            'project',
            $project_id,
            $project_id
        )) {
            $pdo->rollBack();
            header('Location: ' . $project_return_url . '&msg=db');
            exit;
        }
    }

    $pdo->commit();
    header('Location: ' . $project_return_url . '&msg=' . $notice);
    exit;
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    logError($e->getMessage());
    header('Location: ' . $project_return_url . '&msg=db');
    exit;
}
