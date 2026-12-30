// assets/js/bottom-bar.js
// The Menu button of the floating bottom bar (navRenderBottomBar() in includes/nav.php): opens the panel with
// every page. The panel closes on a tap outside, Escape, or the phone's Back button.
// Loaded site-wide via includes/footer.php.
(function () {
    'use strict';

    var button = document.getElementById('atBarMenu');
    var panel = document.getElementById('atBarPanel');
    var shade = document.getElementById('atBarShade');

    // While the panel is open, a history entry is added so Back closes it instead of leaving the page.
    var historyPushed = false;

    function show(open) {
        panel.hidden = shade.hidden = !open;
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    function openPanel() {
        show(true);
        history.pushState({ atBarMenu: true }, '');
        historyPushed = true;
        var here = panel.querySelector('.at-bar-here');
        if (here) {
            here.scrollIntoView({ block: 'nearest' });
        }
    }

    function closePanel() {
        show(false);
        if (historyPushed) {
            historyPushed = false;
            history.back();
        }
    }

    button.addEventListener('click', function () {
        if (!panel.hidden) {
            closePanel();
        } else if (document.querySelector('.bc-drop.bc-open')) {
            // This tap also closes the open breadcrumb list, which steps back in the history first.
            setTimeout(openPanel, 100);
        } else {
            openPanel();
        }
    });

    shade.addEventListener('click', closePanel);

    // One section open at a time.
    panel.addEventListener('click', function (e) {
        var section = e.target.closest('.at-bar-section');
        if (!section) {
            return;
        }
        var willOpen = section.getAttribute('aria-expanded') !== 'true';
        panel.querySelectorAll('.at-bar-section').forEach(function (other) {
            var open = other === section && willOpen;
            other.setAttribute('aria-expanded', open ? 'true' : 'false');
            other.nextElementSibling.hidden = !open;
        });
        if (willOpen) {
            section.nextElementSibling.scrollIntoView({ block: 'nearest' });
            section.scrollIntoView({ block: 'nearest' });
        }
    });

    // A link in the panel or on the bar: replace the extra history entry, so Back from the next page returns here, once.
    document.addEventListener('click', function (e) {
        var link = e.target.closest('.at-bar-panel a, .at-bar a');
        if (link && historyPushed && !e.ctrlKey && !e.metaKey && !e.shiftKey && e.button === 0) {
            e.preventDefault();
            historyPushed = false;
            location.replace(link.href);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !panel.hidden) {
            closePanel();
        }
    });

    window.addEventListener('popstate', function () {
        if (historyPushed) {
            historyPushed = false;
            show(false);
        }
    });

    // Coming back to this page from the browser cache: start with the panel closed.
    window.addEventListener('pageshow', function () {
        historyPushed = false;
        show(false);
    });
})();
