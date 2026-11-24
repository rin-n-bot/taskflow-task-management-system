<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$role = $_SESSION['role'] ?? '';
$is_admin = $role === 'admin';
$is_manager = $role === 'manager';

if (!$is_admin && !$is_manager) {
    header('Location: ' . BASE_URL . '/pages/dashboard.php?msg=forbidden');
    exit;
}

$user_id = (int) $_SESSION['user_id'];
$errors = [];
$projects = [];
$positions = [];
$members = [];
$allowed_projects = [];
$project_names = [];
$project_id = 0;
$position_filter = null;
$assignee_ids = [];
$title = '';
$description = '';
$priority = 'medium';
$status = 'todo';
$due_date = '';

try {
    if ($is_admin) {
        $projects = $pdo->query('SELECT id, title FROM projects ORDER BY title')->fetchAll();
    } else {
        $stmt = $pdo->prepare(
            "SELECT p.id, p.title
             FROM projects p
             JOIN project_members pm ON pm.project_id = p.id
             WHERE pm.user_id = ? AND pm.project_role = 'manager'
             ORDER BY p.title"
        );
        $stmt->execute([$user_id]);
        $projects = $stmt->fetchAll();
    }

    foreach ($projects as $project) {
        $project_key = (int) $project['id'];
        $allowed_projects[$project_key] = true;
        $project_names[$project_key] = $project['title'];
    }

    $raw_project_id = $_GET['project_id'] ?? null;
    $project_filter = filter_var(
        $raw_project_id,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $project_id = $project_filter === false ? 0 : (int) $project_filter;

    $raw_position_filter = sanitize($_GET['position_id'] ?? '');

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
        $status = sanitize($_POST['status'] ?? '');
        $due_date = sanitize($_POST['due_date'] ?? '');

        $assignee_check = validateTaskAssignees($pdo, $project_id, $_POST['assigned_to'] ?? []);
        $assignee_ids = $assignee_check['assignee_ids'];
        $errors = array_merge(validateTask($_POST), $assignee_check['errors']);

        if ($project_id > 0 && !isset($allowed_projects[$project_id])) {
            $errors['project_id'] = 'Choose a valid project.';
        } elseif ($project_id > 0) {
            requireProjectAccess(
                $project_id,
                ['admin', 'manager'],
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

            $pdo->commit();
            header('Location: ' . BASE_URL . '/pages/tasks/index.php?msg=created');
            exit;
        }
    }

    if ($project_id > 0 && isset($allowed_projects[$project_id])) {
        requireProjectAccess(
            $project_id,
            ['admin', 'manager'],
            '/pages/tasks/index.php?msg=notfound'
        );

        // The filter lists this project's positions only, never another project's.
        $stmt = $pdo->prepare(
            'SELECT id, title, level FROM positions WHERE project_id = ? ORDER BY level, title'
        );
        $stmt->execute([$project_id]);
        $positions = $stmt->fetchAll();

        if ($position_filter !== null && $position_filter > 0) {
            $position_ids = array_map('intval', array_column($positions, 'id'));

            if (!in_array($position_filter, $position_ids, true)) {
                $position_filter = null;
            }
        }

        $sql = "SELECT u.id, u.name, pm.position_id, p.title AS position_title
                FROM project_members pm
                JOIN users u ON u.id = pm.user_id
                LEFT JOIN positions p ON p.id = pm.position_id
                WHERE pm.project_id = ? AND pm.project_role = 'member'";
        $params = [$project_id];

        if ($position_filter === 0) {
            $sql .= ' AND pm.position_id IS NULL';
        } elseif ($position_filter !== null) {
            $sql .= ' AND pm.position_id = ?';
            $params[] = $position_filter;
        }

        $sql .= ' ORDER BY p.level, u.name';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $members = $stmt->fetchAll();
    }
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    logError($e->getMessage());
    $errors['general'] = 'Something went wrong. Please try again.';
}

$statuses = taskStatuses();
$priorities = taskPriorities();

$page_title = 'New task';
require_once BASE_PATH . '/includes/header.php';
?>

<h1>New task</h1>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if (empty($projects)): ?>
    <p class="empty">There are no projects you can add tasks to yet.</p>
<?php else: ?>
    <form method="get" action="<?php echo BASE_URL; ?>/pages/tasks/create.php" class="toolbar">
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

        <button type="submit" class="btn btn-primary">Show members</button>
    </form>

    <?php if ($project_id > 0 && isset($allowed_projects[$project_id])): ?>
        <h2>Task details</h2>

        <form method="post" action="<?php echo BASE_URL; ?>/pages/tasks/create.php">
            <?php echo csrfField(); ?>
            <input type="hidden" name="project_id" value="<?php echo $project_id; ?>">
            <input type="hidden" name="position_id" value="<?php echo e($position_filter === null ? '' : (string) $position_filter); ?>">

            <?php if (isset($errors['project_id'])): ?>
                <span class="error"><?php echo e($errors['project_id']); ?></span>
            <?php endif; ?>

            <p>Project: <?php echo e($project_names[$project_id]); ?></p>

            <div class="field<?php echo isset($errors['assigned_to']) ? ' has-error' : ''; ?>">
                <span>Members</span>
                <?php if (empty($members)): ?>
                    <p class="empty">No members match this project and position.</p>
                <?php else: ?>
                    <?php foreach ($members as $member): ?>
                        <label>
                            <input type="checkbox" name="assigned_to[]" value="<?php echo (int) $member['id']; ?>" <?php echo in_array((int) $member['id'], $assignee_ids, true) ? 'checked' : ''; ?>>
                            <?php echo e($member['name']); ?> (<?php echo e($member['position_title'] ?? 'No position'); ?>)
                        </label>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if (isset($errors['assigned_to'])): ?>
                    <span class="error"><?php echo e($errors['assigned_to']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field<?php echo isset($errors['title']) ? ' has-error' : ''; ?>">
                <label for="title">Title</label>
                <input type="text" id="title" name="title" maxlength="150" value="<?php echo e($title); ?>">
                <?php if (isset($errors['title'])): ?>
                    <span class="error"><?php echo e($errors['title']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field<?php echo isset($errors['description']) ? ' has-error' : ''; ?>">
                <label for="description">Description</label>
                <textarea id="description" name="description" maxlength="1000"><?php echo e($description); ?></textarea>
                <?php if (isset($errors['description'])): ?>
                    <span class="error"><?php echo e($errors['description']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field<?php echo isset($errors['priority']) ? ' has-error' : ''; ?>">
                <label for="priority">Priority</label>
                <select id="priority" name="priority">
                    <?php foreach ($priorities as $value => $label): ?>
                        <option value="<?php echo e($value); ?>" <?php echo $priority === $value ? 'selected' : ''; ?>>
                            <?php echo e($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['priority'])): ?>
                    <span class="error"><?php echo e($errors['priority']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field<?php echo isset($errors['status']) ? ' has-error' : ''; ?>">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <?php foreach ($statuses as $value => $label): ?>
                        <option value="<?php echo e($value); ?>" <?php echo $status === $value ? 'selected' : ''; ?>>
                            <?php echo e($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['status'])): ?>
                    <span class="error"><?php echo e($errors['status']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field<?php echo isset($errors['due_date']) ? ' has-error' : ''; ?>">
                <label for="due_date">Due date</label>
                <input type="date" id="due_date" name="due_date" value="<?php echo e($due_date); ?>">
                <?php if (isset($errors['due_date'])): ?>
                    <span class="error"><?php echo e($errors['due_date']); ?></span>
                <?php endif; ?>
            </div>

            <button type="submit" class="btn btn-primary">Create task</button>
            <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php">Cancel</a>
        </form>
    <?php elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($errors['project_id'])): ?>
        <div class="alert-error"><?php echo e($errors['project_id']); ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
