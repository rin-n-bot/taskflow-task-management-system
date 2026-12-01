<dialog class="task-view-modal" id="task-view-dialog" aria-labelledby="task-view-dialog-title" data-task-view-url="<?php echo e(BASE_URL . '/pages/tasks/view.php'); ?>">
    <div class="task-view-modal-head">
        <h2 id="task-view-dialog-title" class="task-view-modal-title">
            <span>Task details</span>
            <span class="task-view-modal-separator" aria-hidden="true">/</span>
            <span class="task-view-modal-project" data-task-project-name></span>
        </h2>
        <div class="task-view-modal-actions">
            <button type="button" class="btn btn-primary" data-task-header-submit disabled hidden>Submit work</button>
            <button type="button" class="btn" data-task-header-unsubmit hidden>Unsubmit</button>
            <?php if ($is_admin || $is_manager): ?>
                <button type="button" class="btn btn-primary" data-task-header-approve hidden>Approve work</button>
            <?php endif; ?>
            <button type="button" class="btn task-detail-icon-button" data-task-header-start aria-label="Start working" title="Start working" hidden>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 5.5v13L18 12 8 5.5Z"></path></svg>
            </button>
            <?php if ($is_manager): ?>
                <a class="btn task-detail-icon-button" href="#" target="_top" data-task-header-edit aria-label="Edit task" title="Edit task" hidden>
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
