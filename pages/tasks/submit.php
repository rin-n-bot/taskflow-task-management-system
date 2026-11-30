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
$draft_files = [];

try {
    $stmt = $pdo->prepare(
        "SELECT f.id, f.original_name
         FROM submissions s
         JOIN submission_files f ON f.submission_id = s.id
         WHERE s.task_id = ? AND s.user_id = ? AND s.status = 'draft'
         ORDER BY f.created_at ASC, f.id ASC"
    );
    $stmt->execute([$id, $user_id]);
    $draft_files = $stmt->fetchAll();
} catch (PDOException $e) {
    logError($e->getMessage());
    $errors['general'] = 'Something went wrong. Please try again.';
}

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
            $chosen_count = 0;

            foreach ($file_list as $file) {
                if ((int) $file['error'] !== UPLOAD_ERR_NO_FILE) {
                    $chosen_count++;
                }
            }

            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    "SELECT status FROM tasks
                     WHERE id = ? AND assigned_to = ? AND status IN ('todo', 'in_progress')
                     FOR UPDATE"
                );
                $stmt->execute([$id, $user_id]);
                $locked_task = $stmt->fetch();

                if (!$locked_task) {
                    $pdo->rollBack();
                    $errors['general'] = 'This task is not open for submission.';
                } else {
                    $stmt = $pdo->prepare(
                        "SELECT id FROM submissions
                         WHERE task_id = ? AND user_id = ? AND status = 'draft'
                         ORDER BY id DESC LIMIT 1 FOR UPDATE"
                    );
                    $stmt->execute([$id, $user_id]);
                    $draft = $stmt->fetch();
                    $submission_id = $draft ? (int) $draft['id'] : 0;
                    $existing_file_count = 0;

                    if ($submission_id > 0) {
                        $stmt = $pdo->prepare('SELECT COUNT(*) FROM submission_files WHERE submission_id = ?');
                        $stmt->execute([$submission_id]);
                        $existing_file_count = (int) $stmt->fetchColumn();
                    }

                    if ($existing_file_count + $chosen_count === 0) {
                        $pdo->rollBack();
                        $errors['files'] = 'Attach at least one file before submitting.';
                    } elseif ($existing_file_count + $chosen_count > SUBMISSION_MAX_FILES) {
                        $pdo->rollBack();
                        $errors['files'] = 'You can submit at most 3 files.';
                    } else {
                        if ($submission_id === 0) {
                            $stmt = $pdo->prepare(
                                "INSERT INTO submissions (task_id, user_id, note, status)
                                 VALUES (?, ?, NULL, 'draft')"
                            );
                            $stmt->execute([$id, $user_id]);
                            $submission_id = (int) $pdo->lastInsertId();
                        }

                        if ($chosen_count > 0) {
                            $result = saveSubmissionFiles($pdo, $submission_id, $file_list);
                            $saved_paths = $result['saved_paths'];
                            $errors = $result['errors'];
                        }

                        if (empty($errors)) {
                            $stmt = $pdo->prepare(
                                "UPDATE submissions
                                 SET note = ?, status = 'submitted', submitted_at = CURRENT_TIMESTAMP
                                 WHERE id = ? AND user_id = ? AND status = 'draft'"
                            );
                            $stmt->execute([$note === '' ? null : $note, $submission_id, $user_id]);

                            if ($stmt->rowCount() !== 1) {
                                $pdo->rollBack();
                                $errors['general'] = 'This draft is no longer available. Refresh and try again.';
                            } else {
                                $stmt = $pdo->prepare(
                                    "UPDATE tasks
                                     SET status = 'in_review', reviewed_by = NULL, reviewed_at = NULL
                                     WHERE id = ? AND status = ? AND assigned_to = ?"
                                );
                                $stmt->execute([$id, $locked_task['status'], $user_id]);

                                if ($stmt->rowCount() !== 1) {
                                    $pdo->rollBack();
                                    $errors['general'] = 'This task is not open for submission.';
                                } else {
                                    $pdo->commit();
                                    header('Location: ' . BASE_URL . '/pages/tasks/view.php?id=' . $id . '&msg=submitted');
                                    exit;
                                }
                            }
                        } else {
                            $pdo->rollBack();
                        }
                    }
                }

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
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

<div class="page-head">
    <div>
        <h1>Submit for review</h1>
        <p><?php echo e($task['title']); ?></p>
    </div>
</div>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if (!$can_submit): ?>
    <div class="alert-info">This task is not open for submission.</div>
<?php else: ?>
    <section class="panel">
        <div class="panel-head"><h2>Submission details</h2></div>
        <div class="panel-body">
    <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/submit.php?id=<?php echo (int) $task['id']; ?>" enctype="multipart/form-data">
        <?php echo csrfField(); ?>

        <div class="field<?php echo isset($errors['files']) ? ' has-error' : ''; ?>">
            <label for="files">Add files (optional)</label>
            <input type="file" id="files" name="files[]" multiple accept=".pdf,.png,.jpg,.jpeg,.docx,.xlsx,.pptx,.txt">
            <span>Attach 1 to 3 files total, up to 5 MB each. Existing draft files count toward the limit. PDF, PNG, JPG, DOCX, XLSX, PPTX, or TXT.</span>
            <?php if (isset($errors['files'])): ?><span class="error"><?php echo e($errors['files']); ?></span><?php endif; ?>
        </div>

        <?php if (!empty($draft_files)): ?>
            <div class="field">
                <span>Draft attachments (<?php echo count($draft_files); ?> of 3)</span>
                <ul class="task-submission-files">
                    <?php foreach ($draft_files as $draft_file): ?>
                        <li>
                            <a href="<?php echo BASE_URL; ?>/pages/tasks/download.php?id=<?php echo (int) $draft_file['id']; ?>"><?php echo e($draft_file['original_name']); ?></a>
                            <form class="task-attachment-remove-form" method="post" action="<?php echo BASE_URL; ?>/pages/tasks/attachment_delete.php">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="id" value="<?php echo (int) $draft_file['id']; ?>">
                                <input type="hidden" name="return" value="modal">
                                <button type="submit" class="task-attachment-remove" aria-label="Remove <?php echo e($draft_file['original_name']); ?>" title="Remove attachment">&times;</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="field<?php echo isset($errors['note']) ? ' has-error' : ''; ?>">
            <label for="note">Note (optional)</label>
            <textarea id="note" name="note" maxlength="500"><?php echo e($note); ?></textarea>
            <?php if (isset($errors['note'])): ?><span class="error"><?php echo e($errors['note']); ?></span><?php endif; ?>
        </div>

        <div class="page-actions">
            <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>">Cancel</a>
            <button type="submit" class="btn btn-primary">Submit for review</button>
        </div>
    </form>
        </div>
    </section>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
