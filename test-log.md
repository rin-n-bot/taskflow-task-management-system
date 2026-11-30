# Task Flow Test Log

Run these cases against the final build. Replace `Not run` with the observed
result and mark Pass or Fail. Do not mark a case passed until it has been
executed.

| Test Case | Input | Expected | Actual | Pass/Fail |
|---|---|---|---|---|
| 1 | Login wrong password | Error, no access | Not run | - |
| 2 | Login empty fields | Validation errors | Not run | - |
| 3 | SQL injection `' OR '1'='1` in login | Rejected, no error shown | Not run | - |
| 4 | Register invalid email | Validation error | Not run | - |
| 5 | Register duplicate email | Friendly message | Not run | - |
| 6 | Register short password | Validation error | Not run | - |
| 7 | Create project empty title | Error, values kept | Not run | - |
| 8 | Create task invalid date | Error | Not run | - |
| 9 | Create task valid | Appears in list with project and assignee | Not run | - |
| 10 | XSS `<script>alert(1)</script>` in title | Displayed as text | Not run | - |
| 11 | Member opens admin page by URL | Blocked | 302 redirect to dashboard with forbidden message | Pass |
| 12 | Member opens another member's task by URL | Not found | Not run | - |
| 13 | Logged-out user opens dashboard | Redirected to login | 302 redirect to login | Pass |
| 14 | Delete project, cancel | Record remains | Not run | - |
| 15 | Delete project, confirm | Project, tasks, comments, submissions, and files gone | Not run | - |
| 16 | Search with no matches | "No results" message | Not run | - |
| 17 | Upload non-image avatar | Rejected with message | Not run | - |
| 18 | Avatar upload larger than 2 MB | Rejected with clear message | Not run | - |
| 19 | Admin deletes own account | Blocked | Not run | - |
| 20 | Member submits own task with a valid file | Status becomes `in_review` | Not run | - |
| 21 | Manager opens another manager's project, task, or file by URL | Not found | Not run | - |
| 22 | Manager creates a task for a non-member via edited POST | Rejected | Not run | - |
| 23 | Manager posts to add a project member | Blocked | Not run | - |
| 24 | Member posts `status=done` directly | Rejected | Not run | - |
| 25 | Upload a `.php` file renamed `.pdf` | Rejected | Not run | - |
| 26 | Submit a file over 5 MB, or more than 3 files | Rejected with clear message | Not run | - |
| 27 | User outside the project requests a submission file by URL | Not found | Not run | - |
| 28 | Return a task without a reason | Error, status unchanged | Not run | - |
| 29 | Approve a task that is not `in_review`, or approve twice | Rejected | Not run | - |
| 30 | POST without a valid CSRF token | Rejected | Not run | - |
| 31 | Five wrong passwords in a row | Account locked with friendly message | Not run | - |
| 32 | Multi-assign with one non-member ticked via edited POST | No tasks created | Not run | - |
| 33 | Second manager added to the same project | Rejected | Not run | - |
| 34 | Change the role of a user who belongs to a project | Blocked | Not run | - |
| 35 | Manager sets a position in another manager's project | Not found | Not run | - |
| 36 | Set a position from a different project, or for a non-member | Rejected | Not run | - |
| 37 | Delete a position still held by a member | Succeeds; members lose the label | Not run | - |
| 38 | Add a duplicate position title in the same project | Rejected; same title in another project allowed | Not run | - |
| 39 | Member opens the team page read-only, then POSTs a position change | Read-only view; POST blocked | Not run | - |
| 40 | Member opens My teams from the sidebar | Sees manager, own position, and teammates; opens read-only team page | Not run | - |
| 41 | Manager approves a task from the review queue | Task becomes `done` and leaves the queue; second approval rejected | Not run | - |
| 42 | Manager completes a project with unfinished tasks | Cancel confirmation: project stays active; confirm: project completes and task statuses remain unchanged | Not run | - |
| 43 | Manager completes a project with no tasks | Rejected; project stays active | Rejected; empty project remained active | Pass |
| 44 | Manager completes a project with all tasks done; admin reopens it | Complete status is visible to admin; reopen succeeds and records an Admin override | Not run | - |
| 45 | Add unfinished work to a completed project | Project returns to `active` | Task creation succeeded; project returned to `active` | Pass |
| 46 | Manager attempts to delete an admin's comment in a managed project | Rejected; comment remains | Not run | - |
| 47 | Manager deletes own comment or member comment in managed project | Comment deleted | Not run | - |
| 48 | Member attempts to delete another user's comment | Rejected; comment remains | Not run | - |
| 49 | Admin deletes any comment, including another admin's | Comment deleted | Not run | - |
| 50 | Admin attempts task create, edit, delete, start, or submit by direct POST | Rejected; task remains unchanged | Not run | - |
| 51 | Admin views tasks across projects | Read-only task visibility; no task mutation actions | Not run | - |
| 52 | Manager assigns a task to someone outside the project's Project Team via edited POST | Rejected; no task created or changed | Not run | - |
| 53 | Admin approves or returns a task that is not `in_review` | Rejected; no audit row written | Not run | - |
| 54 | Admin approves or returns an `in_review` task | Status update and one audit row with Admin, action, project/task, and timestamp commit together; a return also stores the member-facing reason | Not run | - |
| 55 | Admin completes a project with no tasks or any task not `done` | Rejected; project stays active and no audit row is written | Not run | - |
| 56 | Admin completes an eligible project or reopens a completed project | State change and one corresponding audit row commit together; invalid source status is rejected | Not run | - |
| 57 | Admin changes own role or changes a user's role while that user belongs to any project | Rejected; role remains unchanged | Not run | - |
| 58 | Manager submits task creation with an edited `status=done` or `status=in_review` | Task is created as `todo`; workflow cannot be skipped | Not run | - |
| 59 | Admin creates a user with a valid role and password | Account is created with a password hash and no project membership | Not run | - |
| 60 | Create or edit project with due date `2026-02-30` | Rejected with a field error; entered value retained | Not run | - |
| 61 | Create/edit with blank and valid project due dates | Blank is accepted; valid date saves and appears on project cards and details | Not run | - |
| 62 | Manager posts completion for project with unfinished tasks but without confirmation field | Rejected; project stays active | Not run | - |
