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

// Priority supports checking multiple boxes at once; ignore values outside the allowed list.
$raw_priorities = $_GET['priority'] ?? [];

if (!is_array($raw_priorities)) {
    $raw_priorities = $raw_priorities === '' ? [] : [$raw_priorities];
}

$selected_priorities = [];

foreach ($raw_priorities as $raw_priority) {
    if (!is_scalar($raw_priority)) {
        continue;
    }

    $clean_priority = sanitize((string) $raw_priority);

    if (isset($priorities[$clean_priority]) && !in_array($clean_priority, $selected_priorities, true)) {
        $selected_priorities[] = $clean_priority;
    }
}

$project_filter = filter_var(
    $_GET['project_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$project_id = $project_filter === false ? 0 : (int) $project_filter;
$keyword = sanitize($_GET['keyword'] ?? '');
$due_date = '';
$raw_due_date = $_GET['due_date'] ?? '';

if (is_string($raw_due_date) && $raw_due_date !== '') {
    $parsed_due_date = DateTime::createFromFormat('Y-m-d', $raw_due_date);

    if ($parsed_due_date !== false && $parsed_due_date->format('Y-m-d') === $raw_due_date) {
        $due_date = $raw_due_date;
    }
}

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

// Ignore status values that are not in the allowed list.
if (!isset($statuses[$status])) {
    $status = '';
}

// The review queue is the same list with the review filter on; it changes the page's job, not its URL.
$is_review_queue = $status === 'in_review' && ($is_admin || $is_manager);

$tasks = [];
$projects = [];
$members = [];
$project_info = null;
$db_error = '';

try {
    $sql = 'SELECT t.id, t.title, t.description, t.priority, t.status, t.due_date,
                   t.created_at, t.assigned_to, t.project_id,
                   (t.due_date < CURDATE() AND t.status <> \'done\') AS is_overdue,
                   p.title AS project_title, p.color AS project_color, u.name AS assignee_name,
                   u.avatar AS assignee_avatar,
                   creator.name AS creator_name, creator.avatar AS creator_avatar,
                   (SELECT COUNT(*) FROM comments cm WHERE cm.task_id = t.id) AS comment_count,
                   (SELECT COUNT(*) FROM submission_files sf
                    JOIN submissions s ON s.id = sf.submission_id
                    WHERE s.task_id = t.id AND s.status = \'submitted\') AS file_count,
                   (SELECT COUNT(*) FROM submission_files df
                    JOIN submissions ds ON ds.id = df.submission_id
                    WHERE ds.task_id = t.id AND ds.user_id = t.assigned_to AND ds.status = \'draft\') AS draft_file_count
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

    if ($due_date !== '') {
        $where[] = 't.due_date = ?';
        $params[] = $due_date;
    }

    if ($status !== '') {
        $where[] = 't.status = ?';
        $params[] = $status;
    }

    if (!empty($selected_priorities)) {
        $placeholders = implode(', ', array_fill(0, count($selected_priorities), '?'));
        $where[] = 't.priority IN (' . $placeholders . ')';

        foreach ($selected_priorities as $selected_priority) {
            $params[] = $selected_priority;
        }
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
        $projects = $pdo->query('SELECT id, title, color FROM projects ORDER BY title')->fetchAll();
        $members = $pdo->query(
            "SELECT u.id, u.name, u.avatar,
                    GROUP_CONCAT(DISTINCT p.title ORDER BY p.title SEPARATOR ', ') AS position_title
             FROM users u
             LEFT JOIN project_members pm ON pm.user_id = u.id AND pm.project_role = 'member'
             LEFT JOIN positions p ON p.id = pm.position_id
             WHERE u.role = 'member'
             GROUP BY u.id, u.name, u.avatar
             ORDER BY u.name"
        )->fetchAll();
    } else {
        $project_role = $is_manager ? 'manager' : 'member';
        $stmt = $pdo->prepare(
            'SELECT p.id, p.title, p.color
             FROM projects p
             JOIN project_members pm ON pm.project_id = p.id
             WHERE pm.user_id = ? AND pm.project_role = ?
             ORDER BY p.title'
        );
        $stmt->execute([$user_id, $project_role]);
        $projects = $stmt->fetchAll();

        if ($is_manager) {
            $stmt = $pdo->prepare(
                "SELECT u.id, u.name, u.avatar,
                        GROUP_CONCAT(DISTINCT p.title ORDER BY p.title SEPARATOR ', ') AS position_title
                 FROM users u
                 JOIN project_members pm ON pm.user_id = u.id
                 LEFT JOIN positions p ON p.id = pm.position_id
                 WHERE pm.project_role = 'member'
                   AND pm.project_id IN (SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager')
                 GROUP BY u.id, u.name, u.avatar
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

    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $db_error = 'Something went wrong. Please try again.';
}

$project_filter_label = $project_id > 0 ? 'Selected project' : 'All projects';
$project_filter_color = '';

foreach ($projects as $project) {
    if ((int) $project['id'] === $project_id) {
        $project_filter_label = $project['title'];
        $project_filter_color = getProjectColorClass($project['color']);
        break;
    }
}

$selected_assignee = null;

foreach ($members as $member) {
    if ((int) $member['id'] === $assignee_id) {
        $selected_assignee = $member;
        break;
    }
}

$task_groups = [
    'Overdue' => [],
    'Due today' => [],
    'Upcoming' => [],
    'Completed' => [],
];
$today = date('Y-m-d');

foreach ($tasks as $task) {
    $task['due_date_label'] = formatTaskDueDateLabel($task['due_date']);

    if ($task['status'] === 'done') {
        $task_groups['Completed'][] = $task;
        continue;
    }

    if ((int) $task['is_overdue'] === 1) {
        $task_groups['Overdue'][] = $task;
    } elseif ($task['due_date'] === $today) {
        $task_groups['Due today'][] = $task;
    } else {
        $task_groups['Upcoming'][] = $task;
    }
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
    'approved' => 'Task approved.',
    'returned' => 'Task returned to the member.',
];

$code = sanitize($_GET['msg'] ?? '');
$problem = $problems[$code] ?? '';
$success_messages = ['created', 'updated', 'deleted', 'approved', 'returned'];
$admin_override_task_id = filter_var($_GET['override_task'] ?? null, FILTER_VALIDATE_INT);
$admin_override_action = sanitize($_GET['override_action'] ?? '');
$admin_override_errors = null;
$admin_review_reason = '';

if ($is_admin
    && $is_review_queue
    && $admin_override_task_id !== false
    && isset($_SESSION['review_errors']['task_id'])
    && (int) $_SESSION['review_errors']['task_id'] === (int) $admin_override_task_id
    && ($_SESSION['review_errors']['action'] ?? '') === $admin_override_action
    && in_array($admin_override_action, ['approve', 'return'], true)) {
    $admin_override_errors = $_SESSION['review_errors'];
    $admin_review_reason = $_SESSION['review_reason'] ?? '';
    unset($_SESSION['review_errors'], $_SESSION['review_reason']);
}

$has_filters = $status !== '' || !empty($selected_priorities)
    || $project_id > 0 || $assignee_id > 0 || $due_date !== '' || $keyword !== '';
$active_filters = [];

if ($status !== '') {
    $active_filters[] = ['type' => 'status', 'value' => $status, 'label' => $statuses[$status]];
}

foreach ($selected_priorities as $selected_priority) {
    $active_filters[] = ['type' => 'priority', 'value' => $selected_priority, 'label' => $priorities[$selected_priority]];
}

foreach ($projects as $project) {
    if ((int) $project['id'] === $project_id) {
        $active_filters[] = ['type' => 'project', 'value' => $project_id, 'label' => $project['title']];
        break;
    }
}

foreach ($members as $member) {
    if ((int) $member['id'] === $assignee_id) {
        $active_filters[] = ['type' => 'assignee', 'value' => $assignee_id, 'label' => $member['name']];
        break;
    }
}

if ($due_date !== '') {
    $active_filters[] = [
        'type' => 'due_date',
        'value' => $due_date,
        'label' => 'Due ' . date('M j, Y', strtotime($due_date)),
    ];
}

if ($keyword !== '') {
    $active_filters[] = ['type' => 'keyword', 'value' => $keyword, 'label' => $keyword];
}



// The breadcrumb carries where the user is, so the page title never has to.
$breadcrumb = [['label' => 'Task Flow', 'url' => '/pages/dashboard.php']];

if ($project_info !== null) {
    if ($is_admin || $is_manager) {
        $breadcrumb[] = ['label' => $is_manager ? 'My teams' : 'Projects', 'url' => '/pages/projects/index.php'];
    }

    $breadcrumb[] = ['label' => $project_info['title'], 'url' => null];
} elseif ($is_review_queue) {
    $breadcrumb[] = ['label' => 'Tasks', 'url' => '/pages/tasks/index.php'];
}

$breadcrumb[] = ['label' => $is_review_queue ? 'Review queue' : 'Tasks', 'url' => null];

$page_title = $is_review_queue ? 'Review queue' : ($role === 'member' ? 'My tasks' : 'Tasks');
$main_class = 'task-list-page';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1><?php echo e($page_title); ?></h1>
    </div>
    <?php if ($is_manager): ?>
        <div class="page-actions">
            <button type="button" class="btn btn-primary" aria-haspopup="dialog" aria-controls="new-task-dialog"
                data-action-dialog="new-task-dialog"
                data-dialog-src="<?php echo BASE_URL; ?>/pages/tasks/create.php?modal=1<?php echo $project_id > 0 ? '&amp;project_id=' . $project_id : ''; ?>">
                <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <path d="M12 5v14M5 12h14"></path>
                </svg>
                New task
            </button>
        </div>
    <?php endif; ?>
</div>

<?php if ($problem !== ''): ?>
    <div class="<?php echo in_array($code, $success_messages, true) ? 'alert-success' : 'alert-error'; ?>"><?php echo e($problem); ?></div>
<?php endif; ?>

<?php if ($db_error !== ''): ?>
    <div class="alert-error"><?php echo e($db_error); ?></div>
<?php endif; ?>

<?php if ($project_info !== null && !$has_filters): ?>
    <section class="task-project-header">
        <div class="panel-body">
            <div class="row">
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

<section class="task-list-view" aria-label="Task list">
    <form method="get" action="<?php echo BASE_URL; ?>/pages/tasks/index.php" class="toolbar task-toolbar">
        <label class="task-search-control" for="keyword">
            <span class="task-search-icon" aria-hidden="true"></span>
            <input class="task-search-input" type="search" id="keyword" name="keyword" value="<?php echo e($keyword); ?>" placeholder="Search tasks">
        </label>
        <details class="task-filter">
            <summary class="btn">
                <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M4 5h16l-6.5 7.2V19l-3 1v-7.8L4 5Z"></path>
                </svg>
                Filter
            </summary>
            <div class="task-filter-popover">
                <p class="task-filter-title">Filter by</p>
                <div class="task-filter-grid">
                    <div class="field">
                        <span>Status</span>
                        <div class="row task-status-filter-options">
                            <label class="task-status-filter-option is-all"><input type="radio" name="status" value="" <?php echo $status === '' ? 'checked' : ''; ?>> All</label>
                            <?php foreach ($statuses as $value => $label): ?>
                                <label class="task-status-filter-option">
                                    <input type="radio" name="status" value="<?php echo e($value); ?>" <?php echo $status === $value ? 'checked' : ''; ?>>
                                    <span class="task-status-mark task-status-mark-<?php echo e(str_replace('_', '-', $value)); ?>" aria-hidden="true"></span>
                                    <span><?php echo e($label); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="field">
                        <span>Priority</span>
                        <div class="row task-priority-filter-options">
                            <?php foreach ($priorities as $value => $label): ?>
                                <label>
                                    <input type="checkbox" name="priority[]" value="<?php echo e($value); ?>" <?php echo in_array($value, $selected_priorities, true) ? 'checked' : ''; ?>>
                                    <span class="task-priority-mark task-priority-mark-<?php echo e($value); ?>" aria-hidden="true"><i></i><i></i><i></i></span>
                                    <span><?php echo e($label); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="task-filter-select-row">
                        <div class="field">
                            <span>Project</span>
                            <input type="hidden" id="project_id" name="project_id" value="<?php echo $project_id; ?>">
                            <details class="task-create-picker task-filter-picker task-filter-project-picker">
                                <summary class="task-create-picker-trigger" aria-label="Filter by project">
                                    <span class="task-project-dot<?php echo $project_filter_color !== '' ? ' ' . e($project_filter_color) : ''; ?>" data-filter-project-dot aria-hidden="true"<?php echo $project_filter_color !== '' ? '' : ' hidden'; ?>></span>
                                    <span data-filter-project-label><?php echo e($project_filter_label); ?></span>
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="m5 7.5 5 5 5-5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
                                    </svg>
                                </summary>
                                <div class="task-create-picker-menu">
                                    <input class="task-create-picker-search" type="search" placeholder="Search projects" aria-label="Search projects" data-filter-project-search>
                                    <div class="task-create-picker-options">
                                        <button type="button" class="task-create-picker-option" data-filter-project-option data-project-id="0" data-project-title="All projects" data-project-color=""<?php echo $project_id === 0 ? ' aria-current="true"' : ''; ?>>All projects</button>
                                        <?php foreach ($projects as $project): ?>
                                            <?php $option_project_id = (int) $project['id']; ?>
                                            <?php $option_project_color = getProjectColorClass($project['color']); ?>
                                            <button type="button" class="task-create-picker-option" data-filter-project-option data-project-id="<?php echo $option_project_id; ?>" data-project-title="<?php echo e($project['title']); ?>" data-project-color="<?php echo e($option_project_color); ?>"<?php echo $project_id === $option_project_id ? ' aria-current="true"' : ''; ?>>
                                                <span class="task-project-dot <?php echo e($option_project_color); ?>" aria-hidden="true"></span>
                                                <span><?php echo e($project['title']); ?></span>
                                            </button>
                                        <?php endforeach; ?>
                                    </div>
                                    <span class="task-create-picker-empty" hidden data-filter-project-empty>No projects found.</span>
                                </div>
                            </details>
                        </div>
                        <?php if ($is_admin || $is_manager): ?>
                            <div class="field">
                                <span>Assignee</span>
                                <input type="hidden" id="assignee_id" name="assignee_id" value="<?php echo $assignee_id; ?>">
                                <details class="task-assignee-picker task-filter-picker task-filter-assignee-picker<?php echo $assignee_id > 0 ? ' is-assigned' : ''; ?>">
                                    <summary class="task-assignee-trigger" aria-label="Filter by assignee">
                                        <span class="task-assignee-empty-label">All members</span>
                                        <span class="task-assignee-selected-label" data-filter-assignee-summary>
                                            <?php if ($selected_assignee): ?>
                                                <span class="task-assignee-selected-member">
                                                    <?php echo userAvatarMarkup($selected_assignee['name'], $selected_assignee['avatar']); ?>
                                                    <span class="task-assignee-selected-name"><?php echo e($selected_assignee['name']); ?></span>
                                                </span>
                                            <?php elseif ($assignee_id > 0): ?>
                                                Selected member
                                            <?php endif; ?>
                                        </span>
                                        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                            <path d="m5 7.5 5 5 5-5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
                                        </svg>
                                    </summary>
                                    <div class="task-assignee-menu">
                                        <input class="task-create-picker-search" type="search" placeholder="Search members" aria-label="Search members" data-filter-assignee-search>
                                        <div class="task-filter-assignee-options" role="radiogroup" aria-label="Filter by assignee">
                                            <button type="button" class="task-create-picker-option" role="radio" aria-checked="<?php echo $assignee_id === 0 ? 'true' : 'false'; ?>" tabindex="<?php echo $assignee_id === 0 ? '0' : '-1'; ?>" data-filter-assignee-option data-assignee-id="0"<?php echo $assignee_id === 0 ? ' aria-current="true"' : ''; ?>>All members</button>
                                            <?php foreach ($members as $member): ?>
                                                <?php $member_id = (int) $member['id']; ?>
                                                <button type="button" class="task-assignee-option task-filter-assignee-option" role="radio" aria-checked="<?php echo $assignee_id === $member_id ? 'true' : 'false'; ?>" tabindex="<?php echo $assignee_id === $member_id ? '0' : '-1'; ?>" data-filter-assignee-option data-assignee-id="<?php echo $member_id; ?>"<?php echo $assignee_id === $member_id ? ' aria-current="true"' : ''; ?>>
                                                    <span class="task-filter-assignee-indicator" aria-hidden="true"></span>
                                                    <?php echo userAvatarMarkup($member['name'], $member['avatar']); ?>
                                                    <span class="task-assignee-copy">
                                                        <span class="task-assignee-name"><?php echo e($member['name']); ?></span>
                                                        <span class="task-assignee-position"><?php echo e($member['position_title'] ?? 'No position'); ?></span>
                                                    </span>
                                                    <svg class="task-assignee-check" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                                        <path d="m4 10 4 4 8-8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                                                    </svg>
                                                </button>
                                            <?php endforeach; ?>
                                        </div>
                                        <span class="task-create-picker-empty" hidden data-filter-assignee-empty>No members found.</span>
                                    </div>
                                </details>
                            </div>
                        <?php endif; ?>
                        <div class="field">
                            <label for="due_date">Due date</label>
                            <input id="due_date" type="date" name="due_date" value="<?php echo e($due_date); ?>">
                        </div>
                        <button type="submit" class="btn btn-primary task-filter-apply">Apply filters</button>
                    </div>
                </div>
            </div>
        </details>
        <?php foreach ($active_filters as $active_filter): ?>
            <?php
            $remaining_filter_params = [];

            if ($keyword !== '' && $active_filter['type'] !== 'keyword') {
                $remaining_filter_params['keyword'] = $keyword;
            }

            if ($status !== '' && $active_filter['type'] !== 'status') {
                $remaining_filter_params['status'] = $status;
            }

            $remaining_priorities = [];

            foreach ($selected_priorities as $selected_priority) {
                if ($active_filter['type'] !== 'priority' || $active_filter['value'] !== $selected_priority) {
                    $remaining_priorities[] = $selected_priority;
                }
            }

            if (!empty($remaining_priorities)) {
                $remaining_filter_params['priority'] = $remaining_priorities;
            }

            if ($project_id > 0 && $active_filter['type'] !== 'project') {
                $remaining_filter_params['project_id'] = $project_id;
            }

            if ($assignee_id > 0 && $active_filter['type'] !== 'assignee') {
                $remaining_filter_params['assignee_id'] = $assignee_id;
            }

            if ($due_date !== '' && $active_filter['type'] !== 'due_date') {
                $remaining_filter_params['due_date'] = $due_date;
            }

            $remove_filter_url = BASE_URL . '/pages/tasks/index.php';

            if (!empty($remaining_filter_params)) {
                $remove_filter_url .= '?' . http_build_query($remaining_filter_params);
            }
            ?>
            <a class="task-active-filter" href="<?php echo e($remove_filter_url); ?>" aria-label="Remove filter: <?php echo e($active_filter['label']); ?>">
                <span><?php echo e($active_filter['label']); ?></span>
                <span class="task-active-filter-remove" aria-hidden="true">&times;</span>
            </a>
        <?php endforeach; ?>
    </form>

    <div class="task-list-main">
        <?php if ($db_error === '' && empty($tasks)): ?>
                        <p class="empty"><?php echo emptyStateIconMarkup(); ?><?php echo $is_review_queue ? 'Nothing is waiting for review.' : 'No tasks found.'; ?></p>
        <?php elseif (!empty($tasks)): ?>
            <?php
            $task_table_class = 'task-list-table';
            $task_table_class .= $project_id === 0 ? ' has-project-column' : ' is-project-filtered';
            $task_table_class .= $is_review_queue ? ' is-review-queue' : '';
            $task_table_class .= $role === 'member' ? ' is-member' : '';
            $task_table_class .= $is_manager ? ' is-manager' : '';
            ?>
            <div class="<?php echo e($task_table_class); ?>" role="table" aria-label="Tasks">
                <div class="task-list-columns" role="row">
                    <span role="columnheader">Task</span>
                    <span role="columnheader">Status</span>
                    <?php if ($role !== 'member'): ?>
                        <span role="columnheader">Assignee</span>
                    <?php endif; ?>
                    <?php if ($is_admin): ?>
                        <span role="columnheader">Created by</span>
                    <?php endif; ?>
                    <span role="columnheader">Priority</span>
                    <span role="columnheader">Due date</span>
                    <?php if ($project_id === 0): ?>
                        <span role="columnheader">Project</span>
                    <?php endif; ?>
                    <span role="columnheader" class="task-list-actions-heading sr-only">Actions</span>
                </div>
            <?php $first_task_group = true; ?>
            <?php foreach ($task_groups as $group_label => $group_tasks): ?>
                <?php if (!empty($group_tasks)): ?>
                    <details class="task-group" role="rowgroup" <?php echo $first_task_group || $group_label !== 'Completed' ? 'open' : ''; ?>>
                        <summary class="task-group-heading" role="row">
                            <span class="task-group-icon<?php echo $group_label === 'Overdue' ? ' task-group-icon-overdue' : ''; ?><?php echo $group_label === 'Due today' ? ' task-group-icon-today' : ''; ?><?php echo $group_label === 'Completed' ? ' task-group-icon-completed' : ''; ?>" aria-hidden="true">
                                <?php if ($group_label === 'Completed'): ?>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3.5a8.5 8.5 0 1 0 0 17 8.5 8.5 0 0 0 0-17ZM8.5 12l2.2 2.2 4.8-4.8"/></svg>
                                <?php else: ?>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6h16v15H4zM8 3v6M16 3v6M4 11h16"/></svg>
                                <?php endif; ?>
                            </span>
                            <span role="cell" class="task-group-label"><?php echo e($group_label); ?></span>
                            <span role="cell" class="task-group-count"><?php echo count($group_tasks); ?></span>
                        </summary>
                        <div class="task-list-rows" role="rowgroup">
                            <?php foreach ($group_tasks as $task): ?>
                                <div class="task-list-row" role="row" tabindex="0" aria-label="Open task details: <?php echo e($task['title']); ?>">
                                    <div class="task-list-cell task-title-cell" role="cell">
                                        <span class="task-row-id">#<?php echo (int) $task['id']; ?></span>
                                        <a class="task-title-link<?php echo $task['status'] === 'done' ? ' is-completed' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>" aria-haspopup="dialog" aria-controls="task-view-dialog" data-action-dialog="task-view-dialog" data-dialog-src="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>&amp;modal=1"><?php echo e($task['title']); ?></a>
                                        <?php if ($task['meta_label'] !== ''): ?>
                                            <span class="task-row-meta"><?php echo e($task['meta_label']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="task-list-cell task-status-cell" role="cell">
                                        <span class="task-status-mark task-status-mark-<?php echo e(str_replace('_', '-', $task['status'])); ?>" aria-hidden="true"></span>
                                        <span><?php echo e($statuses[$task['status']]); ?></span>
                                    </div>
                                    <?php if ($role !== 'member'): ?>
                                        <div class="task-list-cell task-person-cell" role="cell">
                                            <?php echo userAvatarMarkup($task['assignee_name'], $task['assignee_avatar']); ?>
                                            <span><?php echo e($task['assignee_name']); ?></span>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($is_admin): ?>
                                        <div class="task-list-cell task-creator-cell" role="cell">
                                            <?php if ($task['creator_name'] === null): ?>
                                                &mdash;
                                            <?php else: ?>
                                                <?php echo userAvatarMarkup($task['creator_name'], $task['creator_avatar']); ?>
                                                <span><?php echo e($task['creator_name']); ?></span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="task-list-cell task-priority-cell" role="cell">
                                        <span class="task-priority-mark task-priority-mark-<?php echo e($task['priority']); ?>" aria-hidden="true"><i></i><i></i><i></i></span>
                                        <span><?php echo e($priorities[$task['priority']]); ?></span>
                                    </div>
                                    <div class="task-list-cell task-due-cell<?php echo (int) $task['is_overdue'] === 1 ? ' is-overdue' : ''; ?>" role="cell" aria-label="Due date <?php echo e(date('M j, Y', strtotime($task['due_date']))); ?>">
                                        <span class="task-date-mark" aria-hidden="true"></span>
                                        <span><?php echo e($task['due_date_label']); ?></span>
                                    </div>
                                    <?php if ($project_id === 0): ?>
                                        <div class="task-list-cell task-project-cell" role="cell">
                                            <span class="task-project-dot <?php echo e(getProjectColorClass($task['project_color'])); ?>" aria-hidden="true"></span>
                                            <span><?php echo e($task['project_title']); ?></span>
                                        </div>
                                    <?php endif; ?>
                                    <div class="task-list-cell task-action-cell" role="cell">
                                        <?php if ($is_review_queue): ?>
                                            <?php if ($is_manager): ?>
                                                <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/review.php">
                                                    <?php echo csrfField(); ?>
                                                    <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
                                                    <input type="hidden" name="action" value="approve">
                                                    <input type="hidden" name="return" value="queue">
                                                    <button type="submit" class="btn btn-primary">
                                                        <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                            <path d="m5 12 4 4L19 6"></path>
                                                        </svg>
                                                        Approve
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <?php if (!$is_admin): ?>
                                            <button type="button" class="btn task-action-trigger" aria-label="Open actions for <?php echo e($task['title']); ?>" aria-haspopup="dialog" aria-controls="task-actions-<?php echo (int) $task['id']; ?>" data-action-dialog="task-actions-<?php echo (int) $task['id']; ?>">&#8942;</button>
                                            <dialog class="task-action-dialog" id="task-actions-<?php echo (int) $task['id']; ?>" aria-labelledby="task-actions-title-<?php echo (int) $task['id']; ?>">
                                                <div>
                                                    <header>
                                                        <h2 id="task-actions-title-<?php echo (int) $task['id']; ?>">Task actions</h2>
                                                        <form method="dialog">
                                                            <button type="submit" class="btn" aria-label="Close actions">&times;</button>
                                                        </form>
                                                    </header>
                                                    <p><?php echo e($task['title']); ?></p>
                                                    <div class="page-actions">
                                                        <?php if ($role === 'member' && $task['status'] === 'todo'): ?>
                                                            <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/view.php?id=<?php echo (int) $task['id']; ?>">
                                                                <?php echo csrfField(); ?>
                                                                <input type="hidden" name="action" value="start">
                                                                <button type="submit" class="btn btn-primary">Start task</button>
                                                            </form>
                                                        <?php elseif ($role === 'member' && $task['status'] === 'in_progress'): ?>
                                                            <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/submit.php?id=<?php echo (int) $task['id']; ?>">
                                                                <?php echo csrfField(); ?>
                                                                <input type="hidden" name="return" value="drawer">
                                                                <button type="submit" class="btn btn-primary" <?php echo (int) $task['draft_file_count'] === 0 ? 'disabled' : ''; ?>>Submit work</button>
                                                            </form>
                                                        <?php elseif ($is_manager): ?>
                                                            <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/edit.php?id=<?php echo (int) $task['id']; ?>">Edit</a>
                                                            <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/delete.php" onsubmit="return confirm('Delete this task and its related submissions and comments?');">
                                                                <?php echo csrfField(); ?>
                                                                <input type="hidden" name="id" value="<?php echo (int) $task['id']; ?>">
                                                                <button type="submit" class="btn btn-danger">Delete</button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            </dialog>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </details>
                    <?php $first_task_group = false; ?>
                <?php endif; ?>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

</section>

<?php require BASE_PATH . '/includes/task_view_dialog.php'; ?>

<?php if ($is_admin): ?>
    <dialog class="task-action-dialog task-override-dialog" id="admin-review-override-dialog" aria-labelledby="admin-review-override-title"<?php echo is_array($admin_override_errors) ? ' data-open-on-load' : ''; ?>>
        <div>
            <header>
                <h2 id="admin-review-override-title" data-override-title><?php echo $admin_override_action === 'return' ? 'Return work as Admin?' : 'Approve work as Admin?'; ?></h2>
            </header>
            <p data-override-notice><?php echo $admin_override_action === 'return' ? 'This action will be recorded in the Admin override log. The return note is shared with the member.' : 'This approval will be recorded in the Admin override log.'; ?></p>
            <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/review.php" data-admin-review-form>
                <?php echo csrfField(); ?>
                <input type="hidden" name="id" value="<?php echo isset($admin_override_task_id) ? (int) $admin_override_task_id : ''; ?>">
                <input type="hidden" name="action" value="<?php echo e($admin_override_action ?? 'approve'); ?>">
                <input type="hidden" name="return" value="queue">
                <input type="hidden" name="reason" value="<?php echo e($admin_review_reason); ?>">
                <?php if (is_array($admin_override_errors) && isset($admin_override_errors['reason'])): ?><span class="error"><?php echo e($admin_override_errors['reason']); ?></span><?php endif; ?>
                <div class="page-actions">
                    <button type="button" class="btn" data-dialog-close>Cancel</button>
                    <button type="submit" class="btn btn-primary" data-override-submit><?php echo $admin_override_action === 'return' ? 'Return to member' : 'Approve work'; ?></button>
                </div>
            </form>
        </div>
    </dialog>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
