<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($id === false) {
    header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=notfound');
    exit;
}

$id = (int) $id;

requireProjectAccess($id, ['admin'], '/pages/projects/index.php?msg=notfound');

$errors = [];
$title = '';
$description = '';
$color = 'blue';
$due_date = '';
$manager_id = 0;
$member_ids = [];
$managers = [];
$members = [];
$submitted = false;
$is_modal_request = sanitize($_GET['modal'] ?? $_POST['modal'] ?? '') === '1';

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrf()) {
            $errors['general'] = 'Your session expired. Please refresh and try again.';
        } else {
            $submitted = true;
            $title = sanitize($_POST['title'] ?? '');
            $description = sanitize($_POST['description'] ?? '');
            $color = sanitize($_POST['color'] ?? '');
            $due_date = sanitize($_POST['due_date'] ?? '');

            $new_team = validateProjectTeam($pdo, $_POST);
            $manager_id = $new_team['manager_id'];
            $member_ids = $new_team['member_ids'];
            $errors = array_merge(validateProject($_POST), $new_team['errors']);

            if (empty($new_team['errors'])) {
                $current_team = getProjectTeam($pdo, $id);
                $task_stmt = $pdo->prepare('SELECT id FROM tasks WHERE project_id = ? AND assigned_to = ? LIMIT 1');

                // Members with assigned work must stay until their tasks are reassigned or deleted.
                foreach ($current_team['member_ids'] as $current_member_id) {
                    if (!in_array($current_member_id, $member_ids, true)) {
                        $task_stmt->execute([$id, $current_member_id]);

                        if ($task_stmt->fetch()) {
                            $errors['member_ids'] = 'Reassign or delete their tasks first.';
                            break;
                        }
                    }
                }
            }

            if (empty($errors)) {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    'UPDATE projects SET title = ?, description = ?, color = ?, due_date = ? WHERE id = ?'
                );
                $stmt->execute([$title, $description, $color, $due_date === '' ? null : $due_date, $id]);

                saveProjectTeam($pdo, $id, $manager_id, $member_ids);

                $pdo->commit();

                header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=updated');
                exit;
            }
        }
    }

    $stmt = $pdo->prepare('SELECT id, title, description, color, due_date FROM projects WHERE id = ?');
    $stmt->execute([$id]);
    $project = $stmt->fetch();

    if (!$project) {
        header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=notfound');
        exit;
    }

    if (!$submitted) {
        $title = $project['title'];
        $description = $project['description'] ?? '';
        $color = array_key_exists($project['color'], projectColorOptions()) ? $project['color'] : 'blue';
        $due_date = $project['due_date'] ?? '';
        $team = getProjectTeam($pdo, $id);
        $manager_id = $team['manager_id'];
        $member_ids = $team['member_ids'];
    }

    $managers = $pdo->query("SELECT id, name FROM users WHERE role = 'manager' ORDER BY name")->fetchAll();
    $members = $pdo->query("SELECT id, name FROM users WHERE role = 'member' ORDER BY name")->fetchAll();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    logError($e->getMessage());
    $errors['general'] = 'Something went wrong. Please try again.';
}

$page_title = 'Edit project';
if ($is_modal_request):
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit project | Task Flow</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo filemtime(BASE_PATH . '/assets/css/style.css'); ?>">
</head>
<body class="<?php echo (isset($_COOKIE['theme']) && $_COOKIE['theme'] === 'dark') ? 'theme-dark' : 'theme-light'; ?> task-create-modal-page">
    <main class="task-create-embedded">
<?php else: ?>
    <?php require_once BASE_PATH . '/includes/header.php'; ?>
<?php endif; ?>

<?php if (!$is_modal_request): ?>
<div class="page-head">
    <div>
        <h1>Edit project</h1>
        <p>Update project details and its assigned team.</p>
    </div>
</div>
<?php endif; ?>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<section class="panel">
    <div class="panel-head"><h2>Project details</h2></div>
    <div class="panel-body">
<form method="post" action="<?php echo BASE_URL; ?>/pages/projects/edit.php?id=<?php echo $id; ?><?php echo $is_modal_request ? '&amp;modal=1' : ''; ?>">
    <?php echo csrfField(); ?>
    <?php if ($is_modal_request): ?><input type="hidden" name="modal" value="1"><?php endif; ?>

    <div class="field<?php echo isset($errors['title']) ? ' has-error' : ''; ?>">
        <label for="title">Title</label>
        <input type="text" id="title" name="title" value="<?php echo e($title); ?>">
        <?php if (isset($errors['title'])): ?>
            <span class="error"><?php echo e($errors['title']); ?></span>
        <?php endif; ?>
    </div>

    <div class="field<?php echo isset($errors['description']) ? ' has-error' : ''; ?>">
        <label for="description">Description</label>
        <textarea id="description" name="description"><?php echo e($description); ?></textarea>
        <?php if (isset($errors['description'])): ?>
            <span class="error"><?php echo e($errors['description']); ?></span>
        <?php endif; ?>
    </div>

    <div class="field<?php echo isset($errors['color']) ? ' has-error' : ''; ?>">
        <label for="color">Project color</label>
        <select id="color" name="color">
            <?php foreach (projectColorOptions() as $color_option => $color_label): ?>
                <option value="<?php echo e($color_option); ?>" <?php echo $color === $color_option ? 'selected' : ''; ?>>
                    <?php echo e($color_label); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php if (isset($errors['color'])): ?>
            <span class="error"><?php echo e($errors['color']); ?></span>
        <?php endif; ?>
    </div>

    <div class="field<?php echo isset($errors['due_date']) ? ' has-error' : ''; ?>">
        <label for="due_date">Due date <span class="muted-text">(optional)</span></label>
        <input type="date" id="due_date" name="due_date" value="<?php echo e($due_date); ?>">
        <?php if (isset($errors['due_date'])): ?>
            <span class="error"><?php echo e($errors['due_date']); ?></span>
        <?php endif; ?>
    </div>

    <div class="field<?php echo isset($errors['manager_id']) ? ' has-error' : ''; ?>">
        <label for="manager_id">Manager</label>
        <select id="manager_id" name="manager_id">
            <option value="0">Choose a manager</option>
            <?php foreach ($managers as $manager): ?>
                <option value="<?php echo (int) $manager['id']; ?>" <?php echo $manager_id === (int) $manager['id'] ? 'selected' : ''; ?>>
                    <?php echo e($manager['name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php if (isset($errors['manager_id'])): ?>
            <span class="error"><?php echo e($errors['manager_id']); ?></span>
        <?php endif; ?>
    </div>

    <div class="field<?php echo isset($errors['member_ids']) ? ' has-error' : ''; ?>">
        <label>Members</label>
        <?php foreach ($members as $member): ?>
            <label>
                <input type="checkbox" name="member_ids[]" value="<?php echo (int) $member['id']; ?>" <?php echo in_array((int) $member['id'], $member_ids, true) ? 'checked' : ''; ?>>
                <?php echo e($member['name']); ?>
            </label>
        <?php endforeach; ?>
        <?php if (isset($errors['member_ids'])): ?>
            <span class="error"><?php echo e($errors['member_ids']); ?></span>
        <?php endif; ?>
    </div>

    <div class="page-actions">
        <?php if (!$is_modal_request): ?>
            <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/index.php">Cancel</a>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary">Save changes</button>
    </div>
</form>
    </div>
</section>

<?php if ($is_modal_request): ?>
    </main>
</body>
</html>
<?php else: ?>
    <?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
<?php endif; ?>
