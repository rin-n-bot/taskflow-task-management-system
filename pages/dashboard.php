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

<h1>Dashboard</h1>

<?php if ($notice !== ''): ?>
    <div class="alert-error"><?php echo e($notice); ?></div>
<?php endif; ?>

<p>Welcome, <?php echo e($user_name); ?>. Here is your task summary.</p>

<?php if ($dashboard_error !== ''): ?>
    <div class="alert-error"><?php echo e($dashboard_error); ?></div>
<?php else: ?>
    <section aria-labelledby="task-summary-heading">
        <h2 id="task-summary-heading">Tasks</h2>
        <div class="row">
            <?php foreach (taskStatuses() as $status_key => $status_label): ?>
                <section aria-label="<?php echo e($status_label); ?> tasks">
                    <h3><?php echo e($status_label); ?></h3>
                    <p><strong><?php echo (int) $task_counts[$status_key]; ?></strong></p>
                </section>
            <?php endforeach; ?>
            <section aria-label="Overdue tasks">
                <h3>Overdue</h3>
                <p class="is-overdue"><strong><?php echo (int) $task_counts['overdue']; ?></strong></p>
            </section>
        </div>

        <?php if ($is_admin || $is_manager): ?>
            <p>
                <strong>Awaiting review:</strong> <?php echo (int) $task_counts['in_review']; ?>
                &middot;
                <a href="<?php echo BASE_URL; ?>/pages/tasks/index.php?status=in_review">Open the review list</a>
            </p>
        <?php endif; ?>
    </section>

    <?php if (!$is_admin && !$is_manager): ?>
        <section aria-labelledby="my-teams-heading">
            <h2 id="my-teams-heading">My teams</h2>
            <?php if (empty($my_teams)): ?>
                <p class="empty">You are not in a project yet. An admin adds members to a project.</p>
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
                                <td><?php echo e($my_team['manager_name'] ?? ''); ?></td>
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

    <?php if ($is_admin): ?>
        <section aria-labelledby="team-summary-heading">
            <h2 id="team-summary-heading">Team</h2>
            <div class="row">
                <section aria-label="Projects">
                    <h3>Projects</h3>
                    <p><strong><?php echo $project_count; ?></strong></p>
                </section>
                <section aria-label="Members">
                    <h3>Members</h3>
                    <p><strong><?php echo $member_count; ?></strong></p>
                </section>
            </div>
        </section>
    <?php endif; ?>

    <p><a class="btn btn-primary" href="<?php echo BASE_URL; ?>/pages/tasks/index.php">View tasks</a></p>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
