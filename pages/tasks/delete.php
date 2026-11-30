<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireRole('manager');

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
$user_id = (int) $_SESSION['user_id'];
$sql = "SELECT t.id, t.project_id FROM tasks t
        WHERE t.id = ? AND EXISTS (
            SELECT 1 FROM project_members pm
            WHERE pm.project_id = t.project_id AND pm.user_id = ? AND pm.project_role = 'manager'
        )";
$params = [$id, $user_id];

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $task = $stmt->fetch();

    if (!$task) {
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
        exit;
    }

    requireProjectAccess((int) $task['project_id'], ['manager'], '/pages/tasks/index.php?msg=notfound');

    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT f.stored_name
         FROM submission_files f
         JOIN submissions s ON s.id = f.submission_id
         WHERE s.task_id = ?'
    );
    $stmt->execute([$id]);
    $stored_names = array_column($stmt->fetchAll(), 'stored_name');

    $stmt = $pdo->prepare('DELETE FROM tasks WHERE id = ?');
    $stmt->execute([$id]);

    if ($stmt->rowCount() !== 1) {
        $pdo->rollBack();
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
        exit;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM tasks WHERE project_id = ?');
    $stmt->execute([(int) $task['project_id']]);

    if ((int) $stmt->fetchColumn() === 0) {
        markProjectActive($pdo, (int) $task['project_id']);
    }

    $pdo->commit();

    // Delete uploaded files only after the database cascade has committed.
    deleteSubmissionFiles($stored_names);

    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=deleted');
    exit;
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    logError($e->getMessage());
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=db');
    exit;
}
