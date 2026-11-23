<?php

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireRole('admin');

$errors = [];
$notice = '';
$positions = [];

// Handle add, rename, and delete (all POST, same page).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        header('Location: ' . BASE_URL . '/pages/admin/positions.php?msg=csrf_failed');
        exit;
    }

    $action = sanitize($_POST['action'] ?? '');
    $position_id = (int) ($_POST['position_id'] ?? 0);

    if ($action === 'add_position') {
        $title = sanitize($_POST['title'] ?? '');
        $level_raw = (string) ($_POST['level'] ?? '');
        $level = filter_var($level_raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9]]);

        if ($title === '') {
            $errors['title'] = 'Title is required.';
        } elseif (mb_strlen($title) > 100) {
            $errors['title'] = 'Title must be 100 characters or fewer.';
        }

        if ($level === false) {
            $errors['level'] = 'Level must be a whole number from 1 to 9.';
        }

        if (empty($errors)) {
            $check_stmt = $pdo->prepare('SELECT id FROM positions WHERE title = ?');
            $check_stmt->execute([$title]);
            if ($check_stmt->fetch() !== false) {
                $errors['title'] = 'A position with this title already exists.';
            } else {
                try {
                    $stmt = $pdo->prepare('INSERT INTO positions (title, level) VALUES (?, ?)');
                    $stmt->execute([$title, $level]);
                    header('Location: ' . BASE_URL . '/pages/admin/positions.php?msg=position_added');
                    exit;
                } catch (PDOException $e) {
                    logError($e->getMessage());
                    $errors['general'] = 'Something went wrong. Please try again.';
                }
            }
        }
    } elseif ($action === 'rename_position') {
        $title = sanitize($_POST['title'] ?? '');
        $level_raw = (string) ($_POST['level'] ?? '');
        $level = filter_var($level_raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9]]);

        if ($position_id <= 0) {
            $errors['general'] = 'Invalid position.';
        } elseif ($title === '') {
            $errors['title'] = 'Title is required.';
        } elseif (mb_strlen($title) > 100) {
            $errors['title'] = 'Title must be 100 characters or fewer.';
        } elseif ($level === false) {
            $errors['level'] = 'Level must be a whole number from 1 to 9.';
        } else {
            $check_stmt = $pdo->prepare('SELECT id FROM positions WHERE id = ?');
            $check_stmt->execute([$position_id]);
            if ($check_stmt->fetch() === false) {
                header('Location: ' . BASE_URL . '/pages/admin/positions.php?msg=notfound');
                exit;
            }

            $dup_stmt = $pdo->prepare('SELECT id FROM positions WHERE title = ? AND id <> ?');
            $dup_stmt->execute([$title, $position_id]);
            if ($dup_stmt->fetch() !== false) {
                $errors['title'] = 'A position with this title already exists.';
            } else {
                try {
                    $stmt = $pdo->prepare('UPDATE positions SET title = ?, level = ? WHERE id = ?');
                    $stmt->execute([$title, $level, $position_id]);
                    header('Location: ' . BASE_URL . '/pages/admin/positions.php?msg=position_renamed');
                    exit;
                } catch (PDOException $e) {
                    logError($e->getMessage());
                    $errors['general'] = 'Something went wrong. Please try again.';
                }
            }
        }
    } elseif ($action === 'delete_position') {
        if ($position_id <= 0) {
            $errors['general'] = 'Invalid position.';
        } else {
            $check_stmt = $pdo->prepare('SELECT id FROM positions WHERE id = ?');
            $check_stmt->execute([$position_id]);
            if ($check_stmt->fetch() === false) {
                header('Location: ' . BASE_URL . '/pages/admin/positions.php?msg=notfound');
                exit;
            }

            $used_stmt = $pdo->prepare('SELECT id FROM project_members WHERE position_id = ? LIMIT 1');
            $used_stmt->execute([$position_id]);
            if ($used_stmt->fetch() !== false) {
                $errors['general'] = 'Reassign these members first.';
            } else {
                try {
                    $stmt = $pdo->prepare('DELETE FROM positions WHERE id = ?');
                    $stmt->execute([$position_id]);

                    if ($stmt->rowCount() === 0) {
                        header('Location: ' . BASE_URL . '/pages/admin/positions.php?msg=notfound');
                        exit;
                    }

                    header('Location: ' . BASE_URL . '/pages/admin/positions.php?msg=position_deleted');
                    exit;
                } catch (PDOException $e) {
                    logError($e->getMessage());
                    if ($e->getCode() === '23000') {
                        $errors['general'] = 'Reassign these members first.';
                    } else {
                        $errors['general'] = 'Something went wrong. Please try again.';
                    }
                }
            }
        }
    }
}

// Fetch all positions with member count.
try {
    $stmt = $pdo->prepare(
        'SELECT p.id, p.title, p.level,
                COUNT(pm.user_id) AS member_count
         FROM positions p
         LEFT JOIN project_members pm ON pm.position_id = p.id
         GROUP BY p.id, p.title, p.level
         ORDER BY p.level ASC, p.title ASC'
    );
    $stmt->execute();
    $positions = $stmt->fetchAll();
} catch (PDOException $e) {
    logError($e->getMessage());
    $errors['general'] = 'Something went wrong. Please try again.';
}

$notices = [
    'position_added' => 'Position added.',
    'position_renamed' => 'Position renamed.',
    'position_deleted' => 'Position deleted.',
    'csrf_failed' => 'Invalid request. Please try again.',
];

$page_title = 'Positions';
require_once BASE_PATH . '/includes/header.php';
?>

<h1>Positions</h1>

<?php if ($notice !== ''): ?>
    <div class="alert-success"><?php echo e($notice); ?></div>
<?php endif; ?>

<?php if (isset($errors['general'])): ?>
    <div class="alert-error"><?php echo e($errors['general']); ?></div>
<?php endif; ?>

<?php if (!empty($positions)): ?>
    <table class="table">
        <thead>
            <tr>
                <th>Title</th>
                <th>Level</th>
                <th>Members</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($positions as $position): ?>
                <?php $is_seeded = in_array($position['id'], [1, 2, 3, 4], true); ?>
                <tr>
                    <td><?php echo e($position['title']); ?></td>
                    <td><?php echo e($position['level']); ?></td>
                    <td><?php echo (int) $position['member_count']; ?></td>
                    <td>
                        <button type="button" class="btn" aria-label="Open actions for <?php echo e($position['title']); ?>" aria-haspopup="dialog" aria-controls="position-actions-<?php echo (int) $position['id']; ?>" data-action-dialog="position-actions-<?php echo (int) $position['id']; ?>">&#8942;</button>
                        <dialog id="position-actions-<?php echo (int) $position['id']; ?>" aria-labelledby="position-actions-title-<?php echo (int) $position['id']; ?>">
                            <div>
                                <header>
                                    <h2 id="position-actions-title-<?php echo (int) $position['id']; ?>">Position actions</h2>
                                    <form method="dialog">
                                        <button type="submit" class="btn" aria-label="Close actions">&times;</button>
                                    </form>
                                </header>
                                <p><?php echo e($position['title']); ?></p>

                                <form method="post" action="<?php echo BASE_URL; ?>/pages/admin/positions.php">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="action" value="rename_position">
                                    <input type="hidden" name="position_id" value="<?php echo (int) $position['id']; ?>">
                                    <div class="field<?php echo isset($errors['title']) ? ' has-error' : ''; ?>">
                                        <label for="position-title-<?php echo (int) $position['id']; ?>">Title</label>
                                        <input type="text" id="position-title-<?php echo (int) $position['id']; ?>" name="title" maxlength="100" value="<?php echo e($position['title']); ?>" required>
                                        <?php if (isset($errors['title'])): ?>
                                            <span class="error"><?php echo e($errors['title']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="field<?php echo isset($errors['level']) ? ' has-error' : ''; ?>">
                                        <label for="position-level-<?php echo (int) $position['id']; ?>">Level (1-9)</label>
                                        <input type="number" id="position-level-<?php echo (int) $position['id']; ?>" name="level" min="1" max="9" value="<?php echo e($position['level']); ?>" required>
                                        <?php if (isset($errors['level'])): ?>
                                            <span class="error"><?php echo e($errors['level']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <button type="submit" class="btn btn-primary">Rename</button>
                                </form>

                                <?php if (!$is_seeded): ?>
                                    <form method="post" action="<?php echo BASE_URL; ?>/pages/admin/positions.php" onsubmit="return confirm('Delete this position? Members assigned to it will lose their position label.');">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="action" value="delete_position">
                                        <input type="hidden" name="position_id" value="<?php echo (int) $position['id']; ?>">
                                        <button type="submit" class="btn btn-danger">Delete</button>
                                    </form>
                                <?php else: ?>
                                    <p><em>Seeded position. Cannot be deleted.</em></p>
                                <?php endif; ?>
                            </div>
                        </dialog>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php else: ?>
    <p class="empty">No positions found.</p>
<?php endif; ?>

<h2>Add Position</h2>

<form method="post" action="<?php echo BASE_URL; ?>/pages/admin/positions.php">
    <?php echo csrfField(); ?>
    <input type="hidden" name="action" value="add_position">

    <div class="field<?php echo isset($errors['title']) ? ' has-error' : ''; ?>">
        <label for="new-position-title">Title</label>
        <input type="text" id="new-position-title" name="title" maxlength="100" value="<?php echo e($_POST['title'] ?? ''); ?>" required>
        <?php if (isset($errors['title'])): ?>
            <span class="error"><?php echo e($errors['title']); ?></span>
        <?php endif; ?>
    </div>

    <div class="field<?php echo isset($errors['level']) ? ' has-error' : ''; ?>">
        <label for="new-position-level">Level (1-9)</label>
        <input type="number" id="new-position-level" name="level" min="1" max="9" value="<?php echo e($_POST['level'] ?? ''); ?>" required>
        <?php if (isset($errors['level'])): ?>
            <span class="error"><?php echo e($errors['level']); ?></span>
        <?php endif; ?>
    </div>

    <button type="submit" class="btn btn-primary">Add position</button>
</form>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>