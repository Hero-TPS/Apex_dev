// assets/js/month-nav.js
// Next / Prev month without reloading the page, like the day buttons on the Bookings index. The month name changes at
// once; the figures load once the tapping stops, so months passed over are not loaded. Tapping the month name opens a
// month picker. The figures are the #monthBody of the same page for ?month=YYYY-MM. Without JavaScript the buttons
// are plain links.
// Markup: renderMonthNav() in includes/helpers.php. Used by: Financial Summary, Compare to Last Year, Uber
// Reports, Fuel Reports.
(function () {
    'use strict';

    var nav = document.getElementById('monthNav');
    var body = document.getElementById('monthBody');
    if (!nav || !body || !window.fetch || !window.DOMParser) return;

    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October',
        'November', 'December'];
    var LOAD_DELAY = 350; // ms after the last tap

    var prev = document.getElementById('prevMonthBtn');
    var next = document.getElementById('nextMonthBtn');
    var picker = document.getElementById('monthPicker');
    var note = document.getElementById('monthNote');
    var first = nav.dataset.first;
    var last = nav.dataset.last;
    var today = nav.dataset.today;
    var current = nav.dataset.month;
    var timer = null;
    var loading = false;

    function shifted(month, by) {
        var p = month.split('-');
        var d = new Date(+p[0], +p[1] - 1 + by, 1);
        return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2);
    }

    function monthName(month) {
        return MONTHS[+month.split('-')[1] - 1];
    }

    function address(month) {
        return window.location.pathname + (month === today ? '' : '?month=' + month);
    }

    function button(link, month, text) {
        var shown = month >= first && month <= last;
        link.style.display = shown ? '' : 'none';
        link.href = '?month=' + month;
        link.textContent = text;
    }

    function show(month) {
        if (month < first) month = first;
        if (month > last) month = last;
        if (month === current) {
            picker.value = current;
            return;
        }
        current = month;
        document.getElementById('monthLabel').textContent = monthName(month) + ' ' + month.split('-')[0];
        button(prev, shifted(month, -1), '← ' + monthName(shifted(month, -1)).slice(0, 3));
        button(next, shifted(month, 1), monthName(shifted(month, 1)).slice(0, 3) + ' →');
        picker.value = month;
        if (note) note.textContent = 'Loading…';
        body.classList.add('at-month-loading');
        history.replaceState(null, '', address(month));
        clearTimeout(timer);
        timer = setTimeout(load, LOAD_DELAY);
    }

    // One request at a time; if the month changed meanwhile, that answer is dropped and the new month is loaded
    function load() {
        timer = null;
        if (loading) return;
        loading = true;
        var month = current;
        fetch(window.location.pathname + '?month=' + month, { credentials: 'same-origin' }).then(function (res) {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.text();
        }).then(function (html) {
            loading = false;
            if (month !== current) {
                if (timer === null) load();
                return;
            }
            var page = new DOMParser().parseFromString(html, 'text/html');
            var fresh = page.getElementById('monthBody');
            if (!fresh) { // for example the login page
                window.location.href = address(month);
                return;
            }
            body.innerHTML = fresh.innerHTML;
            body.classList.remove('at-month-loading');
            var freshNote = page.getElementById('monthNote');
            if (note) note.textContent = freshNote ? freshNote.textContent : '';
        }).catch(function (err) {
            loading = false;
            if (month !== current) {
                if (timer === null) load();
                return;
            }
            if (window.logJsError) window.logJsError('error', 'Month could not be loaded: ' + err.message, { month: month });
            if (note) note.textContent = '';
            body.classList.remove('at-month-loading');
            body.innerHTML = '<p class="error-message">Could not load this month. <a href="' + address(month) + '">Try again</a></p>';
        });
    }

    prev.addEventListener('click', function (e) { e.preventDefault(); show(shifted(current, -1)); });
    next.addEventListener('click', function (e) { e.preventDefault(); show(shifted(current, 1)); });
    picker.addEventListener('change', function () {
        if (/^\d{4}-\d{2}$/.test(this.value)) show(this.value);
    });
    picker.addEventListener('click', function () {
        try { this.showPicker(); } catch (e) { /* older browsers open it themselves */ }
    });
})();
