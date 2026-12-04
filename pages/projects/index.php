<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$is_admin = (($_SESSION['role'] ?? '') === 'admin');

// Members do not see the projects page.
if (!$is_admin && ($_SESSION['role'] ?? '') !== 'manager') {
    header('Location: ' . BASE_URL . '/pages/dashboard.php?msg=forbidden');
    exit;
}

$user_id = (int) $_SESSION['user_id'];
$search = sanitize($_GET['q'] ?? '');
$project_status_options = getProjectStatusFilterOptions();
$status_filter = sanitize($_GET['status'] ?? '');
$allowed_project_statuses = array_keys($project_status_options);
$status_filter = in_array($status_filter, $allowed_project_statuses, true) ? $status_filter : '';
$projects = [];
$db_error = '';

try {
    $sql = "SELECT p.id, p.title, p.description, p.color, p.status, p.due_date, p.created_at,
                (p.due_date IS NOT NULL AND p.due_date < CURDATE() AND p.status = 'active') AS is_project_overdue,
                (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id) AS task_count,
                (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'done') AS done_count
            FROM projects p";
    $params = [];
    $conditions = [];

    // Managers only see the projects they manage; scoping happens in the query.
    if (!$is_admin) {
        $conditions[] = "p.id IN (SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager')";
        $params[] = $user_id;
    }

    if ($status_filter === 'not_started') {
        $conditions[] = "p.status = 'active' AND NOT EXISTS (SELECT 1 FROM tasks status_tasks WHERE status_tasks.project_id = p.id)";
    } elseif ($status_filter === 'in_progress') {
        $conditions[] = "p.status = 'active' AND EXISTS (SELECT 1 FROM tasks status_tasks WHERE status_tasks.project_id = p.id)";
    } elseif ($status_filter === 'completed') {
        $conditions[] = "p.status = 'completed'";
    }

    if ($search !== '') {
        $conditions[] = 'p.title LIKE ?';
        $params[] = '%' . $search . '%';
    }

    if (!empty($conditions)) {
        $sql .= ' WHERE ' . implode(' AND ', $conditions);
    }

    $sql .= ' ORDER BY p.created_at DESC, p.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $projects = $stmt->fetchAll();

    $member_stmt = $pdo->prepare(
        "SELECT pm.project_id, u.name, u.avatar
         FROM project_members pm
         JOIN users u ON u.id = pm.user_id
         WHERE pm.project_role = 'member'
           AND pm.project_id IN (
               SELECT p.id FROM projects p" . (!$is_admin
                   ? " WHERE p.id IN (SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager')"
                   : '') . '
           )
         ORDER BY pm.project_id, u.name'
    );
    $member_stmt->execute($is_admin ? [] : [$user_id]);
    $members_by_project = [];

    foreach ($member_stmt->fetchAll() as $project_member) {
        $members_by_project[(int) $project_member['project_id']][] = $project_member;
    }

    // Prepare the card values once, so the HTML only prints them.
    foreach ($projects as $index => $project) {
        $projects[$index]['members'] = $members_by_project[(int) $project['id']] ?? [];
        $projects[$index]['member_total'] = count($projects[$index]['members']);
        $projects[$index]['task_total'] = (int) $project['task_count'];
        $projects[$index]['done_total'] = (int) $project['done_count'];
        $projects[$index]['color_class'] = getProjectColorClass($project['color']);
        $projects[$index]['progress_percent'] = getProjectTaskProgressPercent(
            $projects[$index]['done_total'],
            $projects[$index]['task_total']
        );
        $projects[$index]['status_display'] = getProjectStatusDisplay(
            $project['status'],
            $projects[$index]['task_total']
        );
        $description = trim((string) $project['description']);
        $projects[$index]['description_snippet'] = mb_strlen($description) > 96
            ? mb_substr($description, 0, 96) . '…'
            : $description;
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $db_error = 'Something went wrong. Please try again.';
}

$notices = [
    'created' => 'Project created.',
    'updated' => 'Project updated.',
    'deleted' => 'Project deleted.',
    'completed' => 'Project marked complete.',
    'reopened' => 'Project reopened.',
];

$problems = [
    'notfound' => 'Project not found.',
    'csrf' => 'Your session expired. Please try again.',
    'db' => 'Something went wrong. Please try again.',
    'tasks_remaining' => 'Complete every task before marking this project complete.',
    'no_tasks' => 'Add at least one task before marking this project complete.',
    'confirm_required' => 'Confirm that unfinished tasks are intentionally being closed out or are no longer in scope.',
    'status_unchanged' => 'The project status has already changed. Refresh and try again.',
    'forbidden' => "You don't have access to that action.",
];

$code = sanitize($_GET['msg'] ?? '');
$notice = $notices[$code] ?? '';
$problem = $problems[$code] ?? '';
// Admins browse every project; a manager only ever sees the teams they run.
$page_title = $is_admin ? 'Projects' : 'Assigned Projects';
$main_class = 'project-list-page';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1><?php echo e($page_title); ?></h1>
        <p><?php echo $is_admin ? 'Keep track of project progress and deadlines.' : 'Keep track of your progress and deadlines.'; ?></p>
    </div>
    <div class="page-actions">
        <?php if ($is_admin): ?>
            <button type="button" class="btn btn-primary" aria-haspopup="dialog" aria-controls="new-project-dialog" data-action-dialog="new-project-dialog">
                <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <path d="M12 5v14M5 12h14"></path>
                </svg>
                New project
            </button>
        <?php endif; ?>
    </div>
</div>

<?php if ($notice !== ''): ?>
    <div class="alert-success"><?php echo e($notice); ?></div>
<?php endif; ?>

<?php if ($problem !== ''): ?>
    <div class="alert-error"><?php echo e($problem); ?></div>
<?php endif; ?>

<?php if ($db_error !== ''): ?>
    <div class="alert-error"><?php echo e($db_error); ?></div>
<?php endif; ?>

<form method="get" action="<?php echo BASE_URL; ?>/pages/projects/index.php" class="toolbar task-toolbar" role="search">
    <label class="task-search-control" for="q">
        <span class="task-search-icon" aria-hidden="true"></span>
        <input class="task-search-input" type="search" id="q" name="q" value="<?php echo e($search); ?>" placeholder="Search projects" aria-label="Search projects">
    </label>
    <input type="hidden" name="status" value="<?php echo e($status_filter); ?>">
    <details class="project-status-dropdown">
        <summary class="project-status-trigger" aria-label="Filter projects by status">
            <?php echo e($project_status_options[$status_filter]); ?>
        </summary>
        <div class="project-status-menu">
            <?php foreach ($project_status_options as $status_option => $status_label): ?>
                <?php
                $filter_query = [];
                if ($search !== '') {
                    $filter_query['q'] = $search;
                }
                if ($status_option !== '') {
                    $filter_query['status'] = $status_option;
                }
                $status_url = BASE_URL . '/pages/projects/index.php';
                if (!empty($filter_query)) {
                    $status_url .= '?' . http_build_query($filter_query);
                }
                ?>
                <a class="project-status-option" href="<?php echo e($status_url); ?>"<?php echo $status_filter === $status_option ? ' aria-current="true"' : ''; ?>>
                    <?php echo e($status_label); ?>
                </a>
            <?php endforeach; ?>
        </div>
    </details>
</form>

<?php if ($db_error === '' && empty($projects)): ?>
                    <p class="empty"><?php echo emptyStateIconMarkup(); ?>No projects found.</p>
<?php elseif (!empty($projects)): ?>
    <div class="card-grid">
        <?php foreach ($projects as $project): ?>
            <article class="card">
                <a class="project-card-open" href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo (int) $project['id']; ?>" aria-label="Open project: <?php echo e($project['title']); ?>"></a>
                <div class="card-body">
                    <div class="project-card-title-row">
                        <h2><span class="dashboard-project-progress-icon project-card-icon <?php echo e($project['color_class']); ?>" aria-hidden="true"><?php echo $nav_icons['folder']; ?></span><?php echo e($project['title']); ?></h2>
                        <span class="card-tag project-card-status <?php echo e($project['status_display']['class']); ?>">
                            <?php echo e($project['status_display']['label']); ?>
                        </span>
                        <?php if ($is_admin): ?>
                            <button type="button" class="card-more" aria-label="Open actions for <?php echo e($project['title']); ?>" aria-haspopup="dialog" aria-controls="project-actions-<?php echo (int) $project['id']; ?>" data-action-dialog="project-actions-<?php echo (int) $project['id']; ?>">&#8942;</button>
                        <?php endif; ?>
                    </div>
                    <p class="card-desc"><?php echo e($project['description_snippet']); ?></p>
                    <div class="project-card-progress">
                        <?php if ($project['progress_percent'] === null): ?>
                            <span class="muted-text">No tasks yet</span>
                        <?php else: ?>
                            <progress class="progress <?php echo e($project['color_class']); ?>" value="<?php echo (int) $project['done_total']; ?>" max="<?php echo (int) $project['task_total']; ?>"
                                aria-label="Task completion: <?php echo (int) $project['done_total']; ?> of <?php echo (int) $project['task_total']; ?> tasks complete"><?php echo (int) $project['progress_percent']; ?>%</progress>
                            <span class="project-card-progress-label"><?php echo (int) $project['progress_percent']; ?>%</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card-foot">
                    <div class="card-members">
                        <?php if (empty($project['members'])): ?>
                            <span class="muted-text">No members yet</span>
                        <?php else: ?>
                            <?php 
                            // Show up to 3 avatars, then a +N badge
                            $display_limit = 3; 
                            $total_members = count($project['members']);
                            $display_members = array_slice($project['members'], 0, $display_limit);
                            $remaining_members = $total_members - $display_limit;
                            ?>
                            
                            <?php foreach ($display_members as $project_member): ?>
                                <?php echo userAvatarMarkup($project_member['name'], $project_member['avatar'], 'avatar', $project_member['name']); ?>
                            <?php endforeach; ?>
                            
                            <?php if ($remaining_members > 0): ?>
                                <span class="avatar card-members-overflow" title="<?php echo $remaining_members; ?> more members" aria-label="<?php echo $remaining_members; ?> more members">
                                    +<?php echo $remaining_members; ?>
                                </span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <div class="card-stats">
                        <span role="img" aria-label="<?php echo (int) $project['member_total']; ?> <?php echo (int) $project['member_total'] === 1 ? 'member' : 'members'; ?>">
                            <?php echo $nav_icons['users']; ?>
                            <span aria-hidden="true"><?php echo (int) $project['member_total']; ?></span>
                        </span>
                        <span role="img" aria-label="<?php echo (int) $project['task_total']; ?> <?php echo (int) $project['task_total'] === 1 ? 'task' : 'tasks'; ?>">
                            <?php echo $nav_icons['tasks']; ?>
                            <span aria-hidden="true"><?php echo (int) $project['task_total']; ?></span>
                        </span>
                        <?php if ($project['due_date'] !== null): ?>
                            <span class="task-due-cell<?php echo (int) $project['is_project_overdue'] === 1 ? ' is-overdue' : ''; ?>" role="img" aria-label="Due date <?php echo e(date('M j, Y', strtotime($project['due_date']))); ?>">
                                <span class="task-date-mark" aria-hidden="true"></span>
                                <span aria-hidden="true"><?php echo e(date('M j, Y', strtotime($project['due_date']))); ?></span>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($is_admin): ?>
                    <dialog class="task-action-dialog task-override-dialog" id="project-actions-<?php echo (int) $project['id']; ?>" aria-labelledby="project-actions-title-<?php echo (int) $project['id']; ?>">
                        <div>
                            <header>
                                <h2 id="project-actions-title-<?php echo (int) $project['id']; ?>">Project actions</h2>
                                <form method="dialog">
                                    <button type="submit" class="btn" aria-label="Close actions">&times;</button>
                                </form>
                            </header>
                            <p><?php echo e($project['title']); ?></p>
                            <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/delete.php" onsubmit="return confirm('Delete this project? Its tasks, comments, submissions, and uploaded files will also be deleted.');">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="id" value="<?php echo (int) $project['id']; ?>">
                                <div class="page-actions">
                                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/edit.php?id=<?php echo (int) $project['id']; ?>" aria-haspopup="dialog" aria-controls="edit-project-dialog" data-action-dialog="edit-project-dialog" data-dialog-src="<?php echo BASE_URL; ?>/pages/projects/edit.php?id=<?php echo (int) $project['id']; ?>&amp;modal=1">Edit</a>
                                    <button type="submit" class="btn btn-danger">Delete</button>
                                </div>
                            </form>
                        </div>
                    </dialog>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
