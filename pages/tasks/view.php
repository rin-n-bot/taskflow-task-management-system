<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$is_modal_request = sanitize($_GET['modal'] ?? '') === '1';

$post_csrf_valid = $_SERVER['REQUEST_METHOD'] !== 'POST' || verifyCsrf();
$post_too_large = $_SERVER['REQUEST_METHOD'] === 'POST'
    && empty($_POST)
    && empty($_FILES)
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
$user_id = (int) $_SESSION['user_id'];
$is_admin = ($_SESSION['role'] ?? '') === 'admin';
$raw_id = $_GET['id'] ?? null;
$id = filter_var($raw_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($id === false) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

try {
    $sql = 'SELECT t.id, t.title, t.description, t.priority, t.status, t.due_date,
                   (t.due_date < CURDATE() AND t.status <> \'done\') AS is_overdue,
                   t.created_at, t.assigned_to, t.project_id,
                   p.title AS project_title, p.color AS project_color, u.name AS assignee_name,
                   u.avatar AS assignee_avatar,
                   creator.name AS creator_name, creator.avatar AS creator_avatar
            FROM tasks t
            JOIN projects p ON p.id = t.project_id
            JOIN users u ON u.id = t.assigned_to
            LEFT JOIN users creator ON creator.id = t.created_by
            WHERE t.id = ?';
    $params = [(int) $id];

    // Restrict task visibility in SQL before checking the project's membership.
    if (($_SESSION['role'] ?? '') === 'manager') {
        $sql .= " AND t.project_id IN (SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager')";
        $params[] = $user_id;
    } elseif (!$is_admin) {
        $sql .= ' AND t.assigned_to = ?';
        $params[] = $user_id;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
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
    [],
    '/pages/tasks/index.php?msg=notfound'
);

// A member must be assigned to this task, even if they belong to its project.
if ($access === 'member' && (int) $task['assigned_to'] !== $user_id) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

// Route direct task-detail requests through the task list's primary side drawer.
if (!$is_modal_request && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $redirect_params = ['open_task' => (int) $task['id']];
    $task_message = sanitize($_GET['msg'] ?? '');

    if ($task_message !== '') {
        $redirect_params['task_msg'] = $task_message;
    }

    header('Location: ' . BASE_URL . '/pages/tasks/index.php?' . http_build_query($redirect_params));
    exit;
}

$project_tasks = [];
$project_task_error = '';

try {
    $project_task_sql = 'SELECT id, title, status, priority, due_date
                         FROM tasks
                         WHERE project_id = ?';
    $project_task_params = [(int) $task['project_id']];

    if ($access === 'member') {
        $project_task_sql .= ' AND assigned_to = ?';
        $project_task_params[] = $user_id;
    }

    $project_task_sql .= ' ORDER BY due_date ASC, created_at DESC';
    $project_task_stmt = $pdo->prepare($project_task_sql);
    $project_task_stmt->execute($project_task_params);
    $project_tasks = $project_task_stmt->fetchAll();
} catch (PDOException $e) {
    logError($e->getMessage());
    $project_task_error = 'Something went wrong. Please try again.';
}

$can_start = $access === 'member' && (int) $task['assigned_to'] === $user_id;
$can_submit = $access === 'member'
    && (int) $task['assigned_to'] === $user_id
    && in_array($task['status'], ['todo', 'in_progress'], true);
$can_unsubmit = $access === 'member'
    && (int) $task['assigned_to'] === $user_id
    && $task['status'] === 'in_review';
$can_review = $access === 'admin' || $access === 'manager';
$can_comment = $access === 'admin'
    || $access === 'manager'
    || ($access === 'member' && (int) $task['assigned_to'] === $user_id);
$errors = [];
$comment_body = '';

// Return-form errors and text survive the redirect back from the review handler.
$review_errors = [];
$review_reason = '';
$review_action = '';

if (isset($_SESSION['review_errors']['task_id'])
    && (int) $_SESSION['review_errors']['task_id'] === (int) $task['id']) {
    $review_errors['reason'] = $_SESSION['review_errors']['reason'] ?? '';
    $review_action = $_SESSION['review_errors']['action'] ?? '';
    $review_reason = $_SESSION['review_reason'] ?? '';
    unset($_SESSION['review_errors'], $_SESSION['review_reason']);
}

$submissions = [];
$submission_error = '';
$attachment_count = 0;
$draft_attachment_count = 0;
$attachment_type_classes = [
    'pdf' => 'pdf',
    'png' => 'image',
    'jpg' => 'image',
    'jpeg' => 'image',
    'docx' => 'document',
    'xlsx' => 'spreadsheet',
    'pptx' => 'presentation',
    'txt' => 'text',
];

try {
    $stmt = $pdo->prepare(
        'SELECT s.id, s.status AS submission_status, s.user_id AS submitter_id,
                (s.status = \'submitted\' AND s.id = (
                    SELECT MAX(latest.id) FROM submissions latest
                    WHERE latest.task_id = s.task_id AND latest.status = \'submitted\'
                )) AS is_latest_submitted,
                (s.status = \'draft\' AND s.id = (
                    SELECT MAX(latest_draft.id) FROM submissions latest_draft
                    WHERE latest_draft.task_id = s.task_id
                      AND latest_draft.user_id = s.user_id
                      AND latest_draft.status = \'draft\'
                )) AS is_latest_draft,
                s.submitted_at, f.id AS file_id, f.original_name, f.file_size
         FROM submissions s
         LEFT JOIN submission_files f ON f.submission_id = s.id
         WHERE s.task_id = ?
           AND (s.status = \'submitted\' OR (s.status = \'draft\' AND s.user_id = ?))
         ORDER BY s.submitted_at DESC, f.id ASC'
    );
    $stmt->execute([(int) $task['id'], $user_id]);

    foreach ($stmt->fetchAll() as $row) {
        $submission_id = (int) $row['id'];

        if (!isset($submissions[$submission_id])) {
            $submissions[$submission_id] = [
                'status' => $row['submission_status'],
                'user_id' => (int) $row['submitter_id'],
                'submitted_at' => $row['submitted_at'],
                'files' => [],
            ];
        }

        if ($row['file_id'] !== null) {
            $file_extension = strtolower(pathinfo($row['original_name'], PATHINFO_EXTENSION));
            $submissions[$submission_id]['files'][] = [
                'id' => (int) $row['file_id'],
                'original_name' => $row['original_name'],
                'file_type' => strtoupper($file_extension) ?: 'FILE',
                'file_type_class' => $attachment_type_classes[$file_extension] ?? 'default',
                'file_size_label' => number_format((int) ceil((int) $row['file_size'] / 1024)) . ' KB',
                'can_delete' => $access === 'member'
                    && (int) $row['submitter_id'] === $user_id
                    && (($row['submission_status'] === 'draft' && $can_submit)
                        || ($row['submission_status'] === 'submitted'
                            && $row['is_latest_submitted']
                            && $task['status'] === 'in_review')),
            ];
            $attachment_count++;

            if ($row['submission_status'] === 'draft' && $row['is_latest_draft']) {
                $draft_attachment_count++;
            }
        }
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $submission_error = 'Something went wrong. Please try again.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($post_too_large) {
        $errors['general'] = 'The upload is too large. Choose files that are 5 MB or smaller.';
    } elseif (!$post_csrf_valid) {
        $errors['general'] = 'Your session expired. Please refresh and try again.';
    } else {
        $action = sanitize($_POST['action'] ?? '');

        if ($action === 'start' && $can_start) {
            try {
                // Only a todo task can be started; rowCount blocks repeat requests.
                $sql = "UPDATE tasks SET status = 'in_progress' WHERE id = ? AND status = 'todo'";
                $params = [(int) $id];

                $sql .= ' AND assigned_to = ?';
                $params[] = $user_id;

                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);

                if ($stmt->rowCount() === 0) {
                    $errors['general'] = 'This task cannot be started.';
                } else {
                    header('Location: ' . BASE_URL . '/pages/tasks/view.php?id=' . (int) $id . ($is_modal_request ? '&modal=1' : '') . '&msg=started');
                    exit;
                }
            } catch (PDOException $e) {
                logError($e->getMessage());
                $errors['general'] = 'Something went wrong. Please try again.';
            }
        } elseif ($action === 'upload_attachments' && $can_submit) {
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

            $chosen_count = 0;
            foreach ($file_list as $file) {
                if ((int) $file['error'] !== UPLOAD_ERR_NO_FILE) {
                    $chosen_count++;
                }
            }

            if ($chosen_count === 0) {
                $errors['general'] = 'Choose at least one file to upload.';
            } else {
                $saved_paths = [];

                try {
                    $pdo->beginTransaction();

                    // Lock the task so an upload cannot race with submission or review.
                    $stmt = $pdo->prepare(
                        "SELECT id FROM tasks
                         WHERE id = ? AND assigned_to = ? AND status IN ('todo', 'in_progress')
                         FOR UPDATE"
                    );
                    $stmt->execute([(int) $task['id'], $user_id]);

                    if (!$stmt->fetch()) {
                        $pdo->rollBack();
                        $errors['general'] = 'This task is no longer open for attachments.';
                    } else {
                        $stmt = $pdo->prepare(
                            "SELECT id FROM submissions
                             WHERE task_id = ? AND user_id = ? AND status = 'draft'
                             ORDER BY id DESC LIMIT 1 FOR UPDATE"
                        );
                        $stmt->execute([(int) $task['id'], $user_id]);
                        $draft = $stmt->fetch();

                        if ($draft) {
                            $submission_id = (int) $draft['id'];
                        } else {
                            $stmt = $pdo->prepare(
                                "INSERT INTO submissions (task_id, user_id, note, status)
                                 VALUES (?, ?, NULL, 'draft')"
                            );
                            $stmt->execute([(int) $task['id'], $user_id]);
                            $submission_id = (int) $pdo->lastInsertId();
                        }

                        $stmt = $pdo->prepare('SELECT COUNT(*) FROM submission_files WHERE submission_id = ?');
                        $stmt->execute([$submission_id]);
                        $existing_file_count = (int) $stmt->fetchColumn();

                        if ($existing_file_count + $chosen_count > SUBMISSION_MAX_FILES) {
                            $pdo->rollBack();
                            $errors['general'] = 'You can attach at most 3 files before submitting.';
                        } else {
                            $result = saveSubmissionFiles($pdo, $submission_id, $file_list);
                            $saved_paths = $result['saved_paths'];

                            if (!empty($result['errors'])) {
                                $pdo->rollBack();
                                $errors['general'] = $result['errors']['files'];
                            } else {
                                $pdo->commit();
                                header('Location: ' . BASE_URL . '/pages/tasks/view.php?id=' . (int) $id . ($is_modal_request ? '&modal=1' : '') . '&msg=attachments_added');
                                exit;
                            }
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
        } elseif ($action === 'add_comment' && $can_comment) {
            $comment_body = sanitize($_POST['comment_body'] ?? '');

            if ($comment_body === '') {
                $errors['comment_body'] = 'Comment is required.';
            } elseif (mb_strlen($comment_body) > 1000) {
                $errors['comment_body'] = 'Comment must be 1000 characters or fewer.';
            } else {
                try {
                    $pdo->beginTransaction();
                    // An advisory lock also serializes the first comment, when no row exists yet.
                    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
                    $stmt->execute(['taskflow-comment-' . $user_id]);

                    if ((int) $stmt->fetchColumn() !== 1) {
                        $pdo->rollBack();
                        $errors['comment_body'] = 'Please wait 5 seconds before commenting again.';
                    } else {
                        $stmt = $pdo->prepare(
                            'SELECT id, body, created_at
                             FROM comments
                             WHERE user_id = ?
                             ORDER BY created_at DESC, id DESC
                             LIMIT 1'
                        );
                        $stmt->execute([$user_id]);
                        $last_comment = $stmt->fetch();
                        $too_recent = $last_comment
                            && strtotime($last_comment['created_at']) > time() - 5;

                        if ($too_recent) {
                            $errors['comment_body'] = 'Please wait 5 seconds before commenting again.';
                        } elseif ($last_comment && $last_comment['body'] === $comment_body) {
                            $errors['comment_body'] = 'Your latest comment is identical.';
                        } else {
                            $stmt = $pdo->prepare(
                                'INSERT INTO comments (task_id, user_id, body) VALUES (?, ?, ?)'
                            );
                            $stmt->execute([(int) $task['id'], $user_id, $comment_body]);
                            $pdo->commit();
                            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                            $stmt->execute(['taskflow-comment-' . $user_id]);
                            header('Location: ' . BASE_URL . '/pages/tasks/view.php?id=' . (int) $id . ($is_modal_request ? '&modal=1' : '') . '&msg=comment_added');
                            exit;
                        }

                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                        $stmt->execute(['taskflow-comment-' . $user_id]);
                    }
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $stmt->execute(['taskflow-comment-' . $user_id]);

                    logError($e->getMessage());
                    $errors['general'] = 'Something went wrong. Please try again.';
                }
            }
        } else {
            $errors['general'] = 'You cannot perform that action.';
        }
    }
}

$comments = [];

try {
    $stmt = $pdo->prepare(
        'SELECT c.id, c.user_id, c.body, c.created_at, u.name AS commenter_name,
                u.avatar AS commenter_avatar, u.role AS commenter_role
         FROM comments c
         JOIN users u ON u.id = c.user_id
         WHERE c.task_id = ?
         ORDER BY c.created_at ASC, c.id ASC'
    );
    $stmt->execute([(int) $task['id']]);
    $comments = $stmt->fetchAll();

    foreach ($comments as $index => $comment) {
        $comments[$index]['can_delete'] = $access === 'admin'
            || ($access === 'manager'
                && ((int) $comment['user_id'] === $user_id || $comment['commenter_role'] === 'member'))
            || ($access === 'member' && (int) $comment['user_id'] === $user_id);
        $comments[$index]['time_label'] = formatRelativeTime($comment['created_at']);
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $errors['comment_list'] = 'Something went wrong. Please try again.';
}

$statuses = taskStatuses();
$priorities = taskPriorities();
$comments_scrollable = count($comments) > 5;
$notices = ['started' => 'Task started.'];
$notices['comment_added'] = 'Comment added.';
$notices['attachments_added'] = 'Attachments added. Submit work when you are ready.';
$notices['attachment_deleted'] = 'Attachment removed.';
$notices['comment_deleted'] = 'Comment deleted.';
$notices['submitted'] = 'Work submitted for review.';
$notices['unsubmitted'] = 'Work moved back to in progress. You can update your submission.';
$notices['approved'] = 'Task approved.';
$notices['returned'] = 'Task returned to the member.';
$problems = [
    'db' => 'Something went wrong. Please try again.',
    'notfound' => 'Task not found.',
    'forbidden' => "You don't have access to that action.",
    'review_conflict' => 'This task is no longer waiting for review. Refresh the page and try again.',
    'unsubmit_conflict' => 'This task is no longer waiting for review. Refresh the page and try again.',
    'csrf' => 'Your session expired. Please refresh and try again.',
    'submit_files' => 'Attach at least one file before submitting.',
    'submit_limit' => 'Remove files so the submission has no more than 3 attachments.',
    'submit_conflict' => 'This task is no longer open for submission. Refresh and try again.',
    'submit_error' => 'Something went wrong. Please try again.',
];
$code = sanitize($_GET['msg'] ?? '');
$notice = $notices[$code] ?? '';
$problem = $problems[$code] ?? '';

// The trail keeps the project and the task in view, so the page title is never ambiguous.
$breadcrumb = [['label' => 'Task Flow', 'url' => '/pages/dashboard.php']];

if ($access === 'admin' || $access === 'manager') {
    $breadcrumb[] = ['label' => $access === 'manager' ? 'My teams' : 'Projects', 'url' => '/pages/projects/index.php'];
}

$breadcrumb[] = [
    'label' => $task['project_title'],
    'url' => '/pages/tasks/index.php?project_id=' . (int) $task['project_id'],
];
$breadcrumb[] = ['label' => 'Task', 'url' => null];

$page_title = 'Task details';
if ($is_modal_request):
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($task['title']); ?> | Task Flow</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo filemtime(BASE_PATH . '/assets/css/style.css'); ?>">
    <script src="<?php echo BASE_URL; ?>/assets/js/action-dialog.js?v=<?php echo filemtime(BASE_PATH . '/assets/js/action-dialog.js'); ?>" defer></script>
</head>
<body class="<?php echo (isset($_COOKIE['theme']) && $_COOKIE['theme'] === 'dark') ? 'theme-dark' : 'theme-light'; ?> task-view-modal-page">
    <main class="task-view-embedded"
        data-task-project="<?php echo e($task['project_title']); ?>"
        data-task-id="<?php echo (int) $task['id']; ?>"
        data-task-edit-url="<?php echo e(BASE_URL . '/pages/tasks/edit.php?id=' . (int) $task['id']); ?>"
        data-task-can-edit="<?php echo $access === 'manager' ? 'true' : 'false'; ?>"
        data-task-can-submit="<?php echo $can_submit ? 'true' : 'false'; ?>"
        data-task-has-draft-files="<?php echo $draft_attachment_count > 0 ? 'true' : 'false'; ?>"
        data-task-can-start="<?php echo $task['status'] === 'todo' && $can_start ? 'true' : 'false'; ?>"
        data-task-can-unsubmit="<?php echo $can_unsubmit ? 'true' : 'false'; ?>"
        data-task-can-approve="<?php echo $task['status'] === 'in_review' && $can_review ? 'true' : 'false'; ?>"
        data-task-review-role="<?php echo e($access); ?>">
<?php else: ?>
    <?php require_once BASE_PATH . '/includes/header.php'; ?>
<?php endif; ?>

<div class="page-head">
    <div>
        <h1><?php echo e($task['title']); ?></h1>
        <?php if (!$is_modal_request): ?>
            <p><a href="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo (int) $task['project_id']; ?>"><?php echo e($task['project_title']); ?></a></p>
        <?php endif; ?>
    </div>
    <div class="page-actions">
        <?php if ($access === 'manager' && !$is_modal_request): ?>
            <a class="btn task-detail-icon-button" href="<?php echo BASE_URL; ?>/pages/tasks/edit.php?id=<?php echo (int) $task['id']; ?>" aria-haspopup="dialog" aria-controls="edit-task-dialog" data-action-dialog="edit-task-dialog" data-dialog-src="<?php echo BASE_URL; ?>/pages/tasks/edit.php?id=<?php echo (int) $task['id']; ?>&amp;modal=1" aria-label="Edit task" title="Edit task">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m15 5 4 4M4 20l4.5-1 10.8-10.8a2.1 2.1 0 0 0-3-3L5.5 16 4 20Z"></path>
                </svg>
            </a>
        <?php endif; ?>
        <?php if ($task['status'] === 'todo' && $can_start): ?>
            <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?><?php echo $is_modal_request ? '&amp;modal=1' : ''; ?>"<?php echo $is_modal_request ? ' hidden data-modal-task-start' : ''; ?>>
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="start">
                <button type="submit" class="btn task-detail-icon-button" aria-label="Start working" title="Start working">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 5.5v13L18 12 8 5.5Z"></path></svg>
                </button>
            </form>
        <?php endif; ?>
        <?php if ($can_submit && !$is_modal_request): ?>
            <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/submit.php?id=<?php echo (int) $task['id']; ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="return" value="drawer">
                <button type="submit" class="btn btn-primary" <?php echo $draft_attachment_count === 0 ? 'disabled' : ''; ?>>Submit work</button>
            </form>
        <?php endif; ?>
        <?php if ($can_unsubmit): ?>
            <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/unsubmit.php"<?php echo $is_modal_request ? ' data-modal-member-unsubmit' : ''; ?>>
                <?php echo csrfField(); ?>
                <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
                <?php if ($is_modal_request): ?><input type="hidden" name="return" value="modal"><?php endif; ?>
                <?php if (!$is_modal_request): ?><button type="submit" class="btn">Unsubmit</button><?php endif; ?>
            </form>
        <?php endif; ?>
        <?php if ($task['status'] === 'in_review' && $can_review): ?>
            <?php if ($is_admin): ?>
                <?php if (!$is_modal_request): ?>
                    <button type="button" class="btn btn-primary" data-action-dialog="task-approve-override-dialog">Approve work</button>
                <?php endif; ?>
            <?php else: ?>
                <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/review.php"<?php echo $is_modal_request ? ' data-modal-manager-approve' : ''; ?>>
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
                    <input type="hidden" name="action" value="approve">
                    <?php if ($is_modal_request): ?><input type="hidden" name="return" value="modal"><?php endif; ?>
                    <?php if (!$is_modal_request): ?><button type="submit" class="btn btn-primary">Approve work</button><?php endif; ?>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php if ($can_submit && $is_modal_request): ?>
    <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/submit.php?id=<?php echo (int) $task['id']; ?>" hidden data-modal-member-submit>
        <?php echo csrfField(); ?>
        <input type="hidden" name="return" value="modal">
        <button type="submit">Submit work</button>
    </form>
<?php endif; ?>

<?php if ($is_admin && $task['status'] === 'in_review'): ?>
    <dialog class="task-action-dialog task-override-dialog" id="task-approve-override-dialog" aria-labelledby="task-approve-override-title"<?php echo $review_action === 'approve' ? ' data-open-on-load' : ''; ?>>
        <div>
            <header>
                <h2 id="task-approve-override-title">Approve work as Admin?</h2>
            </header>
            <p>This approval will be recorded in the Admin override log.</p>
            <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/review.php">
                <?php echo csrfField(); ?>
                <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
                <input type="hidden" name="action" value="approve">
                <?php if ($is_modal_request): ?><input type="hidden" name="return" value="modal"><?php endif; ?>
                <div class="page-actions">
                    <button type="button" class="btn" data-dialog-close>Cancel</button>
                    <button type="submit" class="btn btn-primary">Approve work</button>
                </div>
            </form>
        </div>
    </dialog>
<?php endif; ?>

<?php if ((int) $task['is_overdue'] === 1): ?>
    <div class="task-overdue-notice">This task is overdue. Due <?php echo e(date('M j, Y', strtotime($task['due_date']))); ?>.</div>
<?php endif; ?>

<?php if ($notice !== ''): ?><div class="alert-success"><?php echo e($notice); ?></div><?php endif; ?>
<?php if ($problem !== ''): ?><div class="alert-error"><?php echo e($problem); ?></div><?php endif; ?>
<?php if (isset($errors['general'])): ?><div class="alert-error"><?php echo e($errors['general']); ?></div><?php endif; ?>
<?php if ($submission_error !== ''): ?><div class="alert-error"><?php echo e($submission_error); ?></div><?php endif; ?>

<div class="detail-grid task-detail-layout">
    <div class="detail-col">
        <section class="panel task-context-panel">
            <div class="panel-head">
                <h2>Tasks in <?php echo e($task['project_title']); ?></h2>
                <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo (int) $task['project_id']; ?>">View all</a>
            </div>
            <div class="task-context-list">
                <?php if ($project_task_error !== ''): ?>
                    <p class="alert-error"><?php echo e($project_task_error); ?></p>
                <?php elseif (empty($project_tasks)): ?>
                    <p class="empty"><?php echo emptyStateIconMarkup(); ?>No tasks found.</p>
                <?php else: ?>
                    <?php foreach ($project_tasks as $project_task): ?>
                        <a class="task-context-row<?php echo (int) $project_task['id'] === (int) $task['id'] ? ' is-selected' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $project_task['id']; ?><?php echo $is_modal_request ? '&amp;modal=1' : ''; ?>"<?php echo (int) $project_task['id'] === (int) $task['id'] ? ' aria-current="page"' : ''; ?>>
                            <span class="task-context-title"><?php echo e($project_task['title']); ?></span>
                            <span class="badge-<?php echo e(str_replace('_', '-', $project_task['status'])); ?>"><?php echo e($statuses[$project_task['status']]); ?></span>
                            <span class="muted-text"><?php echo e(date('M j', strtotime($project_task['due_date']))); ?></span>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>

        <section class="panel task-overview">
            <div class="panel-head">
                <h2>Description</h2>
            </div>
            <div class="panel-body">
                <p<?php echo $task['description'] === '' ? ' class="muted-text"' : ''; ?>><?php echo $task['description'] !== '' ? e($task['description']) : 'No description.'; ?></p>
            </div>
        </section>

        <?php if ($task['status'] === 'in_review' && $can_review): ?>
            <section class="panel task-return-panel">
                <div class="panel-head">
                    <h2>Return work</h2>
                </div>
                <div class="panel-body">
                    <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/review.php">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
                        <input type="hidden" name="action" value="return">
                        <?php if ($is_modal_request): ?><input type="hidden" name="return" value="modal"><?php endif; ?>
                        <div class="field<?php echo isset($review_errors['reason']) ? ' has-error' : ''; ?>">
                            <textarea id="reason" name="reason" maxlength="500" required aria-label="Reason for returning the work" placeholder="Reason for returning the work..."><?php echo e($review_reason); ?></textarea>
                            <?php if (isset($review_errors['reason'])): ?><span class="error"><?php echo e($review_errors['reason']); ?></span><?php endif; ?>
                        </div>
                        <?php if ($is_admin): ?>
                            <button type="button" class="btn" data-action-dialog="task-return-override-dialog"<?php echo $is_modal_request ? ' data-parent-admin-override="return" data-task-id="' . (int) $task['id'] . '"' : ''; ?>>Return to member</button>
                        <?php else: ?>
                            <button type="submit" class="btn">Return to member</button>
                        <?php endif; ?>
                    </form>
                </div>
            </section>
        <?php endif; ?>

    </div>

    <aside class="detail-col">
        <section class="panel task-properties-panel">
            <?php if (!$is_modal_request): ?>
                <div class="panel-head"><h2>Details</h2></div>
            <?php endif; ?>
            <div class="panel-body">
                <dl class="detail-list">
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3.5a8.5 8.5 0 1 0 0 17 8.5 8.5 0 0 0 0-17ZM8.5 12l2.2 2.2 4.8-4.8"/></svg>Status</dt>
                    <dd class="task-detail-status"><span class="task-status-mark task-status-mark-<?php echo e(str_replace('_', '-', $task['status'])); ?>" aria-hidden="true"></span><?php echo e($statuses[$task['status']]); ?></dd>
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 21V4m0 1h12l-2 3 2 3H5"/></svg>Priority</dt>
                    <dd class="task-detail-priority"><span class="task-priority-mark task-priority-mark-<?php echo e($task['priority']); ?>" aria-hidden="true"><i></i><i></i><i></i></span><?php echo e($priorities[$task['priority']]); ?></dd>
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3.5 7h6l2 2h9v9.5h-17z"/></svg>Project</dt>
                    <dd>
                        <a href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo (int) $task['project_id']; ?>"<?php echo $is_modal_request ? ' target="_top"' : ''; ?>><span class="dashboard-project-progress-icon project-card-icon <?php echo e(getProjectColorClass($task['project_color'])); ?>" aria-hidden="true"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3.5 7h6l2 2h9v9.5h-17z"/></svg></span><?php echo e($task['project_title']); ?></a>
                    </dd>
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 12.2a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4.5 20.5c0-3.9 3.4-6.4 7.5-6.4s7.5 2.5 7.5 6.4"/></svg>Assignee</dt>
                    <dd>
                        <span class="row">
                            <?php echo userAvatarMarkup($task['assignee_name'], $task['assignee_avatar']); ?>
                            <span><?php echo e($task['assignee_name']); ?></span>
                        </span>
                    </dd>
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16v15H4zM8 3v6M16 3v6M4 11h16"/></svg>Due date</dt>
                    <dd><?php echo e(date('M j, Y', strtotime($task['due_date']))); ?></dd>
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 12.2a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4.5 20.5c0-3.9 3.4-6.4 7.5-6.4s7.5 2.5 7.5 6.4M19 8v6M16 11h6"/></svg>Created by</dt>
                    <dd>
                        <?php if ($task['creator_name'] === null): ?>
                            &mdash;
                        <?php else: ?>
                            <span class="row">
                                <?php echo userAvatarMarkup($task['creator_name'], $task['creator_avatar']); ?>
                                <span><?php echo e($task['creator_name']); ?></span>
                            </span>
                        <?php endif; ?>
                    </dd>
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16v15H4zM8 3v6M16 3v6M4 11h16"/></svg>Created</dt>
                    <dd><?php echo e(date('M j, Y', strtotime($task['created_at']))); ?></dd>
                </dl>
            </div>
        </section>

        <section class="panel task-submissions-panel">
            <div class="panel-head">
                <h2>Attachments <span class="task-section-count"><?php echo $attachment_count; ?></span></h2>
            </div>
            <div class="panel-body">
                <?php if ($can_submit): ?>
                    <form class="task-attachment-upload-form" method="post" action="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?><?php echo $is_modal_request ? '&amp;modal=1' : ''; ?>" enctype="multipart/form-data">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="upload_attachments">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.4 11.1-8.5 8.5a5.2 5.2 0 0 1-7.4-7.4l9.2-9.1a3.5 3.5 0 0 1 5 5l-9.2 9.2a1.8 1.8 0 0 1-2.5-2.5l8.5-8.5"/></svg>
                        <span>Drop files or click to attach</span>
                        <input class="task-attachment-file-input" type="file" id="task-attachment-files" name="files[]" multiple accept=".pdf,.png,.jpg,.jpeg,.docx,.xlsx,.pptx,.txt" aria-label="Drop files or click to attach">
                    </form>
                <?php endif; ?>
                <?php if (empty($submissions) && ($access === 'admin' || $access === 'manager')): ?>
                    <p class="empty"><?php echo emptyStateIconMarkup(); ?>No attachments yet.</p>
                <?php endif; ?>
                <?php if (!empty($submissions)): ?>
                    <ul class="task-submission-files">
                    <?php foreach ($submissions as $submission): ?>
                        <?php foreach ($submission['files'] as $file): ?>
                            <li class="task-attachment-entry">
                                <?php if ($submission['status'] === 'draft'): ?>
                                    <p class="task-submission-draft-label">Draft attachments</p>
                                <?php else: ?>
                                    <p class="muted-text task-submission-time"><?php echo e(date('M j, Y g:i a', strtotime($submission['submitted_at']))); ?></p>
                                <?php endif; ?>
                                <div class="task-attachment-card">
                                        <?php if ($file['can_delete']): ?>
                                            <form class="task-attachment-remove-form" method="post" action="<?php echo BASE_URL; ?>/pages/tasks/attachment_delete.php">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="id" value="<?php echo (int) $file['id']; ?>">
                                                <input type="hidden" name="return" value="modal">
                                                <button type="submit" class="task-attachment-remove" aria-label="Remove <?php echo e($file['original_name']); ?>" title="Remove attachment">&times;</button>
                                            </form>
                                        <?php endif; ?>
                                        <div class="task-attachment-preview" aria-hidden="true">
                                            <span class="task-attachment-sheet">
                                                <span class="task-attachment-line task-attachment-line-long"></span>
                                                <span class="task-attachment-line"></span>
                                                <span class="task-attachment-line task-attachment-line-short"></span>
                                                <span class="task-attachment-line"></span>
                                                <span class="task-attachment-line task-attachment-line-short"></span>
                                            </span>
                                            <span class="task-attachment-type task-attachment-type-<?php echo e($file['file_type_class']); ?>"><?php echo e($file['file_type']); ?></span>
                                        </div>
                                        <div class="task-attachment-copy">
                                            <a class="task-attachment-name" href="<?php echo BASE_URL; ?>/pages/tasks/download.php?id=<?php echo (int) $file['id']; ?>"<?php echo $is_modal_request ? ' target="_top"' : ''; ?>><?php echo e($file['original_name']); ?></a>
                                            <span class="task-attachment-details"><?php echo e($file['file_type']); ?> &middot; <?php echo e($file['file_size_label']); ?></span>
                                        </div>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </section>

        <section class="panel task-comments-panel">
            <div class="panel-head"><h2>Comments <span class="task-section-count"><?php echo count($comments); ?></span></h2></div>
            <div class="panel-body">
                <?php if (isset($errors['comment_list'])): ?>
                    <div class="alert-error"><?php echo e($errors['comment_list']); ?></div>
                <?php elseif (empty($comments)): ?>
                    <p class="empty"><?php echo emptyStateIconMarkup(); ?>No comments yet.</p>
                <?php else: ?>
                    <div class="task-comment-list<?php echo $comments_scrollable ? ' is-scrollable' : ''; ?>">
                        <?php foreach ($comments as $comment): ?>
                            <article>
                                <div class="row">
                                    <?php echo userAvatarMarkup($comment['commenter_name'], $comment['commenter_avatar']); ?>
                                    <h3><?php echo e($comment['commenter_name']); ?></h3>
                                    <span class="muted-text"><?php echo e($comment['time_label']); ?></span>
                                    <?php if ($comment['can_delete']): ?>
                                        <form class="comment-delete-form" method="post" action="<?php echo BASE_URL; ?>/pages/tasks/comment_delete.php" onsubmit="return confirm('Delete this comment?');">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="id" value="<?php echo (int) $comment['id']; ?>">
                                            <?php if ($is_modal_request): ?><input type="hidden" name="return" value="modal"><?php endif; ?>
                                            <button type="submit" class="comment-delete-button" aria-label="Delete comment by <?php echo e($comment['commenter_name']); ?>" title="Delete comment">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M4 7h16M10 11v6m4-6v6M6 7l1 13h10l1-13M9 7V4h6v3"></path>
                                                </svg>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                                <p><?php echo nl2br(e($comment['body'])); ?></p>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if ($can_comment): ?>
                    <form class="task-comment-form" method="post" action="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?><?php echo $is_modal_request ? '&amp;modal=1' : ''; ?>">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="add_comment">
                        <div class="field<?php echo isset($errors['comment_body']) ? ' has-error' : ''; ?>">
                            <textarea id="comment_body" name="comment_body" maxlength="1000" aria-label="Add a comment" placeholder="Add a comment..."><?php echo e($comment_body); ?></textarea>
                            <?php if (isset($errors['comment_body'])): ?><span class="error"><?php echo e($errors['comment_body']); ?></span><?php endif; ?>
                        </div>
                        <button type="submit" class="btn btn-primary">Post comment</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>
    </aside>
</div>

<?php if ($is_admin && $task['status'] === 'in_review'): ?>
    <dialog class="task-action-dialog task-override-dialog" id="task-return-override-dialog" aria-labelledby="task-return-override-title"<?php echo $review_action === 'return' ? ' data-open-on-load' : ''; ?>>
        <div>
            <header>
                <h2 id="task-return-override-title">Return work as Admin?</h2>
            </header>
            <p>This action will be recorded in the Admin override log. The return note is shared with the member.</p>
            <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/review.php">
                <?php echo csrfField(); ?>
                <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
                <input type="hidden" name="action" value="return">
                <?php if ($is_modal_request): ?><input type="hidden" name="return" value="modal"><?php endif; ?>
                <input type="hidden" name="reason" value="<?php echo e($review_reason); ?>">
                <div class="page-actions">
                    <button type="button" class="btn" data-dialog-close>Cancel</button>
                    <button type="submit" class="btn btn-primary">Return to member</button>
                </div>
            </form>
        </div>
    </dialog>
<?php endif; ?>

<?php if ($is_modal_request): ?>
    </main>
</body>
</html>
<?php else: ?>
    <?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
<?php endif; ?>
