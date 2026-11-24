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

$task_counts = ['overdue' => 0];

foreach (taskStatuses() as $status_key => $status_label) {
    $task_counts[$status_key] = 0;
}

$project_count = 0;
$member_count = 0;
$my_teams = [];

try {
    // One counted column per allowed status, taken from the shared status list.
    $count_columns = [];
    $task_params = [];

    foreach (taskStatuses() as $status_key => $status_label) {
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
        $task_sql .= ' WHERE assigned_to = ?';
        $task_params[] = $user_id;
    }

    $task_stmt = $pdo->prepare($task_sql);
    $task_stmt->execute($task_params);
    $task_summary = $task_stmt->fetch();

    foreach (taskStatuses() as $status_key => $status_label) {
        $task_counts[$status_key] = (int) $task_summary[$status_key . '_count'];
    }

    $task_counts['overdue'] = (int) $task_summary['overdue_count'];

    if ($is_admin) {
        $project_stmt = $pdo->query('SELECT COUNT(*) FROM projects');
        $project_count = (int) $project_stmt->fetchColumn();

        $member_stmt = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'member'");
        $member_count = (int) $member_stmt->fetchColumn();
    } elseif (!$is_manager) {
        // "My teams" is how a member reaches the team page, since the projects list is closed to them.
        $stmt = $pdo->prepare(
            "SELECT p.id, p.title, manager.name AS manager_name, pos.title AS position_title
             FROM project_members pm
             JOIN projects p ON p.id = pm.project_id
             LEFT JOIN project_members mpm
                ON mpm.project_id = p.id AND mpm.project_role = 'manager'
             LEFT JOIN users manager ON manager.id = mpm.user_id
             LEFT JOIN positions pos ON pos.id = pm.position_id AND pos.project_id = pm.project_id
             WHERE pm.user_id = ? AND pm.project_role = 'member'
             ORDER BY p.title"
        );
        $stmt->execute([$user_id]);
        $my_teams = $stmt->fetchAll();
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
            <?php foreach (taskStatuses() as $status_key => $status_label): ?>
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

    <?php if ($is_admin): ?>
        <section class="panel">
            <div class="panel-head">
                <h2>Workspace</h2>
                <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/index.php">Open projects</a>
            </div>
            <div class="panel-body">
                <div class="stat-row">
                    <div class="stat">
                        <span class="tile-label">Projects</span>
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

    <?php if (!$is_admin && !$is_manager): ?>
        <section class="panel">
            <div class="panel-head">
                <h2>My teams</h2>
            </div>
            <?php if (empty($my_teams)): ?>
                <div class="panel-body">
                    <p class="empty">You are not in a project yet. An admin adds members to a project.</p>
                </div>
            <?php else: ?>
                <table class="table">
                    <thead>
                        <tr>
                            <th>Project</th>
                            <th>Manager</th>
                            <th>My position</th>
                            <th>Team</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($my_teams as $my_team): ?>
                            <tr>
                                <td><?php echo e($my_team['title']); ?></td>
                                <td>
                                    <span class="row">
                                        <span class="avatar" aria-hidden="true"><?php echo e(initials($my_team['manager_name'])); ?></span>
                                        <span><?php echo e($my_team['manager_name'] ?? ''); ?></span>
                                    </span>
                                </td>
                                <td><?php echo $my_team['position_title'] === null ? '&mdash;' : e($my_team['position_title']); ?></td>
                                <td>
                                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo (int) $my_team['id']; ?>">View team</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
