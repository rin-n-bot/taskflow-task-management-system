<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$post_csrf_valid = $_SERVER['REQUEST_METHOD'] !== 'POST' || verifyCsrf();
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
                   t.created_at, t.assigned_to, t.project_id,
                   p.title AS project_title, u.name AS assignee_name
            FROM tasks t
            JOIN projects p ON p.id = t.project_id
            JOIN users u ON u.id = t.assigned_to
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

$can_start = $is_admin
    || ($access === 'member' && (int) $task['assigned_to'] === $user_id);
$can_submit = $access === 'member'
    && (int) $task['assigned_to'] === $user_id
    && in_array($task['status'], ['todo', 'in_progress'], true);
$can_review = $access === 'admin' || $access === 'manager';
$errors = [];

// Return-form errors and text survive the redirect back from the review handler.
$review_errors = [];
$review_reason = '';

if (isset($_SESSION['review_errors']['task_id'])
    && (int) $_SESSION['review_errors']['task_id'] === (int) $task['id']) {
    $review_errors['reason'] = $_SESSION['review_errors']['reason'] ?? '';
    $review_reason = $_SESSION['review_reason'] ?? '';
    unset($_SESSION['review_errors'], $_SESSION['review_reason']);
}

$submissions = [];
$submission_error = '';

try {
    $stmt = $pdo->prepare(
        'SELECT s.id, s.note, s.submitted_at, u.name AS submitter_name,
                f.id AS file_id, f.original_name
         FROM submissions s
         JOIN users u ON u.id = s.user_id
         LEFT JOIN submission_files f ON f.submission_id = s.id
         WHERE s.task_id = ?
         ORDER BY s.submitted_at DESC, f.id ASC'
    );
    $stmt->execute([(int) $task['id']]);

    foreach ($stmt->fetchAll() as $row) {
        $submission_id = (int) $row['id'];

        if (!isset($submissions[$submission_id])) {
            $submissions[$submission_id] = [
                'note' => $row['note'],
                'submitted_at' => $row['submitted_at'],
                'submitter_name' => $row['submitter_name'],
                'files' => [],
            ];
        }

        if ($row['file_id'] !== null) {
            $submissions[$submission_id]['files'][] = [
                'id' => (int) $row['file_id'],
                'original_name' => $row['original_name'],
            ];
        }
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $submission_error = 'Something went wrong. Please try again.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$post_csrf_valid) {
        $errors['general'] = 'Your session expired. Please refresh and try again.';
    } elseif (sanitize($_POST['action'] ?? '') !== 'start' || !$can_start) {
        $errors['general'] = 'You cannot start this task.';
    } else {
        try {
            // Only a todo task can be started; rowCount blocks repeat requests.
            $sql = "UPDATE tasks SET status = 'in_progress' WHERE id = ? AND status = 'todo'";
            $params = [(int) $id];

            if (!$is_admin) {
                $sql .= ' AND assigned_to = ?';
                $params[] = $user_id;
            }

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if ($stmt->rowCount() === 0) {
                $errors['general'] = 'This task cannot be started.';
            } else {
                header('Location: ' . BASE_URL . '/pages/tasks/view.php?id=' . (int) $id . '&msg=started');
                exit;
            }
        } catch (PDOException $e) {
            logError($e->getMessage());
            $errors['general'] = 'Something went wrong. Please try again.';
        }
    }
}

$statuses = taskStatuses();
$priorities = taskPriorities();
$notices = ['started' => 'Task started.'];
$notices['submitted'] = 'Work submitted for review.';
$notices['approved'] = 'Task approved.';
$notices['returned'] = 'Task returned to the member.';
$problems = [
    'db' => 'Something went wrong. Please try again.',
    'notfound' => 'Task not found.',
    'forbidden' => "You don't have access to that action.",
    'review_conflict' => 'This task is no longer waiting for review. Refresh the page and try again.',
];
$code = sanitize($_GET['msg'] ?? '');
$notice = $notices[$code] ?? '';
$problem = $problems[$code] ?? '';

$page_title = 'Task details';
require_once BASE_PATH . '/includes/header.php';
?>

<h1><?php echo e($task['title']); ?></h1>

<?php if ($notice !== ''): ?>
    <div class="alert-success"><?php echo e($notice); ?></div>
<?php endif; ?>

<?php if ($problem !== ''): ?>
    <div class="alert-error"><?php echo e($problem); ?></div>
<?php endif; ?>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if ($submission_error !== ''): ?>
    <div class="alert-error"><?php echo e($submission_error); ?></div>
<?php endif; ?>

<div class="row">
    <span class="badge-<?php echo e($task['priority']); ?>">
        <?php echo e($priorities[$task['priority']]); ?> priority
    </span>
    <span class="badge-<?php echo e(str_replace('_', '-', $task['status'])); ?>">
        <?php echo e($statuses[$task['status']]); ?>
    </span>
</div>

<p><?php echo $task['description'] !== '' ? e($task['description']) : 'No description.'; ?></p>

<table class="table">
    <tbody>
        <tr>
            <th>Project</th>
            <td><?php echo e($task['project_title']); ?></td>
        </tr>
        <tr>
            <th>Assignee</th>
            <td><?php echo e($task['assignee_name']); ?></td>
        </tr>
        <tr>
            <th>Due date</th>
            <td><?php echo e(date('M j, Y', strtotime($task['due_date']))); ?></td>
        </tr>
        <tr>
            <th>Created</th>
            <td><?php echo e(date('M j, Y', strtotime($task['created_at']))); ?></td>
        </tr>
    </tbody>
</table>

<?php if ($task['status'] === 'todo' && $can_start): ?>
    <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>" class="row">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="start">
        <button type="submit" class="btn btn-primary">Start</button>
    </form>
<?php endif; ?>

<?php if ($can_submit): ?>
    <p><a class="btn btn-primary" href="<?php echo BASE_URL; ?>/pages/tasks/submit.php?id=<?php echo (int) $task['id']; ?>">Submit work</a></p>
<?php endif; ?>

<?php if ($task['status'] === 'in_review' && $can_review): ?>
    <section>
        <h2>Review submission</h2>
        <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/review.php">
            <?php echo csrfField(); ?>
            <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
            <input type="hidden" name="action" value="approve">
            <button type="submit" class="btn btn-primary">Approve</button>
        </form>

        <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/review.php">
            <?php echo csrfField(); ?>
            <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
            <input type="hidden" name="action" value="return">
            <div class="field<?php echo isset($review_errors['reason']) ? ' has-error' : ''; ?>">
                <label for="reason">Reason for returning the work</label>
                <textarea id="reason" name="reason" maxlength="500"><?php echo e($review_reason); ?></textarea>
                <?php if (isset($review_errors['reason'])): ?><span class="error"><?php echo e($review_errors['reason']); ?></span><?php endif; ?>
            </div>
            <button type="submit" class="btn">Return to member</button>
        </form>
    </section>
<?php endif; ?>

<section>
    <h2>Submissions</h2>
    <?php if (empty($submissions) && $submission_error === ''): ?>
        <p class="empty">No submissions yet.</p>
    <?php else: ?>
        <?php foreach ($submissions as $submission): ?>
            <article>
                <h3>Submitted by <?php echo e($submission['submitter_name']); ?></h3>
                <p><?php echo e(date('M j, Y g:i a', strtotime($submission['submitted_at']))); ?></p>
                <?php if ($submission['note'] !== null && $submission['note'] !== ''): ?>
                    <p><?php echo e($submission['note']); ?></p>
                <?php endif; ?>
                <ul>
                    <?php foreach ($submission['files'] as $file): ?>
                        <li><a href="<?php echo BASE_URL; ?>/pages/tasks/download.php?id=<?php echo (int) $file['id']; ?>"><?php echo e($file['original_name']); ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
</section>

<p><a href="<?php echo BASE_URL; ?>/pages/tasks/index.php">Back to tasks</a></p>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
