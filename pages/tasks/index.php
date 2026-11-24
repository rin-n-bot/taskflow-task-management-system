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

// The review queue is the same list with the review filter on; it changes the page's job, not its URL.
$is_review_queue = $status === 'in_review' && ($is_admin || $is_manager);

$tasks = [];
$projects = [];
$members = [];
$project_info = null;
$project_members = [];
$db_error = '';

$errors = [];
$quick_title = '';
$quick_assignee = 0;
$quick_due = '';

// Quick add keeps creation inside the project the user is already looking at.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        $errors['general'] = 'Your session expired. Please refresh and try again.';
    } elseif (!$is_admin && !$is_manager) {
        // A rejected action still explains itself instead of bouncing to a "not found".
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=forbidden');
        exit;
    } elseif (sanitize($_POST['action'] ?? '') !== 'quick_add') {
        header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=forbidden');
        exit;
    } else {
        $quick_title = sanitize($_POST['title'] ?? '');
        $quick_due = sanitize($_POST['due_date'] ?? '');
        $posted_assignee = filter_var(
            $_POST['assigned_to'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        $quick_assignee = $posted_assignee === false ? 0 : (int) $posted_assignee;

        $quick_project_filter = filter_var(
            $_POST['project_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        $quick_project = $quick_project_filter === false ? 0 : (int) $quick_project_filter;

        // A task always belongs to a project the user may manage.
        if ($quick_project <= 0) {
            $errors['general'] = 'Choose a project first.';
        } else {
            requireProjectAccess(
                $quick_project,
                ['admin', 'manager'],
                '/pages/tasks/index.php?msg=notfound'
            );
        }

        $quick_data = [
            'project_id' => $quick_project > 0 ? $quick_project : null,
            'title' => $quick_title,
            'description' => '',
            'priority' => 'medium',
            'status' => 'todo',
            'due_date' => $quick_due,
        ];

        $assignee_check = validateTaskAssignees($pdo, $quick_project, [$quick_assignee]);
        $errors = array_merge($errors, validateTask($quick_data), $assignee_check['errors']);

        if (empty($errors)) {
            try {
                $stmt = $pdo->prepare(
                    'INSERT INTO tasks (project_id, assigned_to, created_by, title, description, priority, status, due_date)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([
                    $quick_project,
                    $quick_assignee,
                    $user_id,
                    $quick_title,
                    '',
                    'medium',
                    'todo',
                    $quick_due,
                ]);

                $query = ['msg' => 'quick_added'];

                if ($status !== '') {
                    $query['status'] = $status;
                }

                if ($priority !== '') {
                    $query['priority'] = $priority;
                }

                $query['project_id'] = (string) $quick_project;

                if ($assignee_id > 0) {
                    $query['assignee_id'] = (string) $assignee_id;
                }

                if ($keyword !== '') {
                    $query['keyword'] = $keyword;
                }

                header('Location: ' . BASE_URL . '/pages/tasks/index.php?' . http_build_query($query));
                exit;
            } catch (PDOException $e) {
                logError($e->getMessage());
                $errors['general'] = 'Something went wrong. Please try again.';
            }
        }
    }
}

try {
    $sql = 'SELECT t.id, t.title, t.description, t.priority, t.status, t.due_date,
                   t.created_at, t.assigned_to, t.project_id,
                   (t.due_date < CURDATE() AND t.status <> \'done\') AS is_overdue,
                   p.title AS project_title, u.name AS assignee_name,
                   creator.name AS creator_name,
                   (SELECT COUNT(*) FROM comments cm WHERE cm.task_id = t.id) AS comment_count,
                   (SELECT COUNT(*) FROM submission_files sf
                    JOIN submissions s ON s.id = sf.submission_id
                    WHERE s.task_id = t.id) AS file_count
            FROM tasks t
            JOIN projects p ON t.project_id = p.id
            JOIN users u ON t.assigned_to = u.id
            LEFT JOIN users creator ON creator.id = t.created_by';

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

    // Build the small metadata line once, so the HTML only prints it.
    foreach ($tasks as $index => $task) {
        $meta_parts = [];

        if ((int) $task['comment_count'] > 0) {
            $meta_parts[] = (int) $task['comment_count'] === 1 ? '1 comment' : (int) $task['comment_count'] . ' comments';
        }

        if ((int) $task['file_count'] > 0) {
            $meta_parts[] = (int) $task['file_count'] === 1 ? '1 file' : (int) $task['file_count'] . ' files';
        }

        $tasks[$index]['meta_label'] = implode(' · ', $meta_parts);
    }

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

    // A project filter gives the page its context: title, manager, and the members a task can go to.
    if ($project_id > 0) {
        requireProjectAccess($project_id, ['admin', 'manager', 'member'], '/pages/tasks/index.php?msg=notfound');

        $stmt = $pdo->prepare(
            'SELECT p.id, p.title,
                    (SELECT u.name
                     FROM project_members m
                     JOIN users u ON u.id = m.user_id
                     WHERE m.project_id = p.id AND m.project_role = \'manager\') AS manager_name,
                    (SELECT COUNT(*) FROM project_members m WHERE m.project_id = p.id) AS member_count
             FROM projects p
             WHERE p.id = ?'
        );
        $stmt->execute([$project_id]);
        $project_info = $stmt->fetch();

        if (!$project_info) {
            header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=notfound');
            exit;
        }

        $stmt = $pdo->prepare(
            "SELECT u.id, u.name
             FROM project_members pm
             JOIN users u ON u.id = pm.user_id
             WHERE pm.project_id = ? AND pm.project_role = 'member'
             ORDER BY u.name"
        );
        $stmt->execute([$project_id]);
        $project_members = $stmt->fetchAll();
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
    'forbidden' => "You don't have access to that action.",
    'review_conflict' => 'This task is no longer waiting for review.',
    'quick_added' => 'Task added to this project.',
    'approved' => 'Task approved.',
    'returned' => 'Task returned to the member.',
];

$code = sanitize($_GET['msg'] ?? '');
$problem = $problems[$code] ?? '';
$success_messages = ['created', 'updated', 'deleted', 'quick_added', 'approved', 'returned'];

$has_filters = $status !== '' || $priority !== ''
    || $project_id > 0 || $assignee_id > 0 || $keyword !== '';

$task_total = count($tasks);
$task_total_label = $task_total === 1 ? '1 task in view' : $task_total . ' tasks in view';

if ($is_review_queue) {
    $task_total_label = $task_total === 1 ? '1 task waiting for review' : $task_total . ' tasks waiting for review';
}

$can_quick_add = $project_id > 0 && ($is_admin || $is_manager) && !$is_review_queue;

// The breadcrumb carries where the user is, so the page title never has to.
$breadcrumb = [['label' => 'Task Flow', 'url' => '/pages/dashboard.php']];

if ($project_info !== null) {
    if ($is_admin || $is_manager) {
        $breadcrumb[] = ['label' => 'Projects', 'url' => '/pages/projects/index.php'];
    }

    $breadcrumb[] = ['label' => $project_info['title'], 'url' => null];
} elseif ($is_review_queue) {
    $breadcrumb[] = ['label' => 'Tasks', 'url' => '/pages/tasks/index.php'];
}

$breadcrumb[] = ['label' => $is_review_queue ? 'Review queue' : 'Tasks', 'url' => null];

$page_title = $is_review_queue ? 'Review queue' : 'Tasks';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1><?php echo e($page_title); ?></h1>
        <p><?php echo e($task_total_label); ?></p>
    </div>
</div>

<?php if ($problem !== ''): ?>
    <div class="<?php echo in_array($code, $success_messages, true) ? 'alert-success' : 'alert-error'; ?>"><?php echo e($problem); ?></div>
<?php endif; ?>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if ($db_error !== ''): ?>
    <div class="alert-error"><?php echo e($db_error); ?></div>
<?php endif; ?>

<?php if ($project_info !== null): ?>
    <section class="panel">
        <div class="panel-body">
            <div class="row">
                <span class="avatar avatar-lg" aria-hidden="true"><?php echo e(initials($project_info['title'])); ?></span>
                <div>
                    <h2><?php echo e($project_info['title']); ?></h2>
                    <p class="muted-text">
                        Manager <?php echo e($project_info['manager_name'] ?? '—'); ?>
                        &middot;
                        <?php echo e($project_info['member_count']); ?> on the team
                    </p>
                </div>
                <div class="page-actions">
                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo (int) $project_info['id']; ?>">Team</a>
                    <?php if ($project_id > 0 && $status !== ''): ?>
                        <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo (int) $project_id; ?>">All tasks</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php if ($can_quick_add): ?>
    <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo (int) $project_id; ?>" class="toolbar">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="quick_add">
        <input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">

        <div class="field<?php echo isset($errors['title']) ? ' has-error' : ''; ?>">
            <label for="quick_title">New task</label>
            <input type="text" id="quick_title" name="title" maxlength="150" value="<?php echo e($quick_title); ?>" placeholder="What needs doing?">
            <?php if (isset($errors['title'])): ?>
                <span class="error"><?php echo e($errors['title']); ?></span>
            <?php endif; ?>
        </div>

        <div class="field<?php echo isset($errors['assigned_to']) ? ' has-error' : ''; ?>">
            <label for="quick_assignee">Assignee</label>
            <select id="quick_assignee" name="assigned_to">
                <option value="0">Choose a member</option>
                <?php foreach ($project_members as $project_member): ?>
                    <option value="<?php echo (int) $project_member['id']; ?>" <?php echo $quick_assignee === (int) $project_member['id'] ? 'selected' : ''; ?>>
                        <?php echo e($project_member['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errors['assigned_to'])): ?>
                <span class="error"><?php echo e($errors['assigned_to']); ?></span>
            <?php endif; ?>
        </div>

        <div class="field<?php echo isset($errors['due_date']) ? ' has-error' : ''; ?>">
            <label for="quick_due">Due date</label>
            <input type="date" id="quick_due" name="due_date" value="<?php echo e($quick_due); ?>">
            <?php if (isset($errors['due_date'])): ?>
                <span class="error"><?php echo e($errors['due_date']); ?></span>
            <?php endif; ?>
        </div>

        <button type="submit" class="btn btn-primary">Add task</button>
    </form>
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
    <p class="empty"><?php echo $is_review_queue ? 'Nothing is waiting for review.' : 'No tasks found.'; ?></p>
<?php elseif (!empty($tasks)): ?>
    <table class="table">
        <thead>
            <tr>
                <th>Title</th>
                <?php if ($project_id === 0): ?>
                    <th>Project</th>
                <?php endif; ?>
                <th>Assignee</th>
                <th>Created by</th>
                <th>Priority</th>
                <th>Status</th>
                <th>Due date</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($tasks as $task): ?>
                <tr>
                    <td>
                        <?php echo e($task['title']); ?>
                        <?php if ($task['meta_label'] !== ''): ?>
                            <div class="muted-text"><?php echo e($task['meta_label']); ?></div>
                        <?php endif; ?>
                    </td>
                    <?php if ($project_id === 0): ?>
                        <td><?php echo e($task['project_title']); ?></td>
                    <?php endif; ?>
                    <td>
                        <span class="row">
                            <span class="avatar" aria-hidden="true"><?php echo e(initials($task['assignee_name'])); ?></span>
                            <span><?php echo e($task['assignee_name']); ?></span>
                        </span>
                    </td>
                    <td>
                        <?php if ($task['creator_name'] === null): ?>
                            &mdash;
                        <?php else: ?>
                            <span class="row">
                                <span class="avatar" aria-hidden="true"><?php echo e(initials($task['creator_name'])); ?></span>
                                <span><?php echo e($task['creator_name']); ?></span>
                            </span>
                        <?php endif; ?>
                    </td>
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
                    <td<?php echo (int) $task['is_overdue'] === 1 ? ' class="is-overdue"' : ''; ?>>
                        <?php echo e(date('M j, Y', strtotime($task['due_date']))); ?>
                    </td>
                    <td>
                        <?php if ($is_review_queue): ?>
                            <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/review.php">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
                                <input type="hidden" name="action" value="approve">
                                <input type="hidden" name="return" value="queue">
                                <button type="submit" class="btn btn-primary">Approve</button>
                            </form>
                            <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>">Open</a>
                        <?php endif; ?>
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
