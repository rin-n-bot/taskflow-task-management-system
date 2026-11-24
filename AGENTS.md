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
(PDO) + basic HTML/CSS on XAMPP. Three roles: admin builds projects and teams,
manager runs tasks and reviews work in their own projects, members do the work
and submit files. Eight related tables.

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
- One job per function. Allowed roles, statuses, priorities, and file types
  live in one array each, reused everywhere.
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
- Submission uploads: allow only the types listed in the scope; check
  extension and real MIME (`finfo`), upload error codes, 5 MB per file, max 3
  files; random server-made name; save to `uploads/submissions/` (`.htaccess`
  denies direct access). Never use a client-sent name or path.
- Serve submission files only through `pages/tasks/download.php` after an
  access check. Look the file up by id; send as attachment with
  `X-Content-Type-Options: nosniff`.
- Remove files from disk when their rows are deleted (project or task delete);
  remove saved files if a submit rolls back.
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
- Design direction: a Wrike-like work management product — signal green
  (`#00E05C`) on deep navy (`#142034`), white surfaces, dense rows, a left
  sidebar, a breadcrumb top bar, and pastel status tints. Not a generic
  dashboard template.
- Typeface: **Geist only**, self-hosted at `assets/fonts/geist-latin.woff2`
  (one variable file, weights 100–900). No font CDN and no second family.
- Use only classes in `assets/css/style.css`: `container`, `row`, `stack`,
  `layout`, `sidebar`, `content`, `brand`, `brand-mark`, `nav`, `nav-label`,
  `nav-item`, `nav-icon`, `nav-badge`, `sidebar-cta`, `sidebar-user`, `avatar`,
  `avatar-lg`, `topbar`, `breadcrumb`, `role-chip`, `role-chip-*`,
  `page-head`, `page-actions`, `toolbar`, `tiles`, `tile`, `tile-*`,
  `panel`, `panel-head`, `panel-body`, `review-line`, `stat-row`, `stat`,
  `detail-grid`, `detail-col`, `detail-list`, `muted-text`, `card-grid`,
  `card`, `card-head`, `card-title`, `card-meta`, `card-members`,
  `card-actions`, `progress`, `btn`,
  `btn-primary`, `btn-danger`, `field`, `field.has-error`, `error`, `table`,
  `badge-*`, `alert-*`, `empty`, `is-overdue`, plus the modal classes already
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
- No inline styles. No new classes per page. If a pattern is missing, ask.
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