# Task Flow: Project Scope

App spec for `AGENTS.md`. Rules live there. Professor's rubric lives in `final_project_guide.md`. Everything below aligns to that guide.

## About Task Flow

**Task Flow** is a team task manager. An admin creates and manages projects, then assigns exactly one manager and the project's members. Those assigned people form the project's **Project Team**; reusable cross-project teams are out of scope. The manager owns day-to-day work in their projects, creates and assigns tasks to Project Team members, and reviews submissions. Members do assigned work and submit files for review. Three global account roles combine with project-specific membership. The database has nine related tables, including an audit log for Admin overrides.

**Target users:** small to medium teams (student organizations, project groups, small offices) where work is divided among several people and someone must review it.

---

## 1. Roles & Permissions

Task Flow uses three global account roles (`admin`, `manager`, `member`) combined with per-project membership. Each project's assigned members form its **Project Team** (`team.php`); reusable cross-project teams are out of scope. A position (Developer, UI/UX, etc.) is a project-scoped label that the manager gives a Project Team member; it never changes permissions. The manager manages positions on `team.php`; the admin and project members view them read-only.

| Action / Resource | Admin | Manager | Member |
| :--- | :---: | :---: | :---: |
| Register / login / logout | Yes | Yes | Yes |
| Edit own profile / upload avatar | Yes | Yes | Yes |
| Create users / change eligible users' global role / delete users | Yes; cannot change own role or a role while that user belongs to a project | No | No |
| Create / edit / delete projects | Yes | No | No |
| Assign a manager and Project Team members to a project | Yes | No | No |
| Manage Project Team positions (`team.php`) | No | Own projects | View only |
| Mark a project complete / reopen it | Override; recorded, only with at least one task and every task `done` | Complete own projects with at least one task; unfinished work requires explicit close-out confirmation; cannot reopen | No |
| Create / edit / delete and assign tasks | No | Own projects; assign only to Project Team members | No |
| View tasks | All projects (read only) | Own projects | Own assigned tasks in projects they belong to |
| Start task (`todo` → `in_progress`) | No | No | Own assigned tasks |
| Submit work (`in_progress` → `in_review`) | No | No | Own assigned tasks |
| Approve / return review (`in_review` → `done` / `in_progress`) | Override; recorded | Primary reviewer in own projects | No |
| Download task files (`download.php`) | All projects | Own projects | Own assigned tasks in projects they belong to |
| Post task comments | All projects | Own projects | Own assigned tasks in projects they belong to |
| Delete task comments | All projects | Own and member comments in own projects; never admin comments | Own comments only |

New registrations always get global role `member`. The admin account is seeded in SQL. Only admins can create, edit, or delete projects and assign each project's one manager and Project Team members. A user's global role cannot be changed while that user belongs to any project; admins cannot change their own role. Admins do not create, assign, start, or submit day-to-day tasks.

**Admin Override boundaries:** An Admin override defines who may act when the assigned Manager is unavailable; it never bypasses workflow preconditions. Admin review actions require the task to be `in_review`; Admin project completion requires an active project with at least one task and every task `done`; Admin reopening requires a completed project. Admins do not enter an override reason. The application records the Admin identity, action, affected project/task, and timestamp in `admin_override_logs` in the same transaction as the action. For a returned task, the member-facing return reason remains required and is saved separately as a task comment.

---

## 2. Database

Database: `taskflow`. `database/taskflow.sql` creates the tables and seeds a small, relational demo dataset for local review and presentation. The seed includes the admin, one manager, two members, projects, project positions and memberships, tasks in each workflow status, comments, and submitted work. Every seeded account uses the documented local demo password. Re-importing the file resets the database and restores this same dataset. Do not use the shared demo credentials outside a local development environment.

**users**: id (PK), name VARCHAR(100), email VARCHAR(150) UNIQUE, password_hash VARCHAR(255), role ENUM('admin','manager','member') default 'member', avatar VARCHAR(255) NULL, failed_logins TINYINT UNSIGNED default 0, locked_until DATETIME NULL, created_at TIMESTAMP.

**positions**: id (PK), project_id INT FK→projects.id ON DELETE CASCADE, title VARCHAR(100), level TINYINT UNSIGNED (1 = highest rank). UNIQUE (project_id, title). Created and managed by the project's manager; label only.

**projects**: id (PK), created_by INT FK→users.id ON DELETE RESTRICT, title VARCHAR(150), description TEXT, due_date DATE NULL, color VARCHAR(16) default 'blue' (selected from the fixed app palette), status ENUM('active','completed') default 'active', created_at TIMESTAMP.

**project_members**: project_id INT FK→projects.id ON DELETE CASCADE, user_id INT FK→users.id ON DELETE RESTRICT, project_role ENUM('manager','member') default 'member', position_id INT NULL FK→positions.id ON DELETE SET NULL, created_at TIMESTAMP. PRIMARY KEY (project_id, user_id). One manager per project is enforced by the app.

**tasks**: id (PK), project_id INT FK→projects.id ON DELETE CASCADE, assigned_to INT FK→users.id ON DELETE RESTRICT, created_by INT NULL FK→users.id ON DELETE SET NULL, title VARCHAR(150), description TEXT, priority ENUM('low','medium','high') default 'medium', status ENUM('todo','in_progress','in_review','done') default 'todo', due_date DATE, reviewed_by INT NULL FK→users.id ON DELETE SET NULL, reviewed_at DATETIME NULL, created_at TIMESTAMP.

**comments**: id (PK), task_id INT FK→tasks.id ON DELETE CASCADE, user_id INT FK→users.id ON DELETE CASCADE, body TEXT (text only), created_at TIMESTAMP.

**submissions**: id (PK), task_id INT FK→tasks.id ON DELETE CASCADE, user_id INT FK→users.id ON DELETE RESTRICT, note VARCHAR(500) NULL, status ENUM('draft','submitted') default 'submitted', submitted_at TIMESTAMP. Each submit adds a new row, so review history is kept; drawer uploads remain private drafts until the member submits the task.

**submission_files**: id (PK), submission_id INT FK→submissions.id ON DELETE CASCADE, stored_name VARCHAR(64) UNIQUE (random server-made name), original_name VARCHAR(255) (display only), mime_type VARCHAR(100), file_size INT UNSIGNED, created_at TIMESTAMP.

**admin_override_logs**: id (PK), admin_id INT NULL FK→users.id ON DELETE SET NULL, admin_name VARCHAR(100), admin_email VARCHAR(150), action ENUM('review_approve','review_return','project_complete','project_reopen'), target_type ENUM('task','project'), target_id INT UNSIGNED (record id snapshot; no FK, so history survives target deletion), project_id INT UNSIGNED (project id snapshot), created_at TIMESTAMP. Each row records the Admin identity, action, target, project, and time for one successful Admin override. Actor name/email and target/project IDs are snapshots so the audit remains interpretable if an account or project is later removed.

Relationships (all one-to-many except the junction):
- projects → positions
- positions → project_members
- users → projects (`created_by`)
- projects ↔ users through project_members (many-to-many)
- projects → tasks, users → tasks (`assigned_to`)
- tasks → comments, users → comments
- tasks → submissions → submission_files
- users → admin_override_logs (`admin_id`; nullable to preserve logs after account deletion)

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

Seed account passwords use real `password_hash()` values. Document the shared demo password in README, not in SQL comments or application output. Importing this SQL file drops and recreates all tables, then inserts the demo dataset, so only import it when intentionally resetting the database; re-importing deletes existing website data and leaves uploaded files orphaned in `uploads/`.

---

## 3. Folder Structure

```text
taskflow/
├── index.php
├── config/database.php          (PDO connection, central)
├── includes/{header.php, layout_end.php, functions.php, auth.php, task_view_dialog.php}
├── pages/
│   ├── login.php, register.php, logout.php, dashboard.php, profile.php, teams.php
│   ├── projects/{index,create,edit,delete,view,team}.php
│   ├── tasks/{index,create,edit,delete,view,submit,review,download,comment_delete,attachment_delete}.php
│   └── admin/users.php
├── assets/css/style.css
├── assets/js/{action-dialog.js,user-role-dropdown.js}
├── uploads/  (+ .htaccess)      (avatars)
├── uploads/submissions/  (+ .htaccess: deny all direct access)
├── logs/error.log
├── database/taskflow.sql
├── README.md
└── test-log.md
```

README contents: project name, team members, XAMPP setup + SQL import steps, login credentials for each seeded demo role, feature list, and a warning that importing the SQL file resets the database and restores the sample dataset.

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
- Other pages use a shared workspace shell inspired by Gr8r's layout and navigation patterns while keeping Task Flow's own brand and project scope: a cool light-blue left navigation, slim breadcrumb/action bar, white content canvas, compact bordered panels and rows, and blue primary actions (`#2563EB`). Do not copy Gr8r's name, text, data, or branding.
- On small screens, the sidebar moves above the main content and navigation wraps cleanly. Sidebar links depend on role: admin and managers see **Tasks**, while members see **My tasks**; everyone sees Dashboard, and profile editing opens from the avatar. **Assigned Project** opens the manager's project list or the member's team list; **Projects** is for admin; the **Account** section and **Users** link are admin-only; **Review** is for admin and manager. Review shows how many tasks are waiting for review. The sidebar may show up to six role-scoped project shortcuts, and every shortcut opens that project's workspace on the Tasks tab.
- Workspace pages put the page title and one-line context before actions and notices, then show information in compact tables, task rows, metric strips, or bordered panels. Use status colors consistently and keep forms, role permissions, CRUD operations, and the existing project data unchanged by visual redesign.
- Task and admin user list actions open in a modal from a three-dot button. The admin **Create user** form opens in a floating modal from the Users page header, using the same modal presentation as **New task**. The Users screen uses the task list's full-width layout, toolbar-to-list spacing, row typography, avatar sizing, action trigger, and grid styling, while retaining the Name, Email, Created, Role, and Actions columns. Keep the Name cell flush with its column and leave extra room between Email and Created. The Created date matches the Email text color and weight. Place role-filter tabs close beside the search bar and match the dashboard task-summary tabs' text size, color, and weight. Keep role controls borderless with their dropdown arrows visible. The **Save changes** button includes a save icon. Eligible role controls use the project status filter's dropdown menu style, with the options floating above the table instead of clipping to the row; locked role controls show their restriction in a notification banner when activated, not inline beside the control. The admin-only project-card action menu contains **Edit** and **Delete**; managers and members do not get that menu. Give action modals clear spacing, a close button, Escape-key support, and backdrop dismissal. Keep existing role and self-account restrictions.
- Project and user delete confirmation modals use solid red action buttons with white text.
- Pages do not display a footer. The shared layout closes through `includes/layout_end.php`.

### 4.1 Auth

- Register: name, email, password, confirm. Unique email check, `password_hash()`. Role is always `member`.
- Login: `password_verify()`. On success: `session_regenerate_id(true)`, store `user_id`, `name`, `role`, reset `failed_logins`.
- Wrong email or password always shows the same message ("Invalid email or password"). After 5 failed attempts the account is locked for 5 minutes (`failed_logins`, `locked_until`) with a friendly message.
- Remember-username checkbox → cookie pre-fills email.
- Logout: clear session + cookie, destroy, redirect to login.

### 4.2 Dashboard

- Dashboard content is centered and capped at a compact width across all roles; the top navigation remains full width.
- Admins have a **New project** action in the dashboard header; it opens the existing project-creation dialog. Managers have a **New task** action there; it opens the existing task-creation dialog. The dashboard header does not include **All tasks** or **My teams** actions.
- Dashboard stats are role-specific, use compact icons, status-appropriate color, and a short subtext. Their titles use 13.5px text at weight 550 across all roles:
  Admin sees Active projects, Open tasks, Awaiting review, Completed projects, and Overdue tasks.
  Managers see Managed projects, To do, In progress, Awaiting review, and Overdue tasks.
  Members see To do, In progress, In review, Done, and Overdue tasks. Task counts are scoped to
  all projects for Admin, managed projects for managers, and assigned tasks for members.
- Managers and members also see a compact task-summary card with Upcoming, Overdue, and Completed tabs; tab labels use a 550 font weight, and the active tab uses the same subtle shadow as the selected Users role tab.
  Managers see tasks assigned to members in projects they manage, titled **Assigned to members**;
  members see only their own assigned tasks, titled **My tasks**. Show up to five rows per tab with a
  status mark, task ID, task title, project, priority, and due date; do not show completion checkboxes. Keep both
  card titles visually matched to **Upcoming deadlines**. Place the card beside **Upcoming deadlines** in
  the same two-column layout used by **Project progress**; stack the panels on narrower screens.
- Below the cards, every role sees one compact **Upcoming deadlines** panel grouped into **Today**, **Tomorrow**, and **This week**, with counts and up to four visible rows per group; any remaining rows show a **+N more** link. Match the reference panel's compact bordered layout, colored project dots, priority marks, and small round avatars.
- Admin deadline rows show active projects due through the end of the current week and open that project's Tasks tab; Admin task views remain read-only except for explicit audited review overrides. Manager rows show all unfinished tasks due through the end of the current week in projects they manage; member rows show only unfinished tasks assigned to them due through the end of the current week and open the task detail drawer. Scope every deadline query to the signed-in role.
- Admin also sees a **Project progress** table to the left of Upcoming deadlines, with the five most recently created projects, existing project status, task completion percentage, due date, and a compact Project Team avatar stack. Use task-list typography for the table headers and non-status row data; keep status badges unchanged. Rows open the project Tasks tab; **All projects** opens project management. On narrower screens, stack Project progress above Upcoming deadlines.
- Overdue = `due_date < CURDATE() AND status != 'done'`.
- The app uses the light theme only; there is no theme toggle.

### 4.3 Projects and project team

- Admin: full project CRUD and all-project read-only task visibility. Manager: project cards limited to projects they manage, labelled **My teams** because that is all they can see. Admin, manager, and member project cards show each project's color-coded folder icon and title with one status beside it: **Not started** when no tasks exist, **In progress** once at least one task exists, or **Completed** when the project is manually completed. The three statuses share a white, bordered pill with a muted gray, blue, or green dot; the Details status uses the same design. Admin/manager project lists and the member **My teams** list include a GET status dropdown for these three displayed statuses; choosing an option filters immediately. On the admin/manager list, place project search before the status dropdown with a small gap and do not show a separate Apply button. The dropdown trigger uses a filled downward triangle; the menu marks the selected option with a check, while background tint appears only on hover and selection does not change font weight. On Admin project cards, the action menu sits at the right of the same title row, after the project name and status. Project descriptions on cards wrap to two lines before truncating with an ellipsis. Member count, task count, and optional due date appear in that order at the bottom right of the cards, with larger member/task icons and a calendar icon matching task-list due dates; the member account sees counts for project members and tasks too. Upcoming project dates use the task-list row's text weight. An active project's past due date and calendar icon are red with the lighter weight used for task-list overdue dates; completed projects' dates remain neutral. Project cards do not show task-status counts or task-level overdue indicators. The project workspace uses the full available content width, matching the task list, while the About and Details panels remain centered at their original combined width regardless of description length. Their widths stay fixed within that layout, but each panel's height follows its own content. A card opens the project workspace with **About**, **Tasks**, and **Team** tabs. About uses side-by-side About and Details panels; About shows the description, while Details shows status, optional due date, manager, team size, and created date. Tasks shows a board grouped by the allowed statuses (`todo`, `in_progress`, `in_review`, `done`) with a status-colored dot beside each column heading; done task titles are struck through. Each task card shows the assignee, priority, and due date and opens the task detail page. Admins and managers can view all tasks in a project; only managers get task CRUD actions. Members see the same board structure with only their assigned tasks. Team opens the existing project team page, where members and positions are visible according to the existing role permissions. Members do not see the projects list; the **Assigned Project** sidebar link opens their **My teams** page (`teams.php`), listing the projects they belong to, optional due date, and teammates; position labels remain visible on the Team page. Their project cards open the same workspace with their assigned tasks only. A task's project link opens that workspace too.
- On admin, manager, and member project cards, show a task-completion progress bar directly below the description, calculated as `done` tasks divided by all project tasks and rounded to the nearest whole percent. Display the percent beside the bar; when there are no tasks, show **No tasks yet** instead of a percentage. Keep this value independent of the project's manually controlled status: adding unfinished tasks lowers the percentage, and new tasks reopen a completed project's stored status.
- Reserve two lines for project-card descriptions, including when a description is shorter or empty, so progress bars align vertically across cards.
- Project-card titles stay on one line and truncate with an ellipsis when they exceed the available width.
- The admin/manager Projects list and member My Teams list use the same full-width content area and horizontal padding as the task list.
- Admin **New project** action on the Projects list opens the existing project form in a modal using the shared task-creation dialog pattern. Validation errors retain entered values in the modal; successful creation closes it and returns to the Projects list. The direct create route remains available as a full page.
- Admin project-card **Edit** opens the selected project's edit form in the same modal pattern. Validation errors retain entered values; successful edits close the modal and refresh the Projects list. The direct edit route remains available as a full page.
- The project-card **Edit**/**Delete** actions reuse the shared Admin override action-modal style while preserving the project name, close action, and delete confirmation; place both actions in the bottom-right footer, with Delete solid red and white text.
- Project colors use the fixed `projectColorOptions()` palette and are selected during creation and editing. The saved color drives the project's task-completion bar, solid-color sidebar folder tile with a white icon, task-list project dot, and the solid-color folder tile beside the project name in task details; invalid submitted colors are rejected.
- Create/edit: title required (max 150), description max 1000, optional due date (valid `Y-m-d` date), exactly one manager (user with role `manager`), and members (checkboxes, users with role `member`). Saved in one transaction.
- A user may appear once per project. Adding a second manager is rejected.
- Team page (`team.php`): shows the roster and position titles in separate cards. Each roster row shows the person's project role and position; the project's manager can assign a position there. Position titles show their level and assignment count; the manager expands a title to rename or delete it and can add a title from the same card. The admin views the team and positions read-only. Members assigned to the project can also view this page in read-only mode to see who their manager and teammates are. The manager cannot add or remove members.
- Removing a member who still has tasks in the project is blocked ("Reassign or delete their tasks first."). Positions do not block member removal.
- Deleting a position that members currently hold succeeds; those members simply lose the label (`position_id` becomes NULL).
- Delete with confirm (warn: tasks, comments, submissions, and uploaded files are also deleted). Uploaded files are removed from disk after the database delete succeeds.
- Projects are stored as `active` or `completed`. In project cards and project details, an active project with no tasks displays **Not started**; after at least one task exists it displays **In progress**. A manager may manually mark their project `completed` when at least one task exists. If tasks are unfinished, the manager must explicitly confirm that the work is being closed out or is no longer in scope; task statuses remain unchanged. Completed projects display **Completed**. The Admin may complete a project as an override only when it has at least one task and every task is `done`. Only the Admin may reopen a `completed` project. Every Admin completion or reopening writes a corresponding `admin_override_logs` row in the same transaction as the state change. New tasks on a completed project reopen its stored state as `active`, so its display returns to **In progress**.

### 4.4 Tasks

- Admin: all projects, read-only; no task create, edit, delete, start, submit, or ordinary review action. Manager: only projects they manage; list with filters by status/priority/assignee/project/exact due date/keyword (GET), create, edit, delete with confirm.
- Member: list own only, same filters except assignee.
- Fields: project, assigned member, title (max 150), description (max 1000), priority, status, due_date.
- Assignee must be a member of the task's project (`project_role = 'member'`), checked on the server, not only in the dropdown.
- The member checkboxes show each member's position. The full-page create route filters them by position (GET); the modal uses its position picker. Positions shown belong to the task's project.
- Create: the manager ticks one or more Project Team members; one independent task is created per ticked member (one status each). At least one must be ticked; if any ticked user is not a project member, nothing is created.
- Create page: every manager **New task** action opens the task creation modal with task details visible immediately, including actions on project pages and the project-filtered task list. On the task list, place **New task** at the right of the page-title row rather than in the sidebar. When opened from a project context, that project is selected in the modal. The create route remains usable as a full page. In the full-page route, project and position filters refine the assignee list using a **Filter** button. The form covers title, description, assignees, priority, and due date; every task starts as `todo` so the member starts and submits work through the defined workflow. Do not add unsupported creation fields such as start date, labels, repeat, subtasks, or attachments.
- The new-task modal places task name and description before its wrapped property row. Project, member position, priority, and due date use searchable pressable pickers; selecting a project or position filters the eligible assignees, and selecting members updates the assignee control. Do not show a status pill or dropdown arrows; tasks are still created as `todo` server-side. Keep a clear cancel/create footer and do not add unsupported fields from visual references.
- Edit: single assignee, still limited to Project Team members. Managers cannot change `status` in the edit form (use workflow actions). Admin has no task edit access.
- Past due dates allowed (needed for overdue).
- Default sort: `due_date ASC, created_at DESC`.
- Empty result → "No tasks found."
- When the list is filtered to one project, a manager can open the full task creation modal from that project context; the project is preselected in the form. Admins do not receive task creation actions.
- A project filter also shows that project's context (manager and team size) with a link to its team page.
- The list shows who created each task (`created_by`), its comment and file counts, and highlights an overdue due date. When the list is filtered to one project, the Project column is dropped because it repeats one value.
- The task list groups existing tasks into overdue, due today, upcoming, and completed sections using their current status and due date. Present the list as a continuous, full-width table-like surface with one shared column heading, compact rows, and thin full-width separators; keep each date group as a lightweight collapsible heading. Keep role-scoped fields and task actions in their existing columns; members do not see a row action button and use the task-detail drawer for role-appropriate actions. Status options in the **Filter by** popover use the same status marks and labels as task-list rows; **In review** wraps to the row with **Done**. Priority options use the same priority marks and labels as task-list rows. A full-width divider separates Status/Priority from the Project, optional Assignee, and exact Due date filters. The **Apply filters** action shares a row with those filters, aligns to the right, and matches their height. Selecting a task title opens its details in the right-side drawer, the primary task-detail view. The drawer shows the selected task's properties, description, attachments, comments, and role-appropriate actions. Members may upload and remove their own draft attachments without changing task status. While a task is `in_review`, the assigned member may remove files from their own latest submission to correct a mistaken upload; the task stays in review, including when its last file is removed. Members see only their assigned tasks in the context list.
- Project and Assignee controls in **Filter by** use searchable pickers matching the New task project and member pickers. Project supports **All projects**; Assignee remains single-select.
- Review queue: with the `in_review` filter, manager sees tasks in their projects with an **Approve** action. Admin can inspect all projects read-only and may use an explicit Admin override action; returning work with a member-facing reason still happens on the task page. An Admin override never bypasses the `in_review` precondition.

### 4.5 Submit and review workflow (on `view.php`)

| From | To | Who | How |
|---|---|---|---|
| todo | in_progress | Assigned member | "Start" button |
| todo / in_progress | in_review | Assigned member | Submit for review (files required) |
| in_review | in_progress | Assigned member | Unsubmit their latest submission for corrections |
| in_review | done | Manager of the project; recorded Admin override | Approve (on the task page; manager may also approve inline in the review queue) |
| in_review | in_progress | Manager of the project; recorded Admin override | Return, with required member-facing reason |

- Any other transition is rejected on the server, including a member posting `done`. While a task is `in_review`, the assigned member may choose **Unsubmit**; this moves the task back to `in_progress` and converts their latest submission into an editable draft without deleting its files. A member cannot submit again while a task is `done`.
- Each transition is one guarded UPDATE (`WHERE id = ? AND status = ?`) and checks `rowCount()`, so a double click or two reviewers cannot apply it twice.
- Draft attachment upload: assigned members may upload 1 to 3 files while a task is `todo` or `in_progress`; uploading or removing draft files does not change task status. Members can remove only their own draft files, and may remove files from their own latest submission while the task is `in_review`; this correction does not change task status or delete the submission history row. Allowed types: PDF, PNG, JPG, DOCX, XLSX, PPTX, TXT. Max 5 MB per file. Check extension and real MIME type (`finfo`) and upload error codes, including a request larger than `post_max_size`. Save with a random name in `uploads/submissions/`; the original name is stored for display only.
- Submit work: the drawer CTA stays muted and disabled until the member has at least one draft attachment; clicking it directly submits the existing draft attachments without opening a separate form or adding a note. Require 1 to 3 files. Submit and the guarded transition to `in_review` in one transaction; each later submit adds a history row.
- Approve or return records `reviewed_by` and `reviewed_at`. A return reason (required, max 500) is saved as a comment by the reviewer, so history stays visible. Admin override actions write an `admin_override_logs` row in the same transaction as the guarded status update. Approval/return is allowed only while the task is `in_review`.
- Download goes through `download.php?id=<file id>`. It checks access (admin, manager of the task's project, or the assigned member), reads the stored name from the database only, and sends the file as an attachment with `X-Content-Type-Options: nosniff`. Files are never linked directly.
- If a draft attachment cannot be saved, the upload transaction is rolled back and any already-saved files are removed.

### 4.6 Comments (on `view.php`)

- Text only, trimmed, 1 to 1000 characters. List with JOIN users for commenter name.
- Add (POST): admin, the project's manager, or the assigned member.
- Delete: any admin may delete any comment, including comments written by another admin. A manager may delete their own comments and member comments in projects they manage, but may not delete admin comments. A member may delete only their own comments.
- Spam control: at most one comment per 5 seconds per user, and an identical consecutive comment is rejected.

### 4.7 User Management (admin)

- List users with role. Create accounts with a selected global role, change eligible users' roles, and delete users. New accounts require a valid name/email and a confirmed password of at least eight characters; store passwords only with `password_hash()`.
- Admin cannot delete or change the role of their own account.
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
| 3 | Database | `taskflow.sql` with the 9-table schema, Admin override audit log, admin seed, and relational demo dataset | 6–9 |
| 4 | Auth | register, login (lockout), logout, remember-username cookie, CSRF helpers, session settings | 10 (guide: 15) |
| 5 | Projects + team | full CRUD + search + confirm delete, manager and members (transaction), project-scoped positions on `team.php`, access function | 10–11 |
| 6 | Tasks list + view | JOIN, role-scoped filters, ownership and project access checks, Start action | 11 |
| 7 | Tasks CRUD | create (multi-assign), edit, delete + validation | 11–12 |
| 8 | Submit + review | submissions, file upload, secure download, approve / return | 12–13 |
| 9 | Comments | add + delete with role rules, spam control | 12 |
| 10 | Users | list, change role, delete + SQLSTATE 23000 catch | 15–16 |
| 11 | Profile | name + avatar upload | 17 |
| 12 | Dashboard | role-aware counts, awaiting review, overdue summary | 14 |
| 13 | Audit + docs | walk every file against `AGENTS.md`; README + 62-case test log; verify the seeded demo dataset; manuscript | 13, 17 |
| 14 | Presentation | Demo: DB → register/login → CRUD → filters → roles → submit/review → validation → errors → code walkthrough | 18 |

Functions are added when first needed: `sanitize`, `e`, `logError` at scaffold; `validateUser`, `csrfField`, `verifyCsrf` in Phase 4; `getProjectAccess`, `requireProjectAccess` in Phase 5; `validateTask` in Phase 7; `saveSubmissionFiles` in Phase 8. Full list and signatures live in `AGENTS.md`.

Phases already built before the Manager/Positions/Submission update are reopened one at a time: redo Phase 3 first, then update each finished phase to match this scope before starting the next unbuilt one. Do not skip ahead.

Position update: reopen Phase 3 to make `positions` project-scoped; reopen Phase 5 to add the position create/rename/delete + assign UI on `team.php` (admin and members are read-only); remove `pages/admin/positions.php` (Phase 10) and the user-actions position field.

Finalized Roles & Permissions update: reopen Phase 3 for `admin_override_logs` with Admin identity, action, target, project, and timestamp (no override reason); reopen Phases 5–10 and Phase 13 to align project completion/reopening, Admin read-only task access and audited review overrides, Project Team task assignment, comment deletion limits, user-role locks, UI affordances, and the audit/test documentation. Apply the schema first, then update and verify the affected vertical slices before completing the audit phase.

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

## 7. Test Cases (62)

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
20. Member uploads a valid draft file and clicks **Submit work** → the CTA enables and the task becomes `in_review`; submitting with no draft files is disabled and rejected server-side.
21. Manager opens another manager's project, task, or file by URL → not found.
22. Manager creates a task for a non-member (edited POST) → rejected.
23. Manager posts to add a project member (admin action) → blocked.
24. Member posts `status=done` directly → rejected.
25. Upload a `.php` file renamed `.pdf` → rejected.
26. Upload a draft file over 5 MB, or more than 3 files → rejected with a clear message.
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
40. Member opens **Assigned Project** from the sidebar → sees each project with teammates, optional due date, and the correct **Not started**, **In progress**, or **Completed** status; the link opens that project's read-only team page.
41. Manager approves a task from the review queue → the task becomes `done` and leaves the queue; approving the same task again is rejected.
42. Manager tries to complete a project with unfinished tasks → declining confirmation leaves it active; confirming completes the project while task statuses remain unchanged.
43. Manager completes a project with no tasks → rejected; project stays active.
44. Manager completes a project with all tasks done → project displays **Completed** to admin and manager; Admin reopens it and the action is recorded in the override log.
45. Add unfinished work to a completed project → the project returns to stored status `active` and displays **In progress**.
46. Manager attempts to delete an admin's comment in a managed project → rejected; comment remains.
47. Manager deletes their own comment or a member's comment in a managed project → succeeds.
48. Member attempts to delete another user's comment → rejected; comment remains.
49. Admin deletes any comment, including another admin's → succeeds.
50. Admin attempts task create, edit, delete, start, or submit by direct POST → rejected; task remains unchanged.
51. Admin views tasks across projects → allowed read-only; task mutations remain unavailable.
52. Manager assigns a task to someone outside the project's Project Team (edited POST) → rejected; no task is created or changed.
53. Admin approves or returns a task that is not `in_review` → rejected; no audit row is written.
54. Admin approves or returns an `in_review` task → guarded status update and exactly one audit row with Admin, action, project/task, and timestamp commit together; returning still requires the member-facing return reason.
55. Admin completes a project with no tasks or any task not `done` → rejected; project remains active and no audit row is written.
56. Admin completes an eligible project or reopens a completed project → state changes and exactly one corresponding audit row commit together; an invalid source status is rejected.
57. Admin attempts to change their own role or change a user's role while the user belongs to any project → rejected; role remains unchanged.
58. Manager submits an edited task-creation POST with `status=done` or `status=in_review` → task is still created as `todo`; workflow cannot be skipped.
59. Admin creates a user with a valid role and password → account is created with a password hash and no project membership.
60. Invalid project due date (for example `2026-02-30`) → rejected with a field error; entered value is retained.
61. Create or edit a project with a blank due date, then with a valid date → blank is accepted; valid date is saved and shown on project cards and details; upcoming project-card dates use task-list row weight, active projects past their due date use the red color and lighter weight of task-list overdue dates, and completed-project dates remain neutral.
62. Manager posts project completion with unfinished tasks but without the confirmation field → rejected; project stays active.
63. Project card status → project with no tasks displays **Not started**; project with at least one task displays **In progress**; a manually completed project displays **Completed**. Project cards show no task-status breakdowns or task-level overdue indicators.
64. Admin, manager, or member chooses **Not started**, **In progress**, or **Completed** from the project-list dropdown → the list filters immediately to that displayed status; role scoping and any project-title search remain applied.
65. Project-card progress → projects with no tasks show **No tasks yet**; 3 of 8 done tasks display 38%; all tasks done display 100%; adding one unfinished task to 10 done tasks changes progress to 91%; completing that task restores 100%. The same task-based progress is shown to admins, managers, and project members, regardless of the project's stored status.
66. Project cards with one-line, two-line, or empty descriptions → progress bars remain aligned at the same vertical position.
67. Admin/manager project list and member My Teams page → content area spans the same width as the task list at desktop and responsive sizes.
68. A long project title on a card → remains one line and ends with an ellipsis without moving the progress bar.
69. Admin opens **New project** from the Projects list → form opens in a modal; validation errors keep form values, successful creation closes the modal and returns to the Projects list with confirmation.
70. Create or edit a project with an allowed color → it persists and appears on its progress bar, sidebar dot, and task-list project dot; a color outside the fixed palette is rejected.
71. Admin opens **Edit** from a project card → the selected project loads in the New project modal style; validation errors retain values, successful save closes the modal and refreshes the list, and the direct edit route remains usable.
72. Open task details → the Project row shows the project's saved-color folder tile immediately before its name.
73. Manager opens **New task** → task name and description appear before the compact property row; the project, position, priority, and due-date pickers open and select values, project/position selections filter eligible assignees, multiple members can be selected, and the assignee control reflects the selection. The row has no status pill or dropdown arrows; created tasks still start as **To do**, and cancel/create actions remain available.
