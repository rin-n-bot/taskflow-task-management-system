<?php

require_once dirname(__DIR__) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$role = $_SESSION['role'] ?? '';
$is_admin = $role === 'admin';
$is_manager = $role === 'manager';
$user_name = $_SESSION['name'] ?? 'there';
$dashboard_error = '';
$statuses = taskStatuses();
$priorities = taskPriorities();
$member_task_views = [
    'upcoming' => 'Upcoming',
    'overdue' => 'Overdue',
    'completed' => 'Completed',
];
$member_task_view = sanitize($_GET['my_tasks'] ?? 'upcoming');

if (!isset($member_task_views[$member_task_view])) {
    $member_task_view = 'upcoming';
}

$task_counts = ['overdue' => 0];
$member_task_counts = ['upcoming' => 0, 'overdue' => 0, 'completed' => 0];
$member_tasks = [];

foreach ($statuses as $status_key => $status_label) {
    $task_counts[$status_key] = 0;
}

$project_count = 0;
$member_count = 0;

try {
    // One counted column per allowed status, taken from the shared status list.
    $count_columns = [];
    $task_params = [];

    foreach ($statuses as $status_key => $status_label) {
        $count_columns[] = 'COUNT(CASE WHEN status = ? THEN 1 END) AS ' . $status_key . '_count';
        $task_params[] = $status_key;
    }

    $task_sql = 'SELECT ' . implode(', ', $count_columns) . ',
                        COUNT(CASE WHEN due_date < CURDATE() AND status <> ? THEN 1 END) AS overdue_count
                 FROM tasks';
    $task_params[] = 'done';

    // Access scoping happens in SQL: admins see everything, managers their projects, members their own tasks.
    if ($is_manager) {
        $task_sql .= " WHERE project_id IN (
            SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager'
        )";
        $task_params[] = $user_id;
    } elseif (!$is_admin) {
        $task_sql .= " WHERE assigned_to = ? AND project_id IN (
            SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'member'
        )";
        $task_params[] = $user_id;
        $task_params[] = $user_id;
    }

    $task_stmt = $pdo->prepare($task_sql);
    $task_stmt->execute($task_params);
    $task_summary = $task_stmt->fetch();

    foreach ($statuses as $status_key => $status_label) {
        $task_counts[$status_key] = (int) $task_summary[$status_key . '_count'];
    }

    $task_counts['overdue'] = (int) $task_summary['overdue_count'];

    if (!$is_admin && !$is_manager) {
        $member_task_counts = [
            'upcoming' => max(
                0,
                $task_counts['todo'] + $task_counts['in_progress'] + $task_counts['in_review'] - $task_counts['overdue']
            ),
            'overdue' => $task_counts['overdue'],
            'completed' => $task_counts['done'],
        ];
        $member_task_conditions = [
            'upcoming' => "t.status <> 'done' AND (t.due_date IS NULL OR t.due_date >= CURDATE())",
            'overdue' => "t.status <> 'done' AND t.due_date < CURDATE()",
            'completed' => "t.status = 'done'",
        ];
        $member_task_order = $member_task_view === 'completed'
            ? 't.due_date IS NULL ASC, t.due_date DESC, t.created_at DESC'
            : 't.due_date IS NULL ASC, t.due_date ASC, t.created_at DESC';
        $member_task_sql = 'SELECT t.id, t.title, t.status, t.priority, t.due_date,
                                   p.title AS project_title, p.color AS project_color,
                                   (t.due_date < CURDATE() AND t.status <> \'done\') AS is_overdue
                            FROM tasks t
                            JOIN project_members pm
                              ON pm.project_id = t.project_id
                             AND pm.user_id = ?
                             AND pm.project_role = \'member\'
                            JOIN projects p ON p.id = t.project_id
                            WHERE t.assigned_to = ? AND ' . $member_task_conditions[$member_task_view] . '
                            ORDER BY ' . $member_task_order . '
                            LIMIT 5';
        $member_task_stmt = $pdo->prepare($member_task_sql);
        $member_task_stmt->execute([$user_id, $user_id]);
        $member_tasks = $member_task_stmt->fetchAll();

        foreach ($member_tasks as &$member_task) {
            $member_task['due_date_label'] = formatTaskDueDateLabel($member_task['due_date'], true);
        }
        unset($member_task);
    }

    if ($is_admin) {
        $project_stmt = $pdo->query('SELECT COUNT(*) FROM projects');
        $project_count = (int) $project_stmt->fetchColumn();

        $member_stmt = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'member'");
        $member_count = (int) $member_stmt->fetchColumn();
    } elseif ($is_manager) {
        $project_stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM project_members WHERE user_id = ? AND project_role = 'manager'"
        );
        $project_stmt->execute([$user_id]);
        $project_count = (int) $project_stmt->fetchColumn();

        $member_stmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT pm.user_id)
             FROM project_members pm
             JOIN project_members manager
               ON manager.project_id = pm.project_id
              AND manager.user_id = ?
              AND manager.project_role = 'manager'
             WHERE pm.project_role = 'member'"
        );
        $member_stmt->execute([$user_id]);
        $member_count = (int) $member_stmt->fetchColumn();
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $dashboard_error = 'Something went wrong. Please try again.';
}

// Pages that block an action redirect here, so the reason has to be shown.
$messages = [
    'forbidden' => "You don't have access to that page.",
    'notfound' => 'That record was not found.',
];

$notice = $messages[sanitize($_GET['msg'] ?? '')] ?? '';

$page_title = 'Dashboard';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1>Dashboard</h1>
        <p>Welcome back, <?php echo e($user_name); ?>. Here is where your work stands.</p>
    </div>
    <div class="page-actions">
        <?php if (!$is_admin && !$is_manager): ?>
            <a class="btn" href="<?php echo BASE_URL; ?>/pages/teams.php">My teams</a>
        <?php endif; ?>
        <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php">All tasks</a>
    </div>
</div>

<?php if ($notice !== ''): ?>
    <div class="alert-error"><?php echo e($notice); ?></div>
<?php endif; ?>

<?php if ($dashboard_error !== ''): ?>
    <div class="alert-error"><?php echo e($dashboard_error); ?></div>
<?php else: ?>
    <section aria-label="Task summary">
        <div class="tiles">
            <?php foreach ($statuses as $status_key => $status_label): ?>
                <article class="tile tile-<?php echo e(str_replace('_', '-', $status_key)); ?>">
                    <span class="tile-label"><?php echo e($status_label); ?></span>
                    <span class="tile-value"><?php echo (int) $task_counts[$status_key]; ?></span>
                </article>
            <?php endforeach; ?>
            <article class="tile tile-overdue">
                <span class="tile-label">Overdue</span>
                <span class="tile-value"><?php echo (int) $task_counts['overdue']; ?></span>
            </article>
        </div>
    </section>

    <?php if (!$is_admin && !$is_manager): ?>
        <section class="panel dashboard-member-task-panel" aria-labelledby="member-task-heading">
            <div class="panel-head">
                <h2 id="member-task-heading">My tasks</h2>
                <div class="dashboard-member-task-controls">
                    <nav class="dashboard-member-task-tabs" aria-label="Filter my tasks">
                        <?php foreach ($member_task_views as $task_view_key => $task_view_label): ?>
                            <a class="dashboard-member-task-tab<?php echo $member_task_view === $task_view_key ? ' is-active' : ''; ?>"
                                href="<?php echo BASE_URL; ?>/pages/dashboard.php?my_tasks=<?php echo e($task_view_key); ?>"
                                <?php echo $member_task_view === $task_view_key ? 'aria-current="page"' : ''; ?>>
                                <span><?php echo e($task_view_label); ?></span>
                                <span class="dashboard-member-task-count<?php echo $task_view_key === 'overdue' && $member_task_counts[$task_view_key] > 0 ? ' is-overdue' : ''; ?>"><?php echo (int) $member_task_counts[$task_view_key]; ?></span>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                    <a class="dashboard-member-task-all" href="<?php echo BASE_URL; ?>/pages/tasks/index.php" aria-label="View all my tasks" title="View all my tasks">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M7 17 17 7M7 7h10v10"></path>
                        </svg>
                    </a>
                </div>
            </div>
            <div class="panel-body dashboard-member-task-list">
                <?php if (empty($member_tasks)): ?>
                    <p class="empty"><?php echo $member_task_view === 'upcoming' ? 'No upcoming tasks assigned.' : ($member_task_view === 'overdue' ? "You're all caught up." : 'No completed tasks yet.'); ?></p>
                <?php else: ?>
                    <?php foreach ($member_tasks as $task): ?>
                        <a class="dashboard-member-task-row" href="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>"
                            aria-haspopup="dialog" aria-controls="task-view-dialog"
                            data-action-dialog="task-view-dialog"
                            data-dialog-src="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>&amp;modal=1">
                            <span class="task-status-mark task-status-mark-<?php echo e(str_replace('_', '-', $task['status'])); ?>"
                                role="img" aria-label="<?php echo e($statuses[$task['status']]); ?>"></span>
                            <span class="dashboard-member-task-title<?php echo $task['status'] === 'done' ? ' is-completed' : ''; ?>"><?php echo e($task['title']); ?></span>
                            <span class="dashboard-member-task-project">
                                <span class="task-project-dot <?php echo e(getProjectColorClass($task['project_color'])); ?>" aria-hidden="true"></span>
                                <span><?php echo e($task['project_title']); ?></span>
                            </span>
                            <span class="task-priority-mark task-priority-mark-<?php echo e($task['priority']); ?> dashboard-member-task-priority"
                                role="img" aria-label="<?php echo e($priorities[$task['priority']] . ' priority'); ?>"><i></i><i></i><i></i></span>
                            <span class="dashboard-row-time dashboard-member-task-date<?php echo (int) $task['is_overdue'] === 1 ? ' is-overdue' : ''; ?>">
                                <?php echo e($task['due_date_label'] !== '' ? $task['due_date_label'] : 'No date'); ?>
                            </span>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($is_admin || $is_manager): ?>
        <section class="panel">
            <div class="panel-head">
                <h2>Awaiting review</h2>
                <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?status=in_review">Open review list</a>
            </div>
            <div class="panel-body">
                <div class="review-line">
                    <strong class="tile-value"><?php echo (int) $task_counts['in_review']; ?></strong>
                    <p>Submitted work waiting for a manager decision.</p>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($is_admin || $is_manager): ?>
        <section class="panel">
            <div class="panel-head">
                <h2>Workspace</h2>
                <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/index.php"><?php echo $is_manager ? 'Open my teams' : 'Open projects'; ?></a>
            </div>
            <div class="panel-body">
                <div class="stat-row">
                    <div class="stat">
                        <span class="tile-label"><?php echo $is_manager ? 'My teams' : 'Projects'; ?></span>
                        <span class="tile-value"><?php echo (int) $project_count; ?></span>
                    </div>
                    <div class="stat">
                        <span class="tile-label">Members</span>
                        <span class="tile-value"><?php echo (int) $member_count; ?></span>
                    </div>
                </div>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php if ($dashboard_error === '' && !$is_admin && !$is_manager): ?>
    <?php require BASE_PATH . '/includes/task_view_dialog.php'; ?>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
