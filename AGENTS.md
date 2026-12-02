# AGENTS.md

Coding standards for this project. Load every turn. **What to build is in
`project_scope.md`.** Rubric is in `final_project_guide.md`. If this file and
the scope conflict, the scope wins.

## Files in this repo
- `AGENTS.md` — this file. Rules. Load every turn.
- `project_scope.md` — app spec, phases, tests. Load when building.
- `final_project_guide.md` — professor's rubric. Load for audit / presentation.

## Context
**Task Flow** — team task manager for WS101 (BSIT, HCDC). Plain PHP + MySQL
(PDO) + basic HTML/CSS on XAMPP. Three global roles combine with project
membership: admin manages users and projects, managers run and review work in
their own projects, and members do assigned work and submit files. Each
project's assigned users form its Project Team. Nine related tables include an
Admin override audit log.

---

## PHP standards
- Procedural only. No OOP, classes, namespaces, traits, interfaces, `match`,
  arrow functions, strict types.
- No frameworks, no Composer for app logic, no JS/CSS libraries. Minimal plain
  JavaScript is allowed for row action dialogs and delete confirmation.
- Code must be simple enough for a student to explain line by line.
- 4-space indent. One blank line between functions and top-level blocks.
- Comment: validation rules, access checks, prepared statements, non-obvious
  logic. Don't comment the obvious.
- No duplicated logic. Shared code → `includes/functions.php` or an include.
- Use `BASE_PATH` for `require_once`, `BASE_URL` for links/redirects/CSS.
  Never relative paths.

## Code quality
- Page order: requires + auth checks, POST handling, data fetching, HTML. No
  queries or logic in the HTML part.
- After a successful POST, redirect.
- Check errors and access first, then exit or redirect. Keep nesting shallow.
- One job per function. Allowed roles, statuses, priorities, file types, and
  project colors live in one array each, reused everywhere.
- Names say what they are. No dead or commented-out code.

## Naming
- DB columns + PHP variables: `snake_case`.
- Functions: `camelCase`.
- Files + folders: lowercase.
- Constants: `UPPER_SNAKE_CASE`.

## Database standards
- PDO only. One connection file: `config/database.php`.
- Options: `ERRMODE_EXCEPTION`, `ATTR_EMULATE_PREPARES => false`,
  charset `utf8mb4`.
- Prepared statements on every query with user input. No concatenation.
- Cast IDs to `int` and check existence where relevant.
- Multi-step writes use a transaction (`beginTransaction`, `commit`,
  `rollBack` in the catch).
- Status changes are guarded UPDATEs (`WHERE id = ? AND status = ?`) and check
  `rowCount()`.
- Access scoping happens in the SQL query itself (JOIN or subquery on
  `project_members`), not only in the page.

## Security standards
- `e()` (i.e. `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`) on every output of
  user data, including original file names. Escape on output only, never on
  input.
- `password_hash()` / `password_verify()` only. Never store or display plain
  passwords.
- `session_regenerate_id(true)` on login. Clear session + cookie + destroy on
  logout. Session cookie: HttpOnly, SameSite=Lax. Idle timeout 30 minutes.
- `requireLogin()` on every page except login and register. It re-reads the
  user's role from the database on every request.
- `requireRole()` on every role-restricted page (`'admin'` for admin pages).
- `requireProjectAccess()` on every project, task, comment, and file page.
  Members additionally need `assigned_to === $_SESSION['user_id']` for tasks,
  but can view the team page of projects they belong to read-only.
- A record the user may not see returns the same "not found" message as a
  missing record. Never reveal that it exists.
- Never trust client input for role, status, user id, or project membership.
  Allowed status transitions are checked on the server.
- CSRF: every POST form has `csrfField()`; every handler calls `verifyCsrf()`
  first. Never change data on GET.
- Deletes use **POST**, not GET.
- Login: same message for wrong email or wrong password. Lock the account for
  5 minutes after 5 failed attempts (`failed_logins`, `locked_until`).
- Comments: max 1 per 5 seconds per user; reject an identical consecutive
  comment.
- Avatar uploads: check extension + MIME (`finfo` + `getimagesize`) + size,
  generate unique filename, save to `uploads/` (with `.htaccess`:
  `php_flag engine off`).
- Submission draft uploads: allow only the types listed in the scope; check
  extension and real MIME (`finfo`), upload error codes, 5 MB per file, max 3
  files per draft; random server-made name; save to `uploads/submissions/`
  (`.htaccess` denies direct access). Never use a client-sent name or path.
  Draft uploads do not change task status; only the assigned member may remove
  their own draft files before submission. During `in_review`, that member may
  remove files from their own latest submission to correct a mistaken upload;
  this does not change task status or erase the submission history row.
  The assigned member may unsubmit their latest submission while the task is
  `in_review`, returning it to `in_progress` and converting that submission to
  an editable draft.
- Serve submission files only through `pages/tasks/download.php` after an
  access check. Look the file up by id; send as attachment with
  `X-Content-Type-Options: nosniff`.
- Remove files from disk when their rows are deleted (project, task, or
  attachment delete); remove saved files if an upload or submit rolls back.
- Credentials only in `config/database.php`. Never echo them.

## Error handling
- Every DB call inside `try/catch (PDOException $e)`.
- On catch: `logError($e->getMessage())` + show a friendly message
  (*"Something went wrong. Please try again."*).
- Never display raw errors, SQL, or stack traces. `display_errors` off.
- Handle edge cases: record not found, duplicate email, empty results, failed
  upload, oversized request, double submit, FK `SQLSTATE 23000` on user delete,
  removing a project member who still has tasks, a second manager on a project.
- Messages: role-restricted page → "You don't have access to that page."
  Hidden record → same text as a missing record. Never say which part of a
  login was wrong.

## Validation (server-side, every form)
- Required fields non-empty after trimming.
- Lengths match column sizes and the limits in the scope.
- Email: `filter_var(..., FILTER_VALIDATE_EMAIL)`.
- Password: min 8 chars.
- Dates: `DateTime::createFromFormat('Y-m-d', ...)` and re-format must match
  input (rejects `2026-02-30`).
- Enums: check against explicit allowed array.
- Assignee: must be a member of the task's project.
- Position assignment: the chosen `position_id` must belong to the same
  project as the member's `project_members` row. Cross-project position ids
  are rejected. The target user must already be a member of that project.
- Project team: exactly one manager (role `manager`); members have role
  `member`; no duplicates.
- On error: show messages near the field + keep entered values (sticky).

## UI standards
- Design direction: Task Flow is a calm, compact work-management workspace
  inspired by Gr8r's information architecture and interaction patterns. Use a
  persistent warm-gray left navigation, a slim breadcrumb/action bar, direct
  project shortcuts, a white content area, thin separators, compact bordered
  panels, and blue primary actions (`#2563EB`). Preserve Task Flow's own name,
  copy, database content, routes, and role-based navigation; do not reproduce
  Gr8r branding or content.
- Keep pages scannable: put the page title and one-line context first, then
  relevant actions, notices, and data. Favor compact tables, clear task rows,
  restrained metrics, and status tints over large decorative dashboard cards.
- The sidebar groups links by Workspace and Projects, with Account shown for
  admins only. Profile editing opens from the clickable avatar. Project
  shortcuts are limited to records the signed-in role may access and open each
  project's Tasks tab. On small screens the sidebar moves above the content
  and navigation wraps cleanly.
- Typeface: **Geist only**, self-hosted at `assets/fonts/geist-latin.woff2`
  (one variable file, weights 100–900). No font CDN and no second family.
- Use shared classes in `assets/css/style.css`, including `container`, `row`, `stack`,
  `layout`, `sidebar`, `content`, `brand`, `brand-mark`, `nav`, `nav-label`,
  `nav-item`, `nav-icon`, `nav-badge`, `nav-project-item`, `nav-project-icon`,
  `sidebar-user`, `sidebar-user-meta`, `sidebar-user-name`, `sidebar-user-role`, `sidebar-logout`, `sidebar-avatar-trigger`, `avatar`,
  `avatar-lg`, `topbar`, `topbar-profile`, `breadcrumb`, `role-chip`, `role-chip-*`,
  `page-head`, `page-actions`, `auth-brand`, `auth-form-content`, `auth-app-preview`, `auth-app-preview-person`, `auth-illustration-frame`, `auth-illustration`, `profile-edit-modal-page`, `profile-edit-popover`, `profile-edit-popover-head`, `profile-edit-popover-avatar`, `profile-edit-account`, `profile-edit-account-copy`, `profile-edit-popover-close`, `profile-edit-form-shell`, `profile-edit-form`, `profile-avatar-dropzone`, `profile-edit-form-actions`,
  `toolbar`, `tiles`, `tile`, `tile-*`, `tile-subtext`,
  `panel`, `panel-head`, `panel-body`, `review-line`, `stat-row`, `stat`,
  `detail-grid`, `detail-col`, `detail-list`, `muted-text`, `card-grid`,
  `project-card-open`, `project-card-title-row`, `project-card-status`, `project-card-progress`, `project-card-progress-label`, `project-card-icon`, `project-color-*`, `project-title-icon`, `project-list-page`, `project-status-dropdown`, `project-status-trigger`, `project-status-menu`, `project-status-option`, `project-page`, `project-tabs`, `project-tab`, `project-about-layout`,
  `project-about-panel`, `project-details-panel`, `project-progress-panel`,
  `project-progress-count`, `project-progress-summary`, `project-progress-percent`,
  `project-progress-due`, `project-progress-overdue`, `project-progress-bar`,
  `project-progress-legend`, `project-progress-item`, `project-description`, `project-facts`,
  `project-facts-lead`, `project-facts-members`, `project-task-board`,
  `project-task-column`, `project-task-column-head`, `project-task-count`,
  `project-task-list`, `project-task-card`, `project-task-title`,
  `project-task-description`,
  `project-task-meta`, `project-task-assignee`, `project-task-empty`,
  `project-team-position-form`, `project-position-actions`, `project-position-editor`,
  `task-project-header`, `task-list-view`, `task-list-main`, `task-list-page`,
  `task-list-table`, `task-list-columns`, `task-list-actions-heading`,
  `task-list-row`, `task-list-rows`, `task-list-cell`, `task-search-control`,
  `task-search-icon`, `task-toolbar-icon`, `task-status-filter-options`,
  `task-status-filter-option`, `task-status-filter-dot`, `task-filter-picker`,
  `task-filter-project-picker`, `task-filter-assignee-picker`,
  `task-filter-assignee-options`, `task-filter-assignee-option`,
  `task-filter-assignee-indicator`, `task-group-label`,
  `task-group-icon`, `task-group-icon-overdue`, `task-group-icon-today`,
  `task-group-icon-completed`,
  `task-title-cell`, `task-row-id`,
  `task-row-meta`, `task-project-cell`, `task-project-dot`, `task-person-cell`,
  `task-creator-cell`, `task-priority-cell`, `task-priority-mark`,
  `task-status-cell`, `task-status-mark`, `task-due-cell`, `task-date-mark`,
  `task-action-cell`, `task-action-trigger`,
  `task-group`, `task-group-heading`, `task-group-count`, `task-title-link`,
  `task-detail-layout`, `task-context-panel`, `task-context-list`,
  `task-context-row`, `task-context-title`, `task-overdue-notice`, `task-comment-form`,
  `task-attachment-upload-form`, `task-attachment-file-input`,
  `task-attachment-remove-form`, `task-attachment-remove`, `task-attachment-card`,
  `task-attachment-preview`, `task-attachment-sheet`, `task-attachment-line`,
  `task-attachment-line-long`, `task-attachment-line-short`, `task-attachment-type`,
  `task-attachment-type-pdf`, `task-attachment-type-image`, `task-attachment-type-document`,
  `task-attachment-type-spreadsheet`, `task-attachment-type-presentation`,
  `task-attachment-type-text`, `task-attachment-type-default`,
  `task-attachment-copy`, `task-attachment-name`, `task-attachment-details`,
  `task-submission-draft-label`, `task-attachment-entry`,
  `dashboard-panel`, `dashboard-panel-head`, `dashboard-panel-heading`,
  `dashboard-panel-attention`, `dashboard-panel-registrations`,
  `dashboard-panel-reviews`, `dashboard-panel-workload`, `dashboard-panel-next`,
  `dashboard-panel-activity`, `dashboard-project-row`,
  `dashboard-review-row`, `dashboard-workload-row`, `dashboard-next-row`,
  `dashboard-registration-list`, `dashboard-registration-row`,
  `dashboard-registration-avatar`, `dashboard-registration-copy`,
  `dashboard-workload-person`, `dashboard-workload-copy`, `dashboard-activity-row`,
  `dashboard-row-count`, `dashboard-row-count-danger`,
  `dashboard-row-count-review`, `dashboard-row-time`,
  `dashboard-page`, `dashboard-deadlines`, `dashboard-deadline-calendar`,
  `dashboard-deadline-groups`, `dashboard-deadline-group`,
  `dashboard-deadline-group-heading`, `dashboard-deadline-group-count`,
  `dashboard-deadline-list`, `dashboard-deadline-row`,
  `dashboard-deadline-dot`, `dashboard-deadline-title`,
  `dashboard-deadline-avatar`, `dashboard-deadline-more`,
  `dashboard-deadline-empty`,
  `dashboard-deadline-layout`, `dashboard-project-progress`,
  `dashboard-project-progress-all`, `dashboard-project-progress-table`,
  `dashboard-project-progress-head`, `dashboard-project-progress-row`,
  `dashboard-project-progress-project`, `dashboard-project-progress-icon`,
  `dashboard-project-progress-name`, `dashboard-project-progress-chart`,
  `dashboard-project-progress-percent`, `dashboard-project-progress-due`,
  `dashboard-project-progress-team`, `dashboard-project-progress-avatar`,
  `dashboard-project-progress-overflow`, `dashboard-project-progress-empty`,
  `dashboard-member-task-panel`, `dashboard-member-task-controls`,
  `dashboard-member-task-tabs`, `dashboard-member-task-tab`,
  `dashboard-member-task-count`, `dashboard-member-task-all`,
  `dashboard-member-task-list`, `dashboard-member-task-row`,
  `dashboard-member-task-title`, `dashboard-member-task-project`,
  `dashboard-member-task-priority`, `dashboard-member-task-date`,
  `task-overview`, `task-return-panel`,
  `task-create-layout`, `task-create-filter`, `task-create-filter-submit`,
  `task-create-panel`, `task-create-form`, `task-title-field`,
  `task-description-field`, `task-assignee-field`, `task-assignee-picker`,
  `task-assignee-trigger`, `task-assignee-empty-label`, `task-assignee-menu`,
  `task-assignee-option`, `task-assignee-picker.is-assigned`,
  `task-assignee-copy`, `task-assignee-name`, `task-assignee-position`,
  `task-assignee-check`, `task-assignee-selected-label`,
  `task-assignee-selected-member`, `task-assignee-selected-name`,
  `task-assignee-avatar-stack`, `task-assignee-overflow`,
  `task-create-properties`, `task-create-property-chip`, `task-create-project-name`,
  `task-create-picker`, `task-create-picker-trigger`,
  `task-create-picker-menu`, `task-create-picker-search`, `task-create-picker-options`,
  `task-create-picker-option`, `task-create-picker-empty`, `task-create-picker-portal`,
  `task-create-project-picker`,
  `task-create-position-picker`, `task-create-priority-picker`, `task-create-date-picker`,
  `task-create-date-menu`, `task-create-date-icon`,
  `task-create-date-clear`, `task-create-actions`,
  `task-create-modal`, `task-create-task-dialog`, `task-create-modal-head`,
  `task-create-modal-page`, `task-create-task-modal-page`, `task-create-embedded`,
  `task-view-modal`, `task-view-modal-head`, `task-view-modal-title`,
  `task-view-modal-separator`, `task-view-modal-project`,
  `task-view-modal-actions`, `task-view-modal-page`,
  `task-view-embedded`, `task-action-dialog`,
  `task-properties-panel`, `users-page`, `user-list-toolbar`, `user-search-form`,
  `user-search-control`, `user-role-tabs`, `user-role-tab`, `user-role-notice`,
  `user-role-dropdown`, `user-role-dropdown-portal`,
  `user-list-table`, `user-list-row`, `user-row-id`, `user-name-text`, `user-email-text`,
  `user-role-control`, `user-role-admin-crown`,
  `user-role-select`, `user-role-save-actions`,
  `user-role-save-form`,
  `card`, `card-head`, `card-title`, `card-meta`, `card-members`,
  `card-actions`, `progress`, `btn`,
  `btn-primary`, `btn-danger`, `field`, `field.has-error`, `error`, `table`, `table-scroll`,
  `badge-*`, `alert-*`, `empty`, `empty-icon`, `is-overdue`, plus the modal classes already
  in `style.css`.
- Page order for the visual shell: page head (title, one-line subtitle,
  actions), then alerts, then content in panels or tiles.
- Status badges cover `todo`, `in_progress`, `in_review`, `done`, and each
  gets its own tint.
- Icons are inline SVG in `includes/header.php`. No icon library.
- Shared navigation uses the left sidebar; it moves above the main content on
  small screens. Login and registration screens use a split layout without the
  sidebar and link to the other auth action beside the form.
- Pages do not display a shared footer. `includes/layout_end.php` closes the
  shared page layout.
- No inline styles. Prefer existing shared patterns; add a reusable class to
  the stylesheet and this list only when a real UI pattern needs it.
- Theme: use the light color variables in `body.theme-light`. Dark mode is not
  part of this project.

## Required functions (do not rename)
- `includes/functions.php`: `sanitize`, `e`, `logError`, `validateTask`,
  `validateUser`, `csrfField`, `verifyCsrf`, `saveSubmissionFiles`.
- `includes/auth.php`: `isLoggedIn`, `requireLogin`, `requireRole`,
  `getProjectAccess`, `requireProjectAccess`.
- `getProjectAccess` returns `'admin'`, `'manager'`, `'member'`, or `null`.
  Every project-scoped page calls it through `requireProjectAccess`.

## Workflow
- **One phase per prompt.** Never build the whole app at once.
- One-shot is fine only for pure boilerplate: scaffold, SQL seed, docs.
- Every other feature = vertical slice (form + handler + query in the same
  file), tested before starting the next phase.
- After each phase: read every file, run the relevant test cases from
  `project_scope.md` §7, `git commit`, next phase.
- If you can't explain a line, ask before continuing.
- Never skip the audit phase.

## Do NOT
- OOP, classes, namespaces, `match`, arrow functions.
- Frameworks, Composer, JS/CSS libraries, MySQLi, relative paths.
- Echo without `e()`. SQL concatenation with input. Raw errors to user.
- Link to or serve submission files directly, or trust a client-sent file name,
  path, role, status, or id.
- Change data on GET, or handle a POST without `verifyCsrf()`.
- Build anything outside `project_scope.md`.
- Inline styles, or CSS classes not in the UI standards list.
- Skip the audit phase.

## When unsure
1. Check `project_scope.md`.
2. Out of scope? Don't build. Ask.
3. Scope wins over this file on conflicts.
4. Fix root causes, not symptoms.
5. Don't assume what exists.
