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
                        header('Location: ' . BASE_URL . '/pages/projects/team.php?id=' . $project_id . '&tab=positions&msg=' . $saved_code);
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
    $stmt = $pdo->prepare('SELECT id, title, color FROM projects WHERE id = ?');
    $stmt->execute([$project_id]);
    $project = $stmt->fetch();

    if (!$project) {
        header('Location: ' . BASE_URL . $not_found_path);
        exit;
    }

    // Positions belong to this project only, so another project's titles never appear here.
    $stmt = $pdo->prepare(
        'SELECT p.id, p.title, COUNT(pm.user_id) AS member_count
         FROM positions p
         LEFT JOIN project_members pm ON pm.position_id = p.id AND pm.project_id = p.project_id
         WHERE p.project_id = ?
         GROUP BY p.id, p.title
         ORDER BY p.title ASC'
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
$tab = sanitize($_GET['tab'] ?? '') === 'positions' ? 'positions' : 'team';

$page_title = 'Project team';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1><span class="dashboard-project-progress-icon project-title-icon <?php echo e(getProjectColorClass($project['color'] ?? 'blue')); ?>" aria-hidden="true"><?php echo $nav_icons['folder']; ?></span><?php echo e($project['title'] ?? 'Project'); ?></h1>
        <p>Members, roles, and position labels.</p>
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
        About
    </a>
    <a class="project-tab" href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo $project_id; ?>&amp;tab=tasks">
        Board
    </a>
    <a class="project-tab<?php echo $tab === 'team' ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>"<?php echo $tab === 'team' ? ' aria-current="page"' : ''; ?>>
        Team
    </a>
    <a class="project-tab<?php echo $tab === 'positions' ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>&amp;tab=positions"<?php echo $tab === 'positions' ? ' aria-current="page"' : ''; ?>>
        Positions
    </a>
    <div class="page-actions">
        <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo $project_id; ?>">Open task list</a>
        <?php if ($tab === 'positions' && $can_manage_positions): ?>
            <button type="button" class="btn btn-primary" data-action-dialog="new-position-dialog">+ Add position</button>
        <?php endif; ?>
    </div>
</nav>

<section class="task-list-main" aria-label="Project team">
    <?php if ($tab === 'team'): ?>
        <div class="task-list-table user-list-table team-list-table" role="table" aria-label="Project team">
        <div class="task-list-columns user-list-columns" role="row">
            <div class="task-list-cell" role="columnheader">Name</div>
            <div class="task-list-cell" role="columnheader">Role</div>
            <div class="task-list-cell" role="columnheader">Position</div>
            <div class="task-list-cell task-list-actions-heading" role="columnheader"><span class="sr-only">Actions</span></div>
        </div>

        <?php if ($db_error !== ''): ?>
            <p class="empty"><?php echo emptyStateIconMarkup(); ?>Team members are unavailable right now.</p>
        <?php elseif (empty($team_members)): ?>
            <p class="empty"><?php echo emptyStateIconMarkup(); ?>No team members found.</p>
        <?php else: ?>
            <div class="task-list-rows user-list-rows" role="rowgroup">
                <?php foreach ($team_members as $team_member): ?>
                    <?php
                    $member_id = (int) $team_member['id'];
                    $selected_position_id = $error_user_id === $member_id
                        ? $submitted_position_id
                        : ($team_member['position_id'] === null ? null : (int) $team_member['position_id']);
                    $selected_position_label = 'No position';
                    foreach ($positions as $position) {
                        if ($selected_position_id === (int) $position['id']) {
                            $selected_position_label = $position['title'];
                            break;
                        }
                    }
                    ?>
                    <div class="task-list-row user-list-row" role="row">
                        <div class="task-list-cell" role="cell">
                            <span class="row">
                                <?php echo userAvatarMarkup($team_member['name'], $team_member['avatar']); ?>
                                <span class="user-name-text"><?php echo e($team_member['name']); ?></span>
                            </span>
                        </div>
                        <div class="task-list-cell" role="cell">
                            <span class="user-name-text"><?php echo e(ucfirst($team_member['project_role'])); ?></span>
                        </div>
                        <div class="task-list-cell" role="cell">
                            <?php if ($team_member['position_title'] !== null): ?>
                                <span class="user-name-text"><?php echo e($team_member['position_title']); ?></span>
                            <?php elseif ($team_member['project_role'] === 'manager'): ?>
                                <span class="user-name-text">Project Lead</span>
                            <?php else: ?>
                                <span class="muted-text">&mdash;</span>
                            <?php endif; ?>
                        </div>
                        <div class="task-list-cell task-action-cell" role="cell">
                            <?php if ($team_member['project_role'] === 'member' && $can_manage_positions): ?>
                                <button type="button" class="task-action-trigger" aria-label="Edit position for <?php echo e($team_member['name']); ?>" title="Edit position" data-action-dialog="edit-member-position-dialog-<?php echo $member_id; ?>">
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M13.5 3.5a2.12 2.12 0 0 1 3 3L6.5 16.5l-4 1 1-4z"></path>
                                    </svg>
                                </button>
                                <dialog class="task-create-modal" id="edit-member-position-dialog-<?php echo $member_id; ?>" aria-labelledby="edit-member-position-title-<?php echo $member_id; ?>"<?php echo isset($errors['position_id']) && $error_user_id === $member_id ? ' data-open-on-load' : ''; ?>>
                                    <div class="task-create-modal-head">
                                        <h2 id="edit-member-position-title-<?php echo $member_id; ?>">Edit position</h2>
                                        <button type="button" class="task-view-modal-close" aria-label="Close" data-dialog-close>&times;</button>
                                    </div>
                                    <div class="panel-body">
                                        <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>&amp;tab=positions">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="action" value="assign_position">
                                            <input type="hidden" name="user_id" value="<?php echo $member_id; ?>">
                                            <div class="field<?php echo isset($errors['position_id']) && $error_user_id === $member_id ? ' has-error' : ''; ?>">
                                                <label for="position-for-<?php echo $member_id; ?>">Position for <?php echo e($team_member['name']); ?></label>
                                                <select id="position-for-<?php echo $member_id; ?>" name="position_id">
                                                    <option value="" <?php echo $selected_position_id === null ? 'selected' : ''; ?>>No position</option>
                                                    <?php foreach ($positions as $position): ?>
                                                        <option value="<?php echo (int) $position['id']; ?>" <?php echo $selected_position_id === (int) $position['id'] ? 'selected' : ''; ?>>
                                                            <?php echo e($position['title']); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <?php if (isset($errors['position_id']) && $error_user_id === $member_id): ?>
                                                    <span class="error"><?php echo e($errors['position_id']); ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="task-create-actions">
                                                <button type="button" class="btn" data-dialog-close>Cancel</button>
                                                <button type="submit" class="btn btn-primary">Save</button>
                                            </div>
                                        </form>
                                    </div>
                                </dialog>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div>
            <?php endif; ?>

    </div>
    <?php else: ?>
        <div class="task-list-table user-list-table team-list-table positions-list-table" role="table" aria-label="Position titles">
            <div class="task-list-columns user-list-columns" role="row">
                <div class="task-list-cell" role="columnheader">Position</div>
                <div class="task-list-cell" role="columnheader">Assigned members</div>
                <div class="task-list-cell task-list-actions-heading" role="columnheader"><span class="sr-only">Actions</span></div>
            </div>

            <?php if ($db_error !== ''): ?>
                <p class="empty"><?php echo emptyStateIconMarkup(); ?>Position titles are unavailable right now.</p>
            <?php else: ?>
                <div class="task-list-rows user-list-rows" role="rowgroup">
                    <?php
                    $project_managers = array_values(array_filter($team_members, function ($tm) {
                        return ($tm['project_role'] ?? '') === 'manager';
                    }));
                    $members_by_position = [];
                    foreach ($team_members as $tm) {
                        if ($tm['position_id'] !== null) {
                            $members_by_position[(int) $tm['position_id']][] = $tm;
                        }
                    }
                    ?>
                    <?php if (!empty($project_managers)): ?>
                        <div class="task-list-row user-list-row" role="row">
                            <div class="task-list-cell" role="cell">
                                <span class="user-name-text">Project Lead</span>
                            </div>
                            <div class="task-list-cell" role="cell">
                                <span class="dashboard-project-progress-team">
                                    <?php foreach ($project_managers as $pm): ?>
                                        <span class="dashboard-project-progress-avatar" title="<?php echo e($pm['name']); ?>">
                                            <?php echo userAvatarMarkup($pm['name'], $pm['avatar']); ?>
                                        </span>
                                    <?php endforeach; ?>
                                </span>
                            </div>
                            <div class="task-list-cell task-action-cell" role="cell"></div>
                        </div>
                    <?php endif; ?>
                    <?php foreach ($positions as $position): ?>
                            <?php
                            $pos_id = (int) $position['id'];
                            $is_editing = $action === 'rename_position' && $error_position_id === $pos_id;
                            $edit_title = $is_editing ? $rename_title : $position['title'];
                            ?>
                            <div class="task-list-row user-list-row" role="row">
                                <div class="task-list-cell" role="cell">
                                    <span class="user-name-text"><?php echo e($position['title']); ?></span>
                                </div>
                                <div class="task-list-cell" role="cell">
                                    <?php
                                    $assigned_list = $members_by_position[$pos_id] ?? [];
                                    $visible_members = array_slice($assigned_list, 0, 5);
                                    $extra_members = count($assigned_list) - count($visible_members);
                                    ?>
                                    <?php if (empty($assigned_list)): ?>
                                        <span class="muted-text">&mdash;</span>
                                    <?php else: ?>
                                        <span class="dashboard-project-progress-team">
                                            <?php foreach ($visible_members as $assigned_member): ?>
                                                <span class="dashboard-project-progress-avatar" title="<?php echo e($assigned_member['name']); ?>">
                                                    <?php echo userAvatarMarkup($assigned_member['name'], $assigned_member['avatar']); ?>
                                                </span>
                                            <?php endforeach; ?>
                                            <?php if ($extra_members > 0): ?>
                                                <span class="dashboard-project-progress-overflow">+<?php echo $extra_members; ?></span>
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="task-list-cell task-action-cell" role="cell">
                                    <?php if ($can_manage_positions): ?>
                                        <button type="button" class="task-action-trigger" aria-label="Edit position <?php echo e($position['title']); ?>" title="Edit position" data-action-dialog="edit-position-dialog-<?php echo $pos_id; ?>">
                                            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M13.5 3.5a2.12 2.12 0 0 1 3 3L6.5 16.5l-4 1 1-4z"></path>
                                            </svg>
                                        </button>
                                        <dialog class="task-create-modal" id="edit-position-dialog-<?php echo $pos_id; ?>" aria-labelledby="edit-position-title-<?php echo $pos_id; ?>"<?php echo $is_editing ? ' data-open-on-load' : ''; ?>>
                                            <div class="task-create-modal-head">
                                                <h2 id="edit-position-title-<?php echo $pos_id; ?>">Edit position</h2>
                                                <button type="button" class="task-view-modal-close" aria-label="Close" data-dialog-close>&times;</button>
                                            </div>
                                            <div class="panel-body">
                                                <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>&amp;tab=positions">
                                                    <?php echo csrfField(); ?>
                                                    <input type="hidden" name="action" value="rename_position">
                                                    <input type="hidden" name="position_id" value="<?php echo $pos_id; ?>">
                                                    <div class="field<?php echo $is_editing && isset($errors['title']) ? ' has-error' : ''; ?>">
                                                        <label for="position-title-<?php echo $pos_id; ?>">Position name</label>
                                                        <input type="text" id="position-title-<?php echo $pos_id; ?>" name="title" maxlength="100" value="<?php echo e($edit_title); ?>" required>
                                                        <?php if ($is_editing && isset($errors['title'])): ?><span class="error"><?php echo e($errors['title']); ?></span><?php endif; ?>
                                                    </div>
                                                    <div class="task-create-actions">
                                                        <button type="submit" form="delete-position-form-<?php echo $pos_id; ?>" class="btn btn-danger">Delete position</button>
                                                        <button type="submit" class="btn btn-primary">Save changes</button>
                                                    </div>
                                                </form>
                                                <form id="delete-position-form-<?php echo $pos_id; ?>" method="post" action="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>&amp;tab=positions" onsubmit="return confirm('Delete this position? Members holding it lose the label.');">
                                                    <?php echo csrfField(); ?>
                                                    <input type="hidden" name="action" value="delete_position">
                                                    <input type="hidden" name="position_id" value="<?php echo $pos_id; ?>">
                                                </form>
                                            </div>
                                        </dialog>
                                    <?php else: ?>
                                        <span class="muted-text">&mdash;</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<?php if ($can_manage_positions): ?>
    <dialog class="task-create-modal" id="new-position-dialog" aria-labelledby="new-position-dialog-title"<?php echo $action === 'create_position' && !empty($errors) ? ' data-open-on-load' : ''; ?>>
        <div class="task-create-modal-head">
            <h2 id="new-position-dialog-title">Add position</h2>
            <button type="button" class="task-view-modal-close" aria-label="Close" data-dialog-close>&times;</button>
        </div>
        <div class="panel-body">
            <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>&amp;tab=positions">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="create_position">
                <div class="field<?php echo $action === 'create_position' && isset($errors['title']) ? ' has-error' : ''; ?>">
                    <label for="new-position-title">Title</label>
                    <input type="text" id="new-position-title" name="title" maxlength="100" value="<?php echo e($new_title); ?>" required>
                    <?php if ($action === 'create_position' && isset($errors['title'])): ?>
                        <span class="error"><?php echo e($errors['title']); ?></span>
                    <?php endif; ?>
                </div>
                <div class="task-create-actions">
                    <button type="button" class="btn" data-dialog-close>Cancel</button>
                    <button type="submit" class="btn btn-primary">Add position</button>
                </div>
            </form>
        </div>
    </dialog>
<?php endif; ?>

<div class="user-role-dropdown-portal" data-user-role-portal popover="manual"></div>
<script src="<?php echo BASE_URL; ?>/assets/js/user-role-dropdown.js?v=<?php echo filemtime(BASE_PATH . '/assets/js/user-role-dropdown.js'); ?>" defer></script>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
