// assets/js/breadcrumb.js
// Breadcrumb dropdowns (Home ▾ and the section ▾): open in place on tap, close on a tap outside,
// Escape, or the phone's Back button. Markup comes from buildBreadcrumb() in includes/helpers.php.
// Loaded site-wide via includes/header.php.
(function () {
    'use strict';

    // While a dropdown is open, a history entry is added so Back closes it instead of leaving the page.
    var historyPushed = false;

    function openDrop() {
        return document.querySelector('.bc-drop.bc-open');
    }

    // The page container clips overflow, so keep the open list inside it (and on screen); it scrolls if longer.
    function fitMenu(drop, menu) {
        var bar = drop.closest('.breadcrumb');
        var box = drop.closest('.container') || document.body;
        if (!bar) {
            return;
        }
        var barRect = bar.getBoundingClientRect();
        var boxRect = box.getBoundingClientRect();
        var space = bar.classList.contains('breadcrumb-footer')
            ? barRect.top - Math.max(boxRect.top, 0)
            : Math.min(boxRect.bottom, window.innerHeight) - barRect.bottom;
        menu.style.maxHeight = Math.max(space - 8, 150) + 'px';
    }

    function setOpen(drop, open) {
        var menu = drop.querySelector('.bc-menu');
        var toggle = drop.querySelector('.bc-toggle');
        drop.classList.toggle('bc-open', open);
        if (menu) {
            menu.hidden = !open;
            if (open) {
                fitMenu(drop, menu);
            }
        }
        if (toggle) {
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    // fromHistory: the close came from Back, so the added history entry is already gone.
    function closeAll(fromHistory) {
        var drop = openDrop();
        if (drop) {
            setOpen(drop, false);
        }
        if (historyPushed) {
            historyPushed = false;
            if (!fromHistory) {
                history.back();
            }
        }
    }

    document.addEventListener('click', function (e) {
        var toggle = e.target.closest('.bc-toggle');
        if (toggle) {
            var drop = toggle.closest('.bc-drop');
            var wasOpen = drop.classList.contains('bc-open');
            var current = openDrop();
            if (current && current !== drop) {
                setOpen(current, false);
            }
            if (wasOpen) {
                closeAll(false);
                return;
            }
            setOpen(drop, true);
            if (!historyPushed) {
                history.pushState({ bcDropdown: true }, '');
                historyPushed = true;
            }
            return;
        }

        var link = e.target.closest('.bc-menu a');
        if (link) {
            // Replace the extra history entry so Back from the next page returns here, once.
            if (historyPushed && !e.ctrlKey && !e.metaKey && !e.shiftKey && e.button === 0) {
                e.preventDefault();
                historyPushed = false;
                location.replace(link.href);
            }
            return;
        }

        if (!e.target.closest('.bc-menu')) {
            closeAll(false);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeAll(false);
        }
    });

    window.addEventListener('popstate', function () {
        if (historyPushed) {
            closeAll(true);
        }
    });

    // Coming back to this page from the browser cache: start with everything closed.
    window.addEventListener('pageshow', function () {
        historyPushed = false;
        var drop = openDrop();
        if (drop) {
            setOpen(drop, false);
        }
    });
})();
