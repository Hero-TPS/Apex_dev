<?php
// modules/Bookings/index.php
$page_title = 'Bookings';
$page_subtitle = 'Bookings';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
$breadcrumb = buildBreadcrumb([['label' => 'Bookings']]);
include ROOT_DIR . '/includes/header.php';
?>

<!-- Dynamic Heading -->
<h2 id="bookings-heading">Bookings</h2>

<!-- Day view: one day at a time (default today), Prev / Next and a date picker -->
<div id="dayNav" class="at-day-nav">
    <button type="button" id="prevDayBtn" class="page-action-btn back">← Prev</button>
    <label class="at-day-label" title="Pick a date">
        <strong id="dayLabel"></strong>
        <small id="dayDate"></small>
        <input type="date" id="dayPicker" class="at-day-picker" aria-label="Pick a date">
    </label>
    <button type="button" id="nextDayBtn" class="page-action-btn back">Next →</button>
</div>
<div id="dayAddWrap" class="at-day-add">
    <a id="dayAddBtn" href="<?= BASE_URL ?>/modules/Bookings/add.php" class="page-action-btn save">+ Add booking on this day</a>
</div>

<!-- List view (the "View all bookings" list): back to the day view and the Upcoming / All toggle -->
<div id="listTools" style="display: none;">
    <button type="button" id="dayViewBtn" class="page-action-btn back">← Day view</button>
    <button id="toggleBookingsBtn" class="page-action-btn primary">Show All</button>
</div>

<!-- Client search (filters the rows below) and jump to the first upcoming booking -->
<div class="at-bookings-tools" id="searchTools" style="display: none;">
    <input type="search" id="clientSearch" class="at-bookings-search" placeholder="🔍 Search client…" autocomplete="off">
    <button type="button" id="jumpUpcomingBtn" class="page-action-btn" style="display: none;">⬇ Jump to upcoming</button>
</div>

<!-- Notification Area -->
<div id="notification-area"></div>

<!-- Bookings Table -->
<table class="bookings-table at-bookings-index-table">
    <thead>
        <tr>
            <th>Date</th>
            <th>Time</th>
            <th>Client</th>
            <th>Pickup</th>
            <th>Destination</th>
            <th>Cost</th>
            <th>Distance</th>
            <th>Calc. Cost</th>
            <th>Driver</th>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody id="bookings-table-body">
        <!-- Filled by AJAX -->
    </tbody>
</table>

<!-- Shown when the client search matches nothing -->
<div id="search-empty-message" class="no-bookings" style="display: none;">
    <p>No bookings match that client name.</p>
</div>

<!-- No Bookings Message -->
<div id="no-bookings-message" class="no-bookings" style="display: none;">
    <h3 id="no-bookings-heading">📋 No bookings found</h3>
    <p>
        <a href="<?= BASE_URL ?>/modules/Bookings/add.php" class="page-action-btn primary">+ Create a Booking</a>
    </p>
</div>

<!-- Day view: opens the full list -->
<div id="viewAllWrap" class="at-view-all">
    <button type="button" id="viewAllBtn" class="page-action-btn primary">View all bookings</button>
</div>

<!-- Delete Confirmation Modal -->
<div id="deleteConfirmationModal" class="modal-overlay">
    <div class="modal-content">
        <h3>Are you sure?</h3>
        <p>This will permanently delete the booking. This action cannot be undone.</p>
        <div class="modal-buttons">
            <button id="confirmDeleteBtn" class="modal-btn confirm-btn">Yes, Delete</button>
            <button id="cancelDeleteBtn" class="modal-btn cancel-btn">Cancel</button>
        </div>
    </div>
</div>

<script>
    $(document).ready(function () {
        var tableBody = $('#bookings-table-body');
        var noBookingsMessage = $('#no-bookings-message');
        var notificationArea = $('#notification-area');
        var modal = $('#deleteConfirmationModal');
        var bookingIdToDelete = null;
        var showAll = false;
        // 'day' (one day, the default) or 'list' (the full upcoming / all list); kept in the address so
        // coming back from a booking returns to the same day or list
        var params = new URLSearchParams(window.location.search);
        var mode = params.get('view') === 'list' ? 'list' : 'day';
        var currentDay = /^\d{4}-\d{2}-\d{2}$/.test(params.get('date') || '') ? params.get('date') : localToday();
        var overlapsById = {};
        var clientSearch = $('#clientSearch');

        function renderOverlapBadge(booking) {
            if (!booking.overlaps || booking.overlaps.length === 0) return '';
            overlapsById[booking.id] = booking.overlaps;
            return ' <span class="at-overlap-badge" data-booking-id="' + booking.id + '" title="Overlaps with another booking — tap for details">⚠️</span>';
        }

        // Flight number with its Flightradar24 link, under the pickup (same link as "Track Flight" on the booking page)
        function renderFlight(booking) {
            if (!booking.flight_number) return '';
            return '<div class="at-flight-line">✈️ ' + escapeHtml(booking.flight_number) +
                ' <a href="' + escapeHtmlAttr(booking.flightradar_url) + '" target="_blank" rel="noopener" class="map-link">Track Flight</a></div>';
        }

        // Passenger name under the client (only when it is someone other than the client; the API sends '' otherwise)
        function renderPassenger(booking) {
            if (!booking.passenger_name) return '';
            return '<div class="at-passenger-line">Passenger: ' + escapeHtml(booking.passenger_name) + '</div>';
        }

        // The dropdown has something to send: the client's number, or a message with its own (a passenger's)
        function hasWaTarget(booking) {
            return !!booking.client_phone || (booking.wa_messages || []).some(function (m) { return !!m.phone; });
        }

        // WhatsApp dropdown for a booking row. Same markup as renderWhatsAppMenu() in
        // modules/WhatsApp/helpers.php (the booking page): client messages, a blank message to the client,
        // then each section ("To passenger") under its heading, sent to that message's own number.
        // Behaviour and logging live in assets/js/whatsapp-menu.js.
        function buildWaMenu(booking) {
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
                var note = m.note ? '<small class="at-wa-menu-note">' + escapeHtml(m.note) + '</small>' : '';
                return '<a class="at-wa-menu-item' + (m.confirm ? ' at-wa-menu-item--reminder' : '') + '" target="_blank" rel="noopener" href="' + url + '"' +
                    ' data-wa-key="' + escapeHtmlAttr(m.key) + '" data-wa-msg="' + escapeHtmlAttr(m.text || '') + '"' + confirm + ids + '>' + escapeHtml(m.label) + note + '</a>';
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
                    items += '<div class="at-wa-menu-heading">' + escapeHtml(heading) + '</div>' + sectionItems;
                }
            });
            return '<div class="at-wa-menu"><button type="button" class="action-btn whatsapp-btn at-wa-menu-toggle"' +
                ' aria-haspopup="true" aria-expanded="false">WhatsApp ▾</button>' +
                '<div class="at-wa-menu-list" hidden>' + items + '</div></div>';
        }

        // Payment methods for the dropdown under the cost, from PAYMENT_METHODS
        var paymentMethods = <?= json_encode(array_map('paymentMethodBadge', array_combine(array_keys(PAYMENT_METHODS), array_keys(PAYMENT_METHODS)))) ?>;

        function paymentOptions(selected) {
            var html = '';
            $.each(paymentMethods, function (value, label) {
                html += '<option value="' + escapeHtml(value) + '"' + (value === selected ? ' selected' : '') + '>' + escapeHtml(label) + '</option>';
            });
            return html;
        }

        function loadBookings() {
            tableBody.html('<tr><td colspan="10" style="text-align:center;">Loading bookings...</td></tr>');
            $.ajax({
                type: 'GET',
                url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                data: listParams(),
                dataType: 'json',
                // Tentative bookings are added under the bookings once these have loaded (asking for both at
                // once let whichever answered last wipe the other, so prebookings often went missing)
                complete: function () {
                    loadPrebookings();
                },
                success: function (response) {
                    tableBody.empty();
                    overlapsById = {};
                    if (response.success && response.bookings.length > 0) {
                        $.each(response.bookings, function (index, booking) {
                            var rowClass = booking.is_overdue ? 'booking-overdue' : '';
                            var row =
                                '<tr id="booking-row-' + booking.id + '" ' +
                                'class="' + rowClass + '" ' +
                                'data-name="' + escapeHtml(booking.client_name.toLowerCase()) + '" ' +
                                'data-date="' + escapeHtml(booking.trip_date_raw) + '">' +
                                '<td data-label="Date">' + escapeHtml(booking.trip_date) + '</td>' +
                                '<td data-label="Time">' + escapeHtml(booking.start_time) + renderOverlapBadge(booking) + '</td>' +
                                '<td data-label="Client">' + escapeHtml(booking.client_name) + renderPassenger(booking) + '</td>' +
                                '<td data-label="Pickup">' + escapeHtml(booking.pickup_location) + renderFlight(booking) + '</td>' +
                                '<td data-label="Destination">' + escapeHtml(booking.destination) + '</td>' +
                                '<td data-label="Cost">' +
                                '<label class="at-paid-toggle" title="Tick when the client has prepaid">' +
                                '<input type="checkbox" class="at-paid-check" data-id="' + booking.id + '"' + (booking.payment_received ? ' checked' : '') + '> ' +
                                '<span>' + escapeHtml(booking.cost) + '</span></label>' +
                                '<select class="at-payment-method-select" data-id="' + booking.id + '" data-previous="' + escapeHtml(booking.payment_method) + '" title="Payment method" aria-label="Payment method">' + paymentOptions(booking.payment_method) + '</select>' +
                                '</td>' +
                                '<td data-label="Distance">' + (booking.distance ? escapeHtml(booking.distance) : '<span style="color:#aaa;">—</span>') + '</td>' +
                                '<td data-label="Calc. Cost">' + (booking.calculated_cost ? escapeHtml(booking.calculated_cost) : '<span style="color:#aaa;">—</span>') + '</td>' +
                                '<td data-label="Driver">' + (booking.driver_name ? escapeHtml(booking.driver_name) : '<span style="color:#aaa;">—</span>') + '</td>' +
                                '<td data-label="Actions">' +
                                '<div class="actions-container">' +
                                '<a href="<?= BASE_URL ?>/modules/Bookings/view.php?id=' + booking.id + '" class="action-btn view-details-btn">View</a>' +
                                '<a href="<?= BASE_URL ?>/modules/Bookings/edit.php?id=' + booking.id + '" class="action-btn edit-btn">Edit</a>' +
                                (hasWaTarget(booking) ? buildWaMenu(booking) : '') +
                                '<button class="action-btn delete-btn" data-id="' + booking.id + '">Delete</button>' 

                            // Status button logic
                            var showStatusButton = false;
                            var statusButtonText = '';
                            if (booking.status === 'completed') {
                                if (booking.is_today) {
                                    showStatusButton = true;
                                    statusButtonText = 'Undo Done';
                                }
                            } else {
                                if (booking.is_today || booking.is_past) {
                                    showStatusButton = true;
                                    statusButtonText = 'Mark Done';
                                }
                            }

                            if (showStatusButton) {
                                row += '<button class="action-btn status-toggle-btn ' +
                                    (booking.status === 'completed' ? 'completed' : '') + '" ' +
                                    'data-id="' + booking.id + '" ' +
                                    'data-status="' + booking.status + '">' +
                                    escapeHtml(statusButtonText) +
                                    '</button>';
                            }

                            row += '</div>' +
                                (booking.is_overdue ? '<div class="overdue-label">⚠️ Overdue</div>' : '') +
                                '</td>' +
                                '</tr>';
                            tableBody.append(row);
                            if (mode === 'day' && booking.status === 'completed') {
                                collapseDone($('#booking-row-' + booking.id));
                            }
                        });
                        $('.bookings-table').show();
                        noBookingsMessage.hide();

                        applyClientFilter();
                        if (mode === 'list' && showAll && $.trim(clientSearch.val()) === '') {
                            jumpToUpcoming();
                        }
                    } else {
                        $('#no-bookings-heading').text(mode === 'day' ? '📋 No bookings on this day' : '📋 No bookings found');
                        noBookingsMessage.show();
                        $('.bookings-table').hide();
                    }
                },
                error: function (xhr, status, error) {
                    tableBody.empty();
                    let errorMsg = 'Failed to load bookings';

                    // Try to parse JSON error response
                    try {
                        const response = JSON.parse(xhr.responseText);
                        if (response.message) {
                            errorMsg = response.message;
                        }
                    } catch (e) {
                        // If not JSON, use status text
                        errorMsg = xhr.statusText || error || 'Unknown error occurred';
                    }

                    // Log to console for debugging, and to system_logs since
                    // console isn't visible during mobile-only development
                    console.error('Booking load error:', {
                        status: xhr.status,
                        error: errorMsg,
                        response: xhr.responseText
                    });
                    logJsError('ERROR', 'Booking load error: ' + errorMsg, {
                        status: xhr.status,
                        response: xhr.responseText
                    });

                    showNotification('❌ ' + errorMsg, 'error');
                }
            });
        }

        // Day view: a done booking shrinks to one line above its row, so the next trip is near the top.
        // Tapping the line shows or hides the full row.
        function collapseDone($row) {
            var id = String($row.attr('id')).replace('booking-row-', '');
            $row.prev('.at-done-line').remove();
            var time = $row.children('td').eq(1).clone().children().remove().end().text();
            var client = $row.children('td').eq(2).clone().children().remove().end().text();
            $row.addClass('at-done-collapsed').removeClass('at-done-open').before(
                '<tr class="at-done-line" data-for="' + id + '" data-name="' + escapeHtml(String($row.data('name') || '')) + '">' +
                '<td colspan="10">✓ ' + escapeHtml($.trim(time)) + ' · ' + escapeHtml($.trim(client)) +
                ' <span class="at-done-hint">done ▾</span></td></tr>'
            );
        }

        function expandDone($row) {
            $row.prev('.at-done-line').remove();
            $row.removeClass('at-done-collapsed at-done-open');
        }

        tableBody.on('click', '.at-done-line', function () {
            var $row = $('#booking-row-' + $(this).data('for'));
            var open = !$row.hasClass('at-done-open');
            $row.toggleClass('at-done-open', open);
            $(this).find('.at-done-hint').text(open ? 'done ▴' : 'done ▾');
        });

        // A row the client search has not hidden
        function isRowShown() {
            return this.style.display !== 'none';
        }

        // Client search: shows only rows (bookings and tentative) whose client name contains the typed text
        function applyClientFilter() {
            var term = $.trim(clientSearch.val()).toLowerCase();
            var anyShown = false;
            tableBody.find('tr').not('.prebooking-separator').each(function () {
                var match = term === '' || String($(this).data('name') || '').indexOf(term) !== -1;
                $(this).toggle(match);
                if (match) { anyShown = true; }
            });
            // The "Tentative / Prebookings" heading only stays when one of its rows is showing
            tableBody.find('.prebooking-separator').toggle(tableBody.find('.prebooking-row-info').filter(isRowShown).length > 0);
            var hasRows = tableBody.find('tr').not('.prebooking-separator').length > 0;
            $('#search-empty-message').toggle(term !== '' && hasRows && !anyShown);
        }

        // Today as YYYY-MM-DD on this device (matches the dates the list rows carry)
        function localToday() {
            var d = new Date();
            var pad = function (n) { return (n < 10 ? '0' : '') + n; };
            return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        }

        // Scrolls to the first booking from today onwards (tentative bookings are listed separately below)
        function jumpToUpcoming() {
            var today = localToday();
            var $targetRow = $();
            tableBody.find('tr[id^="booking-row-"]').filter(isRowShown).each(function () {
                if (String($(this).data('date')) >= today) {
                    $targetRow = $(this);
                    return false;
                }
            });
            if ($targetRow.length) {
                $('html, body').animate({
                    scrollTop: $targetRow.offset().top - 150
                }, 500);
                return true;
            }
            return false;
        }

        // What the two list APIs are asked for: one day, or the upcoming / all list
        function listParams() {
            if (mode === 'day') {
                return { show: 'day', date: currentDay };
            }
            return { show: showAll ? 'all' : 'upcoming' };
        }

        function parseDay(ymd) {
            var p = ymd.split('-');
            return new Date(+p[0], +p[1] - 1, +p[2]);
        }

        function formatDay(d) {
            var pad = function (n) { return (n < 10 ? '0' : '') + n; };
            return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        }

        function shiftDay(days) {
            var d = parseDay(currentDay);
            d.setDate(d.getDate() + days);
            currentDay = formatDay(d);
            showView();
        }

        // Day heading: Today / Tomorrow / Yesterday, or the weekday, with the full date under it
        function renderDayLabel() {
            var d = parseDay(currentDay);
            var diff = Math.round((d - parseDay(localToday())) / 86400000);
            var names = { '-1': 'Yesterday', '0': 'Today', '1': 'Tomorrow' };
            var fullDate = d.toLocaleDateString('en-ZA', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
            $('#dayLabel').text(names[diff] || d.toLocaleDateString('en-ZA', { weekday: 'long' }));
            $('#dayDate').text(fullDate);
            $('#dayAddBtn').attr('href', '<?= BASE_URL ?>/modules/Bookings/add.php?trip_date=' + currentDay);
            $('#dayPicker').val(currentDay);
        }

        // Shows the day view or the list view and loads its rows
        function showView() {
            var isDay = mode === 'day';
            $('#dayNav, #dayAddWrap, #viewAllWrap').toggle(isDay);
            $('#listTools, #searchTools').toggle(!isDay);
            $('#jumpUpcomingBtn').toggle(!isDay && showAll);
            if (isDay) {
                renderDayLabel();
                $('#bookings-heading').text('Bookings');
                clientSearch.val('');
            } else {
                $('#bookings-heading').text(showAll ? 'All Bookings' : 'Upcoming Bookings');
            }
            var query = isDay ? (currentDay === localToday() ? '' : '?date=' + currentDay) : '?view=list';
            history.replaceState(null, '', window.location.pathname + query);
            loadBookings();
        }

        showView();

        $('#prevDayBtn').on('click', function () { shiftDay(-1); });
        $('#nextDayBtn').on('click', function () { shiftDay(1); });
        $('#dayPicker').on('change', function () {
            if (this.value) {
                currentDay = this.value;
                showView();
            }
        });
        $('#viewAllBtn').on('click', function () {
            mode = 'list';
            showView();
            window.scrollTo(0, 0);
        });
        $('#dayViewBtn').on('click', function () {
            mode = 'day';
            showView();
        });

        clientSearch.on('input', applyClientFilter);

        $('#jumpUpcomingBtn').on('click', function () {
            if (!jumpToUpcoming()) {
                showNotification('No upcoming bookings to jump to.', 'info');
            }
        });

        $('#toggleBookingsBtn').on('click', function () {
            showAll = !showAll;
            $(this).text(showAll ? 'Show Upcoming Only' : 'Show All Bookings');
            showView();
        });

        // Status toggle
        $(document).on('click', '.status-toggle-btn', function () {
            var bookingId = $(this).data('id');
            var currentStatus = $(this).data('status');
            var newStatus = (currentStatus === 'completed') ? 'confirmed' : 'completed';
            var button = $(this);
            var row = button.closest('tr');

            $.ajax({
                url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                type: 'POST',
                data: {
                    action: 'update_status',
                    id: bookingId,
                    status: newStatus
                },
                dataType: 'json',
                success: function (res) {
                    if (res.success) {
                        // If marking as completed and viewing "Upcoming Only"
                        if (newStatus === 'completed' && mode === 'list' && !showAll) {
                            // Fade out and remove the row
                            row.fadeOut(400, function () {
                                $(this).remove();

                                // Check if table is empty
                                if (tableBody.find('tr').length === 0) {
                                    $('.bookings-table').hide();
                                    noBookingsMessage.show();
                                }
                            });

                            showNotification('✓ Booking marked as completed', 'success');
                        }
                        // If marking as completed and viewing "All Bookings"
                        else if (newStatus === 'completed') {
                            // Just update the button state
                            button
                                .text('Undo Done')
                                .data('status', 'completed')
                                .removeClass('view-details-btn')
                                .addClass('completed');

                            // Add visual indicator to the row
                            row.addClass('booking-completed');
                            if (mode === 'day') {
                                collapseDone(row);
                            }

                            showNotification('✓ Booking marked as completed', 'success');
                        }
                        // If undoing completion
                        else {
                            button
                                .text('Mark Done')
                                .data('status', 'confirmed')
                                .removeClass('completed')
                                .addClass('view-details-btn');

                            // Remove completed styling
                            row.removeClass('booking-completed');
                            expandDone(row);

                            showNotification('✓ Booking status changed to confirmed', 'success');
                        }
                    } else {
                        showNotification('✗ ' + (res.message || 'Failed to update status'), 'error');
                    }
                },
                error: function () {
                    showNotification('❌ Failed to update booking status', 'error');
                }
            });
        });

        // Prepaid checkbox beside the cost: saves straight away, and goes back if saving fails
        tableBody.on('change', '.at-paid-check', function () {
            var box = $(this);
            var wanted = box.is(':checked');
            box.prop('disabled', true);

            $.ajax({
                type: 'POST',
                url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                data: { action: 'update_paid', id: box.data('id'), payment_received: wanted ? 1 : 0 },
                dataType: 'json',
                success: function (res) {
                    if (res.success) {
                        showNotification(wanted ? '✓ Marked as paid' : '✓ Marked as not paid', 'success');
                    } else {
                        box.prop('checked', !wanted);
                        showNotification('✗ ' + (res.message || 'Failed to update payment'), 'error');
                    }
                },
                error: function () {
                    box.prop('checked', !wanted);
                    showNotification('❌ Failed to update payment', 'error');
                },
                complete: function () {
                    box.prop('disabled', false);
                }
            });
        });

        // Payment method dropdown under the cost: saves straight away, and goes back if saving fails
        tableBody.on('change', '.at-payment-method-select', function () {
            var select = $(this);
            var wanted = select.val();
            var previous = select.data('previous');
            select.prop('disabled', true);

            $.ajax({
                type: 'POST',
                url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                data: { action: 'update_payment', id: select.data('id'), payment_method: wanted },
                dataType: 'json',
                success: function (res) {
                    if (res.success) {
                        select.data('previous', wanted);
                        showNotification('✓ Payment method updated', 'success');
                    } else {
                        select.val(previous);
                        showNotification('✗ ' + (res.message || 'Failed to update payment method'), 'error');
                    }
                },
                error: function () {
                    select.val(previous);
                    showNotification('❌ Failed to update payment method', 'error');
                },
                complete: function () {
                    select.prop('disabled', false);
                }
            });
        });

        // Delete booking
        tableBody.on('click', '.delete-btn', function () {
            bookingIdToDelete = $(this).data('id');
            modal.css('display', 'flex');
        });

        // Thank You button
        tableBody.on('click', '.thank-you-btn', function (e) {
            e.preventDefault();
            var button = $(this);
            var bookingId = button.data('id');
            button.text('...');

            $.ajax({
                type: 'GET',
                url: '<?= BASE_URL ?>/api/get_thank_you_link.php',
                data: { id: bookingId },
                dataType: 'json',
                success: function (response) {
                    if (response.success) {
                        window.open(response.whatsapp_link, '_blank');
                    } else {
                        showNotification(response.message, 'error');
                    }
                },
                error: function () {
                    showNotification('❌ Could not generate Thank You link.', 'error');
                },
                complete: function () {
                    button.text('Thank You');
                }
            });
        });

        $('#cancelDeleteBtn').on('click', function () {
            modal.hide();
            bookingIdToDelete = null;
        });

        $('#confirmDeleteBtn').on('click', function () {
            if (!bookingIdToDelete)
                return;
            var confirmBtn = $(this);
            confirmBtn.text('Deleting...').prop('disabled', true);

            $.ajax({
                type: 'POST',
                url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                data: {
                    action: 'delete',
                    id: bookingIdToDelete
                },
                dataType: 'json',
                success: function (response) {
                    if (response.success) {
                        $('.at-done-line[data-for="' + bookingIdToDelete + '"]').remove();
                        $('#booking-row-' + bookingIdToDelete).fadeOut('slow', function () {
                            $(this).remove();
                            if (tableBody.find('tr').length === 0) {
                                loadBookings();
                            }
                        });
                        showNotification(response.message, 'success');
                    } else {
                        showNotification(response.message, 'error');
                    }
                },
                error: function () {
                    showNotification('❌ An unexpected error occurred while deleting.', 'error');
                },
                complete: function () {
                    modal.hide();
                    confirmBtn.text('Yes, Delete').prop('disabled', false);
                    bookingIdToDelete = null;
                }
            });
        });

        function loadPrebookings() {
            // Remove any existing prebooking rows/separator
            tableBody.find('.prebooking-separator, .prebooking-row-info').remove();

            $.ajax({
                type: 'GET',
                url: '<?= BASE_URL ?>/modules/Prebookings/api/index.php',
                data: $.extend({ action: 'list' }, listParams()),
                dataType: 'json',
                success: function (res) {
                    if (!res.success || res.prebookings.length === 0) return;

                    // Add separator row
                    tableBody.append(
                        '<tr class="prebooking-separator">' +
                        '<td colspan="10">📋 Tentative / Prebookings</td>' +
                        '</tr>'
                    );

                    $.each(res.prebookings, function (i, p) {
                        var rowClass = 'prebooking-row-info' + (p.is_past ? ' booking-overdue' : '');
                        var waLink = p.whatsapp_url && p.whatsapp_url !== '#'
                            ? '<a href="' + escapeHtml(p.whatsapp_url) + '" target="_blank" class="action-btn whatsapp-btn">💬 WhatsApp</a>'
                            : '';
                        var row =
                            '<tr id="pre-row-' + p.id + '" class="' + rowClass + '" data-name="' + escapeHtml((p.client_name || '').toLowerCase()) + '" data-date="' + escapeHtml(p.trip_date_raw) + '">' +
                            '<td data-label="Date">' + escapeHtml(p.trip_date) + '</td>' +
                            '<td data-label="Time">' + (p.start_time ? escapeHtml(p.start_time) : '<em>TBC</em>') + '</td>' +
                            '<td data-label="Client">' + escapeHtml(p.client_name) + '</td>' +
                            '<td data-label="Pickup">' + (p.pickup_location ? escapeHtml(p.pickup_location) : '<em>TBC</em>') + renderFlight(p) + '</td>' +
                            '<td data-label="Destination">' + (p.destination ? escapeHtml(p.destination) : '<em>TBC</em>') + '</td>' +
                            '<td data-label="Cost">' + (p.cost ? escapeHtml(p.cost) : '<em>TBC</em>') + '</td>' +
                            '<td data-label="Distance"><span style="color:#aaa;">—</span></td>' +
                            '<td data-label="Calc. Cost"><span style="color:#aaa;">—</span></td>' +
                            '<td data-label="Driver">' +
                            (p.driver_name ? escapeHtml(p.driver_name) + '<br>' : '') +
                            '<span class="prebooking-label">Tentative</span>' +
                            (p.description ? '<div class="prebooking-description">' + escapeHtml(p.description) + '</div>' : '') +
                            '</td>' +
                            '<td data-label="Actions">' +
                            '<div class="actions-container">' +
                            waLink +
                            '<a href="<?= BASE_URL ?>/modules/Prebookings/edit.php?id=' + p.id + '" class="action-btn edit-btn">✏️ Edit</a>' +
                            '<button class="action-btn convert-btn convert-prebooking-btn" data-id="' + p.id + '">🚗 Convert</button>' +
                            '<button class="action-btn delete-btn delete-prebooking-btn" data-id="' + p.id + '">🗑️ Delete</button>' +
                            '</div>' +
                            '</td>' +
                            '</tr>';
                        tableBody.append(row);
                    });

                    $('.bookings-table').show();
                    noBookingsMessage.hide();
                    applyClientFilter();
                }
            });
        }

        // Convert prebooking to full booking
        $(document).on('click', '.convert-prebooking-btn', function () {
            if (!confirm('Convert this tentative booking? The calendar event will be removed and the booking form will open prefilled.')) return;
            var id = $(this).data('id');
            var btn = $(this);
            btn.prop('disabled', true).text('Converting…');

            $.ajax({
                type: 'POST',
                url: '<?= BASE_URL ?>/modules/Prebookings/api/index.php?action=convert',
                data: { id: id },
                dataType: 'json',
                success: function (res) {
                    if (res.success && res.redirect_url) {
                        window.location.href = res.redirect_url;
                    } else {
                        alert('❌ ' + (res.message || 'Could not convert prebooking.'));
                        btn.prop('disabled', false).text('🚗 Convert');
                    }
                },
                error: function () {
                    alert('❌ Request failed. Please try again.');
                    btn.prop('disabled', false).text('🚗 Convert');
                }
            });
        });

        // Delete prebooking from bookings list
        $(document).on('click', '.delete-prebooking-btn', function () {
            if (!confirm('Delete this tentative booking and remove it from Google Calendar?')) return;
            var id = $(this).data('id');
            var btn = $(this);
            btn.prop('disabled', true).text('Deleting…');

            $.ajax({
                type: 'POST',
                url: '<?= BASE_URL ?>/modules/Prebookings/api/index.php?action=delete',
                data: { id: id },
                dataType: 'json',
                success: function (res) {
                    if (res.success) {
                        $('#pre-row-' + id).fadeOut(400, function () { $(this).remove(); });
                        showNotification('✓ Tentative booking deleted', 'success');
                    } else {
                        alert('❌ ' + (res.message || 'Could not delete.'));
                        btn.prop('disabled', false).text('🗑️ Delete');
                    }
                },
                error: function () {
                    alert('❌ Request failed. Please try again.');
                    btn.prop('disabled', false).text('🗑️ Delete');
                }
            });
        });

        // Tap an overlap badge to reveal which booking(s) it conflicts with
        $(document).on('click', '.at-overlap-badge', function () {
            var badge = $(this);
            var existing = badge.next('.at-overlap-detail');
            if (existing.length) {
                existing.remove();
                return;
            }
            $('.at-overlap-detail').remove();
            var overlaps = overlapsById[badge.data('booking-id')] || [];
            var html = overlaps.map(function (o) {
                var driverText = o.driver_name ? ('Driver: ' + escapeHtml(o.driver_name)) : 'No driver assigned';
                return '<div>' + escapeHtml(o.start_time) + '–' + escapeHtml(o.end_time) +
                    ' — ' + escapeHtml(o.client_name) + ' (' + driverText + ')</div>';
            }).join('');
            badge.after('<div class="at-overlap-detail">' + html + '</div>');
        });

        function showNotification(message, type) {
            const className = type === 'success' ? 'success-message' : 'error-message';
            const notification = $('<div class="' + className + '">' + message + '</div>');
            notificationArea.html(notification);

            setTimeout(function () {
                notification.fadeOut(function () {
                    $(this).remove();
                });
            }, 3000);
        }

        function escapeHtml(str) {
            var div = document.createElement('div');
            div.appendChild(document.createTextNode(str || ''));
            return div.innerHTML;
        }

        function escapeHtmlAttr(text) {
            return String(text === null || text === undefined ? '' : text)
                .replace(/&/g, '&amp;')
                .replace(/"/g, '&quot;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
        }
    });
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
