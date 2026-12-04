<?php

require_once dirname(__DIR__) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

requireLogin();

if (($_GET['modal'] ?? '') !== '1') {
    header('Location: ' . BASE_URL . '/pages/dashboard.php');
    exit;
}

$user_id = (int) $_SESSION['user_id'];
$errors = [];
$name = '';
$user = [];
$notice = '';

try {
    $stmt = $pdo->prepare('SELECT name, avatar FROM users WHERE id = ?');
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} catch (PDOException $e) {
    logError($e->getMessage());
    $errors['general'] = 'Something went wrong. Please try again.';
}

if ($user === false) {
    header('Location: ' . BASE_URL . '/pages/logout.php');
    exit;
}

if ($user !== []) {
    $name = $user['name'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $user !== []) {
    if (!verifyCsrf()) {
        $redirect_query = '?modal=1&msg=csrf_failed';
        header('Location: ' . BASE_URL . '/pages/profile.php' . $redirect_query);
        exit;
    }

    $name = sanitize($_POST['name'] ?? '');

    if ($name === '') {
        $errors['name'] = 'Name is required.';
    } elseif (mb_strlen($name) > 100) {
        $errors['name'] = 'Name must be 100 characters or fewer.';
    }

    $avatar_file = $_FILES['avatar'] ?? [
        'error' => UPLOAD_ERR_NO_FILE,
        'name' => '',
        'tmp_name' => '',
        'size' => 0,
    ];

    if (!is_array($avatar_file)
        || !is_scalar($avatar_file['error'] ?? null)
        || !is_scalar($avatar_file['name'] ?? null)
        || !is_scalar($avatar_file['tmp_name'] ?? null)
        || !is_scalar($avatar_file['size'] ?? null)) {
        $errors['avatar'] = 'Choose a valid image file.';
        $avatar_file = [
            'error' => UPLOAD_ERR_NO_FILE,
            'name' => '',
            'tmp_name' => '',
            'size' => 0,
        ];
    }

    $avatar_error = (int) $avatar_file['error'];
    $avatar_name_raw = (string) $avatar_file['name'];
    $avatar_tmp_name = (string) $avatar_file['tmp_name'];
    $avatar_size = (int) $avatar_file['size'];
    $has_avatar_upload = $avatar_error !== UPLOAD_ERR_NO_FILE;
    $avatar_extension = '';

    if ($has_avatar_upload) {
        if ($avatar_error === UPLOAD_ERR_INI_SIZE || $avatar_error === UPLOAD_ERR_FORM_SIZE) {
            $errors['avatar'] = 'Avatar must be 2 MB or smaller.';
        } elseif ($avatar_error !== UPLOAD_ERR_OK) {
            $errors['avatar'] = 'The avatar could not be uploaded. Please try again.';
        } elseif ($avatar_size > 2 * 1024 * 1024) {
            $errors['avatar'] = 'Avatar must be 2 MB or smaller.';
        } elseif (!is_uploaded_file($avatar_tmp_name)) {
            $errors['avatar'] = 'Choose a valid image file.';
        } else {
            $extension = strtolower(pathinfo($avatar_name_raw, PATHINFO_EXTENSION));
            $allowed_mime_types = [
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'png' => 'image/png',
            ];

            $file_info = finfo_open(FILEINFO_MIME_TYPE);
            $file_mime_type = $file_info ? finfo_file($file_info, $avatar_tmp_name) : false;
            if ($file_info) {
                finfo_close($file_info);
            }

            $image_info = @getimagesize($avatar_tmp_name);

            if (!isset($allowed_mime_types[$extension])
                || $file_mime_type !== $allowed_mime_types[$extension]
                || $image_info === false
                || $image_info['mime'] !== $allowed_mime_types[$extension]) {
                $errors['avatar'] = 'Choose a JPG or PNG image.';
            } else {
                $avatar_extension = $extension === 'png' ? 'png' : 'jpg';
            }
        }
    }

    if (empty($errors)) {
        $avatar_name = $user['avatar'];
        $new_avatar_path = '';

        if ($has_avatar_upload) {
            $avatar_name = bin2hex(random_bytes(16)) . '.' . $avatar_extension;
            $new_avatar_path = BASE_PATH . '/uploads/' . $avatar_name;

            if (!move_uploaded_file($avatar_tmp_name, $new_avatar_path)) {
                $errors['avatar'] = 'The avatar could not be saved. Please try again.';
            }
        }

        if (empty($errors)) {
            try {
                $stmt = $pdo->prepare('UPDATE users SET name = ?, avatar = ? WHERE id = ?');
                $stmt->execute([$name, $avatar_name, $user_id]);

                $_SESSION['name'] = $name;
                $_SESSION['avatar'] = $avatar_name;

                if ($new_avatar_path !== '' && !empty($user['avatar'])
                    && basename($user['avatar']) === $user['avatar']) {
                    $old_avatar_path = BASE_PATH . '/uploads/' . $user['avatar'];
                    if (is_file($old_avatar_path)) {
                        unlink($old_avatar_path);
                    }
                }

                $redirect_query = '?modal=1&msg=updated';
                header('Location: ' . BASE_URL . '/pages/profile.php' . $redirect_query);
                exit;
            } catch (PDOException $e) {
                logError($e->getMessage());

                if ($new_avatar_path !== '' && is_file($new_avatar_path)) {
                    unlink($new_avatar_path);
                }

                $errors['general'] = 'Something went wrong. Please try again.';
            }
        }
    }
}

if (($_GET['msg'] ?? '') === 'updated') {
    $notice = 'Profile updated.';
} elseif (($_GET['msg'] ?? '') === 'csrf_failed') {
    $notice = 'Invalid request. Please try again.';
}

?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Edit profile | Task Flow</title>
        <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo filemtime(BASE_PATH . '/assets/css/style.css'); ?>">
        <script src="<?php echo BASE_URL; ?>/assets/js/action-dialog.js?v=<?php echo filemtime(BASE_PATH . '/assets/js/action-dialog.js'); ?>" defer></script>
    </head>
    <body class="<?php echo (isset($_COOKIE['theme']) && $_COOKIE['theme'] === 'dark') ? 'theme-dark' : 'theme-light'; ?> task-create-modal-page profile-edit-modal-page">
        <main class="task-create-embedded profile-edit-form-shell">
            <?php if ($notice !== ''): ?>
                <div class="alert-success"><?php echo e($notice); ?></div>
            <?php endif; ?>
            <?php if (isset($errors['general'])): ?>
                <div class="alert-error"><?php echo e($errors['general']); ?></div>
            <?php endif; ?>
            <?php if ($user !== []): ?>
            <form class="profile-edit-form" method="post" action="<?php echo BASE_URL; ?>/pages/profile.php?modal=1" enctype="multipart/form-data">
                <?php echo csrfField(); ?>
                <div class="field<?php echo isset($errors['name']) ? ' has-error' : ''; ?>">
                    <label for="name">Name</label>
                    <input type="text" id="name" name="name" maxlength="100" value="<?php echo e($name); ?>" required>
                    <?php if (isset($errors['name'])): ?>
                        <span class="error"><?php echo e($errors['name']); ?></span>
                    <?php endif; ?>
                </div>

                <div class="field<?php echo isset($errors['avatar']) ? ' has-error' : ''; ?>">
                    <label for="avatar">Avatar (JPG or PNG, up to 2 MB)</label>
                    <div class="profile-avatar-dropzone">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m21.4 11.1-8.5 8.5a5.2 5.2 0 0 1-7.4-7.4l9.2-9.1a3.5 3.5 0 0 1 5 5l-9.2 9.2a1.8 1.8 0 0 1-2.5-2.5l8.5-8.5"></path>
                        </svg>
                        <span id="avatar-upload-prompt">Drop files or click to attach</span>
                        <input type="file" id="avatar" name="avatar" accept="image/jpeg,image/png" aria-describedby="avatar-upload-prompt">
                    </div>
                    <?php if (isset($errors['avatar'])): ?>
                        <span class="error"><?php echo e($errors['avatar']); ?></span>
                    <?php endif; ?>
                </div>

                <div class="profile-edit-form-actions">
                    <button type="submit" class="btn btn-primary">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M5 4h12l3 3v13H4V4h1Z"></path>
                            <path d="M8 4v6h8V4M8 20v-6h8v6"></path>
                        </svg>
                        Save profile
                    </button>
                </div>
            </form>
            <?php endif; ?>
        </main>
    </body>
    </html>
<?php
exit;
