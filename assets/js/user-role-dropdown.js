/* FLOATING ROLE & POSITION DROPDOWN PORTAL */
document.addEventListener('DOMContentLoaded', function () {
    var portal = document.querySelector('[data-user-role-portal]');
    var active_dropdown = null;
    var active_menu = null;

    function positionMenu(dropdown, menu) {
        var summary = dropdown.querySelector('summary');
        if (!summary) {
            return;
        }

        var trigger_rect = summary.getBoundingClientRect();
        var menu_rect = menu.getBoundingClientRect();
        var edge_gap = 12;
        var left = Math.max(
            edge_gap,
            Math.min(trigger_rect.left, window.innerWidth - menu_rect.width - edge_gap)
        );
        var top = trigger_rect.bottom + 5;

        if (top + menu_rect.height > window.innerHeight - edge_gap) {
            var top_above_trigger = trigger_rect.top - menu_rect.height - 5;
            top = top_above_trigger >= edge_gap
                ? top_above_trigger
                : Math.max(edge_gap, window.innerHeight - menu_rect.height - edge_gap);
        }

        menu.style.left = left + 'px';
        menu.style.top = top + 'px';
    }

    function restoreMenu() {
        if (!active_menu) {
            active_dropdown = null;
            return;
        }

        if (portal && portal.matches(':popover-open')) {
            portal.hidePopover();
        }

        var original_parent = active_menu._userRoleOriginalParent;
        var original_next_sibling = active_menu._userRoleOriginalNextSibling;
        active_menu.style.position = '';
        active_menu.style.left = '';
        active_menu.style.top = '';

        if (original_parent) {
            if (original_next_sibling && original_next_sibling.parentNode === original_parent) {
                original_parent.insertBefore(active_menu, original_next_sibling);
            } else {
                original_parent.appendChild(active_menu);
            }
        }

        delete active_menu._userRoleOriginalParent;
        delete active_menu._userRoleOriginalNextSibling;
        active_menu = null;
        active_dropdown = null;
    }

    function openMenu(dropdown) {
        if (!portal || typeof portal.showPopover !== 'function') {
            return;
        }

        var menu = dropdown.querySelector('.project-status-menu');
        if (!menu) {
            return;
        }

        if (active_dropdown && active_dropdown !== dropdown) {
            active_dropdown.open = false;
            restoreMenu();
        }

        active_dropdown = dropdown;
        active_menu = menu;
        menu._userRoleOriginalParent = dropdown;
        menu._userRoleOriginalNextSibling = menu.nextSibling;
        menu.style.position = 'fixed';
        menu.style.left = '0';
        menu.style.top = '0';
        portal.appendChild(menu);
        portal.showPopover();
        positionMenu(dropdown, menu);

        var selected_option = menu.querySelector('[aria-current="true"]')
            || menu.querySelector('[data-role-option]');
        if (selected_option) {
            selected_option.focus();
        }
    }

    document.querySelectorAll('[data-user-role-dropdown]').forEach(function (dropdown) {
        var control = dropdown.parentElement;
        var select = control.querySelector('[data-user-role-select]');
        var label = dropdown.querySelector('[data-role-label]');
        var options = dropdown.querySelectorAll('[data-role-option]');
        var summary = dropdown.querySelector('summary');

        if (!select || !label || !summary || options.length === 0) {
            return;
        }

        if (!portal || typeof portal.showPopover !== 'function') {
            return;
        }

        select.hidden = true;
        dropdown.hidden = false;

        dropdown.addEventListener('toggle', function () {
            if (dropdown.open) {
                openMenu(dropdown);
            } else if (active_dropdown === dropdown) {
                restoreMenu();
            }
        });

        options.forEach(function (option) {
            option.addEventListener('click', function () {
                var role = option.getAttribute('data-role-value');
                var selected_option = null;

                for (var index = 0; index < select.options.length; index++) {
                    if (select.options[index].value === role) {
                        selected_option = select.options[index];
                        break;
                    }
                }

                if (!selected_option) {
                    return;
                }

                select.value = role;
                label.textContent = selected_option.textContent.trim();

                options.forEach(function (other_option) {
                    if (other_option === option) {
                        other_option.setAttribute('aria-current', 'true');
                    } else {
                        other_option.removeAttribute('aria-current');
                    }
                });

                dropdown.open = false;
                restoreMenu();
                summary.focus();
            });
        });
    });

    document.addEventListener('click', function (event) {
        if (active_dropdown
            && !active_dropdown.contains(event.target)
            && !portal.contains(event.target)) {
            active_dropdown.open = false;
            restoreMenu();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && active_dropdown) {
            var summary = active_dropdown.querySelector('summary');
            active_dropdown.open = false;
            restoreMenu();
            summary.focus();
        }
    });

    window.addEventListener('resize', function () {
        if (active_dropdown && active_menu) {
            positionMenu(active_dropdown, active_menu);
        }
    });

    window.addEventListener('scroll', function () {
        if (active_dropdown && active_menu) {
            positionMenu(active_dropdown, active_menu);
        }
    }, true);
});
