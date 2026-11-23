<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

// Deletes only happen through the confirmation form (POST).
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/pages/projects/index.php');
    exit;
}

if (!verifyCsrf()) {
    header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=csrf');
    exit;
}

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($id === false) {
    header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=notfound');
    exit;
}

$id = (int) $id;

requireProjectAccess($id, ['admin'], '/pages/projects/index.php?msg=notfound');

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT f.stored_name
         FROM submission_files f
         JOIN submissions s ON s.id = f.submission_id
         JOIN tasks t ON t.id = s.task_id
         WHERE t.project_id = ?'
    );
    $stmt->execute([$id]);
    $stored_names = [];

    foreach ($stmt->fetchAll() as $row) {
        $stored_names[] = $row['stored_name'];
    }

    // Cascades to project_members, tasks, comments, submissions, and files.
    $stmt = $pdo->prepare('DELETE FROM projects WHERE id = ?');
    $stmt->execute([$id]);

    $pdo->commit();

    // Remove uploaded files from disk after the database delete succeeds.
    foreach ($stored_names as $stored_name) {
        $path = BASE_PATH . '/uploads/submissions/' . basename($stored_name);

        if (is_file($path) && !unlink($path)) {
            logError('Could not delete submission file: ' . $path);
        }
    }

    header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=deleted');
    exit;
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    logError($e->getMessage());
    header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=db');
    exit;
}
