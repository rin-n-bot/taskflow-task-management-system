/* PROFILE EDIT POPOVER, MODALS, TASK DRAWER & SEARCHABLE PICKERS */
var profile_edit_popover = document.getElementById('profile-edit-popover');
var profile_edit_frame = profile_edit_popover
    ? profile_edit_popover.querySelector('[data-dialog-frame]')
    : null;
var profile_edit_avatar = profile_edit_popover
    ? profile_edit_popover.querySelector('.profile-edit-popover-avatar')
    : null;
var profile_edit_avatar_original = profile_edit_avatar
    ? profile_edit_avatar.cloneNode(true)
    : null;

function restoreProfileEditAvatar() {
    if (!profile_edit_popover || !profile_edit_avatar_original) {
        return;
    }

    var current_avatar = profile_edit_popover.querySelector('.profile-edit-popover-avatar');
    if (current_avatar) {
        var original_avatar = profile_edit_avatar_original.cloneNode(true);
        current_avatar.replaceWith(original_avatar);
        profile_edit_avatar = original_avatar;
    }
}

if (profile_edit_popover) {
    profile_edit_popover.addEventListener('toggle', function () {
        var is_open = profile_edit_popover.matches(':popover-open');
        var active_anchor = profile_edit_popover.getAttribute('data-anchor');

        document.querySelectorAll('[data-profile-popover-anchor]').forEach(function (trigger) {
            var is_active_trigger = is_open
                && trigger.getAttribute('data-profile-popover-anchor') === active_anchor;
            trigger.setAttribute('aria-expanded', is_active_trigger ? 'true' : 'false');
        });
    });
}

if (profile_edit_frame) {
    profile_edit_frame.addEventListener('load', restoreProfileEditAvatar);

    window.addEventListener('message', function (event) {
        if (event.origin !== window.location.origin
            || event.source !== profile_edit_frame.contentWindow
            || !event.data) {
            return;
        }

        if (event.data.type === 'taskflow:profile-avatar-preview'
            && typeof event.data.dataUrl === 'string'
            && /^data:image\/(png|jpeg);base64,/i.test(event.data.dataUrl)) {
            var avatar_image = profile_edit_popover.querySelector('.profile-edit-popover-avatar');

            if (avatar_image && avatar_image.tagName === 'IMG') {
                avatar_image.src = event.data.dataUrl;
            } else if (avatar_image) {
                var preview_image = document.createElement('img');
                preview_image.className = avatar_image.className;
                preview_image.alt = '';
                preview_image.src = event.data.dataUrl;
                avatar_image.replaceWith(preview_image);
            }

            return;
        }

        if (event.data.type === 'taskflow:profile-updated') {
            profile_edit_popover.hidePopover();
            window.location.reload();
        }
    });
}

// The embedded profile form notifies the parent after a successful save.
var profile_modal_query = new URLSearchParams(window.location.search);
if (window.parent !== window
    && profile_modal_query.get('modal') === '1'
    && profile_modal_query.get('msg') === 'updated') {
    window.parent.postMessage({ type: 'taskflow:profile-updated' }, window.location.origin);
}

var profile_avatar_input = document.getElementById('avatar');
if (profile_avatar_input && window.parent !== window && profile_modal_query.get('modal') === '1') {
    profile_avatar_input.addEventListener('change', function () {
        var selected_file = profile_avatar_input.files[0];
        if (!selected_file
            || (selected_file.type !== 'image/jpeg' && selected_file.type !== 'image/png')
            || selected_file.size > 2 * 1024 * 1024) {
            return;
        }

        var avatar_reader = new FileReader();
        avatar_reader.addEventListener('load', function () {
            if (typeof avatar_reader.result === 'string') {
                window.parent.postMessage({
                    type: 'taskflow:profile-avatar-preview',
                    dataUrl: avatar_reader.result
                }, window.location.origin);
            }
        });
        avatar_reader.readAsDataURL(selected_file);
    });
}

document.addEventListener('change', function (event) {
    var attachment_input = event.target.closest('.task-attachment-file-input');
    if (!attachment_input || attachment_input.files.length === 0 || !attachment_input.form) {
        return;
    }

    if (typeof attachment_input.form.requestSubmit === 'function') {
        attachment_input.form.requestSubmit();
    } else {
        attachment_input.form.submit();
    }
});

document.addEventListener('click', function (event) {
    var profile_popover_close = event.target.closest('[data-profile-popover-close]');

    if (profile_popover_close && profile_edit_popover) {
        profile_edit_popover.hidePopover();
        return;
    }

    var profile_popover_trigger = event.target.closest('[data-profile-popover-anchor]');

    if (profile_popover_trigger && profile_edit_popover) {
        var profile_anchor = profile_popover_trigger.getAttribute('data-profile-popover-anchor');
        var same_profile_anchor = profile_edit_popover.matches(':popover-open')
            && profile_edit_popover.getAttribute('data-anchor') === profile_anchor;

        if (same_profile_anchor) {
            event.preventDefault();
            profile_edit_popover.hidePopover();
            return;
        }

        profile_edit_popover.setAttribute('data-anchor', profile_anchor);

        var profile_frame_src = profile_edit_frame
            ? profile_edit_frame.getAttribute('data-src')
            : '';
        if (profile_frame_src && !profile_edit_frame.getAttribute('src')) {
            profile_edit_frame.setAttribute('src', profile_frame_src);
        }
    }

    var parent_override_trigger = event.target.closest('[data-parent-admin-override]');

    if (parent_override_trigger && window.parent !== window) {
        var return_form = parent_override_trigger.closest('form');
        var return_note = return_form ? return_form.querySelector('[name="reason"]') : null;

        if (parent_override_trigger.getAttribute('data-parent-admin-override') === 'return'
            && return_form
            && !return_form.checkValidity()) {
            return_form.reportValidity();
            return;
        }

        window.parent.postMessage({
            type: 'taskflow:admin-review-override',
            taskId: parent_override_trigger.getAttribute('data-task-id'),
            action: parent_override_trigger.getAttribute('data-parent-admin-override'),
            reason: return_note ? return_note.value : ''
        }, window.location.origin);
        return;
    }

    var close_trigger = event.target.closest('[data-dialog-close]');

    if (close_trigger) {
        var parent_dialog = close_trigger.closest('dialog');

        if (parent_dialog) {
            parent_dialog.close();
        }

        return;
    }

    var trigger = event.target.closest('[data-action-dialog]');

    if (trigger) {
        var modified_link_click = trigger.tagName === 'A'
            && (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey);

        if (modified_link_click) {
            return;
        }

        var dialog_id = trigger.getAttribute('data-action-dialog');
        var action_dialog = document.getElementById(dialog_id);

        if (action_dialog && typeof action_dialog.showModal === 'function') {
            var current_dialog = trigger.closest('dialog');

            if (current_dialog && current_dialog !== action_dialog && current_dialog.open) {
                current_dialog.close();
            }

            if (dialog_id === 'task-return-override-dialog') {
                var return_form = trigger.closest('form');
                var return_note = return_form ? return_form.querySelector('[name="reason"]') : null;

                if (return_form && !return_form.checkValidity()) {
                    return_form.reportValidity();
                    return;
                }

                var override_form = action_dialog.querySelector('form:not([method="dialog"])');
                var override_note = override_form ? override_form.querySelector('[name="reason"]') : null;

                if (return_note && override_note) {
                    override_note.value = return_note.value;
                }
            }

            if (trigger.tagName === 'A') {
                event.preventDefault();
            }

            var dialog_frame = action_dialog.querySelector('[data-dialog-frame]');

            if (dialog_frame) {
                var requested_src = trigger.getAttribute('data-dialog-src');
                var default_src = dialog_frame.getAttribute('data-src');
                var next_src = requested_src || default_src;

                if (next_src && dialog_frame.getAttribute('src') !== next_src) {
                    dialog_frame.setAttribute('src', next_src);
                }
            }

            action_dialog.showModal();
        }

        return;
    }

    var task_row = event.target.closest('.task-list-row');
    var row_control = event.target.closest('a, button, input, select, textarea, form, label, [role="button"]');

    if (task_row && !row_control) {
        var task_link = task_row.querySelector('.task-title-link[data-action-dialog]');

        if (task_link) {
            task_link.click();
        }

        return;
    }

    if (event.target.tagName === 'DIALOG' && event.target.open) {
        event.target.close();
    }
});

document.addEventListener('keydown', function (event) {
    if ((event.key !== 'Enter' && event.key !== ' ') || !event.target.matches('.task-list-row')) {
        return;
    }

    event.preventDefault();
    var task_link = event.target.querySelector('.task-title-link[data-action-dialog]');

    if (task_link) {
        task_link.click();
    }
});

function closeDialogOnListReturn(action_dialog, dialog_frame, return_path) {
    try {
        var frame_url = new URL(dialog_frame.contentWindow.location.href);

        if (frame_url.pathname.endsWith(return_path)) {
            action_dialog.close();

            var parent_url = new URL(window.location.href);
            var is_parent_on_return_path = parent_url.pathname.endsWith(return_path);
            var return_url = action_dialog.getAttribute('data-return-url');

            if (!is_parent_on_return_path && return_url) {
                parent_url = new URL(return_url, window.location.href);
            }

            if (frame_url.searchParams.has('msg')) {
                parent_url.searchParams.set('msg', frame_url.searchParams.get('msg'));
                window.location.href = parent_url.toString();
                return;
            }

            if (!is_parent_on_return_path && return_url) {
                window.location.href = parent_url.toString();
                return;
            }

            window.location.reload();
        }
    } catch (error) {
        // Ignore navigation to a page that does not share this app's origin.
    }
}

function resizeCreateDialogFrame(dialog_frame) {
    try {
        var frame_content = dialog_frame.contentDocument.querySelector('.task-create-embedded');

        if (frame_content) {
            var max_frame_height = Math.max(180, window.innerHeight - 100);
            var content_height = Math.ceil(frame_content.getBoundingClientRect().height);
            var menu_height = 0;

            frame_content.querySelectorAll('details[open] .task-create-picker-menu, details[open] .task-assignee-menu').forEach(function (menu) {
                menu_height = Math.max(menu_height, Math.ceil(menu.getBoundingClientRect().bottom + 16));
            });

            dialog_frame.height = Math.min(Math.max(content_height, menu_height), max_frame_height);
        }
    } catch (error) {
        // Ignore content that does not share this app's origin.
    }
}

function getCreateDialogPickerPortal(action_dialog) {
    var picker_portal = action_dialog.querySelector('.task-create-picker-portal');

    if (!picker_portal) {
        picker_portal = action_dialog.ownerDocument.createElement('div');
        picker_portal.className = 'task-create-task-modal-page task-create-picker-portal';
        picker_portal.setAttribute('popover', 'manual');
        action_dialog.appendChild(picker_portal);
    }

    return picker_portal;
}

function positionCreateDialogPickerMenu(dialog_frame, picker, menu) {
    var trigger = picker.querySelector('summary');
    if (!trigger) {
        return;
    }

    var frame_rect = dialog_frame.getBoundingClientRect();
    var trigger_rect = trigger.getBoundingClientRect();
    var menu_rect = menu.getBoundingClientRect();
    var edge_gap = 12;
    var left = frame_rect.left + trigger_rect.left;
    var top = frame_rect.top + trigger_rect.bottom + 5;

    left = Math.max(edge_gap, Math.min(left, window.innerWidth - menu_rect.width - edge_gap));

    if (top + menu_rect.height > window.innerHeight - edge_gap) {
        var top_above_trigger = frame_rect.top + trigger_rect.top - menu_rect.height - 5;
        top = top_above_trigger >= edge_gap
            ? top_above_trigger
            : Math.max(edge_gap, window.innerHeight - menu_rect.height - edge_gap);
    }

    menu.style.left = left + 'px';
    menu.style.top = top + 'px';
}

function restoreCreateDialogPickerMenus(dialog_frame) {
    var action_dialog = dialog_frame.closest('dialog');
    if (!action_dialog) {
        return;
    }

    var picker_portal = action_dialog.querySelector('.task-create-picker-portal');
    if (!picker_portal) {
        return;
    }

    if (typeof picker_portal.hidePopover === 'function'
        && picker_portal.matches(':popover-open')) {
        picker_portal.hidePopover();
    }

    while (picker_portal.firstElementChild) {
        var menu = picker_portal.firstElementChild;
        var original_picker = menu._taskCreateOriginalPicker;
        var original_next_sibling = menu._taskCreateOriginalNextSibling;

        menu.style.position = '';
        menu.style.left = '';
        menu.style.top = '';

        if (original_picker) {
            if (original_next_sibling && original_next_sibling.parentNode === original_picker) {
                original_picker.insertBefore(menu, original_next_sibling);
            } else {
                original_picker.appendChild(menu);
            }
        } else {
            picker_portal.removeChild(menu);
        }

        delete menu._taskCreateOriginalPicker;
        delete menu._taskCreateOriginalNextSibling;
    }
}

function openCreateDialogPickerMenu(action_dialog, dialog_frame, picker) {
    var menu = picker.querySelector('.task-create-picker-menu, .task-assignee-menu');
    if (!menu) {
        return;
    }

    var picker_portal = getCreateDialogPickerPortal(action_dialog);
    if (typeof picker_portal.showPopover !== 'function') {
        return;
    }

    restoreCreateDialogPickerMenus(dialog_frame);
    menu._taskCreateOriginalPicker = picker;
    menu._taskCreateOriginalNextSibling = menu.nextSibling;
    menu.style.position = 'fixed';
    menu.style.left = '0';
    menu.style.top = '0';
    picker_portal.appendChild(menu);
    picker_portal.showPopover();
    positionCreateDialogPickerMenu(dialog_frame, picker, menu);

    var search_input = menu.querySelector('[data-picker-search]');
    if (search_input) {
        search_input.focus();
    }
}

function closeCreateDialogPicker(dialog_frame) {
    try {
        var frame_document = dialog_frame.contentDocument;
        var open_picker = frame_document.querySelector(
            'details.task-create-picker[open], details.task-assignee-picker[open]'
        );

        if (open_picker) {
            open_picker.open = false;
        }

        restoreCreateDialogPickerMenus(dialog_frame);
    } catch (error) {
        // Ignore content that does not share this app's origin.
    }
}

function repositionCreateDialogPickerMenu(dialog_frame) {
    var action_dialog = dialog_frame.closest('dialog');
    var picker_portal = action_dialog
        ? action_dialog.querySelector('.task-create-picker-portal')
        : null;
    var menu = picker_portal ? picker_portal.firstElementChild : null;

    if (menu && menu._taskCreateOriginalPicker) {
        positionCreateDialogPickerMenu(
            dialog_frame,
            menu._taskCreateOriginalPicker,
            menu
        );
    }
}

function setupTaskFilterPickers() {
    var filter = document.querySelector('.task-filter');

    if (!filter) {
        return;
    }

    var project_picker = filter.querySelector('.task-filter-project-picker');
    var assignee_picker = filter.querySelector('.task-filter-assignee-picker');
    var project_field = filter.querySelector('#project_id');
    var assignee_field = filter.querySelector('#assignee_id');

    function closeOtherPickers(open_picker) {
        filter.querySelectorAll('.task-filter-picker').forEach(function (picker) {
            if (picker !== open_picker) {
                picker.open = false;
            }
        });
    }

    function filterOptions(search_input, options, empty_message) {
        var query = search_input.value.trim().toLocaleLowerCase();
        var visible_count = 0;

        options.forEach(function (option) {
            var matches_query = option.textContent.trim().toLocaleLowerCase().indexOf(query) !== -1;
            option.hidden = !matches_query;
            if (matches_query) {
                visible_count++;
            }
        });

        if (empty_message) {
            empty_message.hidden = visible_count > 0;
        }
    }

    if (project_picker && project_field) {
        var project_label = project_picker.querySelector('[data-filter-project-label]');
        var project_dot = project_picker.querySelector('[data-filter-project-dot]');
        var project_search = project_picker.querySelector('[data-filter-project-search]');
        var project_options = project_picker.querySelectorAll('[data-filter-project-option]');
        var project_empty = project_picker.querySelector('[data-filter-project-empty]');

        function setProjectSelection(option) {
            var project_id = option.getAttribute('data-project-id');
            var project_color = option.getAttribute('data-project-color');

            project_field.value = project_id;
            project_label.textContent = option.getAttribute('data-project-title');
            project_options.forEach(function (project_option) {
                if (project_option === option) {
                    project_option.setAttribute('aria-current', 'true');
                } else {
                    project_option.removeAttribute('aria-current');
                }
            });

            project_dot.hidden = project_id === '0';
            project_dot.className = /^project-color-(blue|teal|green|orange|purple|rose)$/.test(project_color)
                ? 'task-project-dot ' + project_color
                : 'task-project-dot';

            project_search.value = '';
            filterOptions(project_search, project_options, project_empty);
            project_picker.open = false;
            project_picker.querySelector('summary').focus();
        }

        project_picker.addEventListener('toggle', function () {
            if (project_picker.open) {
                closeOtherPickers(project_picker);
                project_search.focus();
            }
        });

        project_search.addEventListener('input', function () {
            filterOptions(project_search, project_options, project_empty);
        });
        project_search.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
        });

        project_options.forEach(function (option) {
            option.addEventListener('click', function () {
                setProjectSelection(option);
            });
        });
    }

    if (assignee_picker && assignee_field) {
        var assignee_trigger = assignee_picker.querySelector('.task-assignee-trigger');
        var assignee_summary = assignee_picker.querySelector('[data-filter-assignee-summary]');
        var assignee_search = assignee_picker.querySelector('[data-filter-assignee-search]');
        var assignee_options = Array.prototype.slice.call(
            assignee_picker.querySelectorAll('[data-filter-assignee-option]')
        );
        var assignee_empty = assignee_picker.querySelector('[data-filter-assignee-empty]');
        var assignee_group = assignee_picker.querySelector('[role="radiogroup"]');

        function updateAssigneeSummary(option) {
            var assignee_id = option.getAttribute('data-assignee-id');
            var is_assigned = assignee_id !== '0';
            var selected_name = '';

            assignee_field.value = assignee_id;
            assignee_picker.classList.toggle('is-assigned', is_assigned);
            assignee_options.forEach(function (assignee_option) {
                var is_selected = assignee_option === option;
                assignee_option.setAttribute('aria-checked', is_selected ? 'true' : 'false');
                assignee_option.tabIndex = is_selected ? 0 : -1;

                if (is_selected) {
                    assignee_option.setAttribute('aria-current', 'true');
                } else {
                    assignee_option.removeAttribute('aria-current');
                }
            });

            assignee_summary.textContent = '';
            if (!is_assigned) {
                assignee_trigger.setAttribute('aria-label', 'Filter by assignee');
                return;
            }

            var selected_avatar = option.querySelector('.avatar');
            var selected_name_element = option.querySelector('.task-assignee-name');
            var selected_member = document.createElement('span');
            var selected_name_copy = document.createElement('span');
            selected_member.className = 'task-assignee-selected-member';
            selected_name_copy.className = 'task-assignee-selected-name';
            selected_name = selected_name_element
                ? selected_name_element.textContent.trim()
                : 'Selected member';
            selected_name_copy.textContent = selected_name;

            if (selected_avatar) {
                selected_member.appendChild(selected_avatar.cloneNode(true));
            }

            selected_member.appendChild(selected_name_copy);
            assignee_summary.appendChild(selected_member);
            assignee_trigger.setAttribute('aria-label', 'Filter by assignee: ' + selected_name);
        }

        function selectAssignee(option, close_picker) {
            updateAssigneeSummary(option);
            if (close_picker) {
                assignee_search.value = '';
                filterOptions(assignee_search, assignee_options, assignee_empty);
                assignee_picker.open = false;
                assignee_trigger.focus();
            }
        }

        assignee_picker.addEventListener('toggle', function () {
            if (assignee_picker.open) {
                closeOtherPickers(assignee_picker);
                assignee_search.focus();
            }
        });

        assignee_search.addEventListener('input', function () {
            filterOptions(assignee_search, assignee_options, assignee_empty);
        });
        assignee_search.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
        });

        assignee_options.forEach(function (option) {
            option.addEventListener('click', function () {
                selectAssignee(option, true);
            });
        });

        assignee_group.addEventListener('keydown', function (event) {
            if (['ArrowDown', 'ArrowRight', 'ArrowUp', 'ArrowLeft'].indexOf(event.key) === -1) {
                return;
            }

            var visible_options = assignee_options.filter(function (option) {
                return !option.hidden;
            });
            var selected_index = visible_options.findIndex(function (option) {
                return option.getAttribute('aria-checked') === 'true';
            });
            var direction = event.key === 'ArrowDown' || event.key === 'ArrowRight' ? 1 : -1;
            var next_index = selected_index + direction;

            if (next_index < 0) {
                next_index = visible_options.length - 1;
            } else if (next_index >= visible_options.length) {
                next_index = 0;
            }

            if (visible_options[next_index]) {
                event.preventDefault();
                selectAssignee(visible_options[next_index], false);
                visible_options[next_index].focus();
            }
        });

        var selected_assignee_option = assignee_options.find(function (option) {
            return option.getAttribute('data-assignee-id') === assignee_field.value;
        });
        if (selected_assignee_option) {
            updateAssigneeSummary(selected_assignee_option);
        } else if (assignee_field.value !== '0') {
            assignee_picker.classList.add('is-assigned');
            assignee_summary.textContent = 'Selected member';
        }
    }

    filter.querySelectorAll('.task-filter-picker').forEach(function (picker) {
        picker.addEventListener('toggle', function () {
            if (picker.open) {
                closeOtherPickers(picker);
            }
        });
    });

    filter.addEventListener('toggle', function () {
        if (!filter.open) {
            closeOtherPickers(null);
        }
    });

    document.addEventListener('click', function (event) {
        if (!filter.contains(event.target) || !event.target.closest('.task-filter-picker')) {
            closeOtherPickers(null);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }

        var open_picker = filter.querySelector('.task-filter-picker[open]');
        if (open_picker) {
            event.preventDefault();
            open_picker.open = false;
            open_picker.querySelector('summary').focus();
        }
    });
}

function setupTaskCreatePickers() {
    var picker_page = document.querySelector('.task-create-task-modal-page');

    if (!picker_page) {
        return;
    }

    var form = picker_page.querySelector('.task-create-form');
    if (!form) {
        return;
    }

    var project_picker = picker_page.querySelector('.task-create-project-picker');
    var position_picker = picker_page.querySelector('.task-create-position-picker');
    var manager_picker = picker_page.querySelector('.project-manager-picker');
    var color_picker = picker_page.querySelector('.project-color-picker');
    var assignee_picker = picker_page.querySelector('.task-assignee-picker');
    var priority_picker = picker_page.querySelector('.task-create-priority-picker');
    var date_picker = picker_page.querySelector('.task-create-date-picker');

    var due_date_input = date_picker ? date_picker.querySelector('[data-due-date]') : null;
    var clear_date_button = date_picker ? date_picker.querySelector('[data-clear-date]') : null;
    var project_id_field = form.querySelector('[name="project_id"]');
    var position_id_field = form.querySelector('[name="position_id"]');
    var project_label = project_picker ? project_picker.querySelector('[data-picker-label]') : null;
    var project_dot = project_picker ? project_picker.querySelector('[data-project-trigger-dot]') : null;
    var position_label = position_picker ? position_picker.querySelector('[data-picker-label]') : null;
    var assignee_summary = assignee_picker ? assignee_picker.querySelector('[data-assignee-summary]') : null;
    var assignee_trigger = assignee_picker ? assignee_picker.querySelector('.task-assignee-trigger') : null;
    var assignee_inputs = assignee_picker
        ? assignee_picker.querySelectorAll('input[name="assigned_to[]"], input[name="member_ids[]"]')
        : [];
    var project_search = project_picker ? project_picker.querySelector('[data-picker-search]') : null;
    var assignee_search = assignee_picker ? assignee_picker.querySelector('[data-picker-search]') : null;

    function closeOtherPickers(open_picker) {
        picker_page.querySelectorAll('details.task-create-picker, details.task-assignee-picker').forEach(function (picker) {
            if (picker !== open_picker) {
                picker.open = false;
            }
        });
    }

    function filterMenu(search_input) {
        if (!search_input) {
            return;
        }

        var menu = search_input.closest('.task-create-picker-menu, .task-assignee-menu');
        var query = search_input.value.trim().toLocaleLowerCase();
        var visible_count = 0;
        var selected_project_id = project_id_field ? project_id_field.value : '';
        var selected_position_id = position_id_field ? position_id_field.value : '';

        menu.querySelectorAll('[data-picker-option]').forEach(function (option) {
            var matches_query = option.textContent.trim().toLocaleLowerCase().indexOf(query) !== -1;
            var option_member_project = option.getAttribute('data-member-project');
            var option_member_position = option.getAttribute('data-member-position');

            if (option_member_project !== null) {
                var matches_project = option_member_project === selected_project_id;
                var matches_position = selected_position_id === ''
                    || option_member_position === selected_position_id;
                matches_query = matches_query && matches_project && matches_position;
            }

            option.hidden = !matches_query;
            if (matches_query) {
                visible_count++;
            }
        });

        var empty_message = menu.querySelector('[data-picker-empty]');
        if (empty_message) {
            empty_message.hidden = visible_count > 0;
        }
    }

    function filterPositionOptions() {
        if (!position_picker || !project_id_field) {
            return;
        }

        var selected_project_id = project_id_field.value;

        position_picker.querySelectorAll('[data-position-option]').forEach(function (option) {
            var option_project_id = option.getAttribute('data-project-id');
            option.hidden = option_project_id !== 'all' && option_project_id !== selected_project_id;
        });
    }

    function updateAssigneeSummary() {
        if (!assignee_picker || !assignee_summary) {
            return;
        }

        var selected_members = [];
        assignee_inputs.forEach(function (checkbox) {
            if (checkbox.checked) {
                selected_members.push(checkbox);
            }
        });

        assignee_picker.classList.toggle('is-assigned', selected_members.length > 0);
        assignee_summary.textContent = '';

        if (!selected_members.length) {
            assignee_trigger.removeAttribute('aria-label');
            return;
        }

        if (selected_members.length === 1) {
            var selected_member = selected_members[0].closest('.task-assignee-option');
            var selected_copy = document.createElement('span');
            var selected_avatar = selected_member.querySelector('.avatar');
            var selected_name = selected_member.querySelector('.task-assignee-name').textContent.trim();
            var selected_name_element = document.createElement('span');
            selected_copy.className = 'task-assignee-selected-member';
            selected_name_element.className = 'task-assignee-selected-name';
            selected_name_element.textContent = selected_name;

            if (selected_avatar) {
                selected_copy.appendChild(selected_avatar.cloneNode(true));
            }

            selected_copy.appendChild(selected_name_element);
            assignee_summary.appendChild(selected_copy);
            assignee_trigger.setAttribute('aria-label', 'Assigned to ' + selected_name);
            return;
        }

        var avatar_stack = document.createElement('span');
        avatar_stack.className = 'task-assignee-avatar-stack';

        for (var member_index = 0; member_index < Math.min(3, selected_members.length); member_index++) {
            var member_option = selected_members[member_index].closest('.task-assignee-option');
            var member_avatar = member_option.querySelector('.avatar');

            if (member_avatar) {
                avatar_stack.appendChild(member_avatar.cloneNode(true));
            }
        }

        assignee_summary.appendChild(avatar_stack);

        if (selected_members.length > 3) {
            var extra_members = document.createElement('span');
            extra_members.className = 'task-assignee-overflow';
            extra_members.textContent = String(selected_members.length - 3);
            assignee_summary.appendChild(extra_members);
        }

        assignee_trigger.setAttribute('aria-label', selected_members.length + ' members selected');
    }

    function clearAssignees() {
        if (!assignee_picker) {
            return;
        }

        assignee_inputs.forEach(function (checkbox) {
            checkbox.checked = false;
        });
        updateAssigneeSummary();
    }

    function markCurrentOption(picker, attribute_name, current_value) {
        picker.querySelectorAll('[data-picker-option]').forEach(function (option) {
            if (option.getAttribute(attribute_name) === current_value) {
                option.setAttribute('aria-current', 'true');
            } else {
                option.removeAttribute('aria-current');
            }
        });
    }

    function resetPositionPicker() {
        if (!position_id_field || !position_label || !position_picker) {
            return;
        }

        position_id_field.value = '';
        position_label.textContent = 'All positions';
        markCurrentOption(position_picker, 'data-position-value', '');
        filterPositionOptions();
    }

    function updateDueDateClearButton() {
        clear_date_button.hidden = !due_date_input.value;
    }

    function updatePriorityLabel(radio) {
        if (!priority_picker || !radio) {
            return;
        }

        var option = radio.closest('.task-create-picker-option');
        var label = priority_picker.querySelector('[data-priority-label]');
        var mark = priority_picker.querySelector('[data-priority-trigger-mark]');
        var priority_name = radio.value;

        if (!/^(low|medium|high)$/.test(priority_name)) {
            return;
        }

        label.textContent = option.querySelector('[data-priority-option-label]').textContent.trim();
        mark.className = 'task-priority-mark task-priority-mark-' + priority_name;
    }

    picker_page.querySelectorAll('details.task-create-picker, details.task-assignee-picker').forEach(function (picker) {
        picker.addEventListener('toggle', function () {
            if (picker.open) {
                closeOtherPickers(picker);

                var search_input = picker.querySelector('[data-picker-search]');
                if (search_input) {
                    search_input.focus();
                }
            }
        });
    });

    [project_search, assignee_search].forEach(function (search_input) {
        if (!search_input) {
            return;
        }

        search_input.addEventListener('input', function () {
            filterMenu(search_input);
        });
        search_input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
        });
    });

    if (project_picker) {
        project_picker.querySelectorAll('[data-project-option]').forEach(function (option) {
            option.addEventListener('click', function () {
                var next_project_id = option.getAttribute('data-project-id');

                if (next_project_id === project_id_field.value) {
                    project_picker.open = false;
                    return;
                }

                project_id_field.value = next_project_id;
                project_label.textContent = option.getAttribute('data-project-title');

                var color_class = option.getAttribute('data-project-color');
                if (/^project-color-(blue|teal|green|orange|purple|rose)$/.test(color_class)) {
                    project_dot.className = 'task-project-dot ' + color_class;
                }

                markCurrentOption(project_picker, 'data-project-id', next_project_id);
                resetPositionPicker();
                clearAssignees();

                if (project_search) {
                    project_search.value = '';
                    filterMenu(project_search);
                }

                if (assignee_search) {
                    assignee_search.value = '';
                }
                filterMenu(assignee_search);
                project_picker.open = false;
            });
        });
    }

    if (position_picker) {
        position_picker.querySelectorAll('[data-position-option]').forEach(function (option) {
            option.addEventListener('click', function () {
                var next_position_id = option.getAttribute('data-position-value');
                position_id_field.value = next_position_id;
                position_label.textContent = option.textContent.trim();
                markCurrentOption(position_picker, 'data-position-value', next_position_id);
                clearAssignees();

                if (assignee_search) {
                    assignee_search.value = '';
                }
                filterMenu(assignee_search);
                position_picker.open = false;
            });
        });
    }

    if (manager_picker) {
        var manager_id_field = form.querySelector('[name="manager_id"]');
        var manager_label = manager_picker.querySelector('[data-picker-label]');
        var manager_search = manager_picker.querySelector('[data-picker-search]');

        if (manager_search) {
            manager_search.addEventListener('input', function () {
                filterMenu(manager_search);
            });
            manager_search.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                }
            });
        }

        manager_picker.querySelectorAll('[data-manager-option]').forEach(function (option) {
            option.addEventListener('click', function () {
                var next_id = option.getAttribute('data-manager-id');
                manager_id_field.value = next_id;
                manager_label.textContent = option.getAttribute('data-manager-name');
                markCurrentOption(manager_picker, 'data-manager-id', next_id);
                if (manager_search) {
                    manager_search.value = '';
                    filterMenu(manager_search);
                }
                manager_picker.open = false;
            });
        });
    }

    if (color_picker) {
        var color_field = form.querySelector('[name="color"]');
        var color_label = color_picker.querySelector('[data-picker-label]');
        var color_dot = color_picker.querySelector('[data-color-trigger-dot]');

        color_picker.querySelectorAll('[data-color-option]').forEach(function (option) {
            option.addEventListener('click', function () {
                var next_val = option.getAttribute('data-color-value');
                var next_class = option.getAttribute('data-color-class');
                color_field.value = next_val;
                color_label.textContent = option.getAttribute('data-color-label');
                if (color_dot && /^project-color-(blue|teal|green|orange|purple|rose)$/.test(next_class)) {
                    color_dot.className = 'task-project-dot ' + next_class;
                }
                markCurrentOption(color_picker, 'data-color-value', next_val);
                color_picker.open = false;
            });
        });
    }

    if (assignee_picker) {
        assignee_inputs.forEach(function (checkbox) {
            checkbox.addEventListener('change', updateAssigneeSummary);
        });
    }

    if (priority_picker) {
        priority_picker.querySelectorAll('input[name="priority"]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                updatePriorityLabel(radio);
                priority_picker.open = false;
            });
        });

        updatePriorityLabel(priority_picker.querySelector('input[name="priority"]:checked'));
    }

    if (date_picker) {
        due_date_input.addEventListener('input', updateDueDateClearButton);
        due_date_input.addEventListener('change', updateDueDateClearButton);
        clear_date_button.addEventListener('click', function () {
            due_date_input.value = '';
            updateDueDateClearButton();
        });
        updateDueDateClearButton();
    }

    document.addEventListener('click', function (event) {
        if (picker_page.contains(event.target)
            && !event.target.closest('details.task-create-picker, details.task-assignee-picker')) {
            closeOtherPickers(null);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }

        var open_picker = picker_page.querySelector('details.task-create-picker[open], details.task-assignee-picker[open]');
        if (open_picker) {
            open_picker.open = false;
            open_picker.querySelector('summary').focus();
        }
    });

    filterPositionOptions();
    if (assignee_search) {
        filterMenu(assignee_search);
    }
    if (project_search) {
        filterMenu(project_search);
    }
    updateAssigneeSummary();
}

function setupCreateDialogFrame(action_dialog, return_path) {
    if (!action_dialog) {
        return;
    }

    var dialog_frame = action_dialog.querySelector('[data-dialog-frame]');

    if (!dialog_frame) {
        return;
    }

    action_dialog.addEventListener('close', function () {
        closeCreateDialogPicker(dialog_frame);
    });

    action_dialog.ownerDocument.addEventListener('click', function (event) {
        var picker_portal = action_dialog.querySelector('.task-create-picker-portal');

        if (!picker_portal
            || !picker_portal.matches(':popover-open')
            || picker_portal.contains(event.target)
            || event.target === dialog_frame) {
            return;
        }

        closeCreateDialogPicker(dialog_frame);
    });

    action_dialog.ownerDocument.addEventListener('keydown', function (event) {
        var picker_portal = action_dialog.querySelector('.task-create-picker-portal');

        if (event.key !== 'Escape'
            || !picker_portal
            || !picker_portal.matches(':popover-open')) {
            return;
        }

        event.preventDefault();

        try {
            var frame_document = dialog_frame.contentDocument;
            var open_picker = frame_document.querySelector(
                'details.task-create-picker[open], details.task-assignee-picker[open]'
            );
            closeCreateDialogPicker(dialog_frame);

            if (open_picker) {
                open_picker.querySelector('summary').focus();
            }
        } catch (error) {
            // Ignore content that does not share this app's origin.
        }
    });

    dialog_frame.addEventListener('load', function () {
        restoreCreateDialogPickerMenus(dialog_frame);
        resizeCreateDialogFrame(dialog_frame);
        if (return_path) {
            closeDialogOnListReturn(action_dialog, dialog_frame, return_path);
        }

        try {
            var frame_document = dialog_frame.contentDocument;
            frame_document.querySelectorAll('details.task-create-picker, details.task-assignee-picker').forEach(function (picker) {
                picker.addEventListener('toggle', function () {
                    window.requestAnimationFrame(function () {
                        if (picker.open) {
                            openCreateDialogPickerMenu(action_dialog, dialog_frame, picker);
                        } else {
                            restoreCreateDialogPickerMenus(dialog_frame);
                        }

                        resizeCreateDialogFrame(dialog_frame);
                        repositionCreateDialogPickerMenu(dialog_frame);
                    });
                });
            });

            var task_create_form = frame_document.querySelector(
                '.task-create-task-modal-page .task-create-form'
            );
            if (task_create_form) {
                task_create_form.addEventListener('submit', function () {
                    restoreCreateDialogPickerMenus(dialog_frame);
                });
            }

            frame_document.addEventListener('input', function () {
                window.requestAnimationFrame(function () {
                    resizeCreateDialogFrame(dialog_frame);
                });
            });
        } catch (error) {
            // Ignore content that does not share this app's origin.
        }
    });

    window.addEventListener('resize', function () {
        resizeCreateDialogFrame(dialog_frame);
        repositionCreateDialogPickerMenu(dialog_frame);
    });
}

document.addEventListener('DOMContentLoaded', function () {
    setupTaskFilterPickers();
    setupTaskCreatePickers();

    document.querySelectorAll('.task-attachment-file-input').forEach(function (file_input) {
        file_input.addEventListener('change', function () {
            if (file_input.files.length > 0) {
                file_input.form.requestSubmit();
            }
        });
    });

    document.querySelectorAll('.user-search-form .task-search-input').forEach(function (search_input) {
        search_input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                search_input.form.requestSubmit();
            }
        });
    });

    document.querySelectorAll('dialog[data-open-on-load]').forEach(function (action_dialog) {
        if (typeof action_dialog.showModal === 'function') {
            action_dialog.showModal();
        }
    });

    var task_dialog = document.getElementById('new-task-dialog');
    var task_view_dialog = document.getElementById('task-view-dialog');
    setupCreateDialogFrame(profile_edit_popover, null);
    setupCreateDialogFrame(task_dialog, '/pages/tasks/index.php');
    setupCreateDialogFrame(document.getElementById('edit-task-dialog'), '/pages/tasks/index.php');
    setupCreateDialogFrame(document.getElementById('new-project-dialog'), '/pages/projects/index.php');
    setupCreateDialogFrame(document.getElementById('edit-project-dialog'), '/pages/projects/index.php');

    if (task_view_dialog) {
        var task_view_frame = task_view_dialog.querySelector('[data-dialog-frame]');

        if (task_view_frame) {
            var admin_override_dialog = document.getElementById('admin-review-override-dialog');
            var project_name = task_view_dialog.querySelector('[data-task-project-name]');
            var header_edit_link = task_view_dialog.querySelector('[data-task-header-edit]');
            var header_submit_button = task_view_dialog.querySelector('[data-task-header-submit]');
            var header_start_button = task_view_dialog.querySelector('[data-task-header-start]');
            var header_unsubmit_button = task_view_dialog.querySelector('[data-task-header-unsubmit]');
            var header_approve_button = task_view_dialog.querySelector('[data-task-header-approve]');

            function openAdminReviewOverride(task_id, action, reason) {
                if (!admin_override_dialog) {
                    return;
                }

                var form = admin_override_dialog.querySelector('form[data-admin-review-form]');
                var task_id_field = form.querySelector('[name="id"]');
                var action_field = form.querySelector('[name="action"]');
                var title = admin_override_dialog.querySelector('[data-override-title]');
                var notice = admin_override_dialog.querySelector('[data-override-notice]');
                var return_note = form.querySelector('[name="reason"]');
                var submit_button = admin_override_dialog.querySelector('[data-override-submit]');

                task_id_field.value = task_id;
                action_field.value = action;
                title.textContent = action === 'approve' ? 'Approve work as Admin?' : 'Return work as Admin?';
                submit_button.textContent = action === 'approve' ? 'Approve work' : 'Return to member';
                notice.textContent = action === 'approve'
                    ? 'This approval will be recorded in the Admin override log.'
                    : 'This action will be recorded in the Admin override log. The return note is shared with the member.';
                return_note.value = action === 'return' ? reason : '';

                if (admin_override_dialog.open) {
                    admin_override_dialog.close();
                }

                admin_override_dialog.showModal();
                admin_override_dialog.querySelector('[data-dialog-close]').focus();
            }

            function updateTaskViewHeader() {
                var embedded_view;

                try {
                    embedded_view = task_view_frame.contentDocument.querySelector('.task-view-embedded');
                } catch (error) {
                    return;
                }

                if (!embedded_view) {
                    if (project_name) {
                        project_name.textContent = '';
                    }
                    if (header_edit_link) {
                        header_edit_link.hidden = true;
                    }
                    if (header_submit_button) {
                        header_submit_button.hidden = true;
                        header_submit_button.disabled = true;
                    }
                    if (header_start_button) {
                        header_start_button.hidden = true;
                    }
                    if (header_unsubmit_button) {
                        header_unsubmit_button.hidden = true;
                    }
                    if (header_approve_button) {
                        header_approve_button.hidden = true;
                    }
                    return;
                }

                if (project_name) {
                    project_name.textContent = embedded_view.getAttribute('data-task-project') || '';
                }
                if (header_edit_link) {
                    var edit_url = embedded_view.getAttribute('data-task-edit-url') || '#';
                    header_edit_link.href = edit_url;
                    header_edit_link.setAttribute('data-dialog-src', edit_url + '&modal=1');
                    header_edit_link.hidden = embedded_view.getAttribute('data-task-can-edit') !== 'true';
                }
                if (header_submit_button) {
                    header_submit_button.hidden = embedded_view.getAttribute('data-task-can-submit') !== 'true';
                    header_submit_button.disabled = embedded_view.getAttribute('data-task-has-draft-files') !== 'true';
                }
                if (header_start_button) {
                    header_start_button.hidden = embedded_view.getAttribute('data-task-can-start') !== 'true';
                }
                if (header_unsubmit_button) {
                    header_unsubmit_button.hidden = embedded_view.getAttribute('data-task-can-unsubmit') !== 'true';
                }
                if (header_approve_button) {
                    header_approve_button.hidden = embedded_view.getAttribute('data-task-can-approve') !== 'true';
                }
            }

            if (header_approve_button) {
                header_approve_button.addEventListener('click', function () {
                    var embedded_view = task_view_frame.contentDocument.querySelector('.task-view-embedded');

                    if (!embedded_view || embedded_view.getAttribute('data-task-can-approve') !== 'true') {
                        return;
                    }

                    var task_id = parseInt(embedded_view.getAttribute('data-task-id'), 10);

                    if (!Number.isInteger(task_id) || task_id < 1) {
                        return;
                    }

                    if (embedded_view.getAttribute('data-task-review-role') === 'admin') {
                        openAdminReviewOverride(task_id, 'approve', '');
                        return;
                    }

                    var manager_approve_form = task_view_frame.contentDocument.querySelector('[data-modal-manager-approve]');
                    if (manager_approve_form) {
                        manager_approve_form.requestSubmit();
                    }
                });
            }

            if (header_start_button) {
                header_start_button.addEventListener('click', function () {
                    var start_form = task_view_frame.contentDocument.querySelector('[data-modal-task-start]');

                    if (start_form) {
                        start_form.requestSubmit();
                    }
                });
            }

            if (header_submit_button) {
                header_submit_button.addEventListener('click', function () {
                    if (header_submit_button.disabled) {
                        return;
                    }

                    var submit_form = task_view_frame.contentDocument.querySelector('[data-modal-member-submit]');

                    if (submit_form) {
                        submit_form.requestSubmit();
                    }
                });
            }

            if (header_unsubmit_button) {
                header_unsubmit_button.addEventListener('click', function () {
                    var unsubmit_form = task_view_frame.contentDocument.querySelector('[data-modal-member-unsubmit]');

                    if (unsubmit_form) {
                        unsubmit_form.requestSubmit();
                    }
                });
            }

            window.addEventListener('message', function (event) {
                if (event.origin !== window.location.origin
                    || event.source !== task_view_frame.contentWindow
                    || !event.data
                    || event.data.type !== 'taskflow:admin-review-override') {
                    return;
                }

                var task_id = parseInt(event.data.taskId, 10);
                var action = event.data.action;

                if (!Number.isInteger(task_id) || task_id < 1 || !['approve', 'return'].includes(action)) {
                    return;
                }

                openAdminReviewOverride(task_id, action, event.data.reason || '');
            });

            task_view_frame.addEventListener('load', function () {
                updateTaskViewHeader();
                closeDialogOnListReturn(task_view_dialog, task_view_frame, '/pages/tasks/index.php');
            });

            var page_params = new URLSearchParams(window.location.search);
            var open_task_id = page_params.get('open_task');

            if (open_task_id && /^[1-9]\d*$/.test(open_task_id)) {
                var task_view_url = new URL(task_view_dialog.getAttribute('data-task-view-url'), window.location.href);
                task_view_url.searchParams.set('id', open_task_id);
                task_view_url.searchParams.set('modal', '1');

                var task_message = page_params.get('task_msg');
                if (task_message) {
                    task_view_url.searchParams.set('msg', task_message);
                }

                task_view_frame.src = task_view_url.toString();
                task_view_dialog.showModal();

                page_params.delete('open_task');
                page_params.delete('task_msg');
                var page_url = new URL(window.location.href);
                page_url.search = page_params.toString();
                window.history.replaceState(null, '', page_url.toString());
            }
        }
    }
});
