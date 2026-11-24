<?php

require_once dirname(__DIR__) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireRole('member');

$user_id = (int) $_SESSION['user_id'];
$teams = [];
$db_error = '';

try {
    $stmt = $pdo->prepare(
        "SELECT p.id, p.title,
                (SELECT u.name
                 FROM project_members m
                 JOIN users u ON u.id = m.user_id
                 WHERE m.project_id = p.id AND m.project_role = 'manager') AS manager_name,
                pos.title AS position_title,
                (SELECT COUNT(*) FROM project_members m WHERE m.project_id = p.id) AS member_count,
                (SELECT GROUP_CONCAT(u.name ORDER BY u.name SEPARATOR ', ')
                 FROM project_members m
                 JOIN users u ON u.id = m.user_id
                 WHERE m.project_id = p.id) AS member_names
         FROM project_members pm
         JOIN projects p ON p.id = pm.project_id
         LEFT JOIN positions pos ON pos.id = pm.position_id AND pos.project_id = pm.project_id
         WHERE pm.user_id = ? AND pm.project_role = 'member'
         ORDER BY p.title"
    );
    $stmt->execute([$user_id]);
    $teams = $stmt->fetchAll();

    // Prepare the card values once, so the HTML only prints them.
    foreach ($teams as $index => $team) {
        $names = $team['member_names'];

        $teams[$index]['members'] = ($names === null || $names === '') ? [] : explode(', ', $names);
    }
} catch (PDOException $e) {
    logError($e->getMessage());
    $db_error = 'Something went wrong. Please try again.';
}

$page_title = 'My teams';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1>My teams</h1>
        <p>The projects you belong to, and who you work with.</p>
    </div>
</div>

<?php if ($db_error !== ''): ?>
    <div class="alert-error"><?php echo e($db_error); ?></div>
<?php endif; ?>

<?php if ($db_error === '' && empty($teams)): ?>
    <p class="empty">You are not in a project yet. An admin adds members to a project.</p>
<?php elseif (!empty($teams)): ?>
    <div class="card-grid">
        <?php foreach ($teams as $team): ?>
            <article class="card">
                <div class="card-head">
                    <span class="avatar avatar-lg" aria-hidden="true"><?php echo e(initials($team['title'])); ?></span>
                    <div class="card-title">
                        <h2><?php echo e($team['title']); ?></h2>
                        <p class="muted-text">
                            <?php echo e($team['manager_name'] ?? 'No manager'); ?> &middot; manager
                        </p>
                    </div>
                </div>

                <div class="card-meta">
                    <span>My position: <?php echo $team['position_title'] === null ? '—' : e($team['position_title']); ?></span>
                    <span><?php echo (int) $team['member_count']; ?> on the team</span>
                </div>

                <div class="card-members">
                    <?php foreach (array_slice($team['members'], 0, 4) as $member_name): ?>
                        <span class="avatar" aria-hidden="true"><?php echo e(initials($member_name)); ?></span>
                    <?php endforeach; ?>
                    <?php if (count($team['members']) > 4): ?>
                        <span class="avatar" aria-hidden="true">+<?php echo count($team['members']) - 4; ?></span>
                    <?php endif; ?>
                </div>

                <div class="card-actions">
                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo (int) $team['id']; ?>">Team</a>
                    <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo (int) $team['id']; ?>">My tasks</a>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
