<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

$project_id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($project_id === false) {
    header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=notfound');
    exit;
}

$project_id = (int) $project_id;

requireProjectAccess(
    $project_id,
    ['admin', 'manager'],
    '/pages/projects/index.php?msg=notfound'
);

$errors = [];
$error_user_id = 0;
$submitted_position_id = null;
$project = null;
$positions = [];
$team_members = [];
$db_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        $errors['general'] = 'Your session expired. Please refresh and try again.';
    } else {
        $user_id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $error_user_id = $user_id === false ? 0 : (int) $user_id;
        $raw_position_value = $_POST['position_id'] ?? '';
        $raw_position_id = is_scalar($raw_position_value) ? trim((string) $raw_position_value) : 'invalid';
        $position_id = null;

        if ($raw_position_id !== '') {
            $validated_position_id = filter_var(
                $raw_position_id,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            if ($validated_position_id === false) {
                $errors['position_id'] = 'Choose a valid position.';
            } else {
                $position_id = (int) $validated_position_id;
                $submitted_position_id = $position_id;
            }
        }

        if ($error_user_id <= 0) {
            $errors['general'] = 'Member not found.';
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    "SELECT user_id FROM project_members
                     WHERE project_id = ? AND user_id = ? AND project_role = 'member'
                     FOR UPDATE"
                );
                $stmt->execute([$project_id, $error_user_id]);

                if (!$stmt->fetch()) {
                    $errors['general'] = 'Member not found.';
                }

                if ($position_id !== null && empty($errors)) {
                    $stmt = $pdo->prepare('SELECT id FROM positions WHERE id = ?');
                    $stmt->execute([$position_id]);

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
                    $pdo->commit();

                    header('Location: ' . BASE_URL . '/pages/projects/team.php?id=' . $project_id . '&msg=updated');
                    exit;
                }

                $pdo->rollBack();
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                logError($e->getMessage());
                $errors['general'] = 'Something went wrong. Please try again.';
            }
        }
    }
}

try {
    $stmt = $pdo->prepare('SELECT id, title FROM projects WHERE id = ?');
    $stmt->execute([$project_id]);
    $project = $stmt->fetch();

    if (!$project) {
        header('Location: ' . BASE_URL . '/pages/projects/index.php?msg=notfound');
        exit;
    }

    $positions = $pdo->query('SELECT id, title, level FROM positions ORDER BY level, title')->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT u.id, u.name, pm.project_role, pm.position_id, p.title AS position_title
         FROM project_members pm
         JOIN users u ON u.id = pm.user_id
         LEFT JOIN positions p ON p.id = pm.position_id
         WHERE pm.project_id = ?
         ORDER BY pm.project_role, u.name"
    );
    $stmt->execute([$project_id]);
    $team_members = $stmt->fetchAll();
} catch (PDOException $e) {
    logError($e->getMessage());
    $db_error = 'Something went wrong. Please try again.';
}

$notice = ($_GET['msg'] ?? '') === 'updated' ? 'Member position updated.' : '';
$page_title = 'Project team';
require_once BASE_PATH . '/includes/header.php';
?>

<h1>Project team</h1>
<p>Project: <?php echo e($project['title'] ?? ''); ?></p>

<div class="row">
    <a class="btn" href="<?php echo BASE_URL; ?>/pages/projects/index.php">Back to projects</a>
    <a class="btn" href="<?php echo BASE_URL; ?>/pages/tasks/index.php?project_id=<?php echo $project_id; ?>">View project tasks</a>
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

<?php if (empty($positions) && $db_error === ''): ?>
    <div class="alert-info">No position titles are available. Ask an admin to add one.</div>
<?php endif; ?>

<?php if ($db_error === '' && empty($team_members)): ?>
    <p class="empty">No team members found.</p>
<?php elseif ($db_error === ''): ?>
    <table class="table">
        <thead>
            <tr>
                <th>Name</th>
                <th>Project role</th>
                <th>Position</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($team_members as $team_member): ?>
                <tr>
                    <td><?php echo e($team_member['name']); ?></td>
                    <td><?php echo e(ucfirst($team_member['project_role'])); ?></td>
                    <td>
                        <?php if ($team_member['project_role'] === 'member'): ?>
                            <form method="post" action="<?php echo BASE_URL; ?>/pages/projects/team.php?id=<?php echo $project_id; ?>">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="user_id" value="<?php echo (int) $team_member['id']; ?>">
                                <div class="field<?php echo isset($errors['position_id']) && $error_user_id === (int) $team_member['id'] ? ' has-error' : ''; ?>">
                                    <label for="position-<?php echo (int) $team_member['id']; ?>">Position for <?php echo e($team_member['name']); ?></label>
                                    <select id="position-<?php echo (int) $team_member['id']; ?>" name="position_id">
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
                                <button type="submit" class="btn btn-primary">Save position</button>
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

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
