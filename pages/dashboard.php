<?php

require_once dirname(__DIR__) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$role = $_SESSION['role'] ?? '';
$is_admin = $role === 'admin';
$is_manager = $role === 'manager';

$user_name = $_SESSION['name'] ?? 'there';
$first_name = explode(' ', trim($user_name))[0];

// Determine the time of day for the greeting
$hour = (int) date('H');
if ($hour < 12) {
    $greeting = 'Good morning';
} elseif ($hour < 18) {
    $greeting = 'Good afternoon';
} else {
    $greeting = 'Good evening';
}

$dashboard_error = '';
$statuses = taskStatuses();
$priorities = taskPriorities();
$task_counts = ['overdue' => 0];
$dashboard_task_tabs = [
    'upcoming' => 'Upcoming',
    'overdue' => 'Overdue',
    'completed' => 'Completed',
];
$dashboard_task_tab = $_GET['task_view'] ?? 'upcoming';
if (!is_string($dashboard_task_tab) || !isset($dashboard_task_tabs[$dashboard_task_tab])) {
    $dashboard_task_tab = 'upcoming';
}
$dashboard_task_counts = ['upcoming' => 0, 'overdue' => 0, 'completed' => 0];
$dashboard_tasks = [];
$project_counts = ['active' => 0, 'completed' => 0, 'managed' => 0];
$progress_projects = [];
$project_members_by_id = [];
$deadline_items = [];
$deadline_groups = [
    'today' => ['label' => 'Today', 'items' => []],
    'tomorrow' => ['label' => 'Tomorrow', 'items' => []],
    'this_week' => ['label' => 'This week', 'items' => []],
];
$days_until_week_end = 7 - (int) date('N');
$week_end = date('Y-m-d', strtotime('+' . $days_until_week_end . ' days'));

foreach ($statuses as $status_key => $status_label) {
    $task_counts[$status_key] = 0;
}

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

    if (!$is_admin) {
        if ($is_manager) {
            $dashboard_task_scope_sql = "
                JOIN project_members manager_membership
                  ON manager_membership.project_id = t.project_id
                 AND manager_membership.user_id = ?
                 AND manager_membership.project_role = 'manager'
                JOIN project_members assigned_member
                  ON assigned_member.project_id = t.project_id
                 AND assigned_member.user_id = t.assigned_to
                 AND assigned_member.project_role = 'member'
                WHERE 1 = 1
            ";
            $dashboard_task_scope_params = [$user_id];
        } else {
            $dashboard_task_scope_sql = "
                JOIN project_members member_membership
                  ON member_membership.project_id = t.project_id
                 AND member_membership.user_id = ?
                 AND member_membership.project_role = 'member'
                WHERE t.assigned_to = ?
            ";
            $dashboard_task_scope_params = [$user_id, $user_id];
        }

        $dashboard_task_count_stmt = $pdo->prepare(
            "SELECT COUNT(CASE WHEN t.status <> 'done' AND t.due_date >= CURDATE() THEN 1 END) AS upcoming_count,
                    COUNT(CASE WHEN t.status <> 'done' AND t.due_date < CURDATE() THEN 1 END) AS overdue_count,
                    COUNT(CASE WHEN t.status = 'done' THEN 1 END) AS completed_count
             FROM tasks t
             " . $dashboard_task_scope_sql
        );
        $dashboard_task_count_stmt->execute($dashboard_task_scope_params);
        $dashboard_task_summary = $dashboard_task_count_stmt->fetch();
        $dashboard_task_counts['upcoming'] = (int) $dashboard_task_summary['upcoming_count'];
        $dashboard_task_counts['overdue'] = (int) $dashboard_task_summary['overdue_count'];
        $dashboard_task_counts['completed'] = (int) $dashboard_task_summary['completed_count'];

        $dashboard_task_filters = [
            'upcoming' => "t.status <> 'done' AND t.due_date >= CURDATE()",
            'overdue' => "t.status <> 'done' AND t.due_date < CURDATE()",
            'completed' => "t.status = 'done'",
        ];
        $dashboard_task_orders = [
            'upcoming' => 't.due_date ASC, t.id ASC',
            'overdue' => 't.due_date DESC, t.id DESC',
            'completed' => 't.id DESC',
        ];
        $dashboard_tasks_stmt = $pdo->prepare(
            "SELECT t.id, t.title, t.status, t.priority, t.due_date, p.title AS project_title,
                    p.color AS project_color,
                    (t.due_date < CURDATE() AND t.status <> 'done') AS is_overdue
             FROM tasks t
             JOIN projects p ON p.id = t.project_id
             " . $dashboard_task_scope_sql . "
               AND " . $dashboard_task_filters[$dashboard_task_tab] . "
             ORDER BY " . $dashboard_task_orders[$dashboard_task_tab] . "
             LIMIT 8"
        );
        $dashboard_tasks_stmt->execute($dashboard_task_scope_params);
        $dashboard_tasks = $dashboard_tasks_stmt->fetchAll();
    }

    if ($is_admin) {
        $project_count_stmt = $pdo->query(
            "SELECT COUNT(CASE WHEN status = 'active' THEN 1 END) AS active_count,
                    COUNT(CASE WHEN status = 'completed' THEN 1 END) AS completed_count
             FROM projects"
        );
        $project_summary = $project_count_stmt->fetch();
        $project_counts['active'] = (int) $project_summary['active_count'];
        $project_counts['completed'] = (int) $project_summary['completed_count'];

        $progress_stmt = $pdo->query(
            "SELECT p.id, p.title, p.color, p.status, p.due_date, p.created_at,
                    (p.due_date IS NOT NULL AND p.due_date < CURDATE() AND p.status = 'active') AS is_project_overdue,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id) AS task_count,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'done') AS done_count
             FROM projects p
             ORDER BY p.created_at DESC, p.id DESC
             LIMIT 8"
        );
        $progress_projects = $progress_stmt->fetchAll();

        if (!empty($progress_projects)) {
            $progress_project_ids = array_map('intval', array_column($progress_projects, 'id'));
            $project_id_placeholders = implode(',', array_fill(0, count($progress_project_ids), '?'));
            $team_stmt = $pdo->prepare(
                "SELECT pm.project_id, u.name, u.avatar
                 FROM project_members pm
                 JOIN users u ON u.id = pm.user_id
                 WHERE pm.project_id IN (" . $project_id_placeholders . ")
                 ORDER BY pm.project_id, (pm.project_role = 'manager') DESC, u.name"
            );
            $team_stmt->execute($progress_project_ids);

            foreach ($team_stmt->fetchAll() as $team_member) {
                $project_members_by_id[(int) $team_member['project_id']][] = $team_member;
            }
        }

        $deadline_stmt = $pdo->prepare(
            "SELECT p.id, p.title, p.due_date, p.color,
                    manager_user.name AS manager_name, manager_user.avatar AS manager_avatar
             FROM projects p
             LEFT JOIN project_members project_manager
               ON project_manager.project_id = p.id AND project_manager.project_role = 'manager'
             LEFT JOIN users manager_user ON manager_user.id = project_manager.user_id
             WHERE p.status = 'active'
               AND p.due_date >= CURDATE()
               AND p.due_date <= ?
             ORDER BY p.due_date ASC, p.title ASC"
        );
        $deadline_stmt->execute([$week_end]);
        $deadline_items = $deadline_stmt->fetchAll();
    } elseif ($is_manager) {
        $project_count_stmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM project_members
             WHERE user_id = ? AND project_role = 'manager'"
        );
        $project_count_stmt->execute([$user_id]);
        $project_counts['managed'] = (int) $project_count_stmt->fetchColumn();

        $deadline_stmt = $pdo->prepare(
            "SELECT t.id, t.title, t.status, t.priority, t.due_date, p.color AS project_color,
                    assignee.name AS assignee_name, assignee.avatar AS assignee_avatar
             FROM tasks t
             JOIN project_members manager_membership
               ON manager_membership.project_id = t.project_id
              AND manager_membership.user_id = ?
              AND manager_membership.project_role = 'manager'
             JOIN projects p ON p.id = t.project_id
             JOIN users assignee ON assignee.id = t.assigned_to
             WHERE t.status <> 'done'
               AND t.due_date >= CURDATE()
               AND t.due_date <= ?
             ORDER BY t.due_date ASC, t.title ASC"
        );
        $deadline_stmt->execute([$user_id, $week_end]);
        $deadline_items = $deadline_stmt->fetchAll();
    } else {
        $deadline_stmt = $pdo->prepare(
            "SELECT t.id, t.title, t.status, t.priority, t.due_date, p.color AS project_color,
                    assignee.name AS assignee_name, assignee.avatar AS assignee_avatar
             FROM tasks t
             JOIN project_members member_membership
               ON member_membership.project_id = t.project_id
              AND member_membership.user_id = ?
              AND member_membership.project_role = 'member'
             JOIN projects p ON p.id = t.project_id
             JOIN users assignee ON assignee.id = t.assigned_to
             WHERE t.assigned_to = ?
               AND t.status <> 'done'
               AND t.due_date >= CURDATE()
               AND t.due_date <= ?
             ORDER BY t.due_date ASC, t.title ASC"
        );
        $deadline_stmt->execute([$user_id, $user_id, $week_end]);
        $deadline_items = $deadline_stmt->fetchAll();
    }

    // Recent activity: actions performed by the current user, scoped to their role.
    // Admin: across all projects. Manager: in projects they manage. Member: on their own assigned tasks.
    $recent_activities = [];
    $activity_limit = 6;

    if ($is_admin) {
        $activity_sql = "
            (
                SELECT 'task_created' AS type, t.id AS ref_id, t.title AS item_title, p.title AS project_title, t.created_at AS activity_time
                FROM tasks t
                JOIN projects p ON p.id = t.project_id
                WHERE t.created_by = ?
            )
            UNION ALL
            (
                SELECT 'submission_created' AS type, s.id AS ref_id, t.title AS item_title, p.title AS project_title, s.submitted_at AS activity_time
                FROM submissions s
                JOIN tasks t ON t.id = s.task_id
                JOIN projects p ON p.id = t.project_id
                WHERE s.user_id = ?
            )
            UNION ALL
            (
                SELECT 'comment_created' AS type, c.id AS ref_id, t.title AS item_title, p.title AS project_title, c.created_at AS activity_time
                FROM comments c
                JOIN tasks t ON t.id = c.task_id
                JOIN projects p ON p.id = t.project_id
                WHERE c.user_id = ?
            )
            ORDER BY activity_time DESC
            LIMIT ?
        ";
        $activity_stmt = $pdo->prepare($activity_sql);
        $activity_stmt->execute([$user_id, $user_id, $user_id, $activity_limit]);
    } elseif ($is_manager) {
        $activity_sql = "
            (
                SELECT 'task_created' AS type, t.id AS ref_id, t.title AS item_title, p.title AS project_title, t.created_at AS activity_time
                FROM tasks t
                JOIN projects p ON p.id = t.project_id
                WHERE t.created_by = ?
                  AND t.project_id IN (
                    SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager'
                  )
            )
            UNION ALL
            (
                SELECT 'submission_created' AS type, s.id AS ref_id, t.title AS item_title, p.title AS project_title, s.submitted_at AS activity_time
                FROM submissions s
                JOIN tasks t ON t.id = s.task_id
                JOIN projects p ON p.id = t.project_id
                WHERE s.user_id = ?
                  AND t.project_id IN (
                    SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager'
                  )
            )
            UNION ALL
            (
                SELECT 'comment_created' AS type, c.id AS ref_id, t.title AS item_title, p.title AS project_title, c.created_at AS activity_time
                FROM comments c
                JOIN tasks t ON t.id = c.task_id
                JOIN projects p ON p.id = t.project_id
                WHERE c.user_id = ?
                  AND t.project_id IN (
                    SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager'
                  )
            )
            ORDER BY activity_time DESC
            LIMIT ?
        ";
        $activity_stmt = $pdo->prepare($activity_sql);
        $activity_stmt->execute([$user_id, $user_id, $user_id, $user_id, $user_id, $user_id, $activity_limit]);
    } else {
        // Members do not create tasks; they only submit work and comment on their assigned tasks.
        $activity_sql = "
            (
                SELECT 'submission_created' AS type, s.id AS ref_id, t.title AS item_title, p.title AS project_title, s.submitted_at AS activity_time
                FROM submissions s
                JOIN tasks t ON t.id = s.task_id
                JOIN projects p ON p.id = t.project_id
                WHERE s.user_id = ?
                  AND t.assigned_to = ?
                  AND t.project_id IN (
                    SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'member'
                  )
            )
            UNION ALL
            (
                SELECT 'comment_created' AS type, c.id AS ref_id, t.title AS item_title, p.title AS project_title, c.created_at AS activity_time
                FROM comments c
                JOIN tasks t ON t.id = c.task_id
                JOIN projects p ON p.id = t.project_id
                WHERE c.user_id = ?
                  AND t.assigned_to = ?
                  AND t.project_id IN (
                    SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'member'
                  )
            )
            ORDER BY activity_time DESC
            LIMIT ?
        ";
        $activity_stmt = $pdo->prepare($activity_sql);
        $activity_stmt->execute([$user_id, $user_id, $user_id, $user_id, $user_id, $user_id, $activity_limit]);
    }
    $recent_activities = $activity_stmt->fetchAll();
} catch (PDOException $e) {
    logError($e->getMessage());
    $dashboard_error = 'Something went wrong. Please try again.';
}

foreach ($dashboard_tasks as $index => $task) {
    $dashboard_tasks[$index]['due_date_label'] = formatTaskDueDateLabel($task['due_date']);
    $dashboard_tasks[$index]['due_date_accessible_label'] = date('M j, Y', strtotime($task['due_date']));
    $dashboard_tasks[$index]['color_class'] = getProjectColorClass($task['project_color']);
}

$dashboard_task_heading = $is_manager ? 'Assigned to members' : 'My tasks';
$dashboard_task_link_label = $is_manager ? 'View all assigned tasks' : 'View all my tasks';

if ($is_admin) {
    $stat_tiles = [
        [
            'label' => 'Active projects',
            'value' => $project_counts['active'],
            'subtext' => 'Currently underway',
            'icon' => 'folder',
            'tone' => 'projects',
        ],
        [
            'label' => 'Open tasks',
            'value' => $task_counts['todo'] + $task_counts['in_progress'],
            'subtext' => 'To do and in progress',
            'icon' => 'tasks',
            'tone' => 'open',
        ],
        [
            'label' => 'Awaiting review',
            'value' => $task_counts['in_review'],
            'subtext' => 'Submitted for review',
            'icon' => 'inbox',
            'tone' => 'review',
        ],
        [
            'label' => 'Completed projects',
            'value' => $project_counts['completed'],
            'subtext' => 'Closed out',
            'icon' => 'completed',
            'tone' => 'completed',
        ],
        [
            'label' => 'Overdue tasks',
            'value' => $task_counts['overdue'],
            'subtext' => 'Need attention',
            'icon' => 'clock',
            'tone' => 'overdue',
        ],
    ];
} elseif ($is_manager) {
    $stat_tiles = [
        [
            'label' => 'Managed projects',
            'value' => $project_counts['managed'],
            'subtext' => 'Projects you manage',
            'icon' => 'folder',
            'tone' => 'projects',
        ],
        [
            'label' => 'To do',
            'value' => $task_counts['todo'],
            'subtext' => 'Ready to start',
            'icon' => 'tasks',
            'tone' => 'todo',
        ],
        [
            'label' => 'In progress',
            'value' => $task_counts['in_progress'],
            'subtext' => 'Work underway',
            'icon' => 'progress',
            'tone' => 'in-progress',
        ],
        [
            'label' => 'Awaiting review',
            'value' => $task_counts['in_review'],
            'subtext' => 'Submitted by members',
            'icon' => 'inbox',
            'tone' => 'review',
        ],
        [
            'label' => 'Overdue tasks',
            'value' => $task_counts['overdue'],
            'subtext' => 'Need attention',
            'icon' => 'clock',
            'tone' => 'overdue',
        ],
    ];
} else {
    $stat_tiles = [
        [
            'label' => 'To do',
            'value' => $task_counts['todo'],
            'subtext' => 'Ready to start',
            'icon' => 'tasks',
            'tone' => 'todo',
        ],
        [
            'label' => 'In progress',
            'value' => $task_counts['in_progress'],
            'subtext' => 'Your active tasks',
            'icon' => 'progress',
            'tone' => 'in-progress',
        ],
        [
            'label' => 'In review',
            'value' => $task_counts['in_review'],
            'subtext' => 'Waiting for review',
            'icon' => 'inbox',
            'tone' => 'in-review',
        ],
        [
            'label' => 'Done',
            'value' => $task_counts['done'],
            'subtext' => 'Completed tasks',
            'icon' => 'completed',
            'tone' => 'done',
        ],
        [
            'label' => 'Overdue tasks',
            'value' => $task_counts['overdue'],
            'subtext' => 'Need attention',
            'icon' => 'clock',
            'tone' => 'overdue',
        ],
    ];
}

foreach ($progress_projects as $index => $project) {
    $progress_projects[$index]['task_count'] = (int) $project['task_count'];
    $progress_projects[$index]['done_count'] = (int) $project['done_count'];
    $progress_projects[$index]['color_class'] = getProjectColorClass($project['color']);
    $progress_projects[$index]['status_display'] = getProjectStatusDisplay(
        $project['status'],
        $progress_projects[$index]['task_count']
    );
    $progress_projects[$index]['progress_percent'] = getProjectTaskProgressPercent(
        $progress_projects[$index]['done_count'],
        $progress_projects[$index]['task_count']
    );
    $progress_projects[$index]['members'] = $project_members_by_id[(int) $project['id']] ?? [];
    $progress_projects[$index]['member_count'] = count($progress_projects[$index]['members']);

    if ($project['due_date'] !== null) {
        $due_timestamp = strtotime($project['due_date']);
        $progress_projects[$index]['due_date_label'] = date('M j', $due_timestamp);

        if (date('Y', $due_timestamp) !== date('Y')) {
            $progress_projects[$index]['due_date_label'] .= date(', Y', $due_timestamp);
        }
    } else {
        $progress_projects[$index]['due_date_label'] = '';
    }
}

// Group deadlines into the same short horizons as the dashboard reference.
$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('+1 day'));

foreach ($deadline_items as $deadline_item) {
    if ($deadline_item['due_date'] === $today) {
        $group_key = 'today';
    } elseif ($deadline_item['due_date'] === $tomorrow) {
        $group_key = 'tomorrow';
    } else {
        $group_key = 'this_week';
    }

    $deadline_groups[$group_key]['items'][] = $deadline_item;
}

foreach ($deadline_groups as &$deadline_group) {
    $deadline_group['count'] = count($deadline_group['items']);
    $deadline_group['remaining'] = max(0, $deadline_group['count'] - 4);
    $deadline_group['items'] = array_slice($deadline_group['items'], 0, 4);
}
unset($deadline_group);
$has_deadlines = !empty($deadline_items);

// Pages that block an action redirect here, so the reason has to be shown.
$messages = [
    'forbidden' => "You don't have access to that page.",
    'notfound' => 'That record was not found.',
];

$notice = $messages[sanitize($_GET['msg'] ?? '')] ?? '';

$page_title = $greeting . ', ' . $first_name;
$main_class = 'dashboard-page';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1><?php echo e($greeting . ', ' . $first_name); ?></h1>
    </div>
    <?php if ($is_admin || $is_manager): ?>
    <div class="page-actions">
        <?php if ($is_manager): ?>
            <button type="button" class="btn btn-primary" aria-haspopup="dialog" aria-controls="new-task-dialog"
                data-action-dialog="new-task-dialog"
                data-dialog-src="<?php echo BASE_URL; ?>/pages/tasks/create.php?modal=1">
                <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <path d="M12 5v14M5 12h14"></path>
                </svg>
                New task
            </button>
        <?php endif; ?>
        <?php if ($is_admin): ?>
            <button type="button" class="btn btn-primary" aria-haspopup="dialog" aria-controls="new-project-dialog" data-action-dialog="new-project-dialog">
                <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <path d="M12 5v14M5 12h14"></path>
                </svg>
                New project
            </button>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($notice !== ''): ?>
    <div class="alert-error"><?php echo e($notice); ?></div>
<?php endif; ?>

<?php if ($dashboard_error !== ''): ?>
    <div class="alert-error"><?php echo e($dashboard_error); ?></div>
<?php else: ?>
    <section aria-label="Work summary">
        <div class="tiles">
            <?php foreach ($stat_tiles as $stat_tile): ?>
                <article class="tile tile-<?php echo e($stat_tile['tone']); ?>">
                    <span class="tile-label">
                        <?php echo $nav_icons[$stat_tile['icon']]; ?>
                        <?php echo e($stat_tile['label']); ?>
                    </span>
                    <span class="tile-value"><?php echo (int) $stat_tile['value']; ?></span>
                </article>
            <?php endforeach; ?>
        </div>
    </section>

    <div class="dashboard-deadline-layout">
        <?php if (!$is_admin): ?>
        <section class="panel dashboard-member-task-panel" aria-labelledby="dashboard-member-task-heading">
            <div class="panel-head">
                <h2 id="dashboard-member-task-heading"><?php echo e($dashboard_task_heading); ?></h2>
                <div class="dashboard-member-task-controls">
                    <div class="dashboard-member-task-tabs" role="group" aria-label="Filter task summary">
                        <?php foreach ($dashboard_task_tabs as $tab_key => $tab_label): ?>
                            <a class="dashboard-member-task-tab<?php echo $dashboard_task_tab === $tab_key ? ' is-active' : ''; ?>"
                                href="<?php echo BASE_URL; ?>/pages/dashboard.php?task_view=<?php echo e($tab_key); ?>"
                                <?php echo $dashboard_task_tab === $tab_key ? 'aria-current="page"' : ''; ?>>
                                <?php echo e($tab_label); ?>
                                <span class="dashboard-member-task-count">
                                    <?php echo (int) $dashboard_task_counts[$tab_key]; ?>
                                </span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <a class="dashboard-member-task-all" href="<?php echo BASE_URL; ?>/pages/tasks/index.php"
                        aria-label="<?php echo e($dashboard_task_link_label); ?>"
                        title="<?php echo e($dashboard_task_link_label); ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M7 17 17 7M8 7h9v9"></path>
                        </svg>
                    </a>
                </div>
            </div>
            <div class="panel-body dashboard-member-task-list">
                <div class="dashboard-member-task-columns" role="row">
                    <span role="columnheader">Project</span>
                    <span role="columnheader">Status</span>
                    <span role="columnheader">ID</span>
                    <span role="columnheader">Task</span>
                    <span role="columnheader">Priority</span>
                    <span role="columnheader">Due</span>
                </div>
                <?php if (empty($dashboard_tasks)): ?>
                    <p class="empty">No tasks in this view.</p>
                <?php else: ?>
                    <?php foreach ($dashboard_tasks as $task): ?>
                        <a class="dashboard-member-task-row"
                            href="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>"
                            aria-label="Open task details: <?php echo e($task['title']); ?>"
                            <?php if (!$is_manager): ?>
                                aria-haspopup="dialog" aria-controls="task-view-dialog"
                                data-action-dialog="task-view-dialog"
                                data-dialog-src="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>&amp;modal=1"
                            <?php endif; ?>>
                            
                            <!-- 1. Project is now first -->
                            <span class="dashboard-member-task-project">
                                <span class="nav-project-icon <?php echo e($task['color_class']); ?>" aria-hidden="true">
                                    <?php echo $nav_icons['folder']; ?>
                                </span>
                                <span><?php echo e($task['project_title']); ?></span>
                            </span>
                            
                            <!-- 2. Status is second -->
                            <span class="task-status-mark task-status-mark-<?php echo e(str_replace('_', '-', $task['status'])); ?>" aria-hidden="true"></span>
                            
                            <!-- 3. ID is third -->
                            <span class="task-row-id">#<?php echo (int) $task['id']; ?></span>
                            
                            <!-- 4. Task is fourth -->
                            <span class="dashboard-member-task-title<?php echo $task['status'] === 'done' ? ' is-completed' : ''; ?>">
                                <span class="dashboard-member-task-title-text"><?php echo e($task['title']); ?></span>
                            </span>
                            
                            <!-- 5. Priority is fifth -->
                            <span class="task-priority-mark dashboard-member-task-priority task-priority-mark-<?php echo e($task['priority']); ?>"
                                role="img" aria-label="<?php echo e($priorities[$task['priority']] . ' priority'); ?>"><i></i><i></i><i></i></span>
                                
                            <!-- 6. Due date is sixth -->
                            <span class="dashboard-member-task-date<?php echo (int) $task['is_overdue'] === 1 ? ' is-overdue' : ''; ?>"
                                role="img" aria-label="Due date <?php echo e($task['due_date_accessible_label']); ?>">
                                <?php echo e($task['due_date_label']); ?>
                            </span>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($is_admin): ?>
            <section class="panel dashboard-project-progress" aria-labelledby="dashboard-project-progress-heading">
                <div class="panel-head">
                    <h2 id="dashboard-project-progress-heading">Project progress</h2>
                    <a class="dashboard-project-progress-all" href="<?php echo BASE_URL; ?>/pages/projects/index.php">
                        <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M7 17 17 7M8 7h9v9"></path>
                        </svg>
                        All projects
                    </a>
                </div>
                <?php if (empty($progress_projects)): ?>
                    <p class="dashboard-project-progress-empty">No projects yet.</p>
                <?php else: ?>
                    <div class="dashboard-project-progress-table" role="table" aria-label="Project progress">
                        <div class="dashboard-project-progress-head" role="row">
                            <span role="columnheader">Project</span>
                            <span role="columnheader">Status</span>
                            <span role="columnheader">Progress</span>
                            <span role="columnheader">Due</span>
                            <span role="columnheader">Members</span>
                        </div>
                        <?php foreach ($progress_projects as $project): ?>
                            <?php $progress_percent = $project['progress_percent'] ?? 0; ?>
                            <a class="dashboard-project-progress-row" role="row" href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo (int) $project['id']; ?>&amp;tab=tasks">
                                <span class="dashboard-project-progress-project" role="cell">
                                    <span class="dashboard-project-progress-icon <?php echo e($project['color_class']); ?>" aria-hidden="true">
                                        <?php echo $nav_icons['folder']; ?>
                                    </span>
                                    <span class="dashboard-project-progress-name"><?php echo e($project['title']); ?></span>
                                </span>
                                <span role="cell">
                                    <span class="card-tag project-card-status <?php echo e($project['status_display']['class']); ?>">
                                        <?php echo e($project['status_display']['label']); ?>
                                    </span>
                                </span>
                                <span class="dashboard-project-progress-chart" role="cell">
                                    <progress class="progress <?php echo e($project['color_class']); ?>"
                                        value="<?php echo (int) $progress_percent; ?>" max="100"
                                        aria-label="Task completion: <?php echo (int) $progress_percent; ?> percent"><?php echo (int) $progress_percent; ?>%</progress>
                                    <span class="dashboard-project-progress-percent"><?php echo (int) $progress_percent; ?>%</span>
                                </span>
                                <span class="dashboard-project-progress-due<?php echo (int) $project['is_project_overdue'] === 1 ? ' is-overdue' : ''; ?>" role="cell">
                                    <?php echo e($project['due_date_label'] !== '' ? $project['due_date_label'] : 'No date'); ?>
                                </span>
                                <span class="dashboard-project-progress-team" role="cell" aria-label="<?php echo (int) $project['member_count']; ?> team members">
                                    <?php foreach (array_slice($project['members'], 0, 3) as $team_member): ?>
                                        <?php echo userAvatarMarkup($team_member['name'], $team_member['avatar'], 'avatar dashboard-project-progress-avatar', $team_member['name']); ?>
                                    <?php endforeach; ?>
                                    <?php if ($project['member_count'] > 3): ?>
                                        <span class="dashboard-project-progress-overflow">+<?php echo (int) $project['member_count'] - 3; ?></span>
                                    <?php endif; ?>
                                </span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="panel dashboard-deadlines" aria-labelledby="dashboard-deadlines-heading">
            <div class="panel-head">
                <h2 id="dashboard-deadlines-heading">Upcoming deadlines</h2>
            </div>
            <div class="panel-body dashboard-deadline-groups">
                <?php foreach ($deadline_groups as $group_key => $deadline_group): ?>
                    <?php if ($deadline_group['count'] > 0): ?>
                        <section class="dashboard-deadline-group" aria-labelledby="deadline-group-<?php echo e($group_key); ?>">
                            <h3 class="dashboard-deadline-group-heading" id="deadline-group-<?php echo e($group_key); ?>">
                                <span><?php echo e($deadline_group['label']); ?></span>
                                <span class="dashboard-deadline-group-count"><?php echo (int) $deadline_group['count']; ?></span>
                            </h3>
                            <div class="dashboard-deadline-list">
                                <?php foreach ($deadline_group['items'] as $deadline_item): ?>
                                    <?php if ($is_admin): ?>
                                        <a class="dashboard-deadline-row" href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo (int) $deadline_item['id']; ?>&amp;tab=tasks">
                                            <span class="dashboard-deadline-dot <?php echo e(getProjectColorClass($deadline_item['color'])); ?>" aria-hidden="true"></span>
                                            <span class="dashboard-deadline-title"><?php echo e($deadline_item['title']); ?></span>
                                            <span></span>
                                            <?php if ($deadline_item['manager_name'] !== null): ?>
                                                <?php echo userAvatarMarkup($deadline_item['manager_name'], $deadline_item['manager_avatar'], 'avatar dashboard-deadline-avatar', $deadline_item['manager_name']); ?>
                                            <?php else: ?>
                                                <span></span>
                                            <?php endif; ?>
                                        </a>
                                    <?php else: ?>
                                        <a class="dashboard-deadline-row" href="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $deadline_item['id']; ?>"
                                            <?php if (!$is_manager): ?>
                                                aria-haspopup="dialog" aria-controls="task-view-dialog"
                                                data-action-dialog="task-view-dialog"
                                                data-dialog-src="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $deadline_item['id']; ?>&amp;modal=1"
                                            <?php endif; ?>>
                                            <span class="dashboard-deadline-dot <?php echo e(getProjectColorClass($deadline_item['project_color'])); ?>" aria-hidden="true"></span>
                                            <span class="dashboard-deadline-title"><?php echo e($deadline_item['title']); ?></span>
                                            <span class="task-priority-mark task-priority-mark-<?php echo e($deadline_item['priority']); ?>"
                                                role="img" aria-label="<?php echo e($priorities[$deadline_item['priority']] . ' priority'); ?>"><i></i><i></i><i></i></span>
                                            <?php echo userAvatarMarkup($deadline_item['assignee_name'], $deadline_item['assignee_avatar'], 'avatar dashboard-deadline-avatar', $deadline_item['assignee_name']); ?>
                                        </a>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                            <?php if ($deadline_group['remaining'] > 0): ?>
                                <a class="dashboard-deadline-more"
                                    href="<?php echo BASE_URL; ?>/pages/<?php echo $is_admin ? 'projects/index.php' : 'tasks/index.php'; ?>">
                                    +<?php echo (int) $deadline_group['remaining']; ?> more
                                </a>
                            <?php endif; ?>
                        </section>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if (!$has_deadlines): ?>
                    <p class="dashboard-deadline-empty">No upcoming deadlines.</p>
                <?php endif; ?>
            </div>
        </section>

        <section class="panel dashboard-activity" aria-labelledby="dashboard-activity-heading">
            <div class="panel-head">
                <h2 id="dashboard-activity-heading">Recent activity</h2>
            </div>
            <div class="panel-body dashboard-activity-list">
                <?php if (!empty($recent_activities)): ?>
                    <?php foreach ($recent_activities as $activity): ?>
                        <?php
                        $activity_time = formatRelativeTime($activity['activity_time']);
                        $item_title = e($activity['item_title']);
                        $project_title = e($activity['project_title']);
                        $task_url = BASE_URL . '/pages/tasks/view.php?id=' . (int) $activity['ref_id'];
                        ?>
                        <a class="dashboard-activity-row" href="<?php echo $task_url; ?>">
                            <span class="dashboard-activity-avatar">
                                <?php echo userAvatarMarkup($user_name, $_SESSION['avatar'] ?? '', 'avatar dashboard-activity-avatar', $user_name); ?>
                            </span>
                            <div class="dashboard-activity-copy">
                                <?php if ($activity['type'] === 'task_created'): ?>
                                    <span class="dashboard-activity-action">You created <strong><?php echo $item_title; ?></strong> in <strong><?php echo $project_title; ?></strong></span>
                                <?php elseif ($activity['type'] === 'submission_created'): ?>
                                    <span class="dashboard-activity-action">You added a file to <strong><?php echo $item_title; ?></strong></span>
                                    <p class="dashboard-activity-detail"><?php echo $project_title; ?></p>
                                <?php else: ?>
                                    <span class="dashboard-activity-action">You commented on <strong><?php echo $item_title; ?></strong></span>
                                    <p class="dashboard-activity-detail"><?php echo $project_title; ?></p>
                                <?php endif; ?>
                            </div>
                            <span class="dashboard-activity-time"><?php echo $activity_time; ?></span>
                        </a>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="dashboard-activity-empty">No recent activity.</p>
                <?php endif; ?>
            </div>
        </section>
    </div>
<?php endif; ?>

<?php if ($dashboard_error === '' && !$is_admin && !$is_manager): ?>
    <?php require BASE_PATH . '/includes/task_view_dialog.php'; ?>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
