<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireRole('admin');

$errors = [];
$title = '';
$description = '';
$manager_id = 0;
$member_ids = [];
$managers = [];
$members = [];

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrf()) {
            $errors['general'] = 'Your session expired. Please refresh and try again.';
        } else {
            $title = sanitize($_POST['title'] ?? '');
            $description = sanitize($_POST['description'] ?? '');

            $team = validateProjectTeam($pdo, $_POST);
            $manager_id = $team['manager_id'];
            $member_ids = $team['member_ids'];
            $errors = array_merge(validateProject($_POST), $team['errors']);

            if (empty($errors)) {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare('INSERT INTO projects (created_by, title, description) VALUES (?, ?, ?)');
                $stmt->execute([
                    (int) $_SESSION['user_id'],
                    $title,
                    $description,
                ]);

                saveProjectTeam($pdo, (int) $pdo->lastInsertId(), $manager_id, $member_ids);

                $pdo->commit();

                header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=created');
                exit;
            }
        }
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

$page_title = 'New project';
require_once BASE_PATH . '/includes/header.php';
?>

<h1>New project</h1>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if (empty($managers)): ?>
    <div class="alert-info">There are no users with the manager role yet. Promote a member on the Users page first.</div>
<?php endif; ?>

<?php if (empty($members)): ?>
    <div class="alert-info">There are no users with the member role yet. A new registration gets the member role.</div>
<?php endif; ?>

<form method="post" action="<?php echo BASE_URL; ?>/pages/projects/create.php">
    <?php echo csrfField(); ?>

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

    <button type="submit" class="btn btn-primary">Create project</button>
    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/index.php">Cancel</a>
</form>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
