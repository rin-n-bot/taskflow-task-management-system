<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$raw_id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($raw_id === false) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

$id = (int) $raw_id;

try {
    // The task must be assigned to the current user before it can be submitted.
    $stmt = $pdo->prepare(
        'SELECT id, title, project_id, assigned_to, status
         FROM tasks WHERE id = ? AND assigned_to = ?'
    );
    $stmt->execute([$id, $user_id]);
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

$can_submit = $task['status'] === 'todo' || $task['status'] === 'in_progress';
$errors = [];
$note = '';

// PHP empties POST and FILES when the request exceeds post_max_size.
$post_too_large = $_SERVER['REQUEST_METHOD'] === 'POST'
    && empty($_POST)
    && empty($_FILES)
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
$csrf_valid = $_SERVER['REQUEST_METHOD'] !== 'POST' || verifyCsrf();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($post_too_large) {
        $errors['general'] = 'The upload is too large. Choose files that are 5 MB or smaller.';
    } elseif (!$csrf_valid) {
        $errors['general'] = 'Your session expired. Please refresh and try again.';
    } else {
        $note = sanitize($_POST['note'] ?? '');

        if (mb_strlen($note) > 500) {
            $errors['note'] = 'Note must be 500 characters or fewer.';
        }

        if (!$can_submit) {
            $errors['general'] = 'This task is not open for submission.';
        }

        $file_list = [];

        if (isset($_FILES['files']) && is_array($_FILES['files']['name'] ?? null)) {
            foreach ($_FILES['files']['name'] as $index => $name) {
                $file_list[] = [
                    'name' => $name,
                    'tmp_name' => $_FILES['files']['tmp_name'][$index] ?? '',
                    'error' => $_FILES['files']['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $_FILES['files']['size'][$index] ?? 0,
                ];
            }
        }

        if (empty($errors)) {
            $saved_paths = [];

            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare('INSERT INTO submissions (task_id, user_id, note) VALUES (?, ?, ?)');
                $stmt->execute([$id, $user_id, $note === '' ? null : $note]);
                $submission_id = (int) $pdo->lastInsertId();

                $result = saveSubmissionFiles($pdo, $submission_id, $file_list);
                $saved_paths = $result['saved_paths'];

                if (!empty($result['errors'])) {
                    $pdo->rollBack();
                    $errors = $result['errors'];
                } else {
                    // Move to review only if another request has not changed the task.
                    $stmt = $pdo->prepare(
                        "UPDATE tasks
                         SET status = 'in_review', reviewed_by = NULL, reviewed_at = NULL
                         WHERE id = ? AND status = ?"
                    );
                    $stmt->execute([$id, $task['status']]);

                    if ($stmt->rowCount() !== 1) {
                        $pdo->rollBack();
                        $errors['general'] = 'This task is not open for submission.';
                    } else {
                        $pdo->commit();
                        header('Location: ' . BASE_URL . '/pages/tasks/view.php?id=' . $id . '&msg=submitted');
                        exit;
                    }
                }

                foreach ($saved_paths as $path) {
                    if (is_file($path) && !unlink($path)) {
                        logError('Could not remove rolled-back submission file: ' . $path);
                    }
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                foreach ($saved_paths as $path) {
                    if (is_file($path) && !unlink($path)) {
                        logError('Could not remove rolled-back submission file: ' . $path);
                    }
                }

                logError($e->getMessage());
                $errors['general'] = 'Something went wrong. Please try again.';
            }
        }
    }
}

$page_title = 'Submit for review';
require_once BASE_PATH . '/includes/header.php';
?>

<h1>Submit for review</h1>
<p><?php echo e($task['title']); ?></p>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if (!$can_submit): ?>
    <div class="alert-info">This task is not open for submission.</div>
<?php else: ?>
    <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/submit.php?id=<?php echo (int) $task['id']; ?>" enctype="multipart/form-data">
        <?php echo csrfField(); ?>

        <div class="field<?php echo isset($errors['files']) ? ' has-error' : ''; ?>">
            <label for="files">Files</label>
            <input type="file" id="files" name="files[]" multiple accept=".pdf,.png,.jpg,.jpeg,.docx,.xlsx,.pptx,.txt">
            <span>Choose 1 to 3 files, up to 5 MB each. PDF, PNG, JPG, DOCX, XLSX, PPTX, or TXT.</span>
            <?php if (isset($errors['files'])): ?><span class="error"><?php echo e($errors['files']); ?></span><?php endif; ?>
        </div>

        <div class="field<?php echo isset($errors['note']) ? ' has-error' : ''; ?>">
            <label for="note">Note (optional)</label>
            <textarea id="note" name="note" maxlength="500"><?php echo e($note); ?></textarea>
            <?php if (isset($errors['note'])): ?><span class="error"><?php echo e($errors['note']); ?></span><?php endif; ?>
        </div>

        <button type="submit" class="btn btn-primary">Submit for review</button>
        <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>">Cancel</a>
    </form>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
