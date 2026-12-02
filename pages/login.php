<?php

require_once dirname(__DIR__) . '/config/database.php';
require_once BASE_PATH . '/includes/auth.php';

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . '/pages/dashboard.php');
    exit;
}

$errors = [];
$email = '';
$remember = false;

// The remember-username cookie pre-fills the email on later visits.
if (isset($_COOKIE['remember_email'])) {
    $email = sanitize($_COOKIE['remember_email']);
    $remember = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        $errors['general'] = 'Your session expired. Please refresh and try again.';
    } else {
        $email = sanitize($_POST['email'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        $remember = isset($_POST['remember']);

        if ($email === '') {
            $errors['email'] = 'Email is required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Enter a valid email address.';
        }

        if ($password === '') {
            $errors['password'] = 'Password is required.';
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare(
                    'SELECT id, name, password_hash, role, failed_logins, locked_until
                     FROM users WHERE email = ? FOR UPDATE'
                );
                $stmt->execute([$email]);
                $user = $stmt->fetch();

                if (!$user) {
                    // Same message for unknown email and wrong password.
                    $errors['general'] = 'Invalid email or password.';
                    $pdo->commit();
                } else {
                    $now = date('Y-m-d H:i:s');

                    if ($user['locked_until'] !== null && $user['locked_until'] > $now) {
                        $errors['general'] = 'Too many failed attempts. This account is locked for 5 minutes.';
                        $pdo->commit();
                    } else {
                        if ($user['locked_until'] !== null) {
                            // The lock expired; give the account a fresh set of attempts.
                            $stmt = $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?');
                            $stmt->execute([(int) $user['id']]);
                            $user['failed_logins'] = 0;
                        }

                        if (password_verify($password, $user['password_hash'])) {
                            $stmt = $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?');
                            $stmt->execute([(int) $user['id']]);

                            $pdo->commit();

                            // New session id after login prevents session fixation.
                            session_regenerate_id(true);
                            $_SESSION['user_id'] = (int) $user['id'];
                            $_SESSION['name'] = $user['name'];
                            $_SESSION['role'] = $user['role'];
                            $_SESSION['last_activity'] = time();

                            if ($remember) {
                                setcookie('remember_email', $email, [
                                    'expires' => time() + (60 * 60 * 24 * 30),
                                    'path' => BASE_URL,
                                    'httponly' => true,
                                    'samesite' => 'Lax',
                                ]);
                            } else {
                                setcookie('remember_email', '', [
                                    'expires' => time() - 3600,
                                    'path' => BASE_URL,
                                    'httponly' => true,
                                    'samesite' => 'Lax',
                                ]);
                            }

                            header('Location: ' . BASE_URL . '/pages/dashboard.php');
                            exit;
                        }

                        $failed_logins = (int) $user['failed_logins'] + 1;

                        if ($failed_logins >= 5) {
                            $stmt = $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?');
                            $stmt->execute([
                                $failed_logins,
                                date('Y-m-d H:i:s', time() + 300),
                                (int) $user['id'],
                            ]);
                            $errors['general'] = 'Too many failed attempts. This account is locked for 5 minutes.';
                        } else {
                            $stmt = $pdo->prepare('UPDATE users SET failed_logins = ? WHERE id = ?');
                            $stmt->execute([$failed_logins, (int) $user['id']]);
                            $errors['general'] = 'Invalid email or password.';
                        }

                        if ($pdo->inTransaction()) {
                            $pdo->commit();
                        }
                    }
                }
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

$page_title = 'Log in';
require_once BASE_PATH . '/includes/header.php';
?>

<section aria-labelledby="login-promo-heading">
    <div class="auth-brand"><span class="brand-mark" aria-hidden="true"></span><strong>Task Flow</strong></div>
    <div class="auth-app-preview" aria-hidden="true">
        <img src="<?php echo BASE_URL; ?>/assets/images/auth-task-preview.png" alt="">
        <img class="auth-app-preview-person" src="<?php echo BASE_URL; ?>/assets/images/auth-mockup-person.png" alt="">
    </div>
    <div>
        <h1 id="login-promo-heading">Bring your team's work into focus.</h1>
    </div>
    <p>Plan the work. Share progress. Finish together.</p>
</section>

<section aria-labelledby="login-heading">
    <div class="auth-form-content">
        <h2 id="login-heading">Welcome back</h2>
        <p>Login to continue.</p>

        <?php if (isset($_GET['registered'])): ?>
            <div class="alert-success">Account created. You can log in now.</div>
        <?php endif; ?>

        <?php if (isset($_GET['timeout'])): ?>
            <div class="alert-info">Your session expired. Please log in again.</div>
        <?php endif; ?>

        <?php if (isset($errors['general'])): ?>
            <div class="alert-error"><?php echo e($errors['general']); ?></div>
        <?php endif; ?>

        <form id="auth-form" method="post" action="<?php echo BASE_URL; ?>/pages/login.php">
            <?php echo csrfField(); ?>

            <div class="field<?php echo isset($errors['email']) ? ' has-error' : ''; ?>">
                <label for="email">Email address</label>
                <input type="email" id="email" name="email" autocomplete="username" value="<?php echo e($email); ?>">
                <?php if (isset($errors['email'])): ?>
                    <span class="error"><?php echo e($errors['email']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field<?php echo isset($errors['password']) ? ' has-error' : ''; ?>">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" autocomplete="current-password">
                <?php if (isset($errors['password'])): ?>
                    <span class="error"><?php echo e($errors['password']); ?></span>
                <?php endif; ?>
            </div>

            <div class="field">
                <label>
                    <input type="checkbox" name="remember" value="1" <?php echo $remember ? 'checked' : ''; ?>>
                    Remember my email
                </label>
            </div>

            <button type="submit" class="btn btn-primary">Login</button>
        </form>

        <p>New to Task Flow? <a href="<?php echo BASE_URL; ?>/pages/register.php">Create an account</a></p>
    </div>
    <span class="auth-illustration-frame" aria-hidden="true"><img class="auth-illustration" src="<?php echo BASE_URL; ?>/assets/images/auth-checklist.png" alt=""></span>
</section>

<?php require_once BASE_PATH . '/includes/layout_end.php'; ?>
