-- Task Flow schema and compact multi-role demo data.
-- Import with: mysql -u root < database/taskflow.sql

CREATE DATABASE IF NOT EXISTS taskflow
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE taskflow;

SET NAMES utf8mb4;

-- Importing this file drops and recreates every table, resetting all database data.
DROP TABLE IF EXISTS submission_files;
DROP TABLE IF EXISTS submissions;
DROP TABLE IF EXISTS admin_override_logs;
DROP TABLE IF EXISTS comments;
DROP TABLE IF EXISTS tasks;
DROP TABLE IF EXISTS project_members;
DROP TABLE IF EXISTS positions;
DROP TABLE IF EXISTS projects;
DROP TABLE IF EXISTS users;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'manager', 'member') NOT NULL DEFAULT 'member',
    avatar VARCHAR(255) NULL,
    failed_logins TINYINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE = InnoDB;

CREATE TABLE projects (
    id INT AUTO_INCREMENT PRIMARY KEY,
    created_by INT NOT NULL,
    title VARCHAR(150) NOT NULL,
    description TEXT NULL,
    due_date DATE NULL,
    color VARCHAR(16) NOT NULL DEFAULT 'blue',
    status ENUM('active', 'completed') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_projects_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT
) ENGINE = InnoDB;

CREATE TABLE positions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    title VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_positions_project_title (project_id, title),
    CONSTRAINT fk_positions_project
        FOREIGN KEY (project_id) REFERENCES projects (id)
        ON DELETE CASCADE
) ENGINE = InnoDB;

CREATE TABLE project_members (
    project_id INT NOT NULL,
    user_id INT NOT NULL,
    project_role ENUM('manager', 'member') NOT NULL DEFAULT 'member',
    position_id INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (project_id, user_id),
    CONSTRAINT fk_project_members_project
        FOREIGN KEY (project_id) REFERENCES projects (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_project_members_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_project_members_position
        FOREIGN KEY (position_id) REFERENCES positions (id)
        ON DELETE SET NULL
) ENGINE = InnoDB;

CREATE TABLE tasks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    assigned_to INT NOT NULL,
    created_by INT NULL,
    title VARCHAR(150) NOT NULL,
    description TEXT NULL,
    priority ENUM('low', 'medium', 'high') NOT NULL DEFAULT 'medium',
    status ENUM('todo', 'in_progress', 'in_review', 'done') NOT NULL DEFAULT 'todo',
    due_date DATE NOT NULL,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_tasks_project
        FOREIGN KEY (project_id) REFERENCES projects (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_tasks_assigned_to
        FOREIGN KEY (assigned_to) REFERENCES users (id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_tasks_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE SET NULL,
    CONSTRAINT fk_tasks_reviewed_by
        FOREIGN KEY (reviewed_by) REFERENCES users (id)
        ON DELETE SET NULL
) ENGINE = InnoDB;

CREATE TABLE comments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    task_id INT NOT NULL,
    user_id INT NOT NULL,
    body TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_comments_task
        FOREIGN KEY (task_id) REFERENCES tasks (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_comments_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE
) ENGINE = InnoDB;

CREATE TABLE submissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    task_id INT NOT NULL,
    user_id INT NOT NULL,
    note VARCHAR(500) NULL,
    status ENUM('draft', 'submitted') NOT NULL DEFAULT 'submitted',
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_submissions_task
        FOREIGN KEY (task_id) REFERENCES tasks (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_submissions_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT
) ENGINE = InnoDB;

CREATE TABLE submission_files (
    id INT AUTO_INCREMENT PRIMARY KEY,
    submission_id INT NOT NULL,
    stored_name VARCHAR(64) NULL UNIQUE,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    file_data LONGBLOB NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_submission_files_submission
        FOREIGN KEY (submission_id) REFERENCES submissions (id)
        ON DELETE CASCADE
) ENGINE = InnoDB;

CREATE TABLE admin_override_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    admin_id INT NULL,
    admin_name VARCHAR(100) NOT NULL,
    admin_email VARCHAR(150) NOT NULL,
    `action` ENUM('review_approve', 'review_return', 'project_complete', 'project_reopen') NOT NULL,
    target_type ENUM('task', 'project') NOT NULL,
    target_id INT UNSIGNED NOT NULL,
    project_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_admin_override_project (project_id, created_at),
    CONSTRAINT fk_admin_override_admin
        FOREIGN KEY (admin_id) REFERENCES users (id)
        ON DELETE SET NULL
) ENGINE = InnoDB;

-- ============================================================================
-- 1. USERS (1 Admin, 1 Manager, 2 Members; all passwords: current hash)
-- ============================================================================
INSERT INTO users (id, name, email, password_hash, role, avatar, failed_logins, locked_until, created_at) VALUES
(1, 'Alex Cruz',   'admin@taskflow.test',        '$2y$10$kJZ1oIyPYUxnGkBWeCqgcO/8MeRMQD5gZNfCqhL6489JzyST1kQCS', 'admin',   NULL, 0, NULL, DATE_SUB(NOW(), INTERVAL 45 DAY)),
(2, 'Maya Santos', 'maya.manager@taskflow.test', '$2y$10$kJZ1oIyPYUxnGkBWeCqgcO/8MeRMQD5gZNfCqhL6489JzyST1kQCS', 'manager', NULL, 0, NULL, DATE_SUB(NOW(), INTERVAL 40 DAY)),
(3, 'Liam Reyes',  'liam.member@taskflow.test',  '$2y$10$kJZ1oIyPYUxnGkBWeCqgcO/8MeRMQD5gZNfCqhL6489JzyST1kQCS', 'member',  NULL, 0, NULL, DATE_SUB(NOW(), INTERVAL 35 DAY)),
(4, 'Sofia Lim',   'sofia.member@taskflow.test', '$2y$10$kJZ1oIyPYUxnGkBWeCqgcO/8MeRMQD5gZNfCqhL6489JzyST1kQCS', 'member',  NULL, 0, NULL, DATE_SUB(NOW(), INTERVAL 32 DAY));

-- ============================================================================
-- 2. PROJECTS (6 Projects: active, overdue active, due today, no due date, completed, not started)
-- ============================================================================
INSERT INTO projects (id, created_by, title, description, due_date, color, status, created_at) VALUES
(1, 1, 'EC Website',                 'Refresh the college website and improve its core pages.',             DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'blue',   'active',    DATE_SUB(NOW(), INTERVAL 25 DAY)),
(2, 1, 'Campus Events Portal',       'Centralized calendar, RSVP system, and QR check-in for org events.', DATE_SUB(CURDATE(), INTERVAL 2 DAY),  'amber',  'active',    DATE_SUB(NOW(), INTERVAL 20 DAY)),
(3, 1, 'Socia Redesign',             'Completed visual refresh for the campus social directory.',          DATE_SUB(CURDATE(), INTERVAL 5 DAY),  'green',  'completed', DATE_SUB(NOW(), INTERVAL 30 DAY)),
(4, 1, 'Library Reservation System', 'Study room booking, seat availability map, and overdue reminders.',  DATE_ADD(CURDATE(), INTERVAL 25 DAY), 'purple', 'active',    DATE_SUB(NOW(), INTERVAL 5 DAY)),
(5, 1, 'Student Feedback Hub',       'Anonymous course feedback forms and department summary reports.',    CURDATE(),                            'blue',   'active',    DATE_SUB(NOW(), INTERVAL 15 DAY)),
(6, 1, 'Alumni Directory',           'Searchable graduate directory with batch and career filters.',       NULL,                                 'green',  'active',    DATE_SUB(NOW(), INTERVAL 10 DAY));

-- ============================================================================
-- 3. POSITIONS (2 project-scoped positions per project = 12 positions)
-- ============================================================================
INSERT INTO positions (id, project_id, title) VALUES
(1,  1, 'Lead Developer'),
(2,  1, 'UI/UX Designer'),
(3,  2, 'Backend Developer'),
(4,  2, 'QA Tester'),
(5,  3, 'Frontend Lead'),
(6,  3, 'Visual Designer'),
(7,  4, 'Database Lead'),
(8,  4, 'Frontend Developer'),
(9,  5, 'Fullstack Dev'),
(10, 5, 'UI Designer'),
(11, 6, 'Data Analyst'),
(12, 6, 'Frontend Developer');

-- ============================================================================
-- 4. PROJECT MEMBERS (Manager #2 + Members #3 and #4)
-- ============================================================================
INSERT INTO project_members (project_id, user_id, project_role, position_id) VALUES
-- Project 1: EC Website
(1, 2, 'manager', NULL),
(1, 3, 'member',  1),
(1, 4, 'member',  2),

-- Project 2: Campus Events Portal
(2, 2, 'manager', NULL),
(2, 3, 'member',  3),
(2, 4, 'member',  4),

-- Project 3: Socia Redesign
(3, 2, 'manager', NULL),
(3, 3, 'member',  5),
(3, 4, 'member',  6),

-- Project 4: Library Reservation System
(4, 2, 'manager', NULL),
(4, 3, 'member',  7),
(4, 4, 'member',  8),

-- Project 5: Student Feedback Hub
(5, 2, 'manager', NULL),
(5, 3, 'member',  9),
(5, 4, 'member',  10),

-- Project 6: Alumni Directory
(6, 2, 'manager', NULL),
(6, 3, 'member',  11),
(6, 4, 'member',  12);

-- ============================================================================
-- 5. TASKS (16 Tasks across all statuses, priorities, and due-date ranges)
-- ============================================================================
INSERT INTO tasks
    (id, project_id, assigned_to, created_by, title, description, priority, status, due_date, reviewed_by, reviewed_at, created_at)
VALUES
-- --- PROJECT 1: EC Website (4 tasks) ---
(1,  1, 3, 2, 'Set up project structure and routing',      'Create base page templates, shared header/footer, and clean routes.',   'medium', 'done',        DATE_SUB(CURDATE(), INTERVAL 4 DAY),  2,    DATE_SUB(NOW(), INTERVAL 3 DAY),  DATE_SUB(NOW(), INTERVAL 22 DAY)),
(2,  1, 4, 2, 'Implement faculty directory search filter', 'Add department and academic rank filters to faculty directory.',        'high',   'in_review',   DATE_SUB(CURDATE(), INTERVAL 1 DAY),  NULL, NULL,                             DATE_SUB(NOW(), INTERVAL 18 DAY)),
(3,  1, 3, 2, 'Build responsive navigation drawer',        'Implement accessible mobile drawer and keyboard dropdown navigation.',   'high',   'in_progress', CURDATE(),                            NULL, NULL,                             DATE_SUB(NOW(), INTERVAL 12 DAY)),
(4,  1, 4, 2, 'Optimize hero banner assets',               'Compress homepage banners and configure responsive image dimensions.',  'low',    'todo',        DATE_ADD(CURDATE(), INTERVAL 5 DAY),  NULL, NULL,                             DATE_SUB(NOW(), INTERVAL 8 DAY)),

-- --- PROJECT 2: Campus Events Portal (4 tasks) ---
(5,  2, 4, 2, 'Build event RSVP capacity & waitlist API',  'Enforce max seat caps and automatic waitlist promotion on cancel.',     'high',   'done',        DATE_SUB(CURDATE(), INTERVAL 6 DAY),  2,    DATE_SUB(NOW(), INTERVAL 5 DAY),  DATE_SUB(NOW(), INTERVAL 19 DAY)),
(6,  2, 3, 2, 'Create mobile QR ticket scanner view',      'Enable event staff to validate student QR passes via phone camera.',   'high',   'in_review',   DATE_ADD(CURDATE(), INTERVAL 1 DAY),  NULL, NULL,                             DATE_SUB(NOW(), INTERVAL 15 DAY)),
(7,  2, 3, 2, 'Fix timezone offset on evening events',     'Resolve server timestamp shift pushing 7 PM events to next day.',       'medium', 'in_progress', DATE_SUB(CURDATE(), INTERVAL 2 DAY),  NULL, NULL,                             DATE_SUB(NOW(), INTERVAL 14 DAY)),
(8,  2, 4, 2, 'Add event reminder email copy',             'Draft reminder templates for 24-hour and 1-hour event notices.',        'low',    'todo',        DATE_ADD(CURDATE(), INTERVAL 10 DAY), NULL, NULL,                             DATE_SUB(NOW(), INTERVAL 6 DAY)),

-- --- PROJECT 3: Socia Redesign (3 tasks: all done -> completed project) ---
(9,  3, 3, 2, 'Refactor profile card grid components',     'Standardize avatar sizes, role badges, and responsive grid gaps.',      'high',   'done',        DATE_SUB(CURDATE(), INTERVAL 8 DAY),  1,    DATE_SUB(NOW(), INTERVAL 7 DAY),  DATE_SUB(NOW(), INTERVAL 28 DAY)),
(10, 3, 4, 2, 'Migrate legacy CSS variables to tokens',    'Replace hardcoded hex colors with semantic CSS custom properties.',     'medium', 'done',        DATE_SUB(CURDATE(), INTERVAL 7 DAY),  2,    DATE_SUB(NOW(), INTERVAL 6 DAY),  DATE_SUB(NOW(), INTERVAL 25 DAY)),
(11, 3, 3, 2, 'Verify cross-browser mobile breakpoints',   'Test layout rendering across Chrome, Safari, and Firefox mobile.',      'low',    'done',        DATE_SUB(CURDATE(), INTERVAL 6 DAY),  2,    DATE_SUB(NOW(), INTERVAL 5 DAY),  DATE_SUB(NOW(), INTERVAL 22 DAY)),

-- --- PROJECT 5: Student Feedback Hub (3 tasks: due today, tomorrow, overdue todo) ---
(12, 5, 4, 2, 'Design anonymous survey form layout',       'Build accessible multi-section rating form with clear error states.',  'high',   'in_review',   CURDATE(),                            NULL, NULL,                             DATE_SUB(NOW(), INTERVAL 10 DAY)),
(13, 5, 3, 2, 'Export department summary CSV',             'Generate downloadable CSV reports grouped by course and semester.',     'medium', 'in_progress', DATE_ADD(CURDATE(), INTERVAL 1 DAY),  NULL, NULL,                             DATE_SUB(NOW(), INTERVAL 9 DAY)),
(14, 5, 4, 2, 'Write survey submission validation rules',  'Ensure required ratings and comment length limits are enforced.',       'medium', 'todo',        DATE_SUB(CURDATE(), INTERVAL 3 DAY),  NULL, NULL,                             DATE_SUB(NOW(), INTERVAL 11 DAY)),

-- --- PROJECT 6: Alumni Directory (2 tasks: due this week, done) ---
(15, 6, 3, 2, 'Implement batch year & degree filters',     'Allow filtering alumni records by graduation year and program.',        'high',   'todo',        DATE_ADD(CURDATE(), INTERVAL 3 DAY),  NULL, NULL,                             DATE_SUB(NOW(), INTERVAL 4 DAY)),
(16, 6, 4, 2, 'Seed sample alumni profile records',        'Prepare anonymized sample graduate entries for directory testing.',    'low',    'done',        DATE_SUB(CURDATE(), INTERVAL 1 DAY),  2,    DATE_SUB(NOW(), INTERVAL 12 HOUR), DATE_SUB(NOW(), INTERVAL 7 DAY));

-- (Project 4 has 0 tasks intentionally so it displays "Not started" and "No tasks yet".)

-- ============================================================================
-- 6. COMMENTS (10 Comments)
-- ============================================================================
INSERT INTO comments (id, task_id, user_id, body, created_at) VALUES
(1,  1,  3, 'Base folder structure, PDO config, and shared layout partials are ready.',          DATE_SUB(NOW(), INTERVAL 4 DAY)),
(2,  1,  2, 'Clean structure and routing. Approved.',                                            DATE_SUB(NOW(), INTERVAL 3 DAY)),
(3,  2,  4, 'Department and rank filters are working; uploaded benchmark report for review.',     DATE_SUB(NOW(), INTERVAL 1 DAY)),
(4,  5,  2, 'RSVP waitlist logic verified and approved.',                                        DATE_SUB(NOW(), INTERVAL 5 DAY)),
(5,  6,  3, 'QR scanner decodes student IDs in under 300ms; test log attached.',                 DATE_SUB(NOW(), INTERVAL 6 HOUR)),
(6,  7,  2, 'Returned for revision: please ensure Asia/Manila timestamps save consistently.',     DATE_SUB(NOW(), INTERVAL 1 DAY)),
(7,  9,  1, 'Admin review override approved so Socia Redesign could close on schedule.',         DATE_SUB(NOW(), INTERVAL 7 DAY)),
(8,  10, 2, 'All color tokens match the light theme palette. Approved.',                         DATE_SUB(NOW(), INTERVAL 6 DAY)),
(9,  12, 4, 'Survey form layout is ready for review with mobile-friendly spacing.',              DATE_SUB(NOW(), INTERVAL 4 HOUR)),
(10, 16, 2, 'Sample alumni records look clean and well-structured. Approved.',                   DATE_SUB(NOW(), INTERVAL 12 HOUR));

-- ============================================================================
-- 7. SUBMISSIONS (10 Submissions: every 'done' & 'in_review' task + 1 draft)
-- ============================================================================
INSERT INTO submissions (id, task_id, user_id, note, status, submitted_at) VALUES
(1,  1,  3, 'Initial directory layout, routing table, and shared templates.',      'submitted', DATE_SUB(NOW(), INTERVAL 4 DAY)),
(2,  2,  4, 'Faculty directory search filter implementation and query benchmarks.', 'submitted', DATE_SUB(NOW(), INTERVAL 1 DAY)),
(3,  3,  3, 'WIP mobile navigation drawer wireframe preview.',                      'draft',     DATE_SUB(NOW(), INTERVAL 3 HOUR)),
(4,  5,  4, 'RSVP capacity enforcement and waitlist promotion documentation.',     'submitted', DATE_SUB(NOW(), INTERVAL 6 DAY)),
(5,  6,  3, 'Mobile QR ticket scanner test report and scan timing results.',       'submitted', DATE_SUB(NOW(), INTERVAL 6 HOUR)),
(6,  9,  3, 'Profile card grid component audit and responsive layout specs.',      'submitted', DATE_SUB(NOW(), INTERVAL 8 DAY)),
(7,  10, 4, 'Semantic CSS variables migration summary.',                           'submitted', DATE_SUB(NOW(), INTERVAL 7 DAY)),
(8,  11, 3, 'Cross-browser mobile viewport QA verification notes.',                'submitted', DATE_SUB(NOW(), INTERVAL 6 DAY)),
(9,  12, 4, 'Anonymous survey form layout screenshots and accessibility notes.',   'submitted', DATE_SUB(NOW(), INTERVAL 4 HOUR)),
(10, 16, 4, 'Anonymized alumni sample dataset.',                                   'submitted', DATE_SUB(NOW(), INTERVAL 1 DAY));

-- ============================================================================
-- 8. SUBMISSION FILES (10 Files: every 'done' & 'in_review' task has an attachment)
-- ============================================================================
INSERT INTO submission_files (id, submission_id, stored_name, original_name, mime_type, file_size, created_at) VALUES
(1,  1,  'ff00000000000000000000000000000000000000000000000000000000000001', 'routing-architecture.pdf',     'application/pdf',                                                       384200, DATE_SUB(NOW(), INTERVAL 4 DAY)),
(2,  2,  'ff00000000000000000000000000000000000000000000000000000000000002', 'faculty-filter-benchmark.pdf', 'application/pdf',                                                       412300, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(3,  3,  'ff00000000000000000000000000000000000000000000000000000000000003', 'nav-drawer-wireframe.png',     'image/png',                                                             924500, DATE_SUB(NOW(), INTERVAL 3 HOUR)),
(4,  4,  'ff00000000000000000000000000000000000000000000000000000000000004', 'rsvp-capacity-spec.docx',      'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 248600, DATE_SUB(NOW(), INTERVAL 6 DAY)),
(5,  5,  'ff00000000000000000000000000000000000000000000000000000000000005', 'qr-scanner-test-report.pdf',   'application/pdf',                                                       531800, DATE_SUB(NOW(), INTERVAL 6 HOUR)),
(6,  6,  'ff00000000000000000000000000000000000000000000000000000000000006', 'profile-grid-audit.xlsx',      'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',      142900, DATE_SUB(NOW(), INTERVAL 8 DAY)),
(7,  7,  'ff00000000000000000000000000000000000000000000000000000000000007', 'style-tokens-summary.pdf',     'application/pdf',                                                       295400, DATE_SUB(NOW(), INTERVAL 7 DAY)),
(8,  8,  'ff00000000000000000000000000000000000000000000000000000000000008', 'mobile-qa-checklist.txt',      'text/plain',                                                             14200, DATE_SUB(NOW(), INTERVAL 6 DAY)),
(9,  9,  'ff00000000000000000000000000000000000000000000000000000000000009', 'survey-layout-preview.png',    'image/png',                                                             618400, DATE_SUB(NOW(), INTERVAL 4 HOUR)),
(10, 10, 'ff00000000000000000000000000000000000000000000000000000000000010', 'alumni-sample-records.xlsx',   'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',       86400, DATE_SUB(NOW(), INTERVAL 1 DAY));

-- ============================================================================
-- 9. ADMIN OVERRIDE LOGS (2 Audit records)
-- ============================================================================
INSERT INTO admin_override_logs (id, admin_id, admin_name, admin_email, `action`, target_type, target_id, project_id, created_at) VALUES
(1, 1, 'Alex Cruz', 'admin@taskflow.test', 'review_approve',   'task',    9, 3, DATE_SUB(NOW(), INTERVAL 7 DAY)),
(2, 1, 'Alex Cruz', 'admin@taskflow.test', 'project_complete', 'project', 3, 3, DATE_SUB(NOW(), INTERVAL 5 DAY));