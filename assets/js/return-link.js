// assets/js/return-link.js
// A link marked data-return (an Edit link) carries the page you are on as ?return=, so the edit page
// can send you back here after Save. It is added at the moment of the tap, so a page that changes its
// own address without reloading (the Bookings day view) returns you to the day you were looking at.
// The edit page reads it with returnUrl() in includes/helpers.php.
(function () {
    'use strict';

    // Also used by pages that open an edit page from script (the Dashboard's today list).
    window.withReturn = function (href) {
        var url = new URL(href, window.location.href);
        url.searchParams.set('return', window.location.pathname + window.location.search);
        return url.toString();
    };

    function addReturn(e) {
        var link = e.target.closest ? e.target.closest('a[data-return]') : null;
        if (link) {
            link.href = window.withReturn(link.href);
        }
    }

    // auxclick covers a middle-click into a new tab.
    document.addEventListener('click', addReturn, true);
    document.addEventListener('auxclick', addReturn, true);
})();
