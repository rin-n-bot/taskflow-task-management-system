# Task Flow: Project Scope

App spec for `AGENTS.md`. Rules live there. Professor's rubric lives in `final_project_guide.md`. Everything below aligns to that guide.

## About Task Flow

**Task Flow** is a team task manager. An admin creates projects and builds each project's team: exactly one manager plus members. The manager creates tasks inside the project and assigns them to its members. Members do the work and submit files for review; the manager approves the work or returns it with a reason. Three roles, eight related tables, full CRUD on projects and tasks.

**Target users:** small to medium teams (student organizations, project groups, small offices) where work is divided among several people and someone must review it.

---

## 1. Roles & Permissions

Role = what you may do in the system. Position (Developer, UI/UX, etc.) is a label the project manager gives each member inside their project to split the work; it never changes permissions. Positions are project-scoped and managed entirely by that project's manager; the admin only views them.

| Action | Admin | Manager | Member |
|---|---|---|---|
| Register / login / logout | Yes | Yes | Yes |
| Edit own profile, upload avatar | Yes | Yes | Yes |
| Create / edit / delete projects | Yes | No | No |
| Set a project's manager and members | Yes | No | No |
| View projects list | All | Only projects they manage | No |
| View project team page | All | Own projects | Only assigned projects (read-only) |
| Create / edit / delete tasks | Any project | Only in projects they manage | No |
| Assign tasks | Any project member | Members of own project | No |
| View tasks | All | Tasks of projects they manage | Only own assigned |
| Start own task (todo → in progress) | Yes | No | Only own |
| Submit work for review | No | No | Only own |
| Approve / return submitted work | Any | Only in projects they manage | No |
| Download submission files | All | Own projects | Only own tasks |
| Add comments | Any task | Tasks of own projects | Only on own tasks |
| Delete comments | Any | Any in own projects | Own only |
| Manage users (role, delete) | Yes | No | No |
| Create / rename / delete position titles, and assign them to members | No | Only in projects they manage | No |

New registrations always get role `member`. The admin account is seeded in SQL. Only the admin can add or remove project members or managers.

---

## 2. Database

Database: `taskflow`. `database/taskflow.sql` creates the tables and seeds only the admin account. Do not include pre-made user, project, task, comment, submission, or position records. Create demo records through the website, then include those manually entered records in the final database export for the professor.

**users**: id (PK), name VARCHAR(100), email VARCHAR(150) UNIQUE, password_hash VARCHAR(255), role ENUM('admin','manager','member') default 'member', avatar VARCHAR(255) NULL, failed_logins TINYINT UNSIGNED default 0, locked_until DATETIME NULL, created_at TIMESTAMP.

**positions**: id (PK), project_id INT FK→projects.id ON DELETE CASCADE, title VARCHAR(100), level TINYINT UNSIGNED (1 = highest rank). UNIQUE (project_id, title). Created and managed by the project's manager; label only.

**projects**: id (PK), created_by INT FK→users.id ON DELETE RESTRICT, title VARCHAR(150), description TEXT, created_at TIMESTAMP.

**project_members**: project_id INT FK→projects.id ON DELETE CASCADE, user_id INT FK→users.id ON DELETE RESTRICT, project_role ENUM('manager','member') default 'member', position_id INT NULL FK→positions.id ON DELETE SET NULL, created_at TIMESTAMP. PRIMARY KEY (project_id, user_id). One manager per project is enforced by the app.

**tasks**: id (PK), project_id INT FK→projects.id ON DELETE CASCADE, assigned_to INT FK→users.id ON DELETE RESTRICT, created_by INT NULL FK→users.id ON DELETE SET NULL, title VARCHAR(150), description TEXT, priority ENUM('low','medium','high') default 'medium', status ENUM('todo','in_progress','in_review','done') default 'todo', due_date DATE, reviewed_by INT NULL FK→users.id ON DELETE SET NULL, reviewed_at DATETIME NULL, created_at TIMESTAMP.

**comments**: id (PK), task_id INT FK→tasks.id ON DELETE CASCADE, user_id INT FK→users.id ON DELETE CASCADE, body TEXT (text only), created_at TIMESTAMP.

**submissions**: id (PK), task_id INT FK→tasks.id ON DELETE CASCADE, user_id INT FK→users.id ON DELETE RESTRICT, note VARCHAR(500) NULL, submitted_at TIMESTAMP. Each submit adds a new row, so review history is kept.

**submission_files**: id (PK), submission_id INT FK→submissions.id ON DELETE CASCADE, stored_name VARCHAR(64) UNIQUE (random server-made name), original_name VARCHAR(255) (display only), mime_type VARCHAR(100), file_size INT UNSIGNED, created_at TIMESTAMP.

Relationships (all one-to-many except the junction):
- projects → positions
- positions → project_members
- users → projects (`created_by`)
- projects ↔ users through project_members (many-to-many)
- projects → tasks, users → tasks (`assigned_to`)
- tasks → comments, users → comments
- tasks → submissions → submission_files

Required JOIN for the tasks list (reference structure only, not the complete query):

```sql
-- Reference JOIN only. The actual query in pages/tasks/index.php:
--   - adds WHERE filters (status, priority, assignee_id, project_id, title LIKE keyword)
--   - scopes by role, always in SQL:
--       admin:   no extra condition
--       manager: AND t.project_id IN (SELECT project_id FROM project_members
--                                     WHERE user_id = :uid AND project_role = 'manager')
--       member:  AND t.assigned_to = :uid
--   - adds ORDER BY t.due_date ASC, t.created_at DESC
--   - uses prepared statements for every value
SELECT t.*, p.title AS project_title, u.name AS assignee_name
FROM tasks t
JOIN projects p ON t.project_id = p.id
JOIN users u ON t.assigned_to = u.id
```

The single admin seed uses a real `password_hash()` value. Plain password goes in README only. Importing this SQL file drops and recreates the tables, so only import it when setting up a clean database; re-importing deletes existing website data and leaves uploaded files orphaned in `uploads/`.

---

## 3. Folder Structure

```text
taskflow/
├── index.php
├── config/database.php          (PDO connection, central)
├── includes/{header.php, layout_end.php, functions.php, auth.php}
├── pages/
│   ├── login.php, register.php, logout.php, dashboard.php, profile.php, teams.php
│   ├── projects/{index,create,edit,delete,team}.php
│   ├── tasks/{index,create,edit,delete,view,submit,review,download,comment_delete}.php
│   └── admin/users.php
├── assets/css/style.css
├── assets/js/action-dialog.js
├── uploads/  (+ .htaccess)      (avatars)
├── uploads/submissions/  (+ .htaccess: deny all direct access)
├── logs/error.log
├── database/taskflow.sql
└── README.md
```

README contents: project name, team members, XAMPP setup + SQL import steps, default admin login, feature list, and instructions to create demo records through the website. Warn that importing the SQL file resets the database.

---

## 4. Features

### 4.0 General rules (all pages)

- All forms: validate on the server, show errors above the form, keep submitted values after an error.
- All DB operations in `try/catch`: log technical errors to `logs/error.log`, show only friendly messages.
- Every POST form carries a CSRF token, checked first in the handler. Data never changes on GET.
- Never trust the client for role, status, user ids, or project membership. Re-check on the server.
- Role is re-read from the database on every request, so a role change takes effect immediately. Sessions expire after 30 minutes idle; the session cookie is HttpOnly and SameSite=Lax.
- Access failures: a role-restricted page shows "You don't have access to that page." A project, task, comment, or file the user may not see shows the same "not found" message as a missing record, so ids cannot be guessed.
- Invalid or missing ID (e.g. in `edit.php`, `view.php`) → friendly message + redirect.
- Multi-step writes (create project with team, multi-assign, submit with files, delete with files) run in one transaction.
- Login and registration pages use a split two-panel layout without the shared sidebar. Keep a link to the other account action beside the form.
- Other pages use the shared left sidebar for navigation. On small screens, the sidebar moves above the main content. Sidebar links depend on role: Dashboard, Tasks and Profile for everyone; **My teams** for members; Review and Projects for admin and manager; Users for admin only. Review shows how many tasks are waiting for review.
- Task, project, and admin user list actions open in a modal from a three-dot button. Give the modal clear spacing, a close button, Escape-key support, and backdrop dismissal. Keep existing role and self-account restrictions.
- Pages do not display a footer. The shared layout closes through `includes/layout_end.php`.

### 4.1 Auth

- Register: name, email, password, confirm. Unique email check, `password_hash()`. Role is always `member`.
- Login: `password_verify()`. On success: `session_regenerate_id(true)`, store `user_id`, `name`, `role`, reset `failed_logins`.
- Wrong email or password always shows the same message ("Invalid email or password"). After 5 failed attempts the account is locked for 5 minutes (`failed_logins`, `locked_until`) with a friendly message.
- Remember-username checkbox → cookie pre-fills email.
- Logout: clear session + cookie, destroy, redirect to login.

### 4.2 Dashboard

- Admin: task counts by status, overdue count, tasks awaiting review, total projects, total members.
- Manager: same counts, limited to projects they manage.
- Member: own task counts by status, own overdue count. Their projects and positions live on the **My teams** page (see 4.3), not on the dashboard.
- Overdue = `due_date < CURDATE() AND status != 'done'`.
- The app uses the light theme only; there is no theme toggle.

### 4.3 Projects and project team

- Admin: full CRUD, list with search-by-title (GET), shown as project cards (manager, member avatars, task progress, overdue count). Manager: list of projects they manage. Members do not see the projects list; they get a **My teams** page in the sidebar instead (`teams.php`), listing the projects they belong to with the manager, their own position, and their teammates, plus links to the team page and their tasks. They can also reach a team page from one of their tasks.
- Create/edit: title required (max 150), description max 1000, exactly one manager (user with role `manager`), and members (checkboxes, users with role `member`). Saved in one transaction.
- A user may appear once per project. Adding a second manager is rejected.
- Team page (`team.php`): shows each member with their position. The project's manager creates, renames, and deletes position titles for their own project and assigns each member's position. The admin views the team and positions read-only. Members assigned to the project can also view this page in read-only mode to see who their manager and teammates are. The manager cannot add or remove members.
- Removing a member who still has tasks in the project is blocked ("Reassign or delete their tasks first."). Positions do not block member removal.
- Deleting a position that members currently hold succeeds; those members simply lose the label (`position_id` becomes NULL).
- Delete with confirm (warn: tasks, comments, submissions, and uploaded files are also deleted). Uploaded files are removed from disk after the database delete succeeds.

### 4.4 Tasks

- Admin: all projects. Manager: only projects they manage. Both: list with filters by status/priority/assignee/project/keyword (GET), create, edit, delete with confirm.
- Member: list own only, same filters except assignee.
- Fields: project, assigned member, title (max 150), description (max 1000), priority, status, due_date.
- Assignee must be a member of the task's project (`project_role = 'member'`), checked on the server, not only in the dropdown.
- The member checkboxes show each member's position, and can be filtered by position (GET). Positions shown belong to the task's project.
- Create: the manager or admin ticks one or more project members; one independent task is created per ticked member (one status each). At least one must be ticked; if any ticked user is not a project member, nothing is created.
- Edit: single assignee, still limited to project members. Managers cannot change `status` in the edit form (use review actions); admin can set any valid status.
- Past due dates allowed (needed for overdue).
- Default sort: `due_date ASC, created_at DESC`.
- Empty result → "No tasks found."
- Quick add: when the list is filtered to one project, admin and manager can add a task inline (title, assignee, due date). It is saved as a medium-priority `todo` task in that project. The full create page stays for multi-assign and for setting description, priority, and status.
- A project filter also shows that project's context (manager and team size) with a link to its team page.
- The list shows who created each task (`created_by`), its comment and file counts, and highlights an overdue due date. When the list is filtered to one project, the Project column is dropped because it repeats one value.
- Review queue: with the `in_review` filter, admin and manager see the tasks waiting for review with an **Approve** button on each row. Returning work with a reason still happens on the task page.

### 4.5 Submit and review workflow (on `view.php`)

| From | To | Who | How |
|---|---|---|---|
| todo | in_progress | Assigned member (or admin) | "Start" button |
| todo / in_progress | in_review | Assigned member | Submit for review (files required) |
| in_review | done | Manager of the project (or admin) | Approve (on the task page or inline in the review queue) |
| in_review | in_progress | Manager of the project (or admin) | Return, with a required reason |

- Any other transition is rejected on the server, including a member posting `done`. While a task is `in_review` or `done`, the member cannot submit again.
- Each transition is one guarded UPDATE (`WHERE id = ? AND status = ?`) and checks `rowCount()`, so a double click or two reviewers cannot apply it twice.
- Submit: 1 to 3 files, optional note (max 500). Allowed types: PDF, PNG, JPG, DOCX, XLSX, PPTX, TXT. Max 5 MB per file. Check extension and real MIME type (`finfo`) and upload error codes, including a request larger than `post_max_size`. Save with a random name in `uploads/submissions/`; the original name is stored for display only.
- Approve or return records `reviewed_by` and `reviewed_at`. A return reason (required, max 500) is saved as a comment by the reviewer, so history stays visible.
- Download goes through `download.php?id=<file id>`. It checks access (admin, manager of the task's project, or the assigned member), reads the stored name from the database only, and sends the file as an attachment with `X-Content-Type-Options: nosniff`. Files are never linked directly.
- If a file cannot be saved, the whole submit is rolled back and any already-saved files are removed.

### 4.6 Comments (on `view.php`)

- Text only, trimmed, 1 to 1000 characters. List with JOIN users for commenter name.
- Add (POST): admin, the project's manager, or the assigned member.
- Delete: admin any; manager any in own projects; member own only.
- Spam control: at most one comment per 5 seconds per user, and an identical consecutive comment is rejected.

### 4.7 User Management (admin)

- List users with role. Change role, delete.
- Admin cannot delete or demote own account.
- Changing a user's role is blocked while they belong to any project ("Remove them from their projects first.").
- Catch SQLSTATE 23000 on delete → "Reassign or delete this user's tasks, projects, and project memberships first."
- Position titles are project-scoped and managed by each project's manager on `team.php`; the admin does not create, edit, assign, or delete them.

### 4.8 Profile

- Edit name.
- Upload avatar: JPG/PNG only, ≤ 2 MB, unique filename in `uploads/`, save filename in `users.avatar`. Clear message for wrong type / too large / upload error.

### 4.9 Optional (only after core is tested)

- Board view: To Do / In Progress / In Review / Done columns, "Move to..." dropdown via POST form that follows the same transition rules. No drag-and-drop.
- Overdue highlight: red when `due_date < today` and `status != done`.

### 4.10 Out of scope

Drag-and-drop, AJAX, real-time, email notifications, REST APIs, frameworks, JS libraries, multi-tenancy, file attachments in comments (files go only through submissions), shared or group tasks, flag feature, managers adding or removing project members, password reset, password change page.

---

## 5. Build Phases

Aligned to the professor's weekly milestones (`final_project_guide.md` §5). Auth is front-loaded so CRUD never needs hardcoded user ids.

| # | Phase | Build | Professor's week |
|---|---|---|---|
| 1 | Proposal | Title, problem, users/roles, features, table list | 2 |
| 2 | Scaffold | Folders, `config/database.php` (PDO), `includes/functions.php` and `includes/auth.php`, shared includes, `style.css`, `index.php`, placeholders, `.htaccess` files, empty log | 3 |
| 3 | Database | `taskflow.sql` with the 8-table schema and admin seed; create demo records through the website | 6–9 |
| 4 | Auth | register, login (lockout), logout, remember-username cookie, CSRF helpers, session settings | 10 (guide: 15) |
| 5 | Projects + team | full CRUD + search + confirm delete, manager and members (transaction), project-scoped positions on `team.php`, access function | 10–11 |
| 6 | Tasks list + view | JOIN, role-scoped filters, ownership and project access checks, Start action | 11 |
| 7 | Tasks CRUD | create (multi-assign), edit, delete + validation | 11–12 |
| 8 | Submit + review | submissions, file upload, secure download, approve / return | 12–13 |
| 9 | Comments | add + delete with role rules, spam control | 12 |
| 10 | Users | list, change role, delete + SQLSTATE 23000 catch | 15–16 |
| 11 | Profile | name + avatar upload | 17 |
| 12 | Dashboard | role-aware counts, awaiting review, overdue summary | 14 |
| 13 | Audit + docs | walk every file against `AGENTS.md`; README + 38-row test log; export manually entered demo records; manuscript | 13, 17 |
| 14 | Presentation | Demo: DB → register/login → CRUD → filters → roles → submit/review → validation → errors → code walkthrough | 18 |

Functions are added when first needed: `sanitize`, `e`, `logError` at scaffold; `validateUser`, `csrfField`, `verifyCsrf` in Phase 4; `getProjectAccess`, `requireProjectAccess` in Phase 5; `validateTask` in Phase 7; `saveSubmissionFiles` in Phase 8. Full list and signatures live in `AGENTS.md`.

Phases already built before the Manager/Positions/Submission update are reopened one at a time: redo Phase 3 first, then update each finished phase to match this scope before starting the next unbuilt one. Do not skip ahead.

Position update: reopen Phase 3 to make `positions` project-scoped; reopen Phase 5 to add the position create/rename/delete + assign UI on `team.php` (admin and members are read-only); remove `pages/admin/positions.php` (Phase 10) and the user-actions position field.

---

## 6. Definition of Done (professor's checklist)

- [ ] Variables, conditions, loops
- [ ] Arrays used meaningfully
- [ ] ≥ 5 custom functions with parameters
- [ ] GET + POST used correctly
- [ ] Server-side validation on all forms
- [ ] Sessions + cookies
- [ ] File handling (avatar upload, submission upload, error log)
- [ ] 3+ related tables with PKs/FKs
- [ ] Full CRUD on ≥ 2 tables
- [ ] JOIN query displaying related data
- [ ] Search or filter
- [ ] try/catch + friendly messages
- [ ] Error log file
- [ ] Registration, login, logout
- [ ] `password_hash` + `password_verify`
- [ ] Three roles with access control
- [ ] Prepared statements everywhere
- [ ] `htmlspecialchars` on output
- [ ] Organized folder structure
- [ ] Tested (test log)
- [ ] Database `.sql` exported
- [ ] README + manuscript

---

## 7. Test Cases (41)

Record in a table: `Test Case | Input | Expected | Actual | Pass/Fail`.

1. Login wrong password → error, no access.
2. Login empty fields → validation errors.
3. SQL injection `' OR '1'='1` in login → rejected, no error shown.
4. Register invalid email → validation error.
5. Register duplicate email → friendly message.
6. Register short password → validation error.
7. Create project empty title → error, values kept.
8. Create task invalid date → error.
9. Create task valid → appears in list with project + assignee.
10. XSS `<script>alert(1)</script>` in title → displayed as text.
11. Member opens admin page by URL → blocked.
12. Member opens other member's task by URL → not found.
13. Logged-out user opens dashboard → redirected to login.
14. Delete project → cancel → record remains.
15. Delete project → confirm → record, its tasks, comments, submissions, and files gone.
16. Search with no matches → "No results" message.
17. Upload non-image avatar → rejected with message.
18. Avatar upload larger than 2 MB → rejected with a clear message.
19. Admin deletes own account → blocked.
20. Member submits own task with a valid file → status becomes `in_review`.
21. Manager opens another manager's project, task, or file by URL → not found.
22. Manager creates a task for a non-member (edited POST) → rejected.
23. Manager posts to add a project member (admin action) → blocked.
24. Member posts `status=done` directly → rejected.
25. Upload a `.php` file renamed `.pdf` → rejected.
26. Submit a file over 5 MB, or more than 3 files → rejected with a clear message.
27. User outside the project requests a submission file by URL → not found.
28. Return a task without a reason → error, status unchanged.
29. Approve a task that is not `in_review`, or approve twice → rejected.
30. POST without a valid CSRF token → rejected.
31. Five wrong passwords in a row → account locked with a friendly message.
32. Multi-assign with one non-member ticked (edited POST) → no tasks created.
33. Second manager added to the same project → rejected.
34. Change the role of a user who belongs to a project → blocked.
35. Manager sets a position in another manager's project → not found.
36. Set a position that belongs to a different project, or for a user who is not a project member → rejected.
37. Delete a position still held by a project member → succeeds; those members lose the label (`position_id` set to NULL).
38. Add a position with a duplicate title within the same project → rejected; same title in a different project is allowed.
39. Member opens the team page of a project they are assigned to → sees members and positions read-only. Member POSTs a position change → blocked.
40. Member opens **My teams** from the sidebar → sees each project with its manager, their own position and teammates; the link opens that project's read-only team page.
41. Manager approves a task from the review queue → the task becomes `done` and leaves the queue; approving the same task again is rejected.