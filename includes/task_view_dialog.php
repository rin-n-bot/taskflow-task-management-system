<dialog class="task-view-modal" id="task-view-dialog" aria-labelledby="task-view-dialog-title" data-task-view-url="<?php echo e(BASE_URL . '/pages/tasks/view.php'); ?>">
    <div class="task-view-modal-head">
        <h2 id="task-view-dialog-title" class="task-view-modal-title">
            <span>Task details</span>
            <span class="task-view-modal-separator" aria-hidden="true">/</span>
            <span class="task-view-modal-project" data-task-project-name></span>
        </h2>
        <div class="task-view-modal-actions">
            <button type="button" class="btn btn-primary" data-task-header-submit disabled hidden>
                <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4m0 0L8 8m4-4 4 4M5 14v5h14v-5"></path></svg>
                Submit work
            </button>
            <button type="button" class="btn" data-task-header-unsubmit hidden>
                <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 14 4 9l5-5"></path><path d="M4 9h10.5a5.5 5.5 0 0 1 5.5 5.5 5.5 5.5 0 0 1-5.5 5.5H11"></path></svg>
                Unsubmit
            </button>
            <?php if ($is_admin || $is_manager): ?>
                <button type="button" class="btn btn-primary" data-task-header-approve hidden>
                    <svg class="task-toolbar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"></path></svg>
                    Approve work
                </button>
            <?php endif; ?>
            <button type="button" class="btn task-detail-icon-button" data-task-header-start aria-label="Start working" title="Start working" hidden>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 5.5v13L18 12 8 5.5Z"></path></svg>
            </button>
            <?php if ($is_manager): ?>
                <a class="btn task-detail-icon-button" href="#" target="_top" data-task-header-edit data-action-dialog="edit-task-dialog" aria-haspopup="dialog" aria-controls="edit-task-dialog" aria-label="Edit task" title="Edit task" hidden>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m15 5 4 4M4 20l4.5-1 10.8-10.8a2.1 2.1 0 0 0-3-3L5.5 16 4 20Z"></path>
                    </svg>
                </a>
            <?php endif; ?>
            <form method="dialog">
                <button type="submit" class="btn" aria-label="Close task details">&times;</button>
            </form>
        </div>
    </div>
    <iframe title="Task details" data-dialog-frame></iframe>
</dialog>
