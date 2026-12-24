// assets/js/whatsapp-menu.js
// Behaviour for the WhatsApp dropdown menu: open / close, and log the message when one is sent.
// Markup comes from renderWhatsAppMenu() in modules/WhatsApp/helpers.php (and the same markup
// built in JS in modules/Clients/index.php, and by atBuildBookingWaMenu() below for the Bookings index and the
// Dashboard). Loaded site-wide via includes/header.php.
(function () {
    'use strict';

    function esc(text) {
        return String(text === null || text === undefined ? '' : text)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    // The dropdown has something to send: the client's number, or a message with its own (a passenger's).
    // booking is a row from the Bookings API list (client_phone, wa_messages, id, contact_id).
    window.atWaHasTarget = function (booking) {
        return !!booking.client_phone || (booking.wa_messages || []).some(function (m) { return !!m.phone; });
    };

    // WhatsApp dropdown for a booking. Same markup as renderWhatsAppMenu() in modules/WhatsApp/helpers.php
    // (the booking page): client messages, a blank message to the client, then each section ("To passenger")
    // under its heading, sent to that message's own number. buttonClass styles the toggle button.
    // Used by: modules/Bookings/index.php, dashboard/index.php
    window.atBuildBookingWaMenu = function (booking, buttonClass) {
        var ids = ' data-booking-id="' + booking.id + '" data-contact-id="' + booking.contact_id + '"';

        function waItem(m) {
            var phone = m.phone || booking.client_phone;
            if (!phone) { return ''; }
            var url = 'https://wa.me/' + phone;
            if (m.text) {
                url += '?text=' + encodeURIComponent(m.text);
            } else if (!m.blank) {
                return ''; // e.g. bank details not filled in yet: nothing to send
            }
            // A tomorrow reminder to the client marks the booking confirmed when sent
            var confirm = m.confirm ? ' data-wa-confirm="1"' : '';
            var note = m.note ? '<small class="at-wa-menu-note">' + esc(m.note) + '</small>' : '';
            return '<a class="at-wa-menu-item' + (m.confirm ? ' at-wa-menu-item--reminder' : '') + '" target="_blank" rel="noopener" href="' + url + '"' +
                ' data-wa-key="' + esc(m.key) + '" data-wa-msg="' + esc(m.text || '') + '"' + confirm + ids + '>' + esc(m.label) + note + '</a>';
        }

        var items = '';
        var sections = {};
        var sectionOrder = [];
        (booking.wa_messages || []).forEach(function (m) {
            if (m.section) {
                if (!sections[m.section]) { sections[m.section] = []; sectionOrder.push(m.section); }
                sections[m.section].push(m);
            } else {
                items += waItem(m);
            }
        });
        if (booking.client_phone) {
            items += waItem({ key: 'message', label: 'Blank message', text: '', blank: true });
        }
        sectionOrder.forEach(function (heading) {
            var sectionItems = '';
            sections[heading].forEach(function (m) { sectionItems += waItem(m); });
            if (sectionItems) {
                items += '<div class="at-wa-menu-heading">' + esc(heading) + '</div>' + sectionItems;
            }
        });
        return '<div class="at-wa-menu"><button type="button" class="' + (buttonClass || '') + ' at-wa-menu-toggle"' +
            ' aria-haspopup="true" aria-expanded="false">WhatsApp ▾</button>' +
            '<div class="at-wa-menu-list" hidden>' + items + '</div></div>';
    };

    function closeAll(except) {
        document.querySelectorAll('.at-wa-menu').forEach(function (menu) {
            if (menu === except) {
                return;
            }
            var list = menu.querySelector('.at-wa-menu-list');
            var toggle = menu.querySelector('.at-wa-menu-toggle');
            if (list) {
                list.hidden = true;
            }
            if (toggle) {
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // Records the send in whatsapp_log (shown under Message History). A blank message has
    // nothing to record, and the log API rejects empty content.
    function logSend(item) {
        var message = item.getAttribute('data-wa-msg') || '';
        if (message === '') {
            return;
        }
        window.atLogWaSend({
            booking_id: item.getAttribute('data-booking-id') || '',
            contact_id: item.getAttribute('data-contact-id') || '',
            message_type: item.getAttribute('data-wa-key') || 'message',
            message_content: message
        });
    }

    // entry: booking_id, contact_id, message_type, message_content
    // Also used by: atOfferReview() in assets/js/whatsapp-preview.js
    window.atLogWaSend = function (entry) {
        var body = new URLSearchParams();
        body.append('action', 'log_whatsapp');
        Object.keys(entry).forEach(function (name) { body.append(name, entry[name]); });
        body.append('sent_by', 'user');

        fetch((window.APP_BASE_URL || '') + '/modules/Bookings/api/index.php', {
            method: 'POST',
            body: body,
            credentials: 'same-origin'
        }).catch(function (err) {
            if (window.logJsError) {
                window.logJsError('warning', 'WhatsApp send log failed', { error: String(err) });
            }
        });
    };

    // A tomorrow reminder to the client (data-wa-confirm): marks the booking confirmed, like
    // "Confirm & Send" on the dashboard. That API also records the message in whatsapp_log.
    function markConfirmed(item) {
        var body = new URLSearchParams();
        body.append('action', 'mark_confirmed');
        body.append('id', item.getAttribute('data-booking-id') || '');
        body.append('message_content', item.getAttribute('data-wa-msg') || '');

        fetch((window.APP_BASE_URL || '') + '/modules/Bookings/api/index.php', {
            method: 'POST',
            body: body,
            credentials: 'same-origin'
        }).then(function (res) {
            return res.json();
        }).then(function (data) {
            if (!data || !data.success) {
                return;
            }
            var note = item.querySelector('.at-wa-menu-note');
            if (!note) {
                note = document.createElement('small');
                note.className = 'at-wa-menu-note';
                item.appendChild(note);
            }
            var now = new Date();
            note.textContent = '✅ sent today ' + ('0' + now.getHours()).slice(-2) + ':' + ('0' + now.getMinutes()).slice(-2);
        }).catch(function (err) {
            if (window.logJsError) {
                window.logJsError('warning', 'Tomorrow reminder: mark confirmed failed', { error: String(err) });
            }
        });
    }

    document.addEventListener('click', function (e) {
        var toggle = e.target.closest('.at-wa-menu-toggle');
        if (toggle) {
            var menu = toggle.closest('.at-wa-menu');
            var list = menu.querySelector('.at-wa-menu-list');
            var opening = list.hidden;
            closeAll(menu);
            list.hidden = !opening;
            toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
            return;
        }

        var item = e.target.closest('.at-wa-menu-item');
        if (item) {
            if (item.getAttribute('data-wa-confirm') === '1' && item.getAttribute('data-booking-id')) {
                markConfirmed(item);
            } else {
                logSend(item);
            }
        }
        closeAll(null);
    });
})();
