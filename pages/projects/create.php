<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireRole('admin');

$errors = [];
$title = '';
$description = '';
$color = 'blue';
$due_date = '';
$manager_id = 0;
$member_ids = [];
$managers = [];
$members = [];
$is_modal_request = sanitize($_GET['modal'] ?? $_POST['modal'] ?? '') === '1';

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrf()) {
            $errors['general'] = 'Your session expired. Please refresh and try again.';
        } else {
            $title = sanitize($_POST['title'] ?? '');
            $description = sanitize($_POST['description'] ?? '');
            $color = sanitize($_POST['color'] ?? '');
            $due_date = sanitize($_POST['due_date'] ?? '');

            $team = validateProjectTeam($pdo, $_POST);
            $manager_id = $team['manager_id'];
            $member_ids = $team['member_ids'];
            $errors = array_merge(validateProject($_POST), $team['errors']);

            if (empty($errors)) {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    'INSERT INTO projects (created_by, title, description, color, due_date)
                     VALUES (?, ?, ?, ?, ?)'
                );
                $stmt->execute([
                    (int) $_SESSION['user_id'],
                    $title,
                    $description,
                    $color,
                    $due_date === '' ? null : $due_date,
                ]);

                saveProjectTeam($pdo, (int) $pdo->lastInsertId(), $manager_id, $member_ids);

                $pdo->commit();

                header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=created');
                exit;
            }
        }
    }

    $managers = $pdo->query("SELECT id, name, avatar FROM users WHERE role = 'manager' ORDER BY name")->fetchAll();
    $members = $pdo->query("SELECT id, name, avatar FROM users WHERE role = 'member' ORDER BY name")->fetchAll();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    logError($e->getMessage());
    $errors['general'] = 'Something went wrong. Please try again.';
}

$page_title = 'New project';
$color_options = projectColorOptions();
$selected_color_label = $color_options[$color] ?? 'Blue';
$selected_manager_name = 'Choose manager';
foreach ($managers as $m) {
    if ((int) $m['id'] === (int) $manager_id) {
        $selected_manager_name = $m['name'];
        break;
    }
}

if ($is_modal_request):
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New project | Task Flow</title>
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
        <h1>New project</h1>
        <p>Set up the project, manager, and initial team.</p>
    </div>
</div>
<?php endif; ?>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if (empty($managers)): ?>
    <div class="alert-info">There are no users with the manager role yet. Promote a member on the Users page first.</div>
<?php endif; ?>

<?php if (empty($members)): ?>
    <div class="alert-info">There are no users with the member role yet. A new registration gets the member role.</div>
<?php endif; ?>

<div class="task-create-layout">
<section class="panel task-create-panel">
    <div class="panel-head"><h2>Project details</h2></div>
    <div class="panel-body">
        <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/create.php<?php echo $is_modal_request ? '?modal=1' : ''; ?>" class="task-create-form project-create-form">
            <?php echo csrfField(); ?>
            <?php if ($is_modal_request): ?><input type="hidden" name="modal" value="1"><?php endif; ?>
            <input type="hidden" name="color" value="<?php echo e($color); ?>">
            <input type="hidden" name="manager_id" value="<?php echo (int) $manager_id; ?>">

            <div class="field task-title-field<?php echo isset($errors['title']) ? ' has-error' : ''; ?>">
                <?php if (!$is_modal_request): ?><label for="title">Title</label><?php endif; ?>
                <input type="text" id="title" name="title" maxlength="150" value="<?php echo e($title); ?>" placeholder="Project name" aria-label="Project name"<?php echo $is_modal_request ? ' autofocus' : ''; ?>>
                <?php if (isset($errors['title'])): ?>
                    <span class="error"><?php echo e($errors['title']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field task-description-field<?php echo isset($errors['description']) ? ' has-error' : ''; ?>">
                <?php if (!$is_modal_request): ?><label for="description">Description</label><?php endif; ?>
                <textarea id="description" name="description" maxlength="1000" placeholder="Add a description... (optional)" aria-label="Description (optional)"><?php echo e($description); ?></textarea>
                <?php if (isset($errors['description'])): ?>
                    <span class="error"><?php echo e($errors['description']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field task-assignee-field<?php echo isset($errors['member_ids']) ? ' has-error' : ''; ?>">
                <span<?php echo $is_modal_request ? ' class="sr-only"' : ''; ?>>Members</span>
                <details class="task-assignee-picker task-create-picker">
                    <summary class="task-assignee-trigger task-create-picker-trigger">
                        <span class="task-assignee-empty-label">Add members</span>
                        <span class="task-assignee-selected-label" data-assignee-summary>Members selected</span>
                    </summary>
                    <div class="task-assignee-menu task-create-picker-menu">
                        <input class="task-create-picker-search" type="search" placeholder="Search members" aria-label="Search members" data-picker-search>
                        <?php foreach ($members as $member): ?>
                            <label class="task-assignee-option" data-picker-option>
                                <input type="checkbox" name="member_ids[]" value="<?php echo (int) $member['id']; ?>" <?php echo in_array((int) $member['id'], $member_ids, true) ? 'checked' : ''; ?>>
                                <?php echo userAvatarMarkup($member['name'], $member['avatar'] ?? null); ?>
                                <span class="task-assignee-copy">
                                    <span class="task-assignee-name"><?php echo e($member['name']); ?></span>
                                </span>
                                <svg class="task-assignee-check" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                    <path d="m4 10 4 4 8-8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                                </svg>
                            </label>
                        <?php endforeach; ?>
                        <span class="task-create-picker-empty"<?php echo empty($members) ? '' : ' hidden'; ?> data-picker-empty>No members found.</span>
                    </div>
                </details>
                <?php if (isset($errors['member_ids'])): ?>
                    <span class="error"><?php echo e($errors['member_ids']); ?></span>
                <?php endif; ?>
            </div>

            <div class="task-create-properties">
                <details class="task-create-picker project-manager-picker<?php echo isset($errors['manager_id']) ? ' has-error' : ''; ?>">
                    <summary class="task-create-picker-trigger" aria-label="Choose manager">
                        <span data-picker-label><?php echo e($selected_manager_name); ?></span>
                    </summary>
                    <div class="task-create-picker-menu">
                        <input class="task-create-picker-search" type="search" placeholder="Search managers..." aria-label="Search managers" data-picker-search>
                        <div class="task-create-picker-options">
                            <?php foreach ($managers as $manager): ?>
                                <?php $opt_id = (int) $manager['id']; ?>
                                <button type="button" class="task-create-picker-option" data-picker-option data-manager-option data-manager-id="<?php echo $opt_id; ?>" data-manager-name="<?php echo e($manager['name']); ?>"<?php echo (int) $manager_id === $opt_id ? ' aria-current="true"' : ''; ?>>
                                    <span><?php echo e($manager['name']); ?></span>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <span class="task-create-picker-empty"<?php echo empty($managers) ? '' : ' hidden'; ?> data-picker-empty>No managers found.</span>
                    </div>
                    <?php if (isset($errors['manager_id'])): ?><span class="error"><?php echo e($errors['manager_id']); ?></span><?php endif; ?>
                </details>

                <details class="task-create-picker project-color-picker<?php echo isset($errors['color']) ? ' has-error' : ''; ?>">
                    <summary class="task-create-picker-trigger" aria-label="Choose color">
                        <span class="task-project-dot <?php echo e(getProjectColorClass($color)); ?>" data-color-trigger-dot aria-hidden="true"></span>
                        <span data-picker-label><?php echo e($selected_color_label); ?></span>
                    </summary>
                    <div class="task-create-picker-menu">
                        <div class="task-create-picker-options">
                            <?php foreach ($color_options as $color_option => $color_label): ?>
                                <button type="button" class="task-create-picker-option" data-picker-option data-color-option data-color-value="<?php echo e($color_option); ?>" data-color-label="<?php echo e($color_label); ?>" data-color-class="<?php echo e(getProjectColorClass($color_option)); ?>"<?php echo $color === $color_option ? ' aria-current="true"' : ''; ?>>
                                    <span class="task-project-dot <?php echo e(getProjectColorClass($color_option)); ?>" aria-hidden="true"></span>
                                    <span><?php echo e($color_label); ?></span>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php if (isset($errors['color'])): ?><span class="error"><?php echo e($errors['color']); ?></span><?php endif; ?>
                </details>

                <div class="task-create-picker task-create-date-picker<?php echo isset($errors['due_date']) ? ' has-error' : ''; ?>">
                    <input class="task-create-date-input" type="date" id="due_date" name="due_date" value="<?php echo e($due_date); ?>" data-due-date aria-label="Due date">
                    <button type="button" class="task-create-date-clear" data-clear-date hidden>Clear date</button>
                    <?php if (isset($errors['due_date'])): ?><span class="error"><?php echo e($errors['due_date']); ?></span><?php endif; ?>
                </div>
            </div>

            <div class="task-create-actions">
                <?php if (!$is_modal_request): ?>
                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/index.php">Cancel</a>
                <?php endif; ?>
                <button type="submit" class="btn btn-primary">Create project</button>
            </div>
        </form>
    </div>
</section>
</div>

<?php if ($is_modal_request): ?>
    </main>
</body>
</html>
<?php else: ?>
    <?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
<?php endif; ?>