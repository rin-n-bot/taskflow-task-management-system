# Task Flow

Task Flow is a team task manager for WS101 (BSIT, Holy Cross of Davao College).
It is built with plain PHP, MySQL (PDO), HTML, CSS, and a small amount of
JavaScript for row-action dialogs.

## Team members

- Ahrone Ambasan
- Axelroy Socobos
- AV Christian Adan
- Philip Cabal
- Evanz Kyle Tumbaga

## Features

- Admin: create accounts and manage eligible roles, create and manage projects,
  assign each project's Project Team, view all work, and perform recorded
  review or project-status overrides when a manager is unavailable.
- Manager: run the projects they manage, manage Project Team positions, create
  and assign `todo` tasks to Project Team members, approve or return submitted
  work, and complete projects with at least one task. Completing a project with
  unfinished tasks requires explicit confirmation; task statuses remain
  unchanged. Project due dates are optional. Adding unfinished work reactivates
  the project.
- Member: see assigned tasks, submit files, comment, and view the read-only team
  page for projects they belong to.
- Shared: login with lockout, registration, profiles with avatars, project and
  task search/filtering, submission file downloads, and role-aware dashboards.

## Requirements

- XAMPP with Apache, PHP, and MySQL/MariaDB.
- Apache must allow `.htaccess` overrides. The root `.htaccess` blocks web access
  to `logs/`, `database/`, `.git/`, `README.md`, and `test-log.md`.

## Setup

1. Start **Apache** and **MySQL** from the XAMPP control panel.
2. Copy this folder to `C:\xampp\htdocs\TaskFlow`.
3. Open phpMyAdmin at `http://localhost/phpmyadmin`.
4. Create a database named `taskflow`.
5. Import `database/taskflow.sql` into that database.
6. Check the database credentials in `config/database.php`.
7. Open `http://localhost/TaskFlow/pages/login.php`.

For an existing Task Flow database, apply only the migrations it still needs in
phpMyAdmin. If the database does not have the `admin_override_logs` table, run
`database/migrations/002_add_admin_override_logs.sql` followed by
`database/migrations/003_remove_admin_override_reason.sql`. If the table exists
and still has its old `reason` column, run migration 003 only. Run
`database/migrations/001_add_project_status.sql` if the `projects.status` column
is missing. Run `database/migrations/004_add_submission_drafts.sql` to enable
private draft attachments. These migrations preserve existing data.
Run `database/migrations/005_add_project_due_date.sql` if `projects.due_date`
is missing to add optional project due dates.

**Warning:** importing `database/taskflow.sql` resets the database and restores
the bundled demo dataset. Any users, projects, tasks, comments, submissions,
and uploaded file records created through the website will be removed. Files
already saved under `uploads/` are not deleted by a SQL import and may become
orphaned, so reset only when you are prepared to lose the existing database
data.

## Demo account logins

| Role | Email |
|---|---|
| Admin | `admin@taskflow.test` |
| Manager | `maya.manager@taskflow.test` |
| Member | `liam.member@taskflow.test` |
| Member | `sofia.member@taskflow.test` |

All four accounts use the password `admin123`. These shared credentials are
for local demos only. Change the passwords before using the application outside
a local demo.

## Demo records

The SQL import preloads sample users, projects, project positions and teams,
tasks in multiple workflow states, comments, and submitted work. Re-import
`database/taskflow.sql` to restore this demo dataset from a clean reset.

## Testing

Record the cases from `project_scope.md` in `test-log.md`. Mark a case passed
only after running it against the final build.

## Submission files

Submission files are stored in `uploads/submissions/`, which denies direct web
access. Files are served only through `pages/tasks/download.php` after the
server checks the user's access to the task.
