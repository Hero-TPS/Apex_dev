// assets/js/booking-distance.js
// Live distance check on the booking forms (modules/Bookings/add.php and edit.php).
// Shows one line of inline text under the destination (never a pop-up), so an address Google
// places in the wrong town is caught before the booking is saved. It only warns: saving is never blocked.
// The text itself comes from distanceCheckMessage() in includes/helpers.php via the Bookings API.
(function (window, $) {
    'use strict';

    // opts: url (Bookings API), note (where the text goes)
    function init(opts) {
        var $note = $(opts.note);
        var timer = null;
        var seq = 0;
        var lastKey = '';

        function location(selectId, otherId) {
            var v = $(selectId).val();
            return v === 'other' ? ($(otherId).val() || '').trim() : (v || '').trim();
        }

        function clear() {
            lastKey = '';
            $note.attr('class', 'at-bk-distance-note').text('');
        }

        function check() {
            // Pickup and destination as entered; the swap box only changes the order, not the distance
            var origin = location('#pickup', '#otherPickup');
            var dest = location('#destination', '#otherDestination');
            if (!origin || !dest) {
                seq++;
                clear();
                return;
            }
            // A same-day round trip is always a round trip for the distance (same rule as saving); the hidden
            // #roundTrip is only there for a booking already marked as a return trip
            var roundTrip = $('#roundTrip').length > 0 || $('#sameDayReturn').is(':checked');
            // The client: hidden #contact_id on the add page, the #contact select on the edit page
            var contactId = $('#contact_id').val() || $('#contact').val() || '';
            var key = origin + '|' + dest + '|' + (roundTrip ? 1 : 0) + '|' + contactId;
            if (key === lastKey) { return; }
            lastKey = key;

            var mySeq = ++seq;
            $note.attr('class', 'at-bk-distance-note at-bk-distance-info').text('Checking distance…');
            $.ajax({
                type: 'GET',
                url: opts.url,
                data: { action: 'check_distance', origin: origin, destination: dest, round_trip: roundTrip ? 1 : 0, contact_id: contactId },
                dataType: 'json',
                global: false,   // a failed check only empties the note; it is not a page error
                success: function (res) {
                    if (mySeq !== seq) { return; }
                    $note.attr('class', 'at-bk-distance-note at-bk-distance-' + (res.level || 'info')).text(res.message || '');
                },
                error: function (xhr) {
                    if (mySeq !== seq) { return; }
                    clear();
                    if (window.logJsError) {
                        window.logJsError('WARNING', 'Booking distance check failed', { status: xhr.status, page_url: window.location.href });
                    }
                }
            });
        }

        function schedule() {
            clearTimeout(timer);
            timer = setTimeout(check, 700);
        }

        // #contact is the client select on the edit page (changing client changes the pickup list)
        $('#pickup, #destination, #sameDayReturn, #contact').on('change', schedule);
        $('#otherPickup, #otherDestination').on('input', schedule);

        // Once on load, for an existing booking or a Book Again / prebooking prefill
        schedule();
    }

    window.AtBookingDistance = { init: init };
})(window, jQuery);
