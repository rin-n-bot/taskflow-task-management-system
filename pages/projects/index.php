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
$projects = [];
$db_error = '';

try {
    $sql = "SELECT p.id, p.title, p.description, p.created_at,
                (SELECT u.name
                 FROM project_members pm
                 JOIN users u ON u.id = pm.user_id
                 WHERE pm.project_id = p.id AND pm.project_role = 'manager') AS manager_name,
                (SELECT GROUP_CONCAT(u.name ORDER BY u.name SEPARATOR ', ')
                 FROM project_members pm
                 JOIN users u ON u.id = pm.user_id
                 WHERE pm.project_id = p.id AND pm.project_role = 'member') AS member_names,
                (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id) AS task_count,
                (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'todo') AS todo_count,
                (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'in_progress') AS progress_count,
                (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'in_review') AS review_count,
                (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'done') AS done_count,
                (SELECT COUNT(*) FROM tasks t
                 WHERE t.project_id = p.id AND t.status <> 'done' AND t.due_date < CURDATE()) AS overdue_count
            FROM projects p";
    $params = [];

    // Managers only see the projects they manage; scoping happens in the query.
    if (!$is_admin) {
        $sql .= " WHERE p.id IN (SELECT project_id FROM project_members WHERE user_id = ? AND project_role = 'manager')";
        $params[] = $user_id;
    }

    if ($search !== '') {
        $sql .= ($is_admin ? ' WHERE' : ' AND') . ' p.title LIKE ?';
        $params[] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY p.created_at DESC, p.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $projects = $stmt->fetchAll();

    // Prepare the card values once, so the HTML only prints them.
    foreach ($projects as $index => $project) {
        $names = $project['member_names'];

        $projects[$index]['members'] = ($names === null || $names === '') ? [] : explode(', ', $names);
        $projects[$index]['task_total'] = (int) $project['task_count'];
        $projects[$index]['done_total'] = (int) $project['done_count'];
        $projects[$index]['overdue_total'] = (int) $project['overdue_count'];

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
];

$problems = [
    'notfound' => 'Project not found.',
    'csrf' => 'Your session expired. Please try again.',
    'db' => 'Something went wrong. Please try again.',
];

$code = $_GET['msg'] ?? '';
$notice = $notices[$code] ?? '';
$problem = $problems[$code] ?? '';

$page_title = 'Projects';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1>Projects</h1>
        <p>Every project with its manager and members.</p>
    </div>
    <div class="page-actions">
        <?php if ($is_admin): ?>
            <a class="btn btn-primary" href="<?php echo BASE_URL; ?>/pages/projects/create.php">New project</a>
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

<form method="get" action="<?php echo BASE_URL; ?>/pages/projects/index.php" class="toolbar">
    <div class="field">
        <label for="q">Search by title</label>
        <input type="text" id="q" name="q" value="<?php echo e($search); ?>">
    </div>
    <button type="submit" class="btn btn-primary">Search</button>
    <?php if ($search !== ''): ?>
        <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/index.php">Clear</a>
    <?php endif; ?>
</form>

<?php if ($db_error === '' && empty($projects)): ?>
    <p class="empty">No projects found.</p>
<?php elseif (!empty($projects)): ?>
    <div class="card-grid">
        <?php foreach ($projects as $project): ?>
            <article class="card">
                <div class="card-head">
                    <span class="avatar avatar-lg" aria-hidden="true"><?php echo e(initials($project['title'])); ?></span>
                    <div class="card-title">
                        <h2><?php echo e($project['title']); ?></h2>
                        <p class="muted-text">
                            <?php echo e($project['manager_name'] ?? 'No manager'); ?> &middot; manager
                        </p>
                    </div>
                </div>

                <?php if ($project['description_snippet'] !== ''): ?>
                    <p class="muted-text"><?php echo e($project['description_snippet']); ?></p>
                <?php endif; ?>

                <div>
                    <div class="card-meta">
                        <?php if ((int) $project['task_total'] === 0): ?>
                            <span>No tasks yet</span>
                        <?php else: ?>
                            <span>To do <?php echo (int) $project['todo_count']; ?></span>
                            <span>In progress <?php echo (int) $project['progress_count']; ?></span>
                            <span>In review <?php echo (int) $project['review_count']; ?></span>
                            <span>Done <?php echo (int) $project['done_total']; ?></span>
                        <?php endif; ?>
                        <?php if ((int) $project['overdue_total'] > 0): ?>
                            <span class="is-overdue"><?php echo (int) $project['overdue_total']; ?> overdue</span>
                        <?php endif; ?>
                    </div>

                    <?php if ((int) $project['task_total'] > 0): ?>
                        <progress class="progress" max="<?php echo (int) $project['task_total']; ?>" value="<?php echo (int) $project['done_total']; ?>">
                            <?php echo (int) $project['done_total']; ?> of <?php echo (int) $project['task_total']; ?> done
                        </progress>
                    <?php endif; ?>
                </div>

                <div class="card-members">
                    <?php if (empty($project['members'])): ?>
                        <span class="muted-text">No members yet</span>
                    <?php else: ?>
                        <?php foreach (array_slice($project['members'], 0, 3) as $member_name): ?>
                            <span class="avatar" aria-hidden="true"><?php echo e(initials($member_name)); ?></span>
                        <?php endforeach; ?>
                        <?php if (count($project['members']) > 3): ?>
                            <span class="avatar" aria-hidden="true">+<?php echo count($project['members']) - 3; ?></span>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <div class="card-actions">
                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo (int) $project['id']; ?>">Tasks</a>
                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo (int) $project['id']; ?>">Team</a>
                    <?php if ($is_admin): ?>
                        <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/edit.php?id=<?php echo (int) $project['id']; ?>">Edit</a>
                        <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/delete.php" onsubmit="return confirm('Delete this project? Its tasks, comments, submissions, and uploaded files will also be deleted.');">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="id" value="<?php echo (int) $project['id']; ?>">
                            <button type="submit" class="btn btn-danger">Delete</button>
                        </form>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
