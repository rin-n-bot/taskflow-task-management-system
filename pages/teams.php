<?php

require_once dirname(__DIR__) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireRole('member');

$user_id = (int) $_SESSION['user_id'];
$project_status_options = getProjectStatusFilterOptions();
$status_filter = sanitize($_GET['status'] ?? '');
$allowed_project_statuses = array_keys($project_status_options);
$status_filter = in_array($status_filter, $allowed_project_statuses, true) ? $status_filter : '';
$teams = [];
$db_error = '';

try {
    $status_condition = '';
    if ($status_filter === 'not_started') {
        $status_condition = " AND p.status = 'active' AND NOT EXISTS (SELECT 1 FROM tasks status_tasks WHERE status_tasks.project_id = p.id)";
    } elseif ($status_filter === 'in_progress') {
        $status_condition = " AND p.status = 'active' AND EXISTS (SELECT 1 FROM tasks status_tasks WHERE status_tasks.project_id = p.id)";
    } elseif ($status_filter === 'completed') {
        $status_condition = " AND p.status = 'completed'";
    }

    $stmt = $pdo->prepare(
        "SELECT p.id, p.title, p.description, p.color, p.status, p.due_date,
                (p.due_date IS NOT NULL AND p.due_date < CURDATE() AND p.status = 'active') AS is_project_overdue,
                (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id) AS task_count,
                (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'done') AS done_count,
                (SELECT COUNT(*) FROM project_members m WHERE m.project_id = p.id) AS member_count
         FROM project_members pm
         JOIN projects p ON p.id = pm.project_id
         WHERE pm.user_id = ? AND pm.project_role = 'member'" . $status_condition . "
         ORDER BY p.title"
    );
    $stmt->execute([$user_id]);
    $teams = $stmt->fetchAll();

    $member_stmt = $pdo->prepare(
        'SELECT pm.project_id, u.name, u.avatar
         FROM project_members pm
         JOIN users u ON u.id = pm.user_id
         WHERE pm.project_id IN (
             SELECT project_id FROM project_members WHERE user_id = ? AND project_role = \'member\'
         )
         ORDER BY pm.project_id, u.name'
    );
    $member_stmt->execute([$user_id]);
    $members_by_project = [];

    foreach ($member_stmt->fetchAll() as $project_member) {
        $members_by_project[(int) $project_member['project_id']][] = $project_member;
    }

    // Prepare the card values once, so the HTML only prints them.
    foreach ($teams as $index => $team) {
        $teams[$index]['members'] = $members_by_project[(int) $team['id']] ?? [];
        $teams[$index]['task_total'] = (int) $team['task_count'];
        $teams[$index]['done_total'] = (int) $team['done_count'];
        $teams[$index]['color_class'] = getProjectColorClass($team['color']);
        $teams[$index]['progress_percent'] = getProjectTaskProgressPercent(
            $teams[$index]['done_total'],
            $teams[$index]['task_total']
        );
        $teams[$index]['status_display'] = getProjectStatusDisplay($team['status'], $teams[$index]['task_total']);

        $description = trim((string) $team['description']);
        $teams[$index]['description_snippet'] = mb_strlen($description) > 96
            ? mb_substr($description, 0, 96) . '…'
            : $description;
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $db_error = 'Something went wrong. Please try again.';
}

$page_title = 'Assigned Projects';
$main_class = 'project-list-page';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1>Assigned Projects</h1>
    </div>
</div>

<?php if ($db_error !== ''): ?>
    <div class="alert-error"><?php echo e($db_error); ?></div>
<?php endif; ?>

<form method="get" action="<?php echo BASE_URL; ?>/pages/teams.php" class="toolbar task-toolbar" role="search">
    <details class="project-status-dropdown">
        <summary class="project-status-trigger" aria-label="Filter projects by status">
            <?php echo e($project_status_options[$status_filter]); ?>
        </summary>
        <div class="project-status-menu">
            <?php foreach ($project_status_options as $status_option => $status_label): ?>
                <?php
                $status_url = BASE_URL . '/pages/teams.php';
                if ($status_option !== '') {
                    $status_url .= '?' . http_build_query(['status' => $status_option]);
                }
                ?>
                <a class="project-status-option" href="<?php echo e($status_url); ?>"<?php echo $status_filter === $status_option ? ' aria-current="true"' : ''; ?>>
                    <?php echo e($status_label); ?>
                </a>
            <?php endforeach; ?>
        </div>
    </details>
</form>

<?php if ($db_error === '' && empty($teams)): ?>
    <p class="empty"><?php echo emptyStateIconMarkup(); ?><?php echo $status_filter === '' ? 'You are not in a project yet. An admin adds members to a project.' : 'No projects match this status.'; ?></p>
<?php elseif (!empty($teams)): ?>
    <div class="card-grid">
        <?php foreach ($teams as $team): ?>
            <article class="card">
                <a class="project-card-open" href="<?php echo BASE_URL; ?>/pages/projects/view.php?id=<?php echo (int) $team['id']; ?>" aria-label="Open project: <?php echo e($team['title']); ?>"></a>
                <div class="card-body">
                    <div class="project-card-title-row">
                        <h2><span class="dashboard-project-progress-icon project-card-icon <?php echo e($team['color_class']); ?>" aria-hidden="true"><?php echo $nav_icons['folder']; ?></span><?php echo e($team['title']); ?></h2>
                        <span class="card-tag project-card-status <?php echo e($team['status_display']['class']); ?>">
                            <?php echo e($team['status_display']['label']); ?>
                        </span>
                    </div>
                    <p class="card-desc"><?php echo e($team['description_snippet']); ?></p>
                    <div class="project-card-progress">
                        <?php if ($team['progress_percent'] === null): ?>
                            <span class="muted-text">No tasks yet</span>
                        <?php else: ?>
                            <progress class="progress <?php echo e($team['color_class']); ?>" value="<?php echo (int) $team['done_total']; ?>" max="<?php echo (int) $team['task_total']; ?>"
                                aria-label="Task completion: <?php echo (int) $team['done_total']; ?> of <?php echo (int) $team['task_total']; ?> tasks complete"><?php echo (int) $team['progress_percent']; ?>%</progress>
                            <span class="project-card-progress-label"><?php echo (int) $team['progress_percent']; ?>%</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card-foot">
                    <div class="card-members">
                        <?php if (empty($team['members'])): ?>
                            <span class="muted-text">No members yet</span>
                        <?php else: ?>
                            <?php 
                            // Show max 3 avatars, then a +N badge (matches admin/manager cards)
                            $display_limit = 3; 
                            $total_members = count($team['members']);
                            $display_members = array_slice($team['members'], 0, $display_limit);
                            $remaining_members = $total_members - $display_limit;
                            ?>
                            
                            <?php foreach ($display_members as $project_member): ?>
                                <?php echo userAvatarMarkup($project_member['name'], $project_member['avatar'], 'avatar', $project_member['name']); ?>
                            <?php endforeach; ?>
                            
                            <?php if ($remaining_members > 0): ?>
                                <span class="avatar card-members-overflow" title="<?php echo $remaining_members; ?> more members" aria-label="<?php echo $remaining_members; ?> more members">
                                    +<?php echo $remaining_members; ?>
                                </span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <div class="card-stats">
                        <span role="img" aria-label="<?php echo (int) $team['member_count']; ?> <?php echo (int) $team['member_count'] === 1 ? 'member' : 'members'; ?>">
                            <?php echo $nav_icons['users']; ?>
                            <span aria-hidden="true"><?php echo (int) $team['member_count']; ?></span>
                        </span>
                        <span role="img" aria-label="<?php echo (int) $team['task_total']; ?> <?php echo (int) $team['task_total'] === 1 ? 'task' : 'tasks'; ?>">
                            <?php echo $nav_icons['tasks']; ?>
                            <span aria-hidden="true"><?php echo (int) $team['task_total']; ?></span>
                        </span>
                        <?php if ($team['due_date'] !== null): ?>
                            <span class="task-due-cell<?php echo (int) $team['is_project_overdue'] === 1 ? ' is-overdue' : ''; ?>" role="img" aria-label="Due date <?php echo e(date('M j, Y', strtotime($team['due_date']))); ?>">
                                <span class="task-date-mark" aria-hidden="true"></span>
                                <span aria-hidden="true"><?php echo e(date('M j, Y', strtotime($team['due_date']))); ?></span>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
