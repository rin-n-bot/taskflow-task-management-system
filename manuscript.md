# Task Flow — Final Project Manuscript

**Course:** Web Systems and Technologies (WS101) — BSIT  
**Institution:** Holy Cross of Davao College  
**Project Title:** Task Flow: Team Task Manager  
**Team Members:** *(Add team member names here)*  
**Date:** *(Add submission date here)*  

---

## 1. Introduction and Objectives

### 1.1 Background and Problem
Small teams, student organizations, and project groups often coordinate tasks through chat apps or scattered spreadsheets. This makes it difficult to see who owns each task, which items are overdue, what files have been submitted, and whether work has been reviewed and approved.

### 1.2 Objectives
- Build a database-driven web application using **plain PHP**, **MySQL (PDO)**, and **HTML/CSS**.
- Implement role-based access control across three roles (**Admin**, **Manager**, **Member**) combined with project-level team membership.
- Provide full CRUD operations for projects, tasks, positions, users, and comments, plus file uploads/downloads for task submissions.
- Apply server-side validation, prepared statements, output escaping, CSRF protection, and error logging.

---

## 2. Description of the System and Its Users

**Task Flow** is a team task management system where projects are organized into dedicated **Project Teams**.

| Role | Responsibilities & Permissions |
| :--- | :--- |
| **Admin** | Manages user accounts and global roles (`admin/users.php`); creates, edits, and deletes projects; assigns 1 manager and members to each project; views all projects/tasks read-only; performs audited overrides (`admin_override_logs`). |
| **Manager** | Manages their assigned projects' task workflow; creates, edits, deletes, and assigns tasks to Project Team members; reviews submitted work (approve or return with a reason); manages project-scoped position titles (`team.php?tab=positions`) and assigns positions to members; marks own projects complete. |
| **Member** | Views assigned projects and tasks; starts tasks (`todo` → `in_progress`); uploads draft files (PDF, PNG, JPG, DOCX, XLSX, PPTX, TXT, ≤ 5 MB) and submits work (`in_review`); unsubmits for corrections; downloads files and posts comments on own assigned tasks. |

---

## 3. Entity Relationship Diagram (ERD) and Table Descriptions

*(Insert your ERD diagram image here — e.g., exported from phpMyAdmin Designer or draw.io.)*

### Table Descriptions (`database/taskflow.sql`)
1. **`users`** — Stores user accounts (`id` PK, `name`, `email` UNIQUE, `password_hash`, `role`, `avatar`, `failed_logins`, `locked_until`, `created_at`).
2. **`projects`** — Stores projects (`id` PK, `created_by` FK → `users.id`, `title`, `description`, `due_date`, `color`, `status`, `created_at`).
3. **`positions`** — Stores project-scoped position labels (`id` PK, `project_id` FK → `projects.id`, `title`, UNIQUE `(project_id, title)`).
4. **`project_members`** — Junction table linking users to projects (`(project_id, user_id)` PK, `project_role` `'manager'|'member'`, `position_id` FK → `positions.id`, `created_at`).
5. **`tasks`** — Stores project tasks (`id` PK, `project_id` FK → `projects.id`, `assigned_to` FK → `users.id`, `created_by` FK → `users.id`, `title`, `description`, `priority`, `status`, `due_date`, `reviewed_by` FK → `users.id`, `reviewed_at`, `created_at`).
6. **`comments`** — Stores text comments on tasks (`id` PK, `task_id` FK → `tasks.id`, `user_id` FK → `users.id`, `body`, `created_at`).
7. **`submissions`** — Stores task submission history and drafts (`id` PK, `task_id` FK → `tasks.id`, `user_id` FK → `users.id`, `note`, `status` `'draft'|'submitted'`, `submitted_at`).
8. **`submission_files`** — Stores uploaded file metadata (`id` PK, `submission_id` FK → `submissions.id`, `stored_name` UNIQUE, `original_name`, `mime_type`, `file_size`, `created_at`).
9. **`admin_override_logs`** — Audit log for Admin review/project overrides (`id` PK, `admin_id` FK → `users.id`, `admin_name`, `admin_email`, `action`, `target_type`, `target_id`, `project_id`, `created_at`).

---

## 4. Screenshots of the Main Pages

*(Paste screenshots from your running XAMPP app under each heading below:)*
1. **Login & Registration** (`pages/login.php`, `pages/register.php`)
2. **Dashboard** (`pages/dashboard.php` — Admin, Manager, and Member views)
3. **Projects List & Project Workspace** (`pages/projects/index.php`, `pages/projects/view.php`, `pages/projects/team.php`)
4. **Tasks List, New Task Modal & Task Detail Drawer** (`pages/tasks/index.php`, `pages/tasks/view.php`)
5. **Admin User Management** (`pages/admin/users.php`)

---

## 5. Implementation of Syllabus Requirements

| Syllabus Requirement | Implementation in Task Flow |
| :--- | :--- |
| **Central DB Connection** | `config/database.php` — Single PDO connection with `ERRMODE_EXCEPTION`, `ATTR_EMULATE_PREPARES => false`, and `utf8mb4`. |
| **PHP Basics, Arrays & Functions** | `includes/functions.php` — Reusable helpers (`sanitize()`, `e()`, `logError()`, `validateTask()`, `validateUser()`, `savePosition()`, `csrfField()`, `verifyCsrf()`, `saveSubmissionFiles()`). |
| **Forms (GET & POST) & Validation** | GET used for search, filters, and record viewing (`pages/tasks/index.php`, `pages/projects/index.php`). POST used for all mutations with server-side validation and sticky form values. |
| **Sessions & Cookies** | `config/database.php` & `pages/login.php` — `HttpOnly`, `SameSite=Lax` session cookie, `session_regenerate_id(true)` on login, 30-minute idle timeout, and `remember_email` cookie. |
| **File Handling** | Avatar uploads (`pages/profile.php` → `uploads/`), submission uploads/downloads (`pages/tasks/submit.php`, `pages/tasks/download.php` → `uploads/submissions/`), and error logging (`logs/error.log`). |
| **JOIN Queries & CRUD** | `pages/tasks/index.php` joins `tasks`, `projects`, and `users` with role-scoped `WHERE` clauses. Full CRUD implemented for `projects`, `tasks`, `users`, `positions`, and `comments`. |
| **Error Handling** | Every DB query is wrapped in `try/catch (PDOException $e)`; technical errors are written to `logs/error.log` via `logError()`, and users see friendly messages only. |
| **Authentication & Security** | `password_hash()` / `password_verify()`, 5-attempt login lockout, `requireLogin()` / `requireRole()` / `requireProjectAccess()` in `includes/auth.php`, prepared statements everywhere, `e()` (`htmlspecialchars`) on output, and CSRF tokens on all POST forms. |

---

## 6. Test Cases and Results

| Test Case | Input | Expected Result | Actual Result | Pass/Fail |
| :--- | :--- | :--- | :--- | :--- |
| **Normal Use** | | | | |
| 1. Valid registration | Valid name, unique email, 8+ char password | Account created as `member`, redirected to login | Account created and redirected | Pass |
| 2. Valid login & logout | Valid email/password, then click Logout | Session starts (`session_regenerate_id`), dashboard opens; logout destroys session | Logged in and logged out cleanly | Pass |
| 3. Create project | Admin submits title, manager, and members | Project saved in transaction and appears in list | Project and team saved | Pass |
| 4. Create task | Manager assigns task to project member with valid date | Task created as `todo` and appears in list | Task created and listed | Pass |
| 5. Search and filter | Filter tasks by status/project or search keyword with no match | Matching tasks shown; empty search shows `"No tasks found."` | Filtered results and empty state shown | Pass |
| 6. Submit & approve work | Member uploads valid PDF (≤ 5 MB) and submits; Manager approves | Task moves `in_progress` → `in_review` → `done` with `reviewed_by` recorded | Status transitions and review saved | Pass |
| 7. Delete with confirmation | Click delete on project/task, cancel, then confirm | Cancel keeps record; confirm deletes record and files | Cancel kept record; confirm deleted it | Pass |
| **Invalid Input** | | | | |
| 8. Login wrong password | Valid email, wrong password | Generic error `"Invalid email or password."`, no access | Error shown, no access | Pass |
| 9. Empty required fields | Submit blank login or project/task form | Validation errors shown; entered values retained | Errors shown, values kept | Pass |
| 10. Invalid / duplicate email | Malformed email or already-registered email | Validation error / friendly duplicate message | Rejected with clear message | Pass |
| 11. Short password | Register with password < 8 characters | Validation error shown | Rejected with error | Pass |
| 12. Invalid due date | Submit `2026-02-30` on task/project | Rejected with date validation error; values kept | Rejected with date error | Pass |
| 13. Invalid / oversized avatar | Upload `.txt` or > 2 MB image in profile | Rejected with clear upload error message | Rejected with error | Pass |
| 14. Return task without reason | Manager returns `in_review` task with blank reason | Rejected; task remains `in_review` | Rejected, status unchanged | Pass |
| **Security** | | | | |
| 15. SQL injection in login | `' OR '1'='1` in email/password | Rejected cleanly; no SQL error displayed | Rejected with generic error | Pass |
| 16. XSS in title | `<script>alert(1)</script>` in task/project title | Saved and rendered as plain text (`e()`) | Displayed as literal text | Pass |
| 17. Role & ownership access | Member opens `pages/admin/users.php` or another member's task URL | Admin page blocked; other member's task shows `"not found"` | Blocked / not found | Pass |
| 18. Unauthenticated & lockout | Logged-out user opens dashboard; 5 wrong passwords in a row | Redirected to login; account locked for 5 minutes | Redirected; account locked | Pass |

---

## 7. Challenges Encountered and Lessons Learned

- **Enforcing access control in both SQL and PHP:** Scoping queries by `project_members` and `assigned_to` in SQL prevented unauthorized record access even when IDs were guessed in the URL.
- **Secure file uploads:** Validating real MIME types with `finfo`, storing files with random server-generated names outside direct web access (`uploads/submissions/.htaccess`), and serving them only through `pages/tasks/download.php` prevented direct file exposure.
- **Modular procedural PHP:** Keeping shared helpers in `includes/functions.php`, auth checks in `includes/auth.php`, and layout partials in `includes/header.php` kept pages readable and easy to maintain.
