<?php

require_once BASE_PATH . '/includes/auth.php';

$page_title = $page_title ?? 'Task Flow';
$is_auth_page = in_array($page_title, ['Log in', 'Register'], true);

$current_role = $_SESSION['role'] ?? '';
$has_action_dialogs = in_array($current_role, ['admin', 'manager', 'member'], true) && !$is_auth_page;
$current_name = $_SESSION['name'] ?? '';
$current_email = '';

// Pages set their own trail; anything else falls back to the page title.
if (empty($breadcrumb)) {
    $breadcrumb = [
        ['label' => 'Task Flow', 'url' => '/pages/dashboard.php'],
        ['label' => $page_title, 'url' => null],
    ];
}

$review_count = 0;
$sidebar_projects = [];

if (isLoggedIn()) {
    $review_count = countAwaitingReview($pdo, (int) ($_SESSION['user_id'] ?? 0), $current_role);

    try {
        $account_stmt = $pdo->prepare('SELECT email FROM users WHERE id = ?');
        $account_stmt->execute([(int) ($_SESSION['user_id'] ?? 0)]);
        $current_email = (string) ($account_stmt->fetchColumn() ?: '');
    } catch (PDOException $e) {
        logError($e->getMessage());
    }

    try {
        $project_sql = "SELECT p.id, p.title, p.status, p.color
                        FROM projects p";
        $project_params = [];

        if ($current_role === 'manager') {
            $project_sql .= " JOIN project_members pm ON pm.project_id = p.id
                              WHERE pm.user_id = ? AND pm.project_role = 'manager'";
            $project_params[] = (int) ($_SESSION['user_id'] ?? 0);
        } elseif ($current_role === 'member') {
            $project_sql .= " JOIN project_members pm ON pm.project_id = p.id
                              WHERE pm.user_id = ? AND pm.project_role = 'member'";
            $project_params[] = (int) ($_SESSION['user_id'] ?? 0);
        }

        $project_sql .= ' ORDER BY p.title LIMIT 6';
        $project_stmt = $pdo->prepare($project_sql);
        $project_stmt->execute($project_params);
        $sidebar_projects = $project_stmt->fetchAll();
    } catch (PDOException $e) {
        logError($e->getMessage());
    }
}

// Which sidebar entry stays highlighted for each page.
$is_dashboard = basename($_SERVER['SCRIPT_NAME'] ?? '') === 'dashboard.php';
$is_tasks = in_array($page_title, ['Tasks', 'My tasks', 'New task', 'Edit task', 'Task details', 'Submit for review'], true);
$is_assigned_projects = $page_title === 'Assigned Projects';
$tasks_nav_label = $current_role === 'member'
    ? 'My tasks'
    : 'Tasks';
$is_review = $page_title === 'Review Queue';
$is_teams = $page_title === 'My teams' || ($current_role === 'member' && $is_assigned_projects);
$is_projects = in_array($page_title, ['Projects', 'New project', 'Edit project', 'Project team'], true)
    || ($current_role === 'manager' && $is_assigned_projects);
$is_users = $page_title === 'Manage Users';

// Inline stroke icons, so the app needs no icon library.
$nav_paths = [
    'home' => 'M3 11.5 12 4l9 7.5M5.5 10v9h13v-9',
    'tasks' => 'M8.5 6.5h11M8.5 12h11M8.5 17.5h11M4 6.5h.01M4 12h.01M4 17.5h.01',
    'inbox' => 'M4 13.5 6.5 6h11l2.5 7.5V18H4zM4 13.5h4l1 2h6l1-2h4',
    'folder' => 'M3.5 7h6l2 2h9v9.5h-17z',
    'progress' => 'M12 3a9 9 0 1 0 9 9M12 7v5l3 2',
    'completed' => 'M22 11.08V12a10 10 0 1 1-5.93-9.14M9 11l3 3L22 4',
    'clock' => 'M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18M12 7v5l3 2',
    'users' => 'M9 11.5a3.2 3.2 0 1 0 0-6.4 3.2 3.2 0 0 0 0 6.4zM3 20c0-3.3 2.7-5.6 6-5.6s6 2.3 6 5.6M16.4 5.6a3 3 0 0 1 0 5.8M17.6 14.6c2.1.7 3.4 2.5 3.4 5.4',
    'user' => 'M12 12.2a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4.5 20.5c0-3.9 3.4-6.4 7.5-6.4s7.5 2.5 7.5 6.4',
    'logout' => 'M15 4h4v16h-4M10 8l-4 4 4 4M6.5 12H15',
];

$nav_icons = [];

foreach ($nav_paths as $icon_name => $icon_path) {
    $nav_icons[$icon_name] = '<svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
        . ' stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="' . $icon_path . '"/></svg>';
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($page_title); ?> | Task Flow</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo filemtime(BASE_PATH . '/assets/css/style.css'); ?>">
    <?php if ($has_action_dialogs): ?>
        <script src="<?php echo BASE_URL; ?>/assets/js/action-dialog.js?v=<?php echo filemtime(BASE_PATH . '/assets/js/action-dialog.js'); ?>" defer></script>
    <?php endif; ?>
</head>
<body class="theme-light"<?php echo $is_auth_page ? ' id="auth-page"' : ''; ?>>
    <div class="layout">
        <?php if (!$is_auth_page): ?>
            <aside class="sidebar">
                <div class="brand">
                    <span class="brand-mark" aria-hidden="true"></span>
                    <span>Task Flow</span>
                </div>

                <?php if (isLoggedIn()): ?>
                    <nav class="nav" aria-label="Main navigation">
                        <p class="nav-label">Workspace</p>

                        <a class="nav-item<?php echo $is_dashboard ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/dashboard.php">
                            <?php echo $nav_icons['home']; ?>
                            <span>Dashboard</span>
                        </a>

                        <a class="nav-item<?php echo $is_tasks ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/tasks/index.php">
                            <?php echo $nav_icons['tasks']; ?>
                            <span><?php echo e($tasks_nav_label); ?></span>
                        </a>

                        <?php if ($current_role === 'member'): ?>
                            <a class="nav-item<?php echo $is_teams ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/teams.php"<?php echo $is_teams ? ' aria-current="page"' : ''; ?>>
                                <?php echo $nav_icons['users']; ?>
                                <span>Assigned Project</span>
                            </a>
                        <?php endif; ?>

                        <?php if ($current_role === 'admin' || $current_role === 'manager'): ?>
                            <a class="nav-item<?php echo $is_review ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?status=in_review">
                                <?php echo $nav_icons['inbox']; ?>
                                <span>Review</span>
                                <?php if ($review_count > 0): ?>
                                    <span class="nav-badge"><?php echo (int) $review_count; ?></span>
                                <?php endif; ?>
                            </a>

                            <a class="nav-item<?php echo $is_projects ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/projects/index.php"<?php echo $is_projects ? ' aria-current="page"' : ''; ?>>
                                <?php echo $nav_icons['folder']; ?>
                                <span><?php echo $current_role === 'admin' ? 'Projects' : 'Assigned Project'; ?></span>
                            </a>
                        <?php endif; ?>

                        <?php if (!empty($sidebar_projects)): ?>
                            <p class="nav-label">Your projects</p>
                            <?php foreach ($sidebar_projects as $sidebar_project): ?>
                                <a class="nav-item nav-project-item<?php echo isset($active_sidebar_project_id) && (int) $active_sidebar_project_id === (int) $sidebar_project['id'] ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo (int) $sidebar_project['id']; ?>&amp;tab=tasks"<?php echo isset($active_sidebar_project_id) && (int) $active_sidebar_project_id === (int) $sidebar_project['id'] ? ' aria-current="page"' : ''; ?>>
                                    <span class="nav-project-icon <?php echo e(getProjectColorClass($sidebar_project['color'])); ?>" aria-hidden="true">
                                        <?php echo $nav_icons['folder']; ?>
                                    </span>
                                    <span><?php echo e($sidebar_project['title']); ?></span>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <?php if ($current_role === 'admin'): ?>
                            <p class="nav-label">Account</p>
                            <a class="nav-item<?php echo $is_users ? ' is-active' : ''; ?>" href="<?php echo BASE_URL; ?>/pages/admin/users.php">
                                <?php echo $nav_icons['users']; ?>
                                <span>Users</span>
                            </a>
                        <?php endif; ?>

                        <div class="sidebar-user">
                            <button type="button" class="sidebar-avatar-trigger" aria-label="Edit profile" title="Edit profile" aria-haspopup="dialog" aria-expanded="false" aria-controls="profile-edit-popover" popovertarget="profile-edit-popover" data-profile-popover-anchor="sidebar">
                                <?php echo userAvatarMarkup($current_name, $_SESSION['avatar'] ?? ''); ?>
                            </button>
                            <div class="sidebar-user-meta">
                                <div class="sidebar-user-name"><?php echo e($current_name); ?></div>
                                <div class="sidebar-user-role"><?php echo e($current_role); ?></div>
                            </div>
                            <form method="post" action="<?php echo BASE_URL; ?>/pages/logout.php">
                                <?php echo csrfField(); ?>
                                <button type="submit" class="nav-item sidebar-logout" aria-label="Log out" title="Log out">
                                    <?php echo $nav_icons['logout']; ?>
                                </button>
                            </form>
                        </div>
                    </nav>

                <?php else: ?>
                    <nav class="nav" aria-label="Main navigation">
                        <p class="nav-label">Get started</p>
                        <a class="nav-item" href="<?php echo BASE_URL; ?>/pages/login.php">
                            <?php echo $nav_icons['user']; ?>
                            <span>Log in</span>
                        </a>
                        <a class="nav-item" href="<?php echo BASE_URL; ?>/pages/register.php">
                            <?php echo $nav_icons['users']; ?>
                            <span>Register</span>
                        </a>
                    </nav>
                <?php endif; ?>
            </aside>
        <?php endif; ?>

        <div class="content">
            <?php if (!$is_auth_page): ?>
                <header class="topbar">
                    <nav class="breadcrumb" aria-label="Breadcrumb">
                        <?php foreach ($breadcrumb as $crumb_index => $crumb): ?>
                            <?php if ($crumb_index > 0): ?>
                                <span class="breadcrumb-sep">/</span>
                            <?php endif; ?>
                            <?php if (!empty($crumb['url'])): ?>
                                <a href="<?php echo BASE_URL . e($crumb['url']); ?>"><?php echo e($crumb['label']); ?></a>
                            <?php else: ?>
                                <strong><?php echo e($crumb['label']); ?></strong>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </nav>
                    <?php if (isLoggedIn()): ?>
                        <div class="topbar-right">
                            <button type="button" class="topbar-profile" aria-label="Edit profile" title="Edit profile" aria-haspopup="dialog" aria-expanded="false" aria-controls="profile-edit-popover" popovertarget="profile-edit-popover" data-profile-popover-anchor="topbar">
                                <?php echo userAvatarMarkup($current_name, $_SESSION['avatar'] ?? ''); ?>
                            </button>
                        </div>
                    <?php endif; ?>
                </header>
            <?php endif; ?>

            <main class="container stack<?php echo isset($main_class) ? ' ' . e($main_class) : ''; ?>"<?php echo $is_auth_page ? ' id="auth-main"' : ''; ?>>
                <?php if (isLoggedIn()): ?>
                    <div class="profile-edit-popover" id="profile-edit-popover" popover="auto" role="dialog" aria-labelledby="profile-edit-name">
                        <div class="profile-edit-popover-head">
                            <div class="profile-edit-account">
                                <?php echo userAvatarMarkup($current_name, $_SESSION['avatar'] ?? '', 'avatar profile-edit-popover-avatar'); ?>
                                <div class="profile-edit-account-copy">
                                    <h2 id="profile-edit-name"><?php echo e($current_name); ?></h2>
                                    <p><?php echo e($current_email); ?></p>
                                </div>
                            </div>
                            <button type="button" class="profile-edit-popover-close" aria-label="Close edit profile" data-profile-popover-close>&times;</button>
                        </div>
                        <iframe data-dialog-frame data-src="<?php echo BASE_URL; ?>/pages/profile.php?modal=1" title="Edit profile form"></iframe>
                    </div>
                <?php endif; ?>
