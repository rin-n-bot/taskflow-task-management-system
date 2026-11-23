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

    if ($title === '') {
        $errors['title'] = 'Title is required.';
    } elseif (mb_strlen($title) > 150) {
        $errors['title'] = 'Title must be 150 characters or fewer.';
    }

    if (mb_strlen($description) > 1000) {
        $errors['description'] = 'Description must be 1000 characters or fewer.';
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
