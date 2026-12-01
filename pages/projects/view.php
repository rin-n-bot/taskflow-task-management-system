<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$project_id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($project_id === false) {
    header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=notfound');
    exit;
}

$project_id = (int) $project_id;
$access = requireProjectAccess($project_id, ['admin', 'manager', 'member'], '/pages/projects/index.php?msg=notfound');
$user_id = (int) $_SESSION['user_id'];
$tab = sanitize($_GET['tab'] ?? 'about');

if (!in_array($tab, ['about', 'tasks'], true)) {
    $tab = 'about';
}

$project = null;
$project_tasks = [];
$team_avatars = [];
$task_groups = [];
$db_error = '';

try {
    $project_stmt = $pdo->prepare(
        "SELECT p.id, p.title, p.description, p.color, p.status, p.due_date, p.created_at,
                (p.due_date IS NOT NULL AND p.due_date < CURDATE() AND p.status = 'active') AS is_project_overdue,
                DATEDIFF(p.due_date, CURDATE()) AS due_in_days,
                COALESCE(task_summary.task_count, 0) AS task_count,
                COALESCE(task_summary.todo_count, 0) AS todo_count,
                COALESCE(task_summary.in_progress_count, 0) AS in_progress_count,
                COALESCE(task_summary.in_review_count, 0) AS in_review_count,
                COALESCE(task_summary.done_count, 0) AS done_count,
                COALESCE(task_summary.overdue_task_count, 0) AS overdue_task_count,
                manager.name AS manager_name, manager.avatar AS manager_avatar
         FROM projects p
         LEFT JOIN (
             SELECT project_id, COUNT(*) AS task_count,
                    SUM(CASE WHEN status = 'todo' THEN 1 ELSE 0 END) AS todo_count,
                    SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_count,
                    SUM(CASE WHEN status = 'in_review' THEN 1 ELSE 0 END) AS in_review_count,
                    SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) AS done_count,
                    SUM(CASE WHEN due_date < CURDATE() AND status <> 'done' THEN 1 ELSE 0 END) AS overdue_task_count
             FROM tasks
             GROUP BY project_id
         ) task_summary ON task_summary.project_id = p.id
         LEFT JOIN project_members pm
           ON pm.project_id = p.id AND pm.project_role = 'manager'
         LEFT JOIN users manager ON manager.id = pm.user_id
         WHERE p.id = ?"
    );
    $project_stmt->execute([$project_id]);
    $project = $project_stmt->fetch();

    if (!$project) {
        header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=notfound');
        exit;
    }

    $project['status_display'] = getProjectStatusDisplay($project['status'], $project['task_count']);
    $project['color_class'] = getProjectColorClass($project['color']);
    $project['progress_percent'] = getProjectTaskProgressPercent(
        $project['done_count'],
        $project['task_count']
    );
    $project['status_counts'] = [
        'todo' => (int) $project['todo_count'],
        'in_progress' => (int) $project['in_progress_count'],
        'in_review' => (int) $project['in_review_count'],
        'done' => (int) $project['done_count'],
    ];
    $project['unfinished_count'] = max(
        0,
        (int) $project['task_count'] - (int) $project['done_count']
    );
    $project['due_summary'] = 'No due date';

    if ($project['due_date'] !== null) {
        $days_until_due = (int) $project['due_in_days'];

        if ($days_until_due > 0) {
            $project['due_summary'] = $days_until_due . ' day'
                . ($days_until_due === 1 ? '' : 's')
                . ' until ' . date('M j', strtotime($project['due_date']));
        } elseif ($days_until_due === 0) {
            $project['due_summary'] = 'Due today';
        } elseif ((int) $project['is_project_overdue'] === 1) {
            $days_overdue = abs($days_until_due);
            $project['due_summary'] = $days_overdue . ' day'
                . ($days_overdue === 1 ? '' : 's')
                . ' overdue';
        } else {
            $project['due_summary'] = 'Due ' . date('M j', strtotime($project['due_date']));
        }
    }

    if ($tab === 'about') {
        $team_stmt = $pdo->prepare(
            'SELECT u.name, u.avatar
             FROM project_members pm
             JOIN users u ON u.id = pm.user_id
             WHERE pm.project_id = ? AND pm.project_role = \'member\'
             ORDER BY u.name'
        );
        $team_stmt->execute([$project_id]);

        foreach ($team_stmt->fetchAll() as $team_member) {
            $team_avatars[] = [
                'name' => $team_member['name'],
                'avatar' => $team_member['avatar'],
            ];
        }
    }

    if ($tab === 'tasks') {
        $task_sql =
            "SELECT t.id, t.title, t.description, t.status, t.priority, t.due_date,
                    (t.due_date < CURDATE() AND t.status <> 'done') AS is_overdue,
                    assignee.name AS assignee_name, assignee.avatar AS assignee_avatar
             FROM tasks t
             JOIN users assignee ON assignee.id = t.assigned_to
             WHERE t.project_id = ?";
        $task_params = [$project_id];

        // Members can see only tasks assigned to them, even on a project they belong to.
        if ($access === 'member') {
            $task_sql .= ' AND t.assigned_to = ?';
            $task_params[] = $user_id;
        }

        $task_sql .= ' ORDER BY t.due_date ASC, t.created_at DESC';
        $task_stmt = $pdo->prepare($task_sql);
        $task_stmt->execute($task_params);
        $project_tasks = $task_stmt->fetchAll();
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $db_error = 'Something went wrong. Please try again.';
}

$status_notices = [
    'completed' => 'Project marked complete.',
    'reopened' => 'Project reopened.',
];
$status_problems = [
    'db' => 'Something went wrong. Please try again.',
    'no_tasks' => 'Add at least one task before marking this project complete.',
    'tasks_remaining' => 'Complete every task before marking this project complete.',
    'confirm_required' => 'Confirm that unfinished tasks are intentionally being closed out or are no longer in scope.',
    'status_unchanged' => 'The project status has already changed. Refresh and try again.',
    'forbidden' => "You don't have access to that action.",
];
$status_code = sanitize($_GET['msg'] ?? '');
$status_notice = $status_notices[$status_code] ?? '';
$status_problem = $status_problems[$status_code] ?? '';

foreach (taskStatuses() as $status_key => $status_label) {
    $task_groups[$status_key] = [];
}

foreach ($project_tasks as $task) {
    if ($task['due_date'] !== null && $task['due_date'] !== '') {
        $due_timestamp = strtotime($task['due_date']);
        $task['due_date_label'] = formatTaskDueDateLabel($task['due_date']);
        $task['due_date_accessible_label'] = date('M j, Y', $due_timestamp);
    } else {
        $task['due_date_label'] = '';
        $task['due_date_accessible_label'] = '';
    }

    if (isset($task_groups[$task['status']])) {
        $task_groups[$task['status']][] = $task;
    }
}

$page_title = $project ? $project['title'] : 'Project';
$active_sidebar_project_id = $project ? (int) $project['id'] : 0;
$main_class = 'project-page';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1><?php echo e($project['title'] ?? 'Project'); ?></h1>
        <p>Project details, tasks, and team.</p>
    </div>
</div>

<?php if ($db_error !== ''): ?>
    <div class="alert-error"><?php echo e($db_error); ?></div>
<?php elseif ($status_notice !== ''): ?>
    <div class="alert-success"><?php echo e($status_notice); ?></div>
<?php elseif ($status_problem !== ''): ?>
    <div class="alert-error"><?php echo e($status_problem); ?></div>
<?php endif; ?>

<nav class="project-tabs" aria-label="Project sections">
    <a class="project-tab<?php echo $tab === 'about' ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo $project_id; ?>&amp;tab=about" <?php echo $tab === 'about' ? 'aria-current="page"' : ''; ?>>
        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
        About
    </a>
    <a class="project-tab<?php echo $tab === 'tasks' ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo $project_id; ?>&amp;tab=tasks" <?php echo $tab === 'tasks' ? 'aria-current="page"' : ''; ?>>
        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13"/><path d="m3.5 6 .8.8 1.7-1.7M3.5 12l.8.8 1.7-1.7M3.5 18l.8.8 1.7-1.7"/></svg>
        Tasks
    </a>
    <a class="project-tab" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>">
        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        Team
    </a>
    <?php if ($tab === 'tasks' && $db_error === ''): ?>
        <div class="page-actions">
            <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo $project_id; ?>">Open task list</a>
            <?php if ($access === 'manager'): ?>
                <button type="button" class="btn btn-primary" aria-haspopup="dialog" aria-controls="new-task-dialog"
                    data-action-dialog="new-task-dialog"
                    data-dialog-src="<?php echo BASE_URL; ?>/pages/tasks/create.php?modal=1&amp;project_id=<?php echo $project_id; ?>">
                    <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <path d="M12 5v14M5 12h14"></path>
                    </svg>
                    New task
                </button>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($tab === 'about' && $db_error === ''): ?>
        <?php if ($project['status'] === 'active'
            && (int) $project['task_count'] > 0
            && $access === 'manager'): ?>
            <div class="page-actions">
                <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/status.php"<?php echo $project['unfinished_count'] > 0 ? ' onsubmit="return confirm(\'' . (int) $project['unfinished_count'] . ' unfinished task' . ((int) $project['unfinished_count'] === 1 ? '' : 's') . ' remain. Confirm they are intentionally being closed out or are no longer in scope? Their statuses will remain unchanged.\')"' : ''; ?>>
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="project_id" value="<?php echo $project_id; ?>">
                    <input type="hidden" name="action" value="complete">
                    <?php if ($project['unfinished_count'] > 0): ?>
                        <input type="hidden" name="confirm_unfinished" value="1">
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary">
                        <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m5 12 4 4L19 6"></path>
                        </svg>
                        Mark as done
                    </button>
                </form>
            </div>
        <?php elseif ($project['status'] === 'active'
            && (int) $project['task_count'] > 0
            && $access === 'admin'
            && (int) $project['done_count'] === (int) $project['task_count']): ?>
            <div class="page-actions">
                <button type="button" class="btn btn-primary" data-action-dialog="project-complete-override">
                    <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m5 12 4 4L19 6"></path>
                    </svg>
                    Mark as done
                </button>
                <dialog class="task-action-dialog" id="project-complete-override" aria-labelledby="project-complete-title">
                    <div>
                        <header>
                            <h2 id="project-complete-title">Complete project as Admin?</h2>
                            <form method="dialog"><button type="submit" class="btn" aria-label="Close project completion dialog">&times;</button></form>
                        </header>
                        <p>This action will be recorded in the Admin override log.</p>
                        <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/status.php">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="project_id" value="<?php echo $project_id; ?>">
                            <input type="hidden" name="action" value="complete">
                            <button type="button" class="btn" data-dialog-close>Cancel</button>
                            <button type="submit" class="btn btn-primary">Mark as done</button>
                        </form>
                    </div>
                </dialog>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</nav>

<?php if ($db_error === '' && $tab === 'about'): ?>
    <div class="project-about-layout">
        <section class="panel project-about-panel" aria-labelledby="project-about-title">
            <div class="panel-head">
                <h2 id="project-about-title">About</h2>
                <?php if ($access === 'admin'): ?>
                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/edit.php?id=<?php echo $project_id; ?>" aria-label="Edit project" title="Edit project">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m15 5 4 4M4 20l4.5-1 10.8-10.8a2.1 2.1 0 0 0-3-3L5.5 16 4 20Z"></path>
                        </svg>
                    </a>
                <?php endif; ?>
            </div>
            <div class="panel-body">
                <p class="project-description">
                    <?php echo trim((string) $project['description']) !== '' ? nl2br(e($project['description'])) : 'No description has been added.'; ?>
                </p>
            </div>
        </section>

        <section class="panel project-progress-panel" aria-labelledby="project-progress-title">
            <div class="panel-head">
                <h2 id="project-progress-title">Progress</h2>
                <?php if ((int) $project['task_count'] > 0): ?>
                    <span class="project-progress-count"><?php echo (int) $project['done_count']; ?> of <?php echo (int) $project['task_count']; ?> tasks done</span>
                <?php endif; ?>
            </div>
            <div class="panel-body">
                <?php if ($project['progress_percent'] === null): ?>
                    <p class="muted-text">No tasks yet.</p>
                <?php else: ?>
                    <div class="project-progress-summary">
                        <strong class="project-progress-percent"><?php echo (int) $project['progress_percent']; ?>%</strong>
                        <span class="project-progress-due<?php echo (int) $project['is_project_overdue'] === 1 ? ' is-overdue' : ''; ?>"><?php echo e($project['due_summary']); ?></span>
                        <?php if ((int) $project['overdue_task_count'] > 0): ?>
                            <span class="project-progress-overdue">
                                <span class="task-group-icon task-group-icon-overdue" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6h16v15H4zM8 3v6M16 3v6M4 11h16"/></svg>
                                </span>
                                <span><?php echo (int) $project['overdue_task_count']; ?> overdue</span>
                            </span>
                        <?php endif; ?>
                    </div>
                    <progress class="progress project-progress-bar <?php echo e($project['color_class']); ?>" value="<?php echo (int) $project['done_count']; ?>" max="<?php echo (int) $project['task_count']; ?>"
                        aria-label="Task completion: <?php echo (int) $project['done_count']; ?> of <?php echo (int) $project['task_count']; ?> tasks complete"><?php echo (int) $project['progress_percent']; ?>%</progress>
                    <ul class="project-progress-legend">
                        <?php foreach (taskStatuses() as $status_key => $status_label): ?>
                            <li class="project-progress-item">
                                <span class="task-status-mark task-status-mark-<?php echo e(str_replace('_', '-', $status_key)); ?>" aria-hidden="true"></span>
                                <span><?php echo e($status_label); ?></span>
                                <strong><?php echo (int) $project['status_counts'][$status_key]; ?></strong>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </section>

        <section class="panel project-details-panel" aria-labelledby="project-details-title">
            <div class="panel-head">
                <h2 id="project-details-title">Details</h2>
                <div class="page-actions">
                    <?php if ($project['status'] === 'completed' && $access === 'admin'): ?>
                        <button type="button" class="btn" data-action-dialog="project-reopen-override">Reopen project</button>
                        <dialog class="task-action-dialog" id="project-reopen-override" aria-labelledby="project-reopen-title">
                            <div>
                                <header>
                                    <h2 id="project-reopen-title">Reopen project as Admin?</h2>
                                    <form method="dialog"><button type="submit" class="btn" aria-label="Close project reopening dialog">&times;</button></form>
                                </header>
                                <p>This action will be recorded in the Admin override log.</p>
                                <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/status.php">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="project_id" value="<?php echo $project_id; ?>">
                                    <input type="hidden" name="action" value="reopen">
                                    <button type="button" class="btn" data-dialog-close>Cancel</button>
                                    <button type="submit" class="btn btn-primary">Reopen project</button>
                                </form>
                            </div>
                        </dialog>
                    <?php endif; ?>
                </div>
            </div>
            <div class="panel-body">
                <dl class="detail-list project-facts">
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5v4.8l3 1.8"/></svg>Status</dt>
                    <dd><span class="card-tag project-card-status <?php echo e($project['status_display']['class']); ?>"><?php echo e($project['status_display']['label']); ?></span></dd>
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="5.5" width="16" height="15" rx="2"/><path d="M8 3.5v4M16 3.5v4M4 10h16"/></svg>Due date</dt>
                    <dd<?php echo (int) $project['is_project_overdue'] === 1 ? ' class="is-overdue"' : ''; ?>>
                        <?php echo $project['due_date'] === null ? 'No due date' : e(date('M j, Y', strtotime($project['due_date']))); ?>
                    </dd>
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z"/><path d="M4.5 20c0-3.6 3.2-5.8 7.5-5.8s7.5 2.2 7.5 5.8"/></svg>Lead</dt>
                    <dd>
                        <?php if ($project['manager_name'] !== null): ?>
                            <span class="project-facts-lead">
                                <?php echo userAvatarMarkup($project['manager_name'], $project['manager_avatar'], 'avatar', $project['manager_name']); ?>
                                <span><?php echo e($project['manager_name']); ?></span>
                            </span>
                        <?php else: ?>
                            Unassigned
                        <?php endif; ?>
                    </dd>
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 11.5a3.2 3.2 0 1 0 0-6.4 3.2 3.2 0 0 0 0 6.4Z"/><path d="M3 20c0-3.3 2.7-5.6 6-5.6s6 2.3 6 5.6M16.4 5.6a3 3 0 0 1 0 5.8M17.6 14.6c2.1.7 3.4 2.5 3.4 5.4"/></svg>Members</dt>
                    <dd class="project-facts-members">
                        <a class="card-members" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>" aria-label="View all <?php echo count($team_avatars); ?> team members">
                            <?php foreach (array_slice($team_avatars, 0, 4) as $team_avatar): ?>
                                <?php echo userAvatarMarkup($team_avatar['name'], $team_avatar['avatar'], 'avatar', $team_avatar['name']); ?>
                            <?php endforeach; ?>
                            <?php if (count($team_avatars) > 4): ?>
                                <span class="muted-text">+<?php echo count($team_avatars) - 4; ?></span>
                            <?php endif; ?>
                        </a>
                    </dd>
                    <dt><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="5.5" width="16" height="15" rx="2"/><path d="M8 3.5v4M16 3.5v4M4 10h16"/></svg>Created</dt>
                    <dd><?php echo e(date('M j, Y', strtotime($project['created_at']))); ?></dd>
                </dl>
            </div>
        </section>
    </div>
<?php elseif ($db_error === ''): ?>
    <?php if (empty($project_tasks)): ?>
        <p class="empty"><?php echo emptyStateIconMarkup(); ?><?php echo $access === 'member' ? 'You have no tasks in this project.' : 'No tasks have been added to this project.'; ?></p>
    <?php else: ?>
        <div class="project-task-board">
            <?php foreach (taskStatuses() as $status_key => $status_label): ?>
                <section class="project-task-column" aria-labelledby="project-task-heading-<?php echo e($status_key); ?>">
                    <div class="project-task-column-head">
                        <h3 id="project-task-heading-<?php echo e($status_key); ?>">
                            <span class="task-status-mark task-status-mark-<?php echo e(str_replace('_', '-', $status_key)); ?>" aria-hidden="true"></span>
                            <?php echo e($status_label); ?>
                        </h3>
                        <span class="project-task-count"><?php echo count($task_groups[$status_key]); ?></span>
                    </div>
                    <div class="project-task-list">
                        <?php if (empty($task_groups[$status_key])): ?>
                            <p class="project-task-empty"><?php echo emptyStateIconMarkup(); ?>No tasks</p>
                        <?php else: ?>
                            <?php foreach ($task_groups[$status_key] as $task): ?>
                                <a class="project-task-card" href="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>">
                                    <span class="project-task-title<?php echo $status_key === 'done' ? ' is-done' : ''; ?>"><?php echo e($task['title']); ?></span>
                                    <?php if (trim((string) $task['description']) !== ''): ?>
                                        <span class="project-task-description"><?php echo e($task['description']); ?></span>
                                    <?php endif; ?>
                                    <span class="project-task-meta">
                                        <span class="task-row-id">#<?php echo (int) $task['id']; ?></span>
                                        <span class="task-priority-cell">
                                            <span class="task-priority-mark task-priority-mark-<?php echo e($task['priority']); ?>" aria-hidden="true"><i></i><i></i><i></i></span>
                                            <span><?php echo e(ucfirst($task['priority'])); ?></span>
                                        </span>
                                        <?php if ($task['due_date_label'] !== ''): ?>
                                            <span class="task-due-cell<?php echo (int) $task['is_overdue'] === 1 ? ' is-overdue' : ''; ?>" role="img" aria-label="Due date <?php echo e($task['due_date_accessible_label']); ?>">
                                                <span class="task-date-mark" aria-hidden="true"></span>
                                                <span aria-hidden="true"><?php echo e($task['due_date_label']); ?></span>
                                            </span>
                                        <?php endif; ?>
                                        <span class="project-task-assignee">
                                            <?php echo userAvatarMarkup($task['assignee_name'], $task['assignee_avatar']); ?>
                                        </span>
                                    </span>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
