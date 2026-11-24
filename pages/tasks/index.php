<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$role = $_SESSION['role'] ?? '';
$is_admin = $role === 'admin';
$is_manager = $role === 'manager';
$user_id = (int) $_SESSION['user_id'];

$statuses = taskStatuses();
$priorities = taskPriorities();

$status = sanitize($_GET['status'] ?? '');
$priority = sanitize($_GET['priority'] ?? '');
$project_filter = filter_var(
    $_GET['project_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$project_id = $project_filter === false ? 0 : (int) $project_filter;
$keyword = sanitize($_GET['keyword'] ?? '');

// The assignee filter is not offered to members.
$assignee_id = 0;

if ($is_admin || $is_manager) {
    $assignee_filter = filter_var(
        $_GET['assignee_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $assignee_id = $assignee_filter === false ? 0 : (int) $assignee_filter;
}

// Ignore filter values that are not in the allowed lists.
if (!isset($statuses[$status])) {
    $status = '';
}

if (!isset($priorities[$priority])) {
    $priority = '';
}

$tasks = [];
$projects = [];
$members = [];
$db_error = '';

try {
    $sql = 'SELECT t.id, t.title, t.description, t.priority, t.status, t.due_date,
                   t.created_at, t.assigned_to, t.project_id,
                   p.title AS project_title, u.name AS assignee_name
            FROM tasks t
            JOIN projects p ON t.project_id = p.id
            JOIN users u ON t.assigned_to = u.id';

    $where = [];
    $params = [];

    // Role scoping happens in SQL so a guessed id or filter cannot widen it.
    if ($is_manager) {
        $where[] = "t.project_id IN (SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager')";
        $params[] = $user_id;
    } elseif (!$is_admin) {
        $where[] = 't.assigned_to = ?';
        $params[] = $user_id;
    }

    if ($assignee_id > 0) {
        $where[] = 't.assigned_to = ?';
        $params[] = $assignee_id;
    }

    if ($status !== '') {
        $where[] = 't.status = ?';
        $params[] = $status;
    }

    if ($priority !== '') {
        $where[] = 't.priority = ?';
        $params[] = $priority;
    }

    if ($project_id > 0) {
        $where[] = 't.project_id = ?';
        $params[] = $project_id;
    }

    if ($keyword !== '') {
        $where[] = 't.title LIKE ?';
        $params[] = '%' . $keyword . '%';
    }

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $sql .= ' ORDER BY t.due_date ASC, t.created_at DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $tasks = $stmt->fetchAll();

    if ($is_admin) {
        $projects = $pdo->query('SELECT id, title FROM projects ORDER BY title')->fetchAll();
        $members = $pdo->query("SELECT id, name FROM users WHERE role = 'member' ORDER BY name")->fetchAll();
    } else {
        $project_role = $is_manager ? 'manager' : 'member';
        $stmt = $pdo->prepare(
            'SELECT p.id, p.title
             FROM projects p
             JOIN project_members pm ON pm.project_id = p.id
             WHERE pm.user_id = ? AND pm.project_role = ?
             ORDER BY p.title'
        );
        $stmt->execute([$user_id, $project_role]);
        $projects = $stmt->fetchAll();

        if ($is_manager) {
            $stmt = $pdo->prepare(
                "SELECT DISTINCT u.id, u.name
                 FROM users u
                 JOIN project_members pm ON pm.user_id = u.id
                 WHERE pm.project_role = 'member'
                   AND pm.project_id IN (SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager')
                 ORDER BY u.name"
            );
            $stmt->execute([$user_id]);
            $members = $stmt->fetchAll();
        }
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $db_error = 'Something went wrong. Please try again.';
}

$problems = [
    'notfound' => 'Task not found.',
    'db' => 'Something went wrong. Please try again.',
    'created' => 'Task created.',
    'updated' => 'Task updated.',
    'deleted' => 'Task deleted.',
    'csrf' => 'Your session expired. Please try again.',
];

$code = sanitize($_GET['msg'] ?? '');
$problem = $problems[$code] ?? '';
$success_messages = ['created', 'updated', 'deleted'];

$has_filters = $status !== '' || $priority !== ''
    || $project_id > 0 || $assignee_id > 0 || $keyword !== '';

$task_total = count($tasks);
$task_total_label = $task_total === 1 ? '1 task in view' : $task_total . ' tasks in view';

$page_title = 'Tasks';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1>Tasks</h1>
        <p><?php echo e($task_total_label); ?></p>
    </div>
</div>

<?php if ($problem !== ''): ?>
    <div class="<?php echo in_array($code, $success_messages, true) ? 'alert-success' : 'alert-error'; ?>"><?php echo e($problem); ?></div>
<?php endif; ?>

<?php if ($db_error !== ''): ?>
    <div class="alert-error"><?php echo e($db_error); ?></div>
<?php endif; ?>

<form method="get" action="<?php echo BASE_URL; ?>/pages/tasks/index.php" class="toolbar">
    <div class="field">
        <label for="status">Status</label>
        <select id="status" name="status">
            <option value="">All statuses</option>
            <?php foreach ($statuses as $value => $label): ?>
                <option value="<?php echo e($value); ?>" <?php echo $status === $value ? 'selected' : ''; ?>>
                    <?php echo e($label); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="field">
        <label for="priority">Priority</label>
        <select id="priority" name="priority">
            <option value="">All priorities</option>
            <?php foreach ($priorities as $value => $label): ?>
                <option value="<?php echo e($value); ?>" <?php echo $priority === $value ? 'selected' : ''; ?>>
                    <?php echo e($label); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="field">
        <label for="project_id">Project</label>
        <select id="project_id" name="project_id">
            <option value="0">All projects</option>
            <?php foreach ($projects as $project): ?>
                <option value="<?php echo (int) $project['id']; ?>" <?php echo $project_id === (int) $project['id'] ? 'selected' : ''; ?>>
                    <?php echo e($project['title']); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <?php if ($is_admin || $is_manager): ?>
        <div class="field">
            <label for="assignee_id">Assignee</label>
            <select id="assignee_id" name="assignee_id">
                <option value="0">All members</option>
                <?php foreach ($members as $member): ?>
                    <option value="<?php echo (int) $member['id']; ?>" <?php echo $assignee_id === (int) $member['id'] ? 'selected' : ''; ?>>
                        <?php echo e($member['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>

    <div class="field">
        <label for="keyword">Keyword</label>
        <input type="text" id="keyword" name="keyword" value="<?php echo e($keyword); ?>">
    </div>

    <button type="submit" class="btn btn-primary">Filter</button>
    <?php if ($has_filters): ?>
        <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php">Clear</a>
    <?php endif; ?>
</form>

<?php if ($db_error === '' && empty($tasks)): ?>
    <p class="empty">No tasks found.</p>
<?php elseif (!empty($tasks)): ?>
    <table class="table">
        <thead>
            <tr>
                <th>Title</th>
                <th>Project</th>
                <th>Assignee</th>
                <th>Priority</th>
                <th>Status</th>
                <th>Due date</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($tasks as $task): ?>
                <tr>
                    <td><?php echo e($task['title']); ?></td>
                    <td><?php echo e($task['project_title']); ?></td>
                    <td><?php echo e($task['assignee_name']); ?></td>
                    <td>
                        <span class="badge-<?php echo e($task['priority']); ?>">
                            <?php echo e($priorities[$task['priority']]); ?>
                        </span>
                    </td>
                    <td>
                        <span class="badge-<?php echo e(str_replace('_', '-', $task['status'])); ?>">
                            <?php echo e($statuses[$task['status']]); ?>
                        </span>
                    </td>
                    <td><?php echo e(date('M j, Y', strtotime($task['due_date']))); ?></td>
                    <td>
                        <button type="button" class="btn" aria-label="Open actions for <?php echo e($task['title']); ?>" aria-haspopup="dialog" aria-controls="task-actions-<?php echo (int) $task['id']; ?>" data-action-dialog="task-actions-<?php echo (int) $task['id']; ?>">&#8942;</button>
                        <dialog id="task-actions-<?php echo (int) $task['id']; ?>" aria-labelledby="task-actions-title-<?php echo (int) $task['id']; ?>">
                            <div>
                                <header>
                                    <h2 id="task-actions-title-<?php echo (int) $task['id']; ?>">Task actions</h2>
                                    <form method="dialog">
                                        <button type="submit" class="btn" aria-label="Close actions">&times;</button>
                                    </form>
                                </header>
                                <p><?php echo e($task['title']); ?></p>
                                <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>">View</a>
                                <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo (int) $task['project_id']; ?>">Team</a>
                                <?php if ($is_admin || $is_manager): ?>
                                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/edit.php?id=<?php echo (int) $task['id']; ?>">Edit</a>
                                    <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/delete.php" onsubmit="return confirm('Delete this task and its related submissions and comments?');">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
                                        <button type="submit" class="btn btn-danger">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </dialog>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
