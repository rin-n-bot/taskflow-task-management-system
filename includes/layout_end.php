<?php
                $task_dialog_project_id = 0;
                if (in_array($page_title ?? '', ['Tasks', 'My tasks'], true) && isset($project_id)) {
                    $task_dialog_project_id = (int) $project_id;
                }
                ?>
                <?php if (($_SESSION['role'] ?? '') === 'manager' && ($page_title ?? '') !== 'New task'): ?>
                    <dialog class="task-create-modal task-create-task-dialog" id="new-task-dialog" aria-labelledby="new-task-dialog-title">
                        <div class="task-create-modal-head">
                            <h2 id="new-task-dialog-title">New task</h2>
                            <form method="dialog">
                                <button type="submit" class="btn" aria-label="Close new task dialog">&times;</button>
                            </form>
                        </div>
                        <iframe
                            title="Create a task"
                            data-dialog-frame
                            data-src="<?php echo BASE_URL; ?>/pages/tasks/create.php?modal=1<?php echo $task_dialog_project_id > 0 ? '&project_id=' . $task_dialog_project_id : ''; ?>"
                            height="320"
                        ></iframe>
                    </dialog>
                <?php endif; ?>
                <?php if (($_SESSION['role'] ?? '') === 'manager' && ($page_title ?? '') !== 'Edit task'): ?>
                    <dialog class="task-create-modal" id="edit-task-dialog" data-return-url="<?php echo BASE_URL; ?>/pages/tasks/index.php" aria-labelledby="edit-task-dialog-title">
                        <div class="task-create-modal-head">
                            <h2 id="edit-task-dialog-title">Edit task</h2>
                            <form method="dialog">
                                <button type="submit" class="btn" aria-label="Close edit task dialog">&times;</button>
                            </form>
                        </div>
                        <iframe title="Edit a task" data-dialog-frame height="320"></iframe>
                    </dialog>
                <?php endif; ?>
                <?php if (($_SESSION['role'] ?? '') === 'admin' && ($page_title ?? '') !== 'New project'): ?>
                    <dialog class="task-create-modal task-create-task-dialog" id="new-project-dialog" data-return-url="<?php echo BASE_URL; ?>/pages/projects/index.php" aria-labelledby="new-project-dialog-title">
                        <div class="task-create-modal-head">
                            <h2 id="new-project-dialog-title">New project</h2>
                            <form method="dialog">
                                <button type="submit" class="btn" aria-label="Close new project dialog">&times;</button>
                            </form>
                        </div>
                        <iframe
                            title="Create a project"
                            data-dialog-frame
                            data-src="<?php echo BASE_URL; ?>/pages/projects/create.php?modal=1"
                            height="320"
                        ></iframe>
                    </dialog>
                <?php endif; ?>
                <?php if (($_SESSION['role'] ?? '') === 'admin' && ($page_title ?? '') !== 'Edit project'): ?>
                    <dialog class="task-create-modal task-create-task-dialog" id="edit-project-dialog" data-return-url="<?php echo BASE_URL; ?>/pages/projects/index.php" aria-labelledby="edit-project-dialog-title">
                        <div class="task-create-modal-head">
                            <h2 id="edit-project-dialog-title">Edit project</h2>
                            <form method="dialog">
                                <button type="submit" class="btn" aria-label="Close edit project dialog">&times;</button>
                            </form>
                        </div>
                        <iframe
                            title="Edit a project"
                            data-dialog-frame
                            height="320"
                        ></iframe>
                    </dialog>
                <?php endif; ?>
            </main>
        </div>
    </div>
</body>
</html>