// assets/js/whatsapp-preview.js
// Every WhatsApp message the intranet sends is shown in a preview popup first. Nothing happens
// (no WhatsApp tab, no log entry, no "confirmed" mark) until "Send to WhatsApp" is pressed.
//   - Links: any click on a wa.me link with a text, or on an element with class at-wa-preview whose
//     wa.me link is in data-wa-url (on itself or a parent), is stopped and previewed. "Send to
//     WhatsApp" then repeats the click, so the page's own handlers (logging, mark confirmed) run as before.
//   - Messages built on request (combined messages, Uber report): the page calls
//     window.atWaPreview({ text, url or title, onSend }) itself; onSend runs inside the Send tap,
//     so it may open a tab.
// Blank messages (a wa.me link without text) open straight away: there is nothing to preview.
// Loaded site-wide via includes/header.php. Styles: assets/css/modules/whatsapp.css (at-wa-preview-*).
(function () {
    'use strict';

    var overlay = null;
    var pending = null;

    function build() {
        overlay = document.createElement('div');
        overlay.className = 'modal-overlay at-wa-preview-overlay';
        overlay.innerHTML =
            '<div class="modal-content at-wa-preview-content" role="dialog" aria-modal="true" aria-labelledby="atWaPreviewTitle">' +
            '<h3 id="atWaPreviewTitle" class="at-wa-preview-title"></h3>' +
            '<div class="at-wa-preview-to"></div>' +
            '<div class="at-wa-preview-text"></div>' +
            '<div class="at-wa-preview-notice"></div>' +
            '<div class="at-wa-preview-buttons">' +
            '<button type="button" class="page-action-btn whatsapp at-wa-preview-send">💬 Send to WhatsApp</button>' +
            '<button type="button" class="page-action-btn back at-wa-preview-back">Back</button>' +
            '</div></div>';
        document.body.appendChild(overlay);

        overlay.querySelector('.at-wa-preview-send').addEventListener('click', function () {
            var p = pending;
            close(false);
            if (p && p.onSend) {
                p.onSend();
            }
        });
        overlay.querySelector('.at-wa-preview-back').addEventListener('click', function () { close(true); });
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) {
                close(true);
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && overlay.style.display === 'flex') {
                close(true);
            }
        });
    }

    function close(cancelled) {
        if (overlay) {
            overlay.style.display = 'none';
        }
        var p = pending;
        pending = null;
        if (cancelled && p && p.onBack) {
            p.onBack();
        }
    }

    // The number a wa.me link goes to, as the digits in the link with a +
    function phoneFromUrl(url) {
        var m = /wa\.me\/(\d+)/.exec(url || '');
        return m ? '+' + m[1] : '';
    }

    function textFromUrl(url) {
        try {
            return new URL(url, window.location.href).searchParams.get('text') || '';
        } catch (e) {
            return '';
        }
    }

    // opts: text (or url to read it from), url (for the number), title, onSend, onBack
    window.atWaPreview = function (opts) {
        if (!overlay) {
            build();
        }
        pending = opts;
        var text = opts.text !== undefined && opts.text !== null ? String(opts.text) : textFromUrl(opts.url);
        var phone = phoneFromUrl(opts.url);
        overlay.querySelector('.at-wa-preview-title').textContent = opts.title || 'WhatsApp preview';
        var to = overlay.querySelector('.at-wa-preview-to');
        to.textContent = phone ? 'To ' + phone : '';
        to.hidden = !phone;
        overlay.querySelector('.at-wa-preview-text').textContent = text;
        overlay.querySelector('.at-wa-preview-notice').textContent = '';
        overlay.style.display = 'flex';
        overlay.querySelector('.at-wa-preview-send').focus();
    };

    // Links: stop the click, preview, and repeat it on Send
    document.addEventListener('click', function (e) {
        var el = e.target.closest('a[href*="wa.me/"], .at-wa-preview');
        if (!el || (overlay && overlay.contains(el))) {
            return;
        }
        if (el.getAttribute('data-wa-preview-ok') === '1') {
            el.removeAttribute('data-wa-preview-ok');
            return;
        }

        var url = el.getAttribute('href') || '';
        if (url.indexOf('wa.me/') === -1) {
            var holder = el.hasAttribute('data-wa-url') ? el : el.closest('[data-wa-url]');
            url = holder ? holder.getAttribute('data-wa-url') || '' : '';
        }
        if (textFromUrl(url) === '') {
            return; // blank message: open WhatsApp straight away
        }

        e.preventDefault();
        e.stopImmediatePropagation();
        window.atWaPreview({
            url: url,
            title: (el.textContent || '').replace(/\s+/g, ' ').trim() || 'WhatsApp preview',
            onSend: function () {
                el.setAttribute('data-wa-preview-ok', '1');
                el.click();
            }
        });
    }, true);
})();
