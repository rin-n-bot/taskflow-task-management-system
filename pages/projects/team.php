<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

// Members cannot open the projects list, so a project they may not see sends them to their tasks.
$not_found_path = ($_SESSION['role'] ?? '') === 'member'
    ? '/pages/tasks/index.php?msg=notfound'
    : '/pages/projects/index.php?msg=notfound';

$project_id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($project_id === false) {
    header('Location: ' . BASE_URL . $not_found_path);
    exit;
}

$project_id = (int) $project_id;

// Admin, the project's manager, and its members may open this page.
// Only the manager changes positions; everyone else sees it read-only.
$access = requireProjectAccess($project_id, ['admin', 'manager', 'member'], $not_found_path);
$can_manage_positions = $access === 'manager';

$errors = [];
$action = '';
$new_title = '';
$new_level = '';
$rename_title = '';
$rename_level = '';
$error_position_id = 0;
$error_user_id = 0;
$submitted_position_id = null;
$project = null;
$positions = [];
$team_members = [];
$db_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = sanitize($_POST['action'] ?? '');

    if (!verifyCsrf()) {
        $errors['general'] = 'Your session expired. Please refresh and try again.';
    } elseif (!$can_manage_positions) {
        // The admin is read-only here; a role sent by the browser is never trusted.
        $errors['general'] = "You don't have access to that action.";
    } else {
        try {
            if ($action === 'assign_position') {
                $user_filter = filter_var(
                    $_POST['user_id'] ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                $error_user_id = $user_filter === false ? 0 : (int) $user_filter;
                $raw_position_value = $_POST['position_id'] ?? '';
                $raw_position_id = is_scalar($raw_position_value) ? trim((string) $raw_position_value) : 'invalid';
                $position_id = null;

                if ($raw_position_id !== '') {
                    $position_filter = filter_var(
                        $raw_position_id,
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]]
                    );

                    if ($position_filter === false) {
                        $errors['position_id'] = 'Choose a valid position.';
                    } else {
                        $position_id = (int) $position_filter;
                        $submitted_position_id = $position_id;
                    }
                }

                if ($error_user_id <= 0) {
                    $errors['general'] = 'Member not found.';
                } elseif (empty($errors)) {
                    // Only a member of this project can receive a position.
                    $stmt = $pdo->prepare(
                        "SELECT user_id FROM project_members
                         WHERE project_id = ? AND user_id = ? AND project_role = 'member'"
                    );
                    $stmt->execute([$project_id, $error_user_id]);

                    if (!$stmt->fetch()) {
                        $errors['general'] = 'Member not found.';
                    }
                }

                if ($position_id !== null && empty($errors)) {
                    // A position from another project must never reach this member.
                    $stmt = $pdo->prepare('SELECT id FROM positions WHERE id = ? AND project_id = ?');
                    $stmt->execute([$position_id, $project_id]);

                    if (!$stmt->fetch()) {
                        $errors['position_id'] = 'Choose a valid position.';
                    }
                }

                if (empty($errors)) {
                    $stmt = $pdo->prepare(
                        "UPDATE project_members SET position_id = ?
                         WHERE project_id = ? AND user_id = ? AND project_role = 'member'"
                    );
                    $stmt->execute([$position_id, $project_id, $error_user_id]);

                    header('Location: ' . BASE_URL . '/pages/projects/team.php?id=' . $project_id . '&msg=position_assigned');
                    exit;
                }
            } elseif ($action === 'create_position' || $action === 'rename_position') {
                $position_id = 0;

                if ($action === 'rename_position') {
                    $position_filter = filter_var(
                        $_POST['position_id'] ?? null,
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]]
                    );
                    $position_id = $position_filter === false ? 0 : (int) $position_filter;
                }

                if ($action === 'rename_position' && $position_id <= 0) {
                    $errors['general'] = 'Position not found.';
                } else {
                    $saved = savePosition($pdo, $project_id, $position_id, $_POST);
                    $errors = $saved['errors'];

                    if ($action === 'create_position') {
                        $new_title = $saved['title'];
                        $new_level = $saved['level'] > 0 ? (string) $saved['level'] : '';
                    } else {
                        $error_position_id = $position_id;
                        $rename_title = $saved['title'];
                        $rename_level = $saved['level'] > 0 ? (string) $saved['level'] : '';
                    }

                    if (empty($errors)) {
                        $saved_code = $position_id > 0 ? 'position_renamed' : 'position_created';
                        header('Location: ' . BASE_URL . '/pages/projects/team.php?id=' . $project_id . '&msg=' . $saved_code);
                        exit;
                    }
                }
            } elseif ($action === 'delete_position') {
                $position_filter = filter_var(
                    $_POST['position_id'] ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                $position_id = $position_filter === false ? 0 : (int) $position_filter;

                if ($position_id <= 0) {
                    $errors['general'] = 'Position not found.';
                } else {
                    $stmt = $pdo->prepare('SELECT id FROM positions WHERE id = ? AND project_id = ?');
                    $stmt->execute([$position_id, $project_id]);

                    if (!$stmt->fetch()) {
                        $errors['general'] = 'Position not found.';
                    } else {
                        // Members keep their place; the label becomes NULL through the foreign key.
                        $stmt = $pdo->prepare('DELETE FROM positions WHERE id = ? AND project_id = ?');
                        $stmt->execute([$position_id, $project_id]);

                        header('Location: ' . BASE_URL . '/pages/projects/team.php?id=' . $project_id . '&msg=position_deleted');
                        exit;
                    }
                }
            } else {
                $errors['general'] = 'You cannot perform that action.';
            }
        } catch (PDOException $e) {
            logError($e->getMessage());
            $errors['general'] = 'Something went wrong. Please try again.';
        }
    }
}

try {
    $stmt = $pdo->prepare('SELECT id, title FROM projects WHERE id = ?');
    $stmt->execute([$project_id]);
    $project = $stmt->fetch();

    if (!$project) {
        header('Location: ' . BASE_URL . $not_found_path);
        exit;
    }

    // Positions belong to this project only, so another project's titles never appear here.
    $stmt = $pdo->prepare(
        'SELECT p.id, p.title, p.level, COUNT(pm.user_id) AS member_count
         FROM positions p
         LEFT JOIN project_members pm ON pm.position_id = p.id AND pm.project_id = p.project_id
         WHERE p.project_id = ?
         GROUP BY p.id, p.title, p.level
         ORDER BY p.level ASC, p.title ASC'
    );
    $stmt->execute([$project_id]);
    $positions = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT u.id, u.name, u.avatar, pm.project_role, pm.position_id, p.title AS position_title
         FROM project_members pm
         JOIN users u ON u.id = pm.user_id
         LEFT JOIN positions p ON p.id = pm.position_id AND p.project_id = pm.project_id
         WHERE pm.project_id = ?
         ORDER BY pm.project_role, u.name"
    );
    $stmt->execute([$project_id]);
    $team_members = $stmt->fetchAll();
} catch (PDOException $e) {
    logError($e->getMessage());
    $db_error = 'Something went wrong. Please try again.';
}

$notices = [
    'position_assigned' => 'Member position updated.',
    'position_created' => 'Position added.',
    'position_renamed' => 'Position renamed.',
    'position_deleted' => 'Position deleted.',
];

$notice = $notices[sanitize($_GET['msg'] ?? '')] ?? '';

$page_title = 'Project team';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1>Team</h1>
        <p><?php echo e($project['title'] ?? 'Project'); ?> · Members, roles, and position labels.</p>
    </div>
    <div class="page-actions">
        <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo $project_id; ?>">Project tasks</a>
    </div>
</div>

<?php if ($notice !== ''): ?>
    <div class="alert-success"><?php echo e($notice); ?></div>
<?php endif; ?>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if ($db_error !== ''): ?>
    <div class="alert-error"><?php echo e($db_error); ?></div>
<?php endif; ?>

<nav class="project-tabs" aria-label="Project sections">
    <a class="project-tab" href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo $project_id; ?>&amp;tab=about">
        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
        About
    </a>
    <a class="project-tab" href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo $project_id; ?>&amp;tab=tasks">
        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13"/><path d="m3.5 6 .8.8 1.7-1.7M3.5 12l.8.8 1.7-1.7M3.5 18l.8.8 1.7-1.7"/></svg>
        Tasks
    </a>
    <a class="project-tab is-active" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>" aria-current="page">
        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        Team
    </a>
</nav>

<section class="panel" aria-labelledby="team-members-title">
    <div class="panel-head">
        <div>
            <h2 id="team-members-title">Team members</h2>
            <p><?php echo count($team_members); ?> people · Project roles define access; positions are optional labels.</p>
        </div>
    </div>
    <div class="panel-body">
<?php if ($db_error !== ''): ?>
                    <p class="empty"><?php echo emptyStateIconMarkup(); ?>Team members are unavailable right now.</p>
<?php elseif (empty($team_members)): ?>
                    <p class="empty"><?php echo emptyStateIconMarkup(); ?>No team members found.</p>
<?php else: ?>
    <table class="table">
        <thead>
            <tr>
                <th>Person</th>
                <th>Project role</th>
                <th>Position</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($team_members as $team_member): ?>
                <tr>
                    <td>
                        <span class="row">
                            <?php echo userAvatarMarkup($team_member['name'], $team_member['avatar']); ?>
                            <span><?php echo e($team_member['name']); ?></span>
                        </span>
                    </td>
                    <td><span class="role-chip role-chip-<?php echo e($team_member['project_role']); ?>"><?php echo e(ucfirst($team_member['project_role'])); ?></span></td>
                    <td>
                        <?php if ($team_member['project_role'] === 'member' && $can_manage_positions): ?>
                            <form class="project-team-position-form" method="post" action="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="assign_position">
                                <input type="hidden" name="user_id" value="<?php echo (int) $team_member['id']; ?>">
                                <div class="field<?php echo isset($errors['position_id']) && $error_user_id === (int) $team_member['id'] ? ' has-error' : ''; ?>">
                                    <label class="sr-only" for="position-for-<?php echo (int) $team_member['id']; ?>">Position for <?php echo e($team_member['name']); ?></label>
                                    <select id="position-for-<?php echo (int) $team_member['id']; ?>" name="position_id">
                                        <option value="">No position</option>
                                        <?php foreach ($positions as $position): ?>
                                            <?php
                                            $selected_position_id = $error_user_id === (int) $team_member['id']
                                                ? $submitted_position_id
                                                : ($team_member['position_id'] === null ? null : (int) $team_member['position_id']);
                                            ?>
                                            <option value="<?php echo (int) $position['id']; ?>" <?php echo $selected_position_id === (int) $position['id'] ? 'selected' : ''; ?>>
                                                <?php echo e($position['title']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (isset($errors['position_id']) && $error_user_id === (int) $team_member['id']): ?>
                                        <span class="error"><?php echo e($errors['position_id']); ?></span>
                                    <?php endif; ?>
                                </div>
                                <button type="submit" class="btn">Save</button>
                            </form>
                        <?php else: ?>
                            <?php echo $team_member['position_title'] === null ? '&mdash;' : e($team_member['position_title']); ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="project-positions-title">
    <div class="panel-head">
        <div>
            <h2 id="project-positions-title">Position titles</h2>
            <p>Optional labels for organizing work. They do not change project permissions.</p>
        </div>
    </div>
    <div class="panel-body">

<?php if (!$can_manage_positions): ?>
    <p class="muted-text">Only this project's manager can add, rename, or delete position titles.</p>
<?php endif; ?>

<?php if ($db_error !== ''): ?>
                    <p class="empty"><?php echo emptyStateIconMarkup(); ?>Position titles are unavailable right now.</p>
<?php elseif (empty($positions)): ?>
                    <p class="empty"><?php echo emptyStateIconMarkup(); ?>No position titles have been added yet.</p>
<?php else: ?>
    <table class="table">
        <thead>
            <tr>
                <th>Position</th>
                <th>Assigned members</th>
                <?php if ($can_manage_positions): ?>
                    <th>Actions</th>
                <?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($positions as $position): ?>
                <?php
                $is_editing = $action === 'rename_position' && $error_position_id === (int) $position['id'];
                $edit_title = $is_editing ? $rename_title : $position['title'];
                $edit_level = $is_editing ? $rename_level : (string) (int) $position['level'];
                ?>
                <tr>
                    <td>
                        <strong><?php echo e($position['title']); ?></strong>
                        <span class="muted-text">Level <?php echo (int) $position['level']; ?></span>
                    </td>
                    <td><?php echo (int) $position['member_count']; ?></td>
                    <?php if ($can_manage_positions): ?>
                        <td>
                            <details class="project-position-actions" <?php echo $is_editing ? 'open' : ''; ?>>
                                <summary class="btn">Edit</summary>
                                <div class="project-position-editor">
                                    <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="action" value="rename_position">
                                        <input type="hidden" name="position_id" value="<?php echo (int) $position['id']; ?>">
                                        <div class="row">
                                            <div class="field<?php echo $is_editing && isset($errors['title']) ? ' has-error' : ''; ?>">
                                                <label for="position-title-<?php echo (int) $position['id']; ?>">Position name</label>
                                                <input type="text" id="position-title-<?php echo (int) $position['id']; ?>" name="title" maxlength="100" value="<?php echo e($edit_title); ?>" required>
                                                <?php if ($is_editing && isset($errors['title'])): ?><span class="error"><?php echo e($errors['title']); ?></span><?php endif; ?>
                                            </div>
                                            <div class="field<?php echo $is_editing && isset($errors['level']) ? ' has-error' : ''; ?>">
                                                <label for="position-level-<?php echo (int) $position['id']; ?>">Level (1 = highest)</label>
                                                <input type="number" id="position-level-<?php echo (int) $position['id']; ?>" name="level" min="1" max="9" value="<?php echo e($edit_level); ?>" required>
                                                <?php if ($is_editing && isset($errors['level'])): ?><span class="error"><?php echo e($errors['level']); ?></span><?php endif; ?>
                                            </div>
                                            <button type="submit" class="btn btn-primary">Save changes</button>
                                        </div>
                                    </form>
                                    <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>" onsubmit="return confirm('Delete this position? Members holding it lose the label.');">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="action" value="delete_position">
                                        <input type="hidden" name="position_id" value="<?php echo (int) $position['id']; ?>">
                                        <button type="submit" class="btn btn-danger">Delete position</button>
                                    </form>
                                </div>
                            </details>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php if ($can_manage_positions): ?>
    <h3>Add a position title</h3>

    <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="create_position">

        <div class="field<?php echo $action === 'create_position' && isset($errors['title']) ? ' has-error' : ''; ?>">
            <label for="new-position-title">Title</label>
            <input type="text" id="new-position-title" name="title" maxlength="100" value="<?php echo e($new_title); ?>" required>
            <?php if ($action === 'create_position' && isset($errors['title'])): ?>
                <span class="error"><?php echo e($errors['title']); ?></span>
            <?php endif; ?>
        </div>

        <div class="field<?php echo $action === 'create_position' && isset($errors['level']) ? ' has-error' : ''; ?>">
            <label for="new-position-level">Level (1 = highest rank)</label>
            <input type="number" id="new-position-level" name="level" min="1" max="9" value="<?php echo e($new_level); ?>" required>
            <?php if ($action === 'create_position' && isset($errors['level'])): ?>
                <span class="error"><?php echo e($errors['level']); ?></span>
            <?php endif; ?>
        </div>

        <button type="submit" class="btn btn-primary">Add position</button>
    </form>
<?php endif; ?>
    </div>
</section>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
