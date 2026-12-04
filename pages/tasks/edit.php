<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireRole('manager');

$user_id = (int) $_SESSION['user_id'];

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($id === false) {
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
    exit;
}

$is_modal_request = sanitize($_GET['modal'] ?? $_POST['modal'] ?? '') === '1';

$errors = [];
$projects = [];
$members = [];
$allowed_projects = [];

try {
    // Managers can only load tasks in projects they manage; hidden ids look missing.
    $sql = 'SELECT t.id, t.project_id, t.assigned_to, t.title, t.description,
                   t.priority, t.status, t.due_date
            FROM tasks t
            WHERE t.id = ?';
    $params = [(int) $id];

    $sql .= " AND EXISTS (
        SELECT 1 FROM project_members pm
        WHERE pm.project_id = t.project_id AND pm.user_id = ? AND pm.project_role = 'manager'
    )";
    $params[] = $user_id;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $task = $stmt->fetch();

    if (!$task) {
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
        exit;
    }

    requireProjectAccess((int) $task['project_id'], ['manager'], '/pages/tasks/index.php?msg=notfound');

    $stmt = $pdo->prepare(
        "SELECT p.id, p.title FROM projects p
         JOIN project_members pm ON pm.project_id = p.id
         WHERE pm.user_id = ? AND pm.project_role = 'manager' ORDER BY p.title"
    );
    $stmt->execute([$user_id]);
    $projects = $stmt->fetchAll();

    foreach ($projects as $project) {
        $allowed_projects[(int) $project['id']] = true;
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=db');
    exit;
}

$project_id = (int) $task['project_id'];
$assigned_to = (int) $task['assigned_to'];
$title = $task['title'];
$description = $task['description'] ?? '';
$priority = $task['priority'];
$status = $task['status'];
$due_date = $task['due_date'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyCsrf()) {
    $errors['general'] = 'Your session expired. Please refresh and try again.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw_project_id = filter_var($_POST['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $project_id = $raw_project_id === false ? 0 : (int) $raw_project_id;
    $raw_assigned_to = $_POST['assigned_to'] ?? null;
    $assigned_to = is_scalar($raw_assigned_to) ? (string) $raw_assigned_to : '';
    $title = sanitize($_POST['title'] ?? '');
    $description = sanitize($_POST['description'] ?? '');
    $priority = sanitize($_POST['priority'] ?? '');
    $due_date = sanitize($_POST['due_date'] ?? '');

    // Task status changes use the workflow actions, not the edit form.
    $status = $task['status'];

    $task_data = $_POST;
    $task_data['project_id'] = $project_id;
    $task_data['status'] = $status;

    if ($project_id > 0 && !isset($allowed_projects[$project_id])) {
        $errors['project_id'] = 'Choose a valid project.';
    } elseif ($project_id > 0) {
        requireProjectAccess($project_id, ['manager'], '/pages/tasks/index.php?msg=notfound');
    }

    try {
        $assignee_check = validateTaskAssignees($pdo, $project_id, [$assigned_to]);
        $errors = array_merge($errors, validateTask($task_data), $assignee_check['errors']);

        if (empty($errors)) {
            $assigned_to = $assignee_check['assignee_ids'][0];
            $previous_project_id = (int) $task['project_id'];

            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                'UPDATE tasks
                 SET project_id = ?, assigned_to = ?, title = ?, description = ?,
                     priority = ?, status = ?, due_date = ?
                 WHERE id = ?'
            );
            $stmt->execute([$project_id, $assigned_to, $title, $description, $priority, $status, $due_date, (int) $id]);

            if ($status !== 'done') {
                markProjectActive($pdo, $project_id);
            }

            if ($previous_project_id !== $project_id) {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM tasks WHERE project_id = ?');
                $stmt->execute([$previous_project_id]);

                if ((int) $stmt->fetchColumn() === 0) {
                    markProjectActive($pdo, $previous_project_id);
                }
            }

            $pdo->commit();

            header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=updated');
            exit;
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        logError($e->getMessage());
        $errors['general'] = 'Something went wrong. Please try again.';
    }
}

try {
    if ($project_id > 0 && isset($allowed_projects[$project_id])) {
        $stmt = $pdo->prepare(
            "SELECT u.id, u.name, p.title AS position_title
             FROM project_members pm
             JOIN users u ON u.id = pm.user_id
             LEFT JOIN positions p ON p.id = pm.position_id AND p.project_id = pm.project_id
             WHERE pm.project_id = ? AND pm.project_role = 'member'
             ORDER BY u.name"
        );
        $stmt->execute([$project_id]);
        $members = $stmt->fetchAll();
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $errors['general'] = 'Something went wrong. Please try again.';
}

$statuses = taskStatuses();
$priorities = taskPriorities();
$page_title = 'Edit task';
if ($is_modal_request):
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit task | Task Flow</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo filemtime(BASE_PATH . '/assets/css/style.css'); ?>">
</head>
<body class="<?php echo (isset($_COOKIE['theme']) && $_COOKIE['theme'] === 'dark') ? 'theme-dark' : 'theme-light'; ?> task-create-modal-page">
    <main class="task-create-embedded">
<?php else: ?>
    <?php require_once BASE_PATH . '/includes/header.php'; ?>
<?php endif; ?>

<?php if (!$is_modal_request): ?>
<div class="page-head">
    <div>
        <h1>Edit task</h1>
        <p>Update task details and its assigned member.</p>
    </div>
</div>
<?php endif; ?>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<section class="panel">
    <div class="panel-head"><h2>Task details</h2></div>
    <div class="panel-body">
<form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/edit.php?id=<?php echo (int) $id; ?><?php echo $is_modal_request ? '&amp;modal=1' : ''; ?>">
    <?php echo csrfField(); ?>
    <?php if ($is_modal_request): ?><input type="hidden" name="modal" value="1"><?php endif; ?>

    <div class="field<?php echo isset($errors['project_id']) ? ' has-error' : ''; ?>">
        <label for="project_id">Project</label>
        <select id="project_id" name="project_id">
            <option value="0">Select project</option>
            <?php foreach ($projects as $project): ?>
                <option value="<?php echo (int) $project['id']; ?>" <?php echo $project_id === (int) $project['id'] ? 'selected' : ''; ?>><?php echo e($project['title']); ?></option>
            <?php endforeach; ?>
        </select>
        <?php if (isset($errors['project_id'])): ?><span class="error"><?php echo e($errors['project_id']); ?></span><?php endif; ?>
    </div>

    <div class="field<?php echo isset($errors['assigned_to']) ? ' has-error' : ''; ?>">
        <label for="assigned_to">Assignee</label>
        <select id="assigned_to" name="assigned_to">
            <option value="0">Select member</option>
            <?php foreach ($members as $member): ?>
                <option value="<?php echo (int) $member['id']; ?>" <?php echo (string) $assigned_to === (string) $member['id'] ? 'selected' : ''; ?>><?php echo e($member['name']); ?> (<?php echo e($member['position_title'] ?? 'No position'); ?>)</option>
            <?php endforeach; ?>
        </select>
        <?php if (isset($errors['assigned_to'])): ?><span class="error"><?php echo e($errors['assigned_to']); ?></span><?php endif; ?>
    </div>

    <div class="field<?php echo isset($errors['title']) ? ' has-error' : ''; ?>">
        <label for="title">Title</label>
        <input type="text" id="title" name="title" maxlength="150" value="<?php echo e($title); ?>">
        <?php if (isset($errors['title'])): ?><span class="error"><?php echo e($errors['title']); ?></span><?php endif; ?>
    </div>

    <div class="field<?php echo isset($errors['description']) ? ' has-error' : ''; ?>">
        <label for="description">Description</label>
        <textarea id="description" name="description" maxlength="1000"><?php echo e($description); ?></textarea>
        <?php if (isset($errors['description'])): ?><span class="error"><?php echo e($errors['description']); ?></span><?php endif; ?>
    </div>

    <div class="field<?php echo isset($errors['priority']) ? ' has-error' : ''; ?>">
        <label for="priority">Priority</label>
        <select id="priority" name="priority">
            <?php foreach ($priorities as $value => $label): ?>
                <option value="<?php echo e($value); ?>" <?php echo $priority === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
            <?php endforeach; ?>
        </select>
        <?php if (isset($errors['priority'])): ?><span class="error"><?php echo e($errors['priority']); ?></span><?php endif; ?>
    </div>

    <p>Status: <span class="badge-<?php echo e(str_replace('_', '-', $status)); ?>"><?php echo e($statuses[$status]); ?></span></p>

    <div class="field<?php echo isset($errors['due_date']) ? ' has-error' : ''; ?>">
        <label for="due_date">Due date</label>
        <input type="date" id="due_date" name="due_date" value="<?php echo e($due_date); ?>">
        <?php if (isset($errors['due_date'])): ?><span class="error"><?php echo e($errors['due_date']); ?></span><?php endif; ?>
    </div>

    <div class="page-actions">
        <?php if (!$is_modal_request): ?>
            <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php">Cancel</a>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary">Save changes</button>
    </div>
</form>
    </div>
</section>

<?php if ($is_modal_request): ?>
    </main>
</body>
</html>
<?php else: ?>
    <?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
<?php endif; ?>
