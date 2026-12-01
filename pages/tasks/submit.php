<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

function redirectToTaskSubmissionResult($task_id, $return_mode, $message)
{
    if ($return_mode === 'modal') {
        $return_url = BASE_URL . '/pages/tasks/view.php?id=' . (int) $task_id . '&modal=1&msg=' . rawurlencode($message);
    } else {
        $return_url = BASE_URL . '/pages/tasks/index.php?open_task=' . (int) $task_id . '&task_msg=' . rawurlencode($message);
    }

    header('Location: ' . $return_url);
    exit;
}

$user_id = (int) $_SESSION['user_id'];
$is_post = $_SERVER['REQUEST_METHOD'] === 'POST';
$csrf_valid = $is_post ? verifyCsrf() : false;
$raw_id = $_GET['id'] ?? null;
$task_id = filter_var($raw_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$return_mode = sanitize($_POST['return'] ?? 'drawer');

if (!in_array($return_mode, ['modal', 'drawer'], true)) {
    $return_mode = 'drawer';
}

if (!$is_post) {
    if ($task_id === false) {
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    } else {
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?open_task=' . (int) $task_id);
    }
    exit;
}

if ($task_id === false || ($_SESSION['role'] ?? '') !== 'member') {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

if (!$csrf_valid) {
    redirectToTaskSubmissionResult((int) $task_id, $return_mode, 'csrf');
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
    redirectToTaskSubmissionResult((int) $task_id, $return_mode, 'submit_error');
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

    // Lock the task so submission cannot race with a review or another submit.
    $stmt = $pdo->prepare(
        "SELECT status FROM tasks
         WHERE id = ? AND assigned_to = ? AND status IN ('todo', 'in_progress')
         FOR UPDATE"
    );
    $stmt->execute([(int) $task_id, $user_id]);
    $locked_task = $stmt->fetch();

    if (!$locked_task) {
        $pdo->rollBack();
        redirectToTaskSubmissionResult((int) $task_id, $return_mode, 'submit_conflict');
    }

    $stmt = $pdo->prepare(
        "SELECT id FROM submissions
         WHERE task_id = ? AND user_id = ? AND status = 'draft'
         ORDER BY id DESC LIMIT 1 FOR UPDATE"
    );
    $stmt->execute([(int) $task_id, $user_id]);
    $draft = $stmt->fetch();

    if (!$draft) {
        $pdo->rollBack();
        redirectToTaskSubmissionResult((int) $task_id, $return_mode, 'submit_files');
    }

    $submission_id = (int) $draft['id'];
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM submission_files WHERE submission_id = ?');
    $stmt->execute([$submission_id]);
    $draft_file_count = (int) $stmt->fetchColumn();

    if ($draft_file_count === 0) {
        $pdo->rollBack();
        redirectToTaskSubmissionResult((int) $task_id, $return_mode, 'submit_files');
    }

    if ($draft_file_count > SUBMISSION_MAX_FILES) {
        $pdo->rollBack();
        redirectToTaskSubmissionResult((int) $task_id, $return_mode, 'submit_limit');
    }

    $stmt = $pdo->prepare(
        "UPDATE submissions
         SET note = NULL, status = 'submitted', submitted_at = CURRENT_TIMESTAMP
         WHERE id = ? AND task_id = ? AND user_id = ? AND status = 'draft'"
    );
    $stmt->execute([$submission_id, (int) $task_id, $user_id]);

    if ($stmt->rowCount() !== 1) {
        $pdo->rollBack();
        redirectToTaskSubmissionResult((int) $task_id, $return_mode, 'submit_conflict');
    }

    $stmt = $pdo->prepare(
        "UPDATE tasks
         SET status = 'in_review', reviewed_by = NULL, reviewed_at = NULL
         WHERE id = ? AND status = ? AND assigned_to = ?"
    );
    $stmt->execute([(int) $task_id, $locked_task['status'], $user_id]);

    if ($stmt->rowCount() !== 1) {
        $pdo->rollBack();
        redirectToTaskSubmissionResult((int) $task_id, $return_mode, 'submit_conflict');
    }

    $pdo->commit();
    redirectToTaskSubmissionResult((int) $task_id, $return_mode, 'submitted');
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    logError($e->getMessage());
    redirectToTaskSubmissionResult((int) $task_id, $return_mode, 'submit_error');
}
