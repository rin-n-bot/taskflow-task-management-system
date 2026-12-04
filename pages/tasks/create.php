<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireRole('manager');

$user_id = (int) $_SESSION['user_id'];
$errors = [];
$projects = [];
$positions = [];
$all_positions = [];
$members = [];
$all_members = [];
$allowed_projects = [];
$project_names = [];
$project_color_classes = [];
$project_id = 0;
$position_filter = null;
$assignee_ids = [];
$title = '';
$description = '';
$priority = 'medium';
$status = 'todo';
$due_date = '';
$is_modal_request = sanitize($_GET['modal'] ?? $_POST['modal'] ?? '') === '1';

try {
    $stmt = $pdo->prepare(
        "SELECT p.id, p.title, p.color
         FROM projects p
         JOIN project_members pm ON pm.project_id = p.id
         WHERE pm.user_id = ? AND pm.project_role = 'manager'
         ORDER BY p.title"
    );
    $stmt->execute([$user_id]);
    $projects = $stmt->fetchAll();

    foreach ($projects as $project) {
        $project_key = (int) $project['id'];
        $allowed_projects[$project_key] = true;
        $project_names[$project_key] = $project['title'];
        $project_color_classes[$project_key] = getProjectColorClass($project['color']);
    }

    $raw_project_id = $_POST['project_id'] ?? $_GET['project_id'] ?? null;
    $project_filter = filter_var(
        $raw_project_id,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $project_id = $project_filter === false ? 0 : (int) $project_filter;

    if (($project_id === 0 || !isset($allowed_projects[$project_id])) && !empty($projects)) {
        $project_id = (int) $projects[0]['id'];
    }

    $raw_position_filter = sanitize($_POST['position_id'] ?? $_GET['position_id'] ?? '');

    if ($raw_position_filter === '0') {
        $position_filter = 0;
    } elseif ($raw_position_filter !== '') {
        $validated_position_filter = filter_var(
            $raw_position_filter,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($validated_position_filter !== false) {
            $position_filter = (int) $validated_position_filter;
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyCsrf()) {
        $errors['general'] = 'Your session expired. Please refresh and try again.';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $project_filter = filter_var(
            $_POST['project_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        $project_id = $project_filter === false ? 0 : (int) $project_filter;

        $raw_position_filter = sanitize($_POST['position_id'] ?? '');
        $position_filter = $raw_position_filter === '0' ? 0 : null;

        if ($raw_position_filter !== '' && $raw_position_filter !== '0') {
            $validated_position_filter = filter_var(
                $raw_position_filter,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $position_filter = $validated_position_filter === false
                ? null
                : (int) $validated_position_filter;
        }

        $title = sanitize($_POST['title'] ?? '');
        $description = sanitize($_POST['description'] ?? '');
        $priority = sanitize($_POST['priority'] ?? '');
        $status = 'todo';
        $due_date = sanitize($_POST['due_date'] ?? '');

        $assignee_check = validateTaskAssignees($pdo, $project_id, $_POST['assigned_to'] ?? []);
        $assignee_ids = $assignee_check['assignee_ids'];
        $task_data = $_POST;
        $task_data['status'] = 'todo';
        $errors = array_merge(validateTask($task_data), $assignee_check['errors']);

        if ($project_id > 0 && !isset($allowed_projects[$project_id])) {
            $errors['project_id'] = 'Choose a valid project.';
        } elseif ($project_id > 0) {
            requireProjectAccess(
                $project_id,
                ['manager'],
                '/pages/tasks/index.php?msg=notfound'
            );
        }

        if (empty($errors)) {
            $pdo->beginTransaction();

            // Each selected project member receives a separate task row.
            $stmt = $pdo->prepare(
                'INSERT INTO tasks
                    (project_id, assigned_to, created_by, title, description, priority, status, due_date)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );

            foreach ($assignee_ids as $assignee_id) {
                $stmt->execute([
                    $project_id,
                    $assignee_id,
                    $user_id,
                    $title,
                    $description,
                    $priority,
                    $status,
                    $due_date,
                ]);
            }

            markProjectActive($pdo, $project_id);

            $pdo->commit();
            header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=created');
            exit;
        }
    }

    if ($project_id > 0 && isset($allowed_projects[$project_id])) {
        requireProjectAccess(
            $project_id,
            ['manager'],
            '/pages/tasks/index.php?msg=notfound'
        );

        if ($is_modal_request) {
            $position_stmt = $pdo->prepare(
                "SELECT id, project_id, title
                 FROM positions
                 WHERE project_id IN (
                     SELECT project_id
                     FROM project_members
                     WHERE user_id = ? AND project_role = 'manager'
                 )
                 ORDER BY project_id, title"
            );
            $position_stmt->execute([$user_id]);
            $all_positions = $position_stmt->fetchAll();

            foreach ($all_positions as $position) {
                if ((int) $position['project_id'] === $project_id) {
                    $positions[] = $position;
                }
            }
        } else {
            // The filter lists this project's positions only, never another project's.
            $stmt = $pdo->prepare(
                'SELECT id, title FROM positions WHERE project_id = ? ORDER BY title'
            );
            $stmt->execute([$project_id]);
            $positions = $stmt->fetchAll();
        }

        if ($position_filter !== null && $position_filter > 0) {
            $position_ids = array_map('intval', array_column($positions, 'id'));

            if (!in_array($position_filter, $position_ids, true)) {
                $position_filter = null;
            }
        }

        if ($is_modal_request) {
            $member_stmt = $pdo->prepare(
                "SELECT pm.project_id, u.id, u.name, u.avatar, pm.position_id, p.title AS position_title
                 FROM project_members pm
                 JOIN users u ON u.id = pm.user_id
                 LEFT JOIN positions p ON p.id = pm.position_id AND p.project_id = pm.project_id
                 WHERE pm.project_role = 'member'
                   AND pm.project_id IN (
                       SELECT project_id
                       FROM project_members
                       WHERE user_id = ? AND project_role = 'manager'
                   )
                 ORDER BY pm.project_id, u.name"
            );
            $member_stmt->execute([$user_id]);
            $all_members = $member_stmt->fetchAll();

            foreach ($all_members as $member) {
                if ((int) $member['project_id'] !== $project_id) {
                    continue;
                }

                if ($position_filter === 0 && $member['position_id'] !== null) {
                    continue;
                }

                if ($position_filter !== null
                    && $position_filter > 0
                    && (int) $member['position_id'] !== $position_filter) {
                    continue;
                }

                $members[] = $member;
            }
        } else {
            $sql = "SELECT u.id, u.name, u.avatar, pm.position_id, p.title AS position_title
                    FROM project_members pm
                    JOIN users u ON u.id = pm.user_id
                    LEFT JOIN positions p ON p.id = pm.position_id AND p.project_id = pm.project_id
                    WHERE pm.project_id = ? AND pm.project_role = 'member'";
            $params = [$project_id];

            if ($position_filter === 0) {
                $sql .= ' AND pm.position_id IS NULL';
            } elseif ($position_filter !== null) {
                $sql .= ' AND pm.position_id = ?';
                $params[] = $position_filter;
            }

            $sql .= ' ORDER BY u.name';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $members = $stmt->fetchAll();
        }
    }
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    logError($e->getMessage());
    $errors['general'] = 'Something went wrong. Please try again.';
}

$priorities = taskPriorities();
$priority_label = $priorities[$priority] ?? 'Choose priority';
$position_label = $position_filter === 0 ? 'No position' : 'All positions';

if ($position_filter !== null && $position_filter > 0) {
    foreach ($positions as $position) {
        if ((int) $position['id'] === $position_filter) {
            $position_label = $position['title'];
            break;
        }
    }
}

$available_members = $is_modal_request ? $all_members : $members;

$page_title = 'New task';
if ($is_modal_request):
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New task | Task Flow</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo filemtime(BASE_PATH . '/assets/css/style.css'); ?>">
    <script src="<?php echo BASE_URL; ?>/assets/js/action-dialog.js?v=<?php echo filemtime(BASE_PATH . '/assets/js/action-dialog.js'); ?>" defer></script>
</head>
<body class="<?php echo (isset($_COOKIE['theme']) && $_COOKIE['theme'] === 'dark') ? 'theme-dark' : 'theme-light'; ?> task-create-modal-page task-create-task-modal-page">
    <main class="task-create-embedded">
<?php else: ?>
    <?php require_once BASE_PATH . '/includes/header.php'; ?>
<?php endif; ?>

<?php if (!$is_modal_request): ?>
    <div class="page-head">
        <div>
            <h1>New task</h1>
            <p>Choose a project, add the task details, and assign it to project members.</p>
        </div>
    </div>
<?php endif; ?>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if (empty($projects)): ?>
                <p class="empty"><?php echo emptyStateIconMarkup(); ?>There are no projects you can add tasks to yet.</p>
<?php else: ?>
    <div class="task-create-layout">
    <?php if (!$is_modal_request): ?>
        <form method="get" action="<?php echo BASE_URL; ?>/pages/tasks/create.php" class="toolbar task-create-filter">
            <div class="field">
                <label for="project_id">Project</label>
                <select id="project_id" name="project_id">
                    <option value="0">Select project</option>
                    <?php foreach ($projects as $project): ?>
                        <option value="<?php echo (int) $project['id']; ?>" <?php echo $project_id === (int) $project['id'] ? 'selected' : ''; ?>>
                            <?php echo e($project['title']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="position_id">Member position</label>
                <select id="position_id" name="position_id">
                    <option value="">All positions</option>
                    <option value="0" <?php echo $position_filter === 0 ? 'selected' : ''; ?>>No position</option>
                    <?php foreach ($positions as $position): ?>
                        <option value="<?php echo (int) $position['id']; ?>" <?php echo $position_filter === (int) $position['id'] ? 'selected' : ''; ?>>
                            <?php echo e($position['title']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <button type="submit" class="btn btn-primary task-create-filter-submit">
                <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                    <path d="M3 4h14l-5.5 6v5l-3 1v-6L3 4Z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"></path>
                </svg>
                Filter
            </button>
        </form>
    <?php endif; ?>

    <?php if ($project_id > 0 && isset($allowed_projects[$project_id])): ?>
        <section class="panel task-create-panel">
        <div class="panel-head">
            <div>
                <h2>Task details</h2>
                <p><?php echo e($project_names[$project_id]); ?> · Select one or more members</p>
            </div>
        </div>
        <div class="panel-body">
        <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/create.php<?php echo $is_modal_request ? '?modal=1' : ''; ?>" class="task-create-form">
            <?php echo csrfField(); ?>
            <?php if ($is_modal_request): ?><input type="hidden" name="modal" value="1"><?php endif; ?>
            <input type="hidden" name="project_id" value="<?php echo $project_id; ?>">
            <input type="hidden" name="position_id" value="<?php echo e($position_filter === null ? '' : (string) $position_filter); ?>">

            <?php if (isset($errors['project_id'])): ?>
                <span class="error"><?php echo e($errors['project_id']); ?></span>
            <?php endif; ?>

            <div class="field task-assignee-field<?php echo isset($errors['assigned_to']) ? ' has-error' : ''; ?>">
                <span<?php echo $is_modal_request ? ' class="sr-only"' : ''; ?>>Assignees</span>
                <?php if (empty($available_members)): ?>
                                    <p class="empty"><?php echo emptyStateIconMarkup(); ?>No members match this project and position.</p>
                <?php else: ?>
                    <details class="task-assignee-picker<?php echo $is_modal_request ? ' task-create-picker' : ''; ?>">
                        <summary class="task-assignee-trigger<?php echo $is_modal_request ? ' task-create-picker-trigger' : ''; ?>">
                            <span class="task-assignee-empty-label">Assign members</span>
                            <span class="task-assignee-selected-label" data-assignee-summary>Members selected</span>
                            <?php if (!$is_modal_request): ?>
                                <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                    <path d="m5 7.5 5 5 5-5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
                                </svg>
                            <?php endif; ?>
                        </summary>
                        <div class="task-assignee-menu<?php echo $is_modal_request ? ' task-create-picker-menu' : ''; ?>">
                            <?php if ($is_modal_request): ?>
                                <input class="task-create-picker-search" type="search" placeholder="Search members" aria-label="Search members" data-picker-search>
                            <?php endif; ?>
                            <?php foreach ($available_members as $member): ?>
                                <?php
                                $member_project_id = isset($member['project_id']) ? (int) $member['project_id'] : $project_id;
                                $member_position_id = $member['position_id'] === null ? '0' : (string) (int) $member['position_id'];
                                $show_member = $member_project_id === $project_id
                                    && ($position_filter === null
                                        || ($position_filter === 0 && $member_position_id === '0')
                                        || ($position_filter > 0 && (int) $member_position_id === $position_filter));
                                ?>
                                <label class="task-assignee-option" data-picker-option data-member-project="<?php echo $member_project_id; ?>" data-member-position="<?php echo e($member_position_id); ?>"<?php echo $is_modal_request && !$show_member ? ' hidden' : ''; ?>>
                                    <input type="checkbox" name="assigned_to[]" value="<?php echo (int) $member['id']; ?>" <?php echo in_array((int) $member['id'], $assignee_ids, true) ? 'checked' : ''; ?>>
                                    <?php echo userAvatarMarkup($member['name'], $member['avatar']); ?>
                                    <span class="task-assignee-copy">
                                        <span class="task-assignee-name"><?php echo e($member['name']); ?></span>
                                        <span class="task-assignee-position"><?php echo e($member['position_title'] ?? 'No position'); ?></span>
                                    </span>
                                    <svg class="task-assignee-check" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="m4 10 4 4 8-8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                                    </svg>
                                </label>
                            <?php endforeach; ?>
                            <?php if ($is_modal_request): ?>
                                <span class="task-create-picker-empty"<?php echo empty($members) ? '' : ' hidden'; ?> data-picker-empty>No members match this project and position.</span>
                            <?php endif; ?>
                        </div>
                    </details>
                <?php endif; ?>
                <?php if (isset($errors['assigned_to'])): ?>
                    <span class="error"><?php echo e($errors['assigned_to']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field task-title-field<?php echo isset($errors['title']) ? ' has-error' : ''; ?>">
                <input type="text" id="title" name="title" maxlength="150" value="<?php echo e($title); ?>" placeholder="Task name" aria-label="Task name"<?php echo $is_modal_request ? ' autofocus' : ''; ?>>
                <?php if (isset($errors['title'])): ?>
                    <span class="error"><?php echo e($errors['title']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field task-description-field<?php echo isset($errors['description']) ? ' has-error' : ''; ?>">
                <textarea id="description" name="description" maxlength="1000" placeholder="Add a description... (optional)" aria-label="Description (optional)"><?php echo e($description); ?></textarea>
                <?php if (isset($errors['description'])): ?>
                    <span class="error"><?php echo e($errors['description']); ?></span>
                <?php endif; ?>
            </div>

            <div class="task-create-properties">
                <?php if ($is_modal_request): ?>
                    <details class="task-create-picker task-create-project-picker">
                        <summary class="task-create-picker-trigger" aria-label="Choose project">
                            <span class="task-project-dot <?php echo e($project_color_classes[$project_id]); ?>" data-project-trigger-dot aria-hidden="true"></span>
                            <span class="task-create-project-name" data-picker-label><?php echo e($project_names[$project_id]); ?></span>
                        </summary>
                        <div class="task-create-picker-menu">
                            <input class="task-create-picker-search" type="search" placeholder="Move to project..." aria-label="Search projects" data-picker-search>
                            <div class="task-create-picker-options">
                                <?php foreach ($projects as $project): ?>
                                    <?php $option_project_id = (int) $project['id']; ?>
                                    <button type="button" class="task-create-picker-option" data-picker-option data-project-option data-project-id="<?php echo $option_project_id; ?>" data-project-title="<?php echo e($project['title']); ?>" data-project-color="<?php echo e($project_color_classes[$option_project_id]); ?>"<?php echo $project_id === $option_project_id ? ' aria-current="true"' : ''; ?>>
                                        <span class="task-project-dot <?php echo e($project_color_classes[$option_project_id]); ?>" aria-hidden="true"></span>
                                        <span><?php echo e($project['title']); ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                            <span class="task-create-picker-empty" hidden data-picker-empty>No projects found.</span>
                        </div>
                    </details>
                    <details class="task-create-picker task-create-position-picker">
                        <summary class="task-create-picker-trigger" aria-label="Filter members by position">
                            <span data-picker-label><?php echo e($position_label); ?></span>
                        </summary>
                        <div class="task-create-picker-menu">
                            <div class="task-create-picker-options">
                                <button type="button" class="task-create-picker-option" data-picker-option data-position-option data-position-value="" data-project-id="all"<?php echo $position_filter === null ? ' aria-current="true"' : ''; ?>>All positions</button>
                                <button type="button" class="task-create-picker-option" data-picker-option data-position-option data-position-value="0" data-project-id="all"<?php echo $position_filter === 0 ? ' aria-current="true"' : ''; ?>>No position</button>
                                <?php foreach ($all_positions as $position): ?>
                                    <button type="button" class="task-create-picker-option" data-picker-option data-position-option data-position-value="<?php echo (int) $position['id']; ?>" data-project-id="<?php echo (int) $position['project_id']; ?>"<?php echo (int) $position['project_id'] === $project_id && $position_filter === (int) $position['id'] ? ' aria-current="true"' : ''; ?>>
                                        <?php echo e($position['title']); ?>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </details>
                <?php endif; ?>
                <?php if (!$is_modal_request): ?>
                    <div class="field task-create-property-chip">
                        <span>Status</span>
                        <span class="badge-todo">To do</span>
                    </div>
                <?php endif; ?>
                <?php if ($is_modal_request): ?>
                    <details class="task-create-picker task-create-priority-picker<?php echo isset($errors['priority']) ? ' has-error' : ''; ?>">
                        <summary class="task-create-picker-trigger" aria-label="Choose priority">
                            <span class="task-priority-mark task-priority-mark-<?php echo e(array_key_exists($priority, $priorities) ? $priority : 'medium'); ?>" data-priority-trigger-mark aria-hidden="true"><i></i><i></i><i></i></span>
                            <span data-priority-label><?php echo e($priority_label); ?></span>
                        </summary>
                        <div class="task-create-picker-menu">
                            <div class="task-create-picker-options">
                                <?php foreach ($priorities as $value => $label): ?>
                                    <label class="task-create-picker-option" data-picker-option>
                                        <input type="radio" name="priority" value="<?php echo e($value); ?>" <?php echo $priority === $value ? 'checked' : ''; ?>>
                                        <span class="task-priority-mark task-priority-mark-<?php echo e($value); ?>" aria-hidden="true"><i></i><i></i><i></i></span>
                                        <span data-priority-option-label><?php echo e($label); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php if (isset($errors['priority'])): ?><span class="error"><?php echo e($errors['priority']); ?></span><?php endif; ?>
                    </details>
                    <div class="task-create-picker task-create-date-picker<?php echo isset($errors['due_date']) ? ' has-error' : ''; ?>">
                        <input class="task-create-date-input" type="date" id="due_date" name="due_date" value="<?php echo e($due_date); ?>" data-due-date aria-label="Due date">
                        <button type="button" class="task-create-date-clear" data-clear-date hidden>Clear date</button>
                        <?php if (isset($errors['due_date'])): ?><span class="error"><?php echo e($errors['due_date']); ?></span><?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="field task-create-property-chip<?php echo isset($errors['priority']) ? ' has-error' : ''; ?>">
                        <label for="priority">Priority</label>
                        <select id="priority" name="priority">
                            <?php foreach ($priorities as $value => $label): ?>
                                <option value="<?php echo e($value); ?>" <?php echo $priority === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (isset($errors['priority'])): ?><span class="error"><?php echo e($errors['priority']); ?></span><?php endif; ?>
                    </div>
                    <div class="field task-create-property-chip<?php echo isset($errors['due_date']) ? ' has-error' : ''; ?>">
                        <label for="due_date">Due date</label>
                        <input type="date" id="due_date" name="due_date" value="<?php echo e($due_date); ?>">
                        <?php if (isset($errors['due_date'])): ?><span class="error"><?php echo e($errors['due_date']); ?></span><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="task-create-actions">
                <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php">Cancel</a>
                <button type="submit" class="btn btn-primary">Create task</button>
            </div>
        </form>
        </div>
        </section>
    <?php elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($errors['project_id'])): ?>
        <div class="alert-error"><?php echo e($errors['project_id']); ?></div>
    <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($is_modal_request): ?>
    </main>
</body>
</html>
<?php else: ?>
    <?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
<?php endif; ?>
