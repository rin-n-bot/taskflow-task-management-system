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
    $sql = "SELECT p.id, p.title, p.created_at,
                (SELECT u.name
                 FROM project_members pm
                 JOIN users u ON u.id = pm.user_id
                 WHERE pm.project_id = p.id AND pm.project_role = 'manager') AS manager_name,
                (SELECT GROUP_CONCAT(u.name ORDER BY u.name SEPARATOR ', ')
                 FROM project_members pm
                 JOIN users u ON u.id = pm.user_id
                 WHERE pm.project_id = p.id AND pm.project_role = 'member') AS member_names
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
    <table class="table">
        <thead>
            <tr>
                <th>Title</th>
                <th>Manager</th>
                <th>Members</th>
                <th>Created</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($projects as $project): ?>
                <tr>
                    <td>
                        <span class="row">
                            <span class="avatar" aria-hidden="true"><?php echo e(initials($project['title'])); ?></span>
                            <span><?php echo e($project['title']); ?></span>
                        </span>
                    </td>
                    <td>
                        <span class="row">
                            <span class="avatar" aria-hidden="true"><?php echo e(initials($project['manager_name'] ?? '')); ?></span>
                            <span><?php echo e($project['manager_name'] ?? ''); ?></span>
                        </span>
                    </td>
                    <td><?php echo $project['member_names'] === null ? '&mdash;' : e($project['member_names']); ?></td>
                    <td><?php echo e(date('M j, Y', strtotime($project['created_at']))); ?></td>
                    <td>
                        <?php if ($is_admin): ?>
                            <button type="button" class="btn" aria-label="Open actions for <?php echo e($project['title']); ?>" aria-haspopup="dialog" aria-controls="project-actions-<?php echo (int) $project['id']; ?>" data-action-dialog="project-actions-<?php echo (int) $project['id']; ?>">&#8942;</button>
                            <dialog id="project-actions-<?php echo (int) $project['id']; ?>" aria-labelledby="project-actions-title-<?php echo (int) $project['id']; ?>">
                                <div>
                                    <header>
                                        <h2 id="project-actions-title-<?php echo (int) $project['id']; ?>">Project actions</h2>
                                        <form method="dialog">
                                            <button type="submit" class="btn" aria-label="Close actions">&times;</button>
                                        </form>
                                    </header>
                                    <p><?php echo e($project['title']); ?></p>
                                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo (int) $project['id']; ?>">Team</a>
                                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/edit.php?id=<?php echo (int) $project['id']; ?>">Edit</a>
                                    <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/delete.php" onsubmit="return confirm('Delete this project? Its tasks, comments, submissions, and uploaded files will also be deleted.');">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="id" value="<?php echo (int) $project['id']; ?>">
                                        <button type="submit" class="btn btn-danger">Delete</button>
                                    </form>
                                </div>
                            </dialog>
                        <?php else: ?>
                            <div class="row">
                                <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo (int) $project['id']; ?>">Tasks</a>
                                <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo (int) $project['id']; ?>">Team</a>
                            </div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
