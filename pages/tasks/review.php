<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireRole(['admin', 'manager']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php');
    exit;
}

if (!verifyCsrf()) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=csrf');
    exit;
}

$raw_id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($raw_id === false) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

$id = (int) $raw_id;
$view_url = BASE_URL . '/pages/tasks/view.php?id=' . $id;
$is_modal_return = sanitize($_POST['return'] ?? '') === 'modal';
$modal_view_url = $view_url . '&modal=1';

// The review queue approves in place, so it asks to come back to the queue.
$return_to = sanitize($_POST['return'] ?? '');
$after_url = $return_to === 'queue'
    ? BASE_URL . '/pages/tasks/index.php?status=in_review'
    : ($is_modal_return ? $modal_view_url : $view_url);
$user_id = (int) $_SESSION['user_id'];
$role = $_SESSION['role'] ?? '';
$is_admin = $role === 'admin';
$sql = 'SELECT t.id, t.project_id, t.status FROM tasks t WHERE t.id = ?';
$params = [$id];

if ($role === 'manager') {
    $sql .= " AND EXISTS (
        SELECT 1 FROM project_members pm
        WHERE pm.project_id = t.project_id AND pm.user_id = ? AND pm.project_role = 'manager'
    )";
    $params[] = $user_id;
}

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $task = $stmt->fetch();

    if (!$task) {
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
        exit;
    }

    requireProjectAccess((int) $task['project_id'], [], '/pages/tasks/index.php?msg=notfound');

    if ($task['status'] !== 'in_review') {
        header('Location: ' . $after_url . '&msg=review_conflict');
        exit;
    }

    $action = sanitize($_POST['action'] ?? '');

    if (!in_array($action, ['approve', 'return'], true)) {
        header('Location: ' . $after_url . '&msg=review_conflict');
        exit;
    }

    $validation_url = $after_url;
    if ($return_to === 'queue') {
        $validation_url .= '&override_task=' . $id . '&override_action=' . urlencode($action);
    }

    if ($action === 'approve') {
        // Keep the guarded transition and any Admin audit row atomic.
        unset($_SESSION['review_errors'], $_SESSION['review_reason']);
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            "UPDATE tasks SET status = 'done', reviewed_by = ?, reviewed_at = NOW()
             WHERE id = ? AND status = 'in_review'"
        );
        $stmt->execute([$user_id, $id]);

        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            header('Location: ' . $after_url . '&msg=review_conflict');
            exit;
        }

        if ($is_admin && !recordAdminOverride(
            $pdo,
            $user_id,
            'review_approve',
            'task',
            $id,
            (int) $task['project_id']
        )) {
            $pdo->rollBack();
            header('Location: ' . $after_url . '&msg=db');
            exit;
        }

        $pdo->commit();

        header('Location: ' . $after_url . '&msg=approved');
        exit;
    }

    $reason = sanitize($_POST['reason'] ?? '');

    if ($reason === '' || mb_strlen($reason) > 500) {
        $_SESSION['review_errors'] = [
            'task_id' => $id,
            'action' => $action,
            'reason' => $reason === '' ? 'Enter a reason for returning this task.' : 'Return reason must be 500 characters or fewer.',
        ];
        $_SESSION['review_reason'] = $reason;
        header('Location: ' . $validation_url);
        exit;
    }

    unset($_SESSION['review_errors'], $_SESSION['review_reason']);
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "UPDATE tasks SET status = 'in_progress', reviewed_by = ?, reviewed_at = NOW()
         WHERE id = ? AND status = 'in_review'"
    );
    $stmt->execute([$user_id, $id]);

    if ($stmt->rowCount() !== 1) {
        $pdo->rollBack();
        header('Location: ' . $after_url . '&msg=review_conflict');
        exit;
    }

    // Keep the return reason in the task history for the member.
    $stmt = $pdo->prepare('INSERT INTO comments (task_id, user_id, body) VALUES (?, ?, ?)');
    $stmt->execute([$id, $user_id, $reason]);

    if ($is_admin && !recordAdminOverride(
        $pdo,
        $user_id,
        'review_return',
        'task',
        $id,
        (int) $task['project_id']
    )) {
        $pdo->rollBack();
        header('Location: ' . $after_url . '&msg=db');
        exit;
    }

    $pdo->commit();

    header('Location: ' . $after_url . '&msg=returned');
    exit;
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    logError($e->getMessage());
    header('Location: ' . $after_url . '&msg=db');
    exit;
}
