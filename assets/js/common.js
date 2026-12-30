// assets/js/common.js
// Small helpers shared by the intranet pages. Loaded by includes/header.php before any page script, so a page
// uses these directly and never keeps its own copy.

/** Text made safe for HTML, both between tags and inside a quoted attribute. null and undefined become ''. */
function escapeHtml(value) {
    return String(value === null || value === undefined ? '' : value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

/**
 * An amount in rand, the same as formatMoney() in includes/helpers.php: "R1 500", "R1 500.50" or "-R200".
 * The space is a non-breaking one, so an amount never splits over two lines.
 */
function formatMoney(amount) {
    var cents = Math.round((parseFloat(amount) || 0) * 100);
    var parts = (Math.abs(cents) / 100).toFixed(2).split('.');
    return (cents < 0 ? '-' : '') + 'R' + parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0') +
        (parts[1] === '00' ? '' : '.' + parts[1]);
}

/** DD/MM/YYYY HH:MM from a database date and time ("2026-12-30 09:05:00"); '' stays ''. */
function formatDateTime(value) {
    var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}:\d{2}))?/.exec(value || '');
    return m ? m[3] + '/' + m[2] + '/' + m[1] + (m[4] ? ' ' + m[4] : '') : String(value || '');
}

/** DD/MM/YYYY from a Date. */
function formatDate(date) {
    return ('0' + date.getDate()).slice(-2) + '/' + ('0' + (date.getMonth() + 1)).slice(-2) + '/' + date.getFullYear();
}

/**
 * Green (type 'success') or red message that fades out by itself.
 * area: jQuery element whose content it replaces; without one it goes above the page's month summary.
 */
function showNotification(message, type, area, milliseconds) {
    var box = $('<div class="' + (type === 'success' ? 'success-message' : 'error-message') + '">' + message + '</div>');
    if (area) {
        area.html(box);
    } else {
        $('.financial-dashboard').before(box);
    }
    setTimeout(function () {
        box.fadeOut(function () { $(this).remove(); });
    }, milliseconds || 5000);
}

/**
 * The site's own pop-up, used by askConfirm() and showAlert() below in place of the browser's boxes.
 * buttons: [[text, colour class of .page-action-btn, answer], ...]; the last one gets the focus.
 * Returns a promise with the answer of the button; Escape or a tap beside the box answers null.
 */
function openDialog(message, buttons, copyText) {
    return new Promise(function (resolve) {
        var before = document.activeElement;
        var overlay = $('<div class="modal-overlay at-dialog" role="dialog" aria-modal="true">');
        var box = $('<div class="modal-content">').append($('<p class="at-dialog-text">').text(message)).appendTo(overlay);
        if (copyText) box.append($('<input type="text" class="at-dialog-copy" readonly>').val(copyText));
        var row = $('<div class="at-dialog-buttons">').appendTo(box);

        function close(answer) {
            $(document).off('keydown.atDialog');
            overlay.remove();
            if (before && before.focus) before.focus({ preventScroll: true });
            resolve(answer);
        }
        buttons.forEach(function (b) {
            $('<button type="button" class="page-action-btn">').addClass(b[1]).text(b[0])
                .on('click', function () { close(b[2]); }).appendTo(row);
        });
        overlay.on('click', function (e) {
            e.stopPropagation(); // menus and lists of the page stay as they are
            if (e.target === this) close(null);
        });
        $(document).on('keydown.atDialog', function (e) {
            if (e.key === 'Escape') close(null);
        });
        overlay.appendTo('body').css('display', 'flex');
        if (copyText) box.find('.at-dialog-copy').trigger('focus').trigger('select');
        else row.find('button:last').trigger('focus');
    });
}

/**
 * Asks before something happens: if (!await askConfirm('Delete this fuel log?', 'Delete', 'delete')) return;
 * yes is the text of the button that goes ahead, colour its class (delete for red, save for green, confirm for
 * orange), no the text of the other one. Answers true, false, or null when closed without choosing.
 */
function askConfirm(message, yes, colour, no) {
    return openDialog(message, [[no || 'Cancel', 'back', false], [yes || 'OK', colour || 'primary', true]]);
}

/** A message with an OK button. copyText: a link or text shown in a field, ready to copy. */
function showAlert(message, copyText) {
    return openDialog(message, [['OK', 'primary', true]], copyText);
}
