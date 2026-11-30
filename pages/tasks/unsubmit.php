<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$task_id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$is_modal_return = sanitize($_POST['return'] ?? '') === 'modal';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf() || ($_SESSION['role'] ?? '') !== 'member' || $task_id === false) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

try {
    $stmt = $pdo->prepare(
        'SELECT id, project_id
         FROM tasks
         WHERE id = ? AND assigned_to = ?'
    );
    $stmt->execute([(int) $task_id, $user_id]);
    $task = $stmt->fetch();
} catch (PDOException $e) {
    logError($e->getMessage());
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=db');
    exit;
}

if (!$task) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

$access = requireProjectAccess(
    (int) $task['project_id'],
    ['member'],
    '/pages/tasks/index.php?msg=notfound'
);

if ($access !== 'member') {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

try {
    $pdo->beginTransaction();

    // Lock the task first so unsubmit cannot race with a review decision.
    $stmt = $pdo->prepare(
        "SELECT id FROM tasks
         WHERE id = ? AND assigned_to = ? AND status = 'in_review'
         FOR UPDATE"
    );
    $stmt->execute([(int) $task_id, $user_id]);

    if (!$stmt->fetch()) {
        $pdo->rollBack();
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=unsubmit_conflict');
        exit;
    }

    $stmt = $pdo->prepare(
        "SELECT id FROM submissions
         WHERE task_id = ? AND user_id = ? AND status = 'submitted'
         ORDER BY id DESC LIMIT 1 FOR UPDATE"
    );
    $stmt->execute([(int) $task_id, $user_id]);
    $submission = $stmt->fetch();

    if (!$submission) {
        $pdo->rollBack();
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=unsubmit_conflict');
        exit;
    }

    // Preserve this attempt and its files as the member's editable draft.
    $stmt = $pdo->prepare(
        "UPDATE submissions SET status = 'draft'
         WHERE id = ? AND task_id = ? AND user_id = ? AND status = 'submitted'"
    );
    $stmt->execute([(int) $submission['id'], (int) $task_id, $user_id]);

    if ($stmt->rowCount() !== 1) {
        $pdo->rollBack();
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=unsubmit_conflict');
        exit;
    }

    $stmt = $pdo->prepare(
        "UPDATE tasks
         SET status = 'in_progress', reviewed_by = NULL, reviewed_at = NULL
         WHERE id = ? AND assigned_to = ? AND status = 'in_review'"
    );
    $stmt->execute([(int) $task_id, $user_id]);

    if ($stmt->rowCount() !== 1) {
        $pdo->rollBack();
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=unsubmit_conflict');
        exit;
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

$return_url = BASE_URL . '/pages/tasks/view.php?id=' . (int) $task_id;
if ($is_modal_return) {
    $return_url .= '&modal=1';
}

header('Location: ' . $return_url . '&msg=unsubmitted');
exit;
