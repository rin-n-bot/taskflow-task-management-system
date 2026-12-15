<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireRole('admin');

$own_id = (int) $_SESSION['user_id'];

$errors = [];
$notice = '';
$problem = '';
$db_error = '';
$create_user_submitted = false;
$users = [];
$roles = ['admin' => 'Admin', 'manager' => 'Manager', 'member' => 'Member'];
$create_name = '';
$create_email = '';
$create_role = 'member';
$role_filter = sanitize($_GET['role'] ?? 'all');
$role_filters = array_merge(['all'], array_keys($roles));
$search_query = sanitize($_GET['q'] ?? '');
$user_counts = array_fill_keys($role_filters, 0);

if (!in_array($role_filter, $role_filters, true)) {
    $role_filter = 'all';
}

$search_query = function_exists('mb_substr')
    ? mb_substr($search_query, 0, 150)
    : substr($search_query, 0, 150);

// Handle account creation, role changes, and deletions (all POST, same page).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        header('Location: ' . BASE_URL . '/pages/admin/users.php?msg=csrf_failed');
        exit;
    }

    $action = sanitize($_POST['action'] ?? '');
    $target_filter = filter_var(
        $_POST['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $target_id = $target_filter === false ? 0 : (int) $target_filter;

    if ($action === 'create_user') {
        $create_user_submitted = true;
        $create_name = sanitize($_POST['name'] ?? '');
        $create_email = sanitize($_POST['email'] ?? '');
        $create_role = sanitize($_POST['role'] ?? '');
        $errors = validateUser($_POST);

        if (!array_key_exists($create_role, $roles)) {
            $errors['role'] = 'Choose a valid role.';
        }

        if (empty($errors)) {
            try {
                $stmt = $pdo->prepare(
                    'INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)'
                );
                $stmt->execute([
                    $create_name,
                    $create_email,
                    password_hash((string) $_POST['password'], PASSWORD_DEFAULT),
                    $create_role,
                ]);

                header('Location: ' . BASE_URL . '/pages/admin/users.php?msg=user_created');
                exit;
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $errors['email'] = 'An account with this email already exists.';
                } else {
                    logError($e->getMessage());
                    $errors['general'] = 'Something went wrong. Please try again.';
                }
            }
        }
    } elseif ($action === 'save_roles') {
        $submitted_roles = $_POST['roles'] ?? [];
        $role_changes = [];

        if (!is_array($submitted_roles)) {
            $errors['general'] = 'Invalid role update.';
        } else {
            try {
                $target_stmt = $pdo->prepare(
                    'SELECT id, role,
                            EXISTS (SELECT 1 FROM project_members pm WHERE pm.user_id = users.id) AS is_project_member
                     FROM users
                     WHERE id = ?'
                );

                foreach ($submitted_roles as $user_id_input => $new_role_input) {
                    $target_filter = filter_var(
                        $user_id_input,
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]]
                    );
                    $target_id = $target_filter === false ? 0 : (int) $target_filter;
                    $new_role = sanitize($new_role_input);

                    if ($target_id <= 0 || !array_key_exists($new_role, $roles)) {
                        $errors['general'] = 'Invalid role update.';
                        break;
                    }

                    $target_stmt->execute([$target_id]);
                    $target_user = $target_stmt->fetch();

                    if (!$target_user) {
                        $errors['general'] = 'One or more users could not be found.';
                        break;
                    }

                    if ($target_user['role'] === $new_role) {
                        continue;
                    }

                    if ($target_id === $own_id) {
                        $errors['general'] = 'You cannot change your own role.';
                        break;
                    }

                    if ((int) $target_user['is_project_member'] === 1) {
                        $errors['general'] = 'Cannot change the role of a user who belongs to a project.';
                        break;
                    }

                    $role_changes[] = ['user_id' => $target_id, 'role' => $new_role];
                }

                if (!isset($errors['general']) && empty($role_changes)) {
                    header('Location: ' . BASE_URL . '/pages/admin/users.php?msg=role_unchanged');
                    exit;
                }

                if (!isset($errors['general'])) {
                    $pdo->beginTransaction();
                    $update_stmt = $pdo->prepare('UPDATE users SET role = ? WHERE id = ?');

                    foreach ($role_changes as $role_change) {
                        $update_stmt->execute([$role_change['role'], $role_change['user_id']]);
                    }

                    $pdo->commit();
                    header('Location: ' . BASE_URL . '/pages/admin/users.php?msg=role_changed');
                    exit;
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                logError($e->getMessage());
                $errors['general'] = 'Something went wrong. Please try again.';
            }
        }
    } elseif ($action === 'delete_user') {
        if ($target_id <= 0) {
            $errors['general'] = 'Invalid user.';
        } elseif ($target_id === $own_id) {
            $errors['general'] = 'You cannot delete your own account.';
        } else {
            try {
                $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
                $stmt->execute([$target_id]);

                if ($stmt->rowCount() === 0) {
                    header('Location: ' . BASE_URL . '/pages/admin/users.php?msg=notfound');
                    exit;
                }

                header('Location: ' . BASE_URL . '/pages/admin/users.php?msg=user_deleted');
                exit;
            } catch (PDOException $e) {
                logError($e->getMessage());

                // FK constraint: user still owns tasks, projects, memberships, or submissions.
                if ($e->getCode() === '23000') {
                    $errors['general'] = 'Reassign or delete this user\'s tasks, projects, project memberships, and submissions first.';
                } else {
                    $errors['general'] = 'Something went wrong. Please try again.';
                }
            }
        }
    }
}

try {
    $count_sql = 'SELECT role, COUNT(*) AS user_count FROM users';
    $count_params = [];

    if ($search_query !== '') {
        $count_sql .= ' WHERE (name LIKE ? OR email LIKE ?)';
        $search_pattern = '%' . $search_query . '%';
        $count_params[] = $search_pattern;
        $count_params[] = $search_pattern;
    }

    $count_sql .= ' GROUP BY role';
    $count_stmt = $pdo->prepare($count_sql);
    $count_stmt->execute($count_params);

    foreach ($count_stmt->fetchAll() as $role_count) {
        $role_key = $role_count['role'];
        $role_value = (int) $role_count['user_count'];
        $user_counts[$role_key] = $role_value;
        $user_counts['all'] += $role_value;
    }

    $sql = 'SELECT id, name, email, role, avatar, created_at,
                   EXISTS (SELECT 1 FROM project_members pm WHERE pm.user_id = users.id) AS is_project_member
            FROM users';
    $conditions = [];
    $params = [];

    if ($role_filter !== 'all') {
        $conditions[] = 'role = ?';
        $params[] = $role_filter;
    }

    if ($search_query !== '') {
        $conditions[] = '(name LIKE ? OR email LIKE ?)';
        $search_pattern = '%' . $search_query . '%';
        $params[] = $search_pattern;
        $params[] = $search_pattern;
    }

    if (!empty($conditions)) {
        $sql .= ' WHERE ' . implode(' AND ', $conditions);
    }

    $sql .= ' ORDER BY id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $users = $stmt->fetchAll();
} catch (PDOException $e) {
    logError($e->getMessage());
    $db_error = 'Something went wrong. Please try again.';
    $users = [];
}

$notices = [
    'user_created' => 'User created.',
    'role_changed' => 'Role updated.',
    'role_unchanged' => 'This user already has that role.',
    'user_deleted' => 'User deleted.',
    'csrf_failed' => 'Invalid request. Please try again.',
];

$problems = [
    'notfound' => 'User not found.',
];

$code = sanitize($_GET['msg'] ?? '');
$notice = $notices[$code] ?? '';
$problem = $problems[$code] ?? '';

$page_title = 'Manage Users';
$main_class = 'users-page';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1>Manage Users</h1>
    </div>
    <?php if ($db_error === ''): ?>
        <div class="page-actions">
            <button type="button" class="btn btn-primary" aria-haspopup="dialog" aria-controls="new-user-dialog" data-action-dialog="new-user-dialog">
                <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <path d="M12 5v14M5 12h14"></path>
                </svg>
                Create user
            </button>
        </div>
    <?php endif; ?>
</div>

<?php if ($notice !== ''): ?>
    <div class="alert-success"><?php echo e($notice); ?></div>
<?php endif; ?>

<?php if ($problem !== ''): ?>
    <div class="alert-error"><?php echo e($problem); ?></div>
<?php endif; ?>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if ($db_error !== ''): ?>
    <div class="alert-error"><?php echo e($db_error); ?></div>
<?php else: ?>
    <dialog class="task-create-modal" id="new-user-dialog" aria-labelledby="new-user-dialog-title"<?php echo $create_user_submitted && !empty($errors) ? ' data-open-on-load' : ''; ?>>
        <div class="task-create-modal-head">
            <h2 id="new-user-dialog-title">Create user</h2>
            <form method="dialog">
                <button type="submit" class="btn" aria-label="Close create user dialog">&times;</button>
            </form>
        </div>
        <div class="task-create-embedded">
            <form method="post" action="<?php echo BASE_URL; ?>/pages/admin/users.php">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="create_user">
                <div class="field<?php echo isset($errors['name']) ? ' has-error' : ''; ?>">
                    <label for="new-user-name">Name</label>
                    <input id="new-user-name" type="text" name="name" maxlength="100" value="<?php echo e($create_name); ?>" required>
                    <?php if (isset($errors['name'])): ?><span class="error"><?php echo e($errors['name']); ?></span><?php endif; ?>
                </div>
                <div class="field<?php echo isset($errors['email']) ? ' has-error' : ''; ?>">
                    <label for="new-user-email">Email</label>
                    <input id="new-user-email" type="email" name="email" maxlength="150" value="<?php echo e($create_email); ?>" required>
                    <?php if (isset($errors['email'])): ?><span class="error"><?php echo e($errors['email']); ?></span><?php endif; ?>
                </div>
                <div class="field<?php echo isset($errors['password']) ? ' has-error' : ''; ?>">
                    <label for="new-user-password">Temporary password</label>
                    <input id="new-user-password" type="password" name="password" minlength="8" required>
                    <?php if (isset($errors['password'])): ?><span class="error"><?php echo e($errors['password']); ?></span><?php endif; ?>
                </div>
                <div class="field<?php echo isset($errors['confirm']) ? ' has-error' : ''; ?>">
                    <label for="new-user-confirm">Confirm password</label>
                    <input id="new-user-confirm" type="password" name="confirm" minlength="8" required>
                    <?php if (isset($errors['confirm'])): ?><span class="error"><?php echo e($errors['confirm']); ?></span><?php endif; ?>
                </div>
                <div class="field<?php echo isset($errors['role']) ? ' has-error' : ''; ?>">
                    <label for="new-user-role">Role</label>
                    <select id="new-user-role" name="role" required>
                        <?php foreach ($roles as $value => $label): ?>
                            <option value="<?php echo e($value); ?>" <?php echo $create_role === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (isset($errors['role'])): ?><span class="error"><?php echo e($errors['role']); ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-primary">Create user</button>
            </form>
        </div>
    </dialog>

    <section class="task-list-view" aria-label="User list">
        <div class="user-list-toolbar">
            <form class="toolbar task-toolbar user-search-form" method="get" action="<?php echo BASE_URL; ?>/pages/admin/users.php">
                <label class="task-search-control user-search-control">
                    <span class="task-search-icon" aria-hidden="true"></span>
                    <input class="task-search-input" type="search" name="q" value="<?php echo e($search_query); ?>" placeholder="Search users" aria-label="Search users by name or email">
                </label>
                <?php if ($role_filter !== 'all'): ?>
                    <input type="hidden" name="role" value="<?php echo e($role_filter); ?>">
                <?php endif; ?>
            </form>

            <nav class="user-role-tabs dashboard-member-task-tabs" aria-label="Filter users by role">
                <?php foreach (['all' => 'All'] + $roles as $filter_value => $filter_label): ?>
                    <?php $filter_url = BASE_URL . '/pages/admin/users.php?' . http_build_query(array_filter([
                        'role' => $filter_value === 'all' ? null : $filter_value,
                        'q' => $search_query !== '' ? $search_query : null,
                    ])); ?>
                    <a class="dashboard-member-task-tab<?php echo $role_filter === $filter_value ? ' is-active' : ''; ?>" href="<?php echo e($filter_url); ?>"<?php echo $role_filter === $filter_value ? ' aria-current="page"' : ''; ?>>
                        <?php echo e($filter_label); ?>
                        <span class="dashboard-member-task-count"><?php echo $user_counts[$filter_value]; ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>

        <div class="task-list-main">
        <?php if (empty($users)): ?>
            <p class="empty"><?php echo emptyStateIconMarkup(); ?><?php echo $search_query !== '' || $role_filter !== 'all' ? 'No users match these filters.' : 'No users found.'; ?></p>
        <?php else: ?>
    <div class="task-list-table user-list-table" role="table" aria-label="Users">
        <div class="task-list-columns" role="row">
            <span role="columnheader">Name</span>
            <span role="columnheader">ID</span>
            <span role="columnheader">Email</span>
            <span role="columnheader">Created</span>
            <span role="columnheader">Role</span>
            <span role="columnheader" class="task-list-actions-heading sr-only">Actions</span>
        </div>
        <div class="task-list-rows" role="rowgroup">
            <?php foreach ($users as $user): ?>
                <?php
                $is_self = (int) $user['id'] === $own_id;
                $role_locked = $is_self || (int) $user['is_project_member'] === 1;
                $role_notice_id = 'user-role-notice-' . (int) $user['id'];
                ?>
                <div class="user-list-row" role="row">
                    <div class="task-list-cell" role="cell">
                        <span class="row">
                            <?php echo userAvatarMarkup($user['name'], $user['avatar']); ?>
                            <span class="user-name-text" title="<?php echo e($user['name']); ?>"><?php echo e($user['name']); ?></span>
                            <?php if ($user['role'] === 'admin'): ?>
                                <svg class="user-role-admin-crown" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-label="Admin">
                                    <path d="m2.5 7 4.3 3.3L12 4l5.2 6.3L21.5 7l-1.7 12H4.2L2.5 7Z"></path>
                                    <path d="M4.2 15.5h15.6"></path>
                                </svg>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="task-list-cell" role="cell">
                        <span class="task-row-id"><?php echo e(formatRecordId('USR', $user['id'])); ?></span>
                    </div>
                    <div class="task-list-cell" role="cell">
                        <span class="user-email-text" title="<?php echo e($user['email']); ?>"><?php echo e($user['email']); ?></span>
                    </div>
                    <div class="task-list-cell task-due-cell" role="cell">
                        <span class="task-date-mark" aria-hidden="true"></span>
                        <span><?php echo e(date('M j, Y', strtotime($user['created_at']))); ?></span>
                    </div>
                    <div class="task-list-cell" role="cell">
                        <div class="user-role-control">
                            <?php if ($role_locked): ?>
                                <button
                                    type="button"
                                    class="user-role-select is-locked"
                                    aria-label="Show role restriction for <?php echo e($user['name']); ?>"
                                    aria-controls="<?php echo e($role_notice_id); ?>"
                                    popovertarget="<?php echo e($role_notice_id); ?>"
                                ><?php echo e($roles[$user['role']]); ?></button>
                                <div class="alert-error user-role-notice" id="<?php echo e($role_notice_id); ?>" popover="auto" role="status">
                                    <?php echo $is_self ? 'Your role is locked.' : 'Remove from projects to change role.'; ?>
                                </div>
                            <?php else: ?>
                                <select class="user-role-select" data-user-role-select form="user-role-form" name="roles[<?php echo (int) $user['id']; ?>]" aria-label="Role for <?php echo e($user['name']); ?>">
                                    <?php foreach ($roles as $value => $label): ?>
                                        <option value="<?php echo e($value); ?>" <?php echo $user['role'] === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <details class="project-status-dropdown user-role-dropdown" data-user-role-dropdown hidden>
                                    <summary class="project-status-trigger" aria-label="Choose role for <?php echo e($user['name']); ?>">
                                        <span data-role-label><?php echo e($roles[$user['role']]); ?></span>
                                    </summary>
                                    <div class="project-status-menu">
                                        <?php foreach ($roles as $value => $label): ?>
                                            <button type="button" class="project-status-option" data-role-option data-role-value="<?php echo e($value); ?>"<?php echo $user['role'] === $value ? ' aria-current="true"' : ''; ?>>
                                                <?php echo e($label); ?>
                                            </button>
                                        <?php endforeach; ?>
                                    </div>
                                </details>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="task-list-cell" role="cell">
                        <button type="button" class="btn task-action-trigger" aria-label="Open actions for <?php echo e($user['name']); ?>" aria-haspopup="dialog" aria-controls="user-actions-<?php echo (int) $user['id']; ?>" data-action-dialog="user-actions-<?php echo (int) $user['id']; ?>">&#8942;</button>
                        <dialog class="user-delete-dialog" id="user-actions-<?php echo (int) $user['id']; ?>" aria-labelledby="user-actions-title-<?php echo (int) $user['id']; ?>">
                            <div class="user-delete-dialog-body">
                                <div class="user-delete-dialog-content">
                                    <span class="user-delete-dialog-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M3 6h18"></path>
                                            <path d="M8 6V4h8v2"></path>
                                            <path d="m19 6-1 14H6L5 6"></path>
                                            <path d="M10 11v5M14 11v5"></path>
                                        </svg>
                                    </span>
                                    <div class="user-delete-dialog-copy">
                                        <h2 id="user-actions-title-<?php echo (int) $user['id']; ?>">Delete user?</h2>
                                        <p><strong><?php echo e($user['name']); ?></strong> and their account data will be permanently deleted. Reassign or delete their tasks, projects, and memberships first.</p>
                                        <?php if ($is_self): ?>
                                            <p class="user-delete-dialog-warning">You cannot delete your own account.</p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="user-delete-dialog-footer">
                                    <?php if (!$is_self): ?>
                                        <form method="dialog">
                                            <button type="submit" class="btn">Cancel</button>
                                        </form>
                                        <form method="post" action="<?php echo BASE_URL; ?>/pages/admin/users.php">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="action" value="delete_user">
                                            <input type="hidden" name="user_id" value="<?php echo (int) $user['id']; ?>">
                                            <button type="submit" class="btn btn-danger">Delete user</button>
                                        </form>
                                    <?php else: ?>
                                        <form method="dialog">
                                            <button type="submit" class="btn">Close</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </dialog>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="user-role-save-actions">
        <form class="user-role-save-form" id="user-role-form" method="post" action="<?php echo BASE_URL; ?>/pages/admin/users.php">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="save_roles">
            <button class="btn btn-primary" type="submit">
                <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M5 4h12l3 3v13H4V4h1Z"></path>
                    <path d="M8 4v6h8V4M8 20v-7h8v7"></path>
                </svg>
                Save changes
            </button>
        </form>
    </div>
        <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<div class="user-role-dropdown-portal" data-user-role-portal popover="manual"></div>
<script src="<?php echo BASE_URL; ?>/assets/js/user-role-dropdown.js?v=<?php echo filemtime(BASE_PATH . '/assets/js/user-role-dropdown.js'); ?>" defer></script>
<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
