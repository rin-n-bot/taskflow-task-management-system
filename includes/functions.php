<?php

// Trim user input; escaping happens on output with e(), never here.
function sanitize($value)
{
    if (!is_scalar($value)) {
        return '';
    }

    return trim((string) $value);
}

// Escape any value before printing it to HTML (prevents XSS).
function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function getProjectStatusDisplay($status, $task_count)
{
    if ($status === 'completed') {
        return ['label' => 'Completed', 'class' => 'badge-done'];
    }

    if ((int) $task_count > 0) {
        return ['label' => 'In progress', 'class' => 'badge-in-progress'];
    }

    return ['label' => 'Not started', 'class' => 'card-tag-neutral'];
}

function getProjectTaskProgressPercent($done_count, $task_count)
{
    $done_count = (int) $done_count;
    $task_count = (int) $task_count;

    if ($task_count <= 0) {
        return null;
    }

    return (int) round(($done_count / $task_count) * 100);
}

function projectColorOptions()
{
    return [
        'blue' => 'Blue',
        'teal' => 'Teal',
        'green' => 'Green',
        'orange' => 'Orange',
        'purple' => 'Purple',
        'rose' => 'Rose',
    ];
}

function getProjectColorClass($color)
{
    $color = sanitize($color);
    $colors = projectColorOptions();

    return array_key_exists($color, $colors) ? 'project-color-' . $color : 'project-color-blue';
}

function getProjectStatusFilterOptions()
{
    return [
        '' => 'All statuses',
        'not_started' => 'Not started',
        'in_progress' => 'In progress',
        'completed' => 'Completed',
    ];
}

function emptyStateIconMarkup()
{
    return '<svg class="empty-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
        . ' stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M4 5h16l1.2 14H2.8L4 5Z"/><path d="M4.4 9h15.2M8 13h2l1.2 2h1.6l1.2-2h2"/>'
        . '</svg>';
}

// Show recent timestamps relatively, then switch to a date after one week.
function formatRelativeTime($timestamp)
{
    $created_at = strtotime((string) $timestamp);

    if ($created_at === false) {
        return '';
    }

    $elapsed_seconds = max(0, time() - $created_at);

    if ($elapsed_seconds < 3600) {
        $minutes = max(1, (int) floor($elapsed_seconds / 60));
        return $minutes . ' min ago';
    }

    if ($elapsed_seconds < 86400) {
        $hours = (int) floor($elapsed_seconds / 3600);
        return $hours . ' hr ago';
    }

    if ($elapsed_seconds <= 7 * 86400) {
        $days = (int) floor($elapsed_seconds / 86400);
        return $days . ' day' . ($days === 1 ? '' : 's') . ' ago';
    }

    return date('M j, Y', $created_at);
}

function formatTaskDueDateLabel($due_date, $show_today_label = false)
{
    if ($due_date === null || $due_date === '') {
        return '';
    }

    $due_timestamp = strtotime($due_date);
    $today_timestamp = strtotime('today');

    if ($show_today_label && $due_timestamp === $today_timestamp) {
        return 'Today';
    }

    $next_week_timestamp = strtotime('+7 days', $today_timestamp);

    return $due_timestamp >= $today_timestamp && $due_timestamp <= $next_week_timestamp
        ? date('D', $due_timestamp)
        : date('M j', $due_timestamp);
}

// First letters of a person's name, used for the round avatar bubbles.
function initials($name)
{
    $parts = preg_split('/\s+/', trim((string) $name));
    $letters = strtoupper(substr($parts[0] ?? '', 0, 1) . substr($parts[1] ?? '', 0, 1));

    return $letters === '' ? '?' : $letters;
}

// Render a saved profile image when available, otherwise show the user's initials.
function userAvatarMarkup($name, $avatar, $class = 'avatar', $title = '')
{
    $name = (string) $name;
    $avatar = (string) $avatar;
    $title_attribute = $title === '' ? '' : ' title="' . e($title) . '"';
    $avatar_path = BASE_PATH . '/uploads/' . $avatar;

    if ($avatar !== '' && basename($avatar) === $avatar && is_file($avatar_path)) {
        $avatar_url = BASE_URL . '/uploads/' . rawurlencode($avatar);

        return '<img class="' . e($class) . '" src="' . e($avatar_url) . '" alt=""' . $title_attribute . '>';
    }

    return '<span class="' . e($class) . '" aria-hidden="true"' . $title_attribute . '>'
        . e(initials($name)) . '</span>';
}

// How many submitted tasks are waiting for this reviewer; drives the sidebar badge.
function countAwaitingReview($pdo, $user_id, $role)
{
    if ($role !== 'admin' && $role !== 'manager') {
        return 0;
    }

    try {
        if ($role === 'admin') {
            $stmt = $pdo->query("SELECT COUNT(*) FROM tasks WHERE status = 'in_review'");
        } else {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM tasks
                 WHERE status = 'in_review'
                   AND project_id IN (
                       SELECT project_id FROM project_members
                       WHERE user_id = ? AND project_role = 'manager'
                   )"
            );
            $stmt->execute([(int) $user_id]);
        }

        return (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        logError($e->getMessage());

        return 0;
    }
}

// Hidden CSRF token input for POST forms.
function csrfField()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return '<input type="hidden" name="csrf_token" value="' . e($_SESSION['csrf_token']) . '">';
}

// Reject a POST whose CSRF token is missing or does not match the session.
function verifyCsrf()
{
    $token = (string) ($_POST['csrf_token'] ?? '');

    return isset($_SESSION['csrf_token'])
        && $token !== ''
        && hash_equals($_SESSION['csrf_token'], $token);
}

// Write technical errors to logs/error.log; users only see friendly messages.
function logError($message)
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    file_put_contents(BASE_PATH . '/logs/error.log', $line, FILE_APPEND | LOCK_EX);
}

// Validate registration input and return field => message errors.
function validateUser($data)
{
    $errors = [];
    $name = sanitize($data['name'] ?? '');
    $email = sanitize($data['email'] ?? '');
    $password = (string) ($data['password'] ?? '');
    $confirm = (string) ($data['confirm'] ?? '');

    if ($name === '') {
        $errors['name'] = 'Name is required.';
    } elseif (mb_strlen($name) > 100) {
        $errors['name'] = 'Name must be 100 characters or fewer.';
    }

    if ($email === '') {
        $errors['email'] = 'Email is required.';
    } elseif (mb_strlen($email) > 150) {
        $errors['email'] = 'Email must be 150 characters or fewer.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address.';
    }

    if ($password === '') {
        $errors['password'] = 'Password is required.';
    } elseif (strlen($password) < 8) {
        $errors['password'] = 'Password must be at least 8 characters.';
    }

    if ($confirm === '') {
        $errors['confirm'] = 'Please confirm your password.';
    } elseif ($confirm !== $password) {
        $errors['confirm'] = 'Passwords do not match.';
    }

    return $errors;
}

// Validate project input and return field => message errors.
function validateProject($data)
{
    $errors = [];
    $title = sanitize($data['title'] ?? '');
    $description = sanitize($data['description'] ?? '');
    $color = sanitize($data['color'] ?? '');
    $raw_due_date = $data['due_date'] ?? '';
    $due_date = sanitize($raw_due_date);
    $project_colors = projectColorOptions();

    if ($title === '') {
        $errors['title'] = 'Title is required.';
    } elseif (mb_strlen($title) > 150) {
        $errors['title'] = 'Title must be 150 characters or fewer.';
    }

    if (mb_strlen($description) > 1000) {
        $errors['description'] = 'Description must be 1000 characters or fewer.';
    }

    if (!array_key_exists($color, $project_colors)) {
        $errors['color'] = 'Choose a valid project color.';
    }

    if (!is_scalar($raw_due_date)) {
        $errors['due_date'] = 'Enter a valid date (YYYY-MM-DD).';
    } elseif ($due_date !== '') {
        $date = DateTime::createFromFormat('Y-m-d', $due_date);

        if (!$date || $date->format('Y-m-d') !== $due_date) {
            $errors['due_date'] = 'Enter a valid date (YYYY-MM-DD).';
        }
    }

    return $errors;
}

// Validate a project's manager and members; return errors plus cleaned ids.
function validateProjectTeam($pdo, $data)
{
    $errors = [];
    $manager_id = filter_var(
        $data['manager_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $manager_id = $manager_id === false ? 0 : (int) $manager_id;
    $raw_member_ids = $data['member_ids'] ?? [];
    $member_ids = [];

    if (!is_array($raw_member_ids)) {
        $raw_member_ids = [];
    }

    foreach ($raw_member_ids as $member_id) {
        $member_id = filter_var(
            $member_id,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($member_id === false) {
            $errors['member_ids'] = 'Choose valid members.';
        } elseif (!in_array((int) $member_id, $member_ids, true)) {
            $member_ids[] = (int) $member_id;
        }
    }

    if ($manager_id <= 0) {
        $errors['manager_id'] = 'Choose a manager.';
    }

    if (in_array($manager_id, $member_ids, true)) {
        $errors['member_ids'] = 'The manager cannot also be a member.';
    }

    if (empty($errors)) {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'manager'");
        $stmt->execute([$manager_id]);

        if (!$stmt->fetch()) {
            $errors['manager_id'] = 'Choose a valid manager.';
        }

        $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'member'");

        foreach ($member_ids as $member_id) {
            $stmt->execute([$member_id]);

            if (!$stmt->fetch()) {
                $errors['member_ids'] = 'Choose valid members.';
                break;
            }
        }
    }

    return [
        'errors' => $errors,
        'manager_id' => $manager_id,
        'member_ids' => $member_ids,
    ];
}

// Replace a project's team with one manager and the given members.
function saveProjectTeam($pdo, $project_id, $manager_id, $member_ids)
{
    // Keep positions for members who stay on the project during an edit.
    $stmt = $pdo->prepare('SELECT user_id, position_id FROM project_members WHERE project_id = ?');
    $stmt->execute([(int) $project_id]);
    $positions_by_user = [];

    foreach ($stmt->fetchAll() as $row) {
        if ($row['position_id'] !== null) {
            $positions_by_user[(int) $row['user_id']] = (int) $row['position_id'];
        }
    }

    $stmt = $pdo->prepare('DELETE FROM project_members WHERE project_id = ?');
    $stmt->execute([(int) $project_id]);

    $stmt = $pdo->prepare(
        'INSERT INTO project_members (project_id, user_id, project_role, position_id)
         VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([(int) $project_id, (int) $manager_id, 'manager', null]);

    foreach ($member_ids as $member_id) {
        $member_id = (int) $member_id;
        $position_id = $positions_by_user[$member_id] ?? null;
        $stmt->execute([(int) $project_id, $member_id, 'member', $position_id]);
    }
}

// Load a project's manager id and member ids.
function getProjectTeam($pdo, $project_id)
{
    $team = ['manager_id' => 0, 'member_ids' => []];
    $stmt = $pdo->prepare('SELECT user_id, project_role FROM project_members WHERE project_id = ?');
    $stmt->execute([(int) $project_id]);

    foreach ($stmt->fetchAll() as $row) {
        if ($row['project_role'] === 'manager') {
            $team['manager_id'] = (int) $row['user_id'];
        } else {
            $team['member_ids'][] = (int) $row['user_id'];
        }
    }

    return $team;
}

// Create a position for a project, or rename one that belongs to it.
// Returns field errors plus the values to show again in the form.
function savePosition($pdo, $project_id, $position_id, $data)
{
    $errors = [];
    $title = sanitize($data['title'] ?? '');
    $level = filter_var(
        sanitize($data['level'] ?? ''),
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 9]]
    );
    $position_id = (int) $position_id;
    $project_id = (int) $project_id;

    if ($title === '') {
        $errors['title'] = 'Title is required.';
    } elseif (mb_strlen($title) > 100) {
        $errors['title'] = 'Title must be 100 characters or fewer.';
    }

    if ($level === false) {
        $errors['level'] = 'Level must be a whole number from 1 to 9.';
    }

    // A rename may only touch a position that belongs to this project.
    if ($position_id > 0) {
        $stmt = $pdo->prepare('SELECT id FROM positions WHERE id = ? AND project_id = ?');
        $stmt->execute([$position_id, $project_id]);

        if (!$stmt->fetch()) {
            $errors['general'] = 'Position not found.';
        }
    }

    if (empty($errors)) {
        // Titles are unique per project only, so two projects may share a title.
        $stmt = $pdo->prepare(
            'SELECT id FROM positions WHERE project_id = ? AND title = ? AND id <> ?'
        );
        $stmt->execute([$project_id, $title, $position_id]);

        if ($stmt->fetch()) {
            $errors['title'] = 'This project already has a position with that title.';
        }
    }

    if (empty($errors)) {
        if ($position_id > 0) {
            $stmt = $pdo->prepare(
                'UPDATE positions SET title = ?, level = ? WHERE id = ? AND project_id = ?'
            );
            $stmt->execute([$title, (int) $level, $position_id, $project_id]);
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO positions (project_id, title, level) VALUES (?, ?, ?)'
            );
            $stmt->execute([$project_id, $title, (int) $level]);
        }
    }

    return [
        'errors' => $errors,
        'title' => $title,
        'level' => $level === false ? 0 : (int) $level,
    ];
}

// Allowed task statuses with their display labels.
function taskStatuses()
{
    return [
        'todo' => 'To do',
        'in_progress' => 'In progress',
        'in_review' => 'In review',
        'done' => 'Done',
    ];
}

// Allowed task priorities with their display labels.
function taskPriorities()
{
    return [
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
    ];
}

// New unfinished work makes a completed project active again.
function markProjectActive($pdo, $project_id)
{
    $stmt = $pdo->prepare("UPDATE projects SET status = 'active' WHERE id = ? AND status = 'completed'");
    $stmt->execute([(int) $project_id]);
}

// Record a successful Admin override in the transaction that changes its target.
function recordAdminOverride($pdo, $admin_id, $action, $target_type, $target_id, $project_id)
{
    $allowed_targets = [
        'review_approve' => 'task',
        'review_return' => 'task',
        'project_complete' => 'project',
        'project_reopen' => 'project',
    ];

    if (!isset($allowed_targets[$action]) || $allowed_targets[$action] !== $target_type) {
        return false;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO admin_override_logs
            (admin_id, admin_name, admin_email, `action`, target_type, target_id, project_id)
         SELECT id, name, email, ?, ?, ?, ?
         FROM users
         WHERE id = ? AND role = \'admin\''
    );
    $stmt->execute([
        $action,
        $target_type,
        (int) $target_id,
        (int) $project_id,
        (int) $admin_id,
    ]);

    return $stmt->rowCount() === 1;
}

// Remove stored submission files after the related database rows are deleted.
function deleteSubmissionFiles($stored_names)
{
    foreach ($stored_names as $stored_name) {
        $stored_name = (string) $stored_name;

        if ($stored_name === '' || basename($stored_name) !== $stored_name) {
            logError('Skipped an invalid stored submission file name.');
            continue;
        }

        $path = BASE_PATH . '/uploads/submissions/' . $stored_name;

        if (is_file($path) && !unlink($path)) {
            logError('Could not delete submission file: ' . $path);
        }
    }
}

// Validate the shared task fields; assignees are checked separately.
function validateTask($data)
{
    $errors = [];
    $project_id = filter_var(
        $data['project_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $title = sanitize($data['title'] ?? '');
    $description = sanitize($data['description'] ?? '');
    $priority = sanitize($data['priority'] ?? '');
    $status = sanitize($data['status'] ?? '');
    $due_date = sanitize($data['due_date'] ?? '');
    $priorities = taskPriorities();
    $statuses = taskStatuses();

    if ($project_id === false) {
        $errors['project_id'] = 'Choose a project.';
    }

    if ($title === '') {
        $errors['title'] = 'Title is required.';
    } elseif (mb_strlen($title) > 150) {
        $errors['title'] = 'Title must be 150 characters or fewer.';
    }

    if (mb_strlen($description) > 1000) {
        $errors['description'] = 'Description must be 1000 characters or fewer.';
    }

    if (!isset($priorities[$priority])) {
        $errors['priority'] = 'Choose a valid priority.';
    }

    if (!isset($statuses[$status])) {
        $errors['status'] = 'Choose a valid status.';
    }

    if ($due_date === '') {
        $errors['due_date'] = 'Due date is required.';
    } else {
        $date = DateTime::createFromFormat('Y-m-d', $due_date);

        // Re-formatting rejects impossible dates such as 2026-02-30.
        if (!$date || $date->format('Y-m-d') !== $due_date) {
            $errors['due_date'] = 'Enter a valid date (YYYY-MM-DD).';
        }
    }

    return $errors;
}

// User ids of a project's members (not its manager).
function getProjectMemberIds($pdo, $project_id)
{
    $stmt = $pdo->prepare("SELECT user_id FROM project_members WHERE project_id = ? AND project_role = 'member'");
    $stmt->execute([(int) $project_id]);

    $ids = [];

    foreach ($stmt->fetchAll() as $row) {
        $ids[] = (int) $row['user_id'];
    }

    return $ids;
}

// Keep only valid assignees; every one must belong to the task's project.
function validateTaskAssignees($pdo, $project_id, $assignee_ids)
{
    $errors = [];
    $clean_ids = [];

    if (!is_array($assignee_ids)) {
        $assignee_ids = [];
    }

    foreach ($assignee_ids as $assignee_id) {
        $assignee_id = filter_var(
            $assignee_id,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($assignee_id === false) {
            $errors['assigned_to'] = 'Choose valid members.';
        } elseif (!in_array((int) $assignee_id, $clean_ids, true)) {
            $clean_ids[] = (int) $assignee_id;
        }
    }

    if (empty($clean_ids)) {
        $errors['assigned_to'] = 'Choose at least one member.';
    } else {
        $member_ids = getProjectMemberIds($pdo, $project_id);

        foreach ($clean_ids as $assignee_id) {
            if (!in_array($assignee_id, $member_ids, true)) {
                $errors['assigned_to'] = 'The assignee must be a member of the selected project.';
                break;
            }
        }
    }

    return [
        'errors' => $errors,
        'assignee_ids' => $clean_ids,
    ];
}

// Submission upload limits.
define('SUBMISSION_MAX_FILES', 3);
define('SUBMISSION_MAX_BYTES', 5 * 1024 * 1024);

// Allowed submission types: extension => accepted real MIME types.
function submissionFileTypes()
{
    return [
        'pdf' => ['application/pdf'],
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
        ],
        'xlsx' => [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
        ],
        'pptx' => [
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/zip',
        ],
        'txt' => ['text/plain'],
    ];
}

// Validate, store, and record submission files. Returns errors and saved paths.
function saveSubmissionFiles($pdo, $submission_id, $files)
{
    $errors = [];
    $saved_paths = [];
    $types = submissionFileTypes();
    $upload_dir = BASE_PATH . '/uploads/submissions';

    // Ignore empty file slots in the multi-file input.
    $chosen = [];

    foreach ($files as $file) {
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $chosen[] = $file;
        }
    }

    if (empty($chosen)) {
        return ['errors' => ['files' => 'Choose at least one file.'], 'saved_paths' => []];
    }

    if (count($chosen) > SUBMISSION_MAX_FILES) {
        return ['errors' => ['files' => 'You can upload at most 3 files.'], 'saved_paths' => []];
    }

    if (!is_dir($upload_dir)) {
        if (!mkdir($upload_dir, 0777, true) && !is_dir($upload_dir)) {
            return ['errors' => ['files' => 'Something went wrong. Please try again.'], 'saved_paths' => []];
        }
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);

    if ($finfo === false) {
        return ['errors' => ['files' => 'Something went wrong. Please try again.'], 'saved_paths' => []];
    }

    $stmt = $pdo->prepare(
        'INSERT INTO submission_files (submission_id, stored_name, original_name, mime_type, file_size)
         VALUES (?, ?, ?, ?, ?)'
    );

    foreach ($chosen as $file) {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $original_name = basename((string) ($file['name'] ?? ''));
        $tmp_name = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        $extension = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            $errors['files'] = 'Each file must be 5 MB or smaller.';
            break;
        }

        if ($error !== UPLOAD_ERR_OK) {
            $errors['files'] = 'A file could not be uploaded. Please try again.';
            break;
        }

        if ($original_name === '' || !isset($types[$extension])) {
            $errors['files'] = 'Allowed types: PDF, PNG, JPG, DOCX, XLSX, PPTX, TXT.';
            break;
        }

        if (mb_strlen($original_name) > 255) {
            $errors['files'] = 'File names must be 255 characters or fewer.';
            break;
        }

        if ($size <= 0) {
            $errors['files'] = 'One of the files is empty.';
            break;
        }

        if ($size > SUBMISSION_MAX_BYTES) {
            $errors['files'] = 'Each file must be 5 MB or smaller.';
            break;
        }

        $mime_type = finfo_file($finfo, $tmp_name);

        if ($mime_type === false || !in_array($mime_type, $types[$extension], true)) {
            $errors['files'] = 'The file type does not match its extension.';
            break;
        }

        // A random server-made name; the client name is only stored for display.
        $stored_name = bin2hex(random_bytes(16)) . '.' . $extension;
        $target = $upload_dir . '/' . $stored_name;

        if (!move_uploaded_file($tmp_name, $target)) {
            $errors['files'] = 'A file could not be saved. Please try again.';
            break;
        }

        $actual_size = filesize($target);

        if ($actual_size === false || $actual_size > SUBMISSION_MAX_BYTES) {
            unlink($target);
            $errors['files'] = 'Each file must be 5 MB or smaller.';
            break;
        }

        try {
            $stmt->execute([(int) $submission_id, $stored_name, $original_name, $mime_type, $actual_size]);
        } catch (PDOException $e) {
            unlink($target);
            logError($e->getMessage());
            $errors['files'] = 'Something went wrong. Please try again.';
            break;
        }

        $saved_paths[] = $target;
    }

    finfo_close($finfo);

    // A failed submit leaves no files behind.
    if (!empty($errors)) {
        foreach ($saved_paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $saved_paths = [];
    }

    return ['errors' => $errors, 'saved_paths' => $saved_paths];
}
