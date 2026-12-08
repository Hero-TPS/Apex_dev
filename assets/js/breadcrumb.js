// assets/js/breadcrumb.js
// Breadcrumb dropdowns. Markup comes from buildBreadcrumb() / navRenderHomeMenu() in includes/.
// - Section ▾: opens in place on click or tap; on a computer it also opens on hover (CSS).
// - Home: on a computer, hovering opens the full menu and hovering a section flies its pages out
//   (CSS), while clicking Home or a section follows the link. On a touch screen, tapping Home opens
//   the menu and tapping a section opens its pages underneath.
// Any open list closes on a tap outside, Escape, or the phone's Back button.
// The breadcrumb is sticky (CSS); it gets bc-stuck while pinned to the top of the screen, for its shadow.
// Loaded site-wide via includes/header.php.
(function () {
    'use strict';

    var hoverDevice = window.matchMedia('(hover: hover) and (pointer: fine)');

    // While a dropdown is open, a history entry is added so Back closes it instead of leaving the page.
    var historyPushed = false;

    function openDrop() {
        return document.querySelector('.bc-drop.bc-open');
    }

    // The Home menu is position: fixed (so the page container can't clip it); place it at its button.
    function placeHomeMenu(drop) {
        var menu = drop.querySelector('.bc-menu');
        var toggle = drop.querySelector('.bc-toggle');
        if (!menu || !toggle) {
            return;
        }
        var rect = toggle.getBoundingClientRect();
        menu.style.left = Math.max(rect.left, 8) + 'px';
        menu.style.top = (rect.bottom + 4) + 'px';
        menu.style.maxHeight = hoverDevice.matches ? '' : Math.max(window.innerHeight - rect.bottom - 12, 150) + 'px';
    }

    // The page container clips overflow, so keep a section list inside it (and on screen); it scrolls if longer.
    function fitMenu(drop, menu) {
        var bar = drop.closest('.breadcrumb');
        var box = drop.closest('.container') || document.body;
        if (!bar) {
            return;
        }
        var barRect = bar.getBoundingClientRect();
        var boxRect = box.getBoundingClientRect();
        var space = Math.min(boxRect.bottom, window.innerHeight) - barRect.bottom;
        menu.style.maxHeight = Math.max(space - 8, 150) + 'px';
    }

    function setOpen(drop, open) {
        var menu = drop.querySelector('.bc-menu');
        var toggle = drop.querySelector('.bc-toggle');
        drop.classList.toggle('bc-open', open);
        if (menu) {
            menu.hidden = !open;
            if (open) {
                if (drop.classList.contains('bc-home')) {
                    placeHomeMenu(drop);
                } else {
                    fitMenu(drop, menu);
                }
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

    // A tap or pen counts as touch even on a device that also reports a mouse.
    function isTouchClick(e) {
        return e.pointerType ? e.pointerType !== 'mouse' : !hoverDevice.matches;
    }

    document.addEventListener('click', function (e) {
        var toggle = e.target.closest('.bc-toggle');
        if (toggle) {
            var drop = toggle.closest('.bc-drop');
            // On a computer Home opens on hover, so a click goes to the Dashboard.
            if (drop.classList.contains('bc-home') && !isTouchClick(e)) {
                return;
            }
            e.preventDefault();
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

        // Touch: a section in the Home menu opens its pages underneath (one section at a time).
        var secToggle = e.target.closest('.bc-sec-toggle');
        if (secToggle && isTouchClick(e)) {
            e.preventDefault();
            var sec = secToggle.closest('.bc-sec');
            var willOpen = !sec.classList.contains('bc-sec-open');
            sec.parentNode.querySelectorAll('.bc-sec-open').forEach(function (other) {
                other.classList.remove('bc-sec-open');
                other.querySelector('.bc-sec-toggle').setAttribute('aria-expanded', 'false');
            });
            sec.classList.toggle('bc-sec-open', willOpen);
            secToggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            if (willOpen) {
                sec.scrollIntoView({ block: 'nearest' });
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

    // Computer: size each list as the mouse comes onto its button (CSS shows it on hover).
    document.querySelectorAll('.bc-drop').forEach(function (drop) {
        drop.addEventListener('mouseenter', function () {
            if (!hoverDevice.matches) {
                return;
            }
            if (drop.classList.contains('bc-home')) {
                placeHomeMenu(drop);
            } else {
                var menu = drop.querySelector('.bc-menu');
                if (menu) {
                    fitMenu(drop, menu);
                }
            }
        });
    });

    // Shadow under the breadcrumb only while it is pinned to the top (page scrolled past where it sits).
    var bar = document.querySelector('.breadcrumb');
    function markStuck() {
        if (bar) {
            bar.classList.toggle('bc-stuck', bar.getBoundingClientRect().top <= 0 && window.scrollY > 0);
        }
    }
    markStuck();

    // Keep an open Home menu attached to its button when the page scrolls or the screen turns.
    function reposition() {
        markStuck();
        var drop = openDrop();
        if (drop && drop.classList.contains('bc-home')) {
            placeHomeMenu(drop);
        }
    }
    window.addEventListener('scroll', reposition, { passive: true });
    window.addEventListener('resize', reposition);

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
