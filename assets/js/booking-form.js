// assets/js/booking-form.js
// What Add Booking and Edit Booking do the same way: the "Other" fields, the overlap warning, the airport notice hint,
// the driver panel with the booking fee preview, the return time and duration of a same-day round trip, and the
// after-hours question. Works on the shared field ids of modules/Bookings/add.php and modules/Bookings/edit.php.
// Needs common.js and same-day-fare.js.
(function (window, $) {
    'use strict';

    var opts = {};
    var overlapTimer = null;

    // ========== Fields that show an "Other" box ==========

    function toggleOther(select, group, input) {
        var other = $(select).val() === 'other';
        $(group).toggleClass('hidden', !other);
        $(input).prop('required', other);
    }
    function togglePickup() { toggleOther('#pickup', '#otherPickupGroup', '#otherPickup'); }
    function toggleDestination() { toggleOther('#destination', '#otherDestinationGroup, #addToDestinationGroup', '#otherDestination'); }
    function toggleCost() { toggleOther('#cost', '#otherCostGroup', '#otherCost'); }

    // ========== Overlap: a soft warning only, never blocks saving ==========

    function checkOverlap() {
        var data = { action: 'check_overlap', trip_date: $('#date').val(), start_time: $('#startTime').val(), duration: $('#duration').val() };
        if (opts.excludeId) data.exclude_id = opts.excludeId; // the booking being edited doesn't overlap with itself

        function show(html) {
            $('#overlapWarningBox').html(html);
            $('#overlapWarningGroup').toggleClass('hidden', html === '');
        }

        clearTimeout(overlapTimer);
        if (!data.trip_date || !data.start_time || !data.duration) {
            show('');
            return;
        }
        overlapTimer = setTimeout(function () {
            $.ajax({ type: 'GET', url: opts.apiUrl, data: data, dataType: 'json' }).done(function (response) {
                var overlaps = response.success && response.overlaps ? response.overlaps : [];
                show(overlaps.length === 0 ? '' : '⚠️ Overlaps with existing booking(s):' + overlaps.map(function (o) {
                    return '<div class="at-overlap-item">' + escapeHtml(o.start_time) + '–' + escapeHtml(o.end_time) + ' — ' + escapeHtml(o.client_name) +
                        ' (' + (o.driver_name ? 'Driver: ' + escapeHtml(o.driver_name) : 'No driver assigned') + ')</div>';
                }).join(''));
            }).fail(function () { show(''); });
        }, 250);
    }

    // ========== Airport pickup notice (preview only, never written into the notes) ==========

    function updateAirportNoticeHint() {
        var pickup = $('#pickup').val() === 'other' ? $('#otherPickup').val() : $('#pickup').val();
        var destination = $('#destination').val() === 'other' ? $('#otherDestination').val() : $('#destination').val();
        var from = (($('#swapLocations').is(':checked') ? destination : pickup) || '').toLowerCase();
        var isAirport = ['cape town', 'airport', 'pickup'].every(function (word) { return from.indexOf(word) !== -1; });
        $('#airportNoticeHint').toggleClass('hidden', !isAirport);
    }

    // ========== Driver panel ==========

    function updateDriverSections() {
        var driverSelected = $('#driver-select').val() !== '';
        $('#bookingFeePctGroup, #driverNotesGroup, #bookingFeeNote').toggleClass('hidden', !driverSelected);
        $('#driverLegGroup').toggleClass('hidden', !(driverSelected && $('#sameDayReturn').is(':checked')));
        $('#driverBadge').toggleClass('hidden', !driverSelected)
            .text(driverSelected ? $('#driver-select option:selected').text().replace(/\s*\(.*\)\s*$/, '').trim() : '');
        if (!driverSelected && opts.clearDriverNotes) $('#driver-notes-input').val('');
    }

    // Fee preview: cost × the chosen percentage (0% = no booking fee, full amount to the driver)
    function updateBookingFee() {
        var pct = parseInt($('#booking-fee-pct-select').val(), 10) || 0;
        if (pct === 0) {
            $('#bookingFeeDisplay').text('No booking fee — the full amount goes to the driver.');
            return;
        }
        var singleLeg = $('#sameDayReturn').is(':checked') && $('#driver-leg-select').val() !== 'whole';
        var cost = AtSameDayFare.total() / (singleLeg ? 2 : 1);
        $('#bookingFeeDisplay').text('Booking fee: ' + formatMoney(cost * pct / 100) +
            ' (' + (singleLeg ? 'half the cost' : 'cost') + ' × ' + pct + '%), ' + opts.feeNote);
    }

    // ========== Same-day round trip: return time and duration ==========

    function returnTimeProblem() {
        if (!$('#sameDayReturn').is(':checked')) return '';
        var ret = $('#returnTime').val();
        var start = $('#startTime').val();
        if (ret && start && ret <= start) {
            return 'The return pickup time (' + ret + ') must be later than the start time (' + start + '). A return on another day is a separate booking.';
        }
        return '';
    }

    function showReturnTimeModal(text) {
        $('#returnTimeModalText').text(text);
        $('#returnTimeModal').css('display', 'flex');
    }

    function timeToMinutes(t) {
        var parts = t.split(':');
        return parseInt(parts[0], 10) * 60 + parseInt(parts[1], 10);
    }

    function unlockDuration() {
        $('#duration').prop('disabled', false);
        $('#durationAuto').remove();
        $('#durationAutoHint').addClass('hidden').text('');
    }

    // Return time - start time + half an hour, rounded up to the next value in the Durations list (the server works
    // it out the same way when saving)
    function updateAutoDuration() {
        var ret = $('#sameDayReturn').is(':checked') ? $('#returnTime').val() : '';
        var start = $('#startTime').val();
        var values = $('#duration option').map(function () { return parseFloat($(this).val()); }).get()
            .filter(function (v) { return v > 0; }).sort(function (a, b) { return a - b; });
        if (!ret || !start || ret <= start || !values.length) {
            unlockDuration();
            return;
        }
        var needed = (timeToMinutes(ret) - timeToMinutes(start)) / 60 + 0.5;
        var pick = values.filter(function (v) { return v + 0.0001 >= needed; })[0];
        var capped = pick === undefined;
        if (capped) pick = values[values.length - 1];

        $('#duration option').each(function () {
            if (parseFloat($(this).val()) === pick) {
                $('#duration').val($(this).val());
                return false;
            }
        });
        // A disabled select is not submitted, so a hidden field carries the value
        $('#duration').prop('disabled', true);
        if (!$('#durationAuto').length) {
            $('<input type="hidden" id="durationAuto" name="duration">').appendTo(opts.form);
        }
        $('#durationAuto').val($('#duration').val());
        $('#durationAutoHint')
            .text('Set from the return time: ' + start + ' to ' + ret + ' plus half an hour' +
                (capped ? '. That is longer than the longest duration in the list, so the longest (' + pick + ' hours) is used' : '') + '.')
            .removeClass('hidden');
        checkOverlap();
    }

    // ========== Saving ==========

    /** Shows what is wrong with the same-day round trip. True when the booking can't be saved as it is. */
    function hasReturnProblem() {
        var problem = returnTimeProblem() || AtSameDayFare.problem();
        if (problem) showReturnTimeModal(problem);
        return problem !== '';
    }

    function isAfterHours(time) {
        var from = opts.afterHours.start;
        var to = opts.afterHours.end;
        if (!time) return false;
        return from <= to ? (time >= from && time < to) : (time >= from || time < to);
    }

    /**
     * Every pickup that falls in after-hours is charged: the outbound pickup and, on a same-day round trip, the return
     * pickup. Asks when there is one. Answers '1' (add the surcharge), '0' (no surcharge) or null (closed: don't save).
     */
    async function askAfterHours() {
        var start = $('#startTime').val();
        var ret = $('#sameDayReturn').is(':checked') ? $('#returnTime').val() : '';
        var legs = [];
        if (isAfterHours(start)) legs.push('the pickup at ' + start);
        if (isAfterHours(ret)) legs.push('the return pickup at ' + ret);
        if (!legs.length) return '0';

        var charge = opts.afterHours.charge;
        var several = legs.length > 1;
        var question = legs.join(' and ').replace(/^./, function (c) { return c.toUpperCase(); }) + (several ? ' fall' : ' falls') +
            ' within after-hours (' + opts.afterHours.start + '–' + opts.afterHours.end + '). Add the ' + formatMoney(charge * legs.length) +
            ' after-hours surcharge' + (several ? ' (' + formatMoney(charge) + ' per pickup)' : '') + ' to the cost?';
        var answer = await askConfirm(question, 'Add surcharge', 'save', 'Save without it');
        return answer === null ? null : (answer ? '1' : '0');
    }

    // ========== Start ==========

    /**
     * Call before the page fills in its own values.
     * opts: apiUrl, form (selector), excludeId (the booking being edited), feeNote (end of the fee line),
     * clearDriverNotes (empty the driver notes when no driver is chosen), afterHours { start, end, charge },
     * discountPct (same-day round trip).
     */
    function init(o) {
        opts = o;
        $('#date, #startTime, #duration').on('change', checkOverlap);
        $('#pickup').on('change', togglePickup);
        $('#destination').on('change', toggleDestination);
        $('#cost').on('change', function () {
            toggleCost();
            updateBookingFee();
        });
        $('#otherCost').on('input', updateBookingFee);
        $('#pickup, #destination, #swapLocations').on('change', updateAirportNoticeHint);
        $('#otherPickup, #otherDestination').on('input', updateAirportNoticeHint);

        // The driver and passenger panels open and close; their fields are submitted either way
        $('.menu-toggle[data-target="manage-driver-section"], .menu-toggle[data-target="passenger-section"]').on('click', function () {
            $('#' + $(this).data('target')).slideToggle(200);
        });
        $('#driver-select').on('change', function () {
            updateBookingFee();
            updateDriverSections();
        });
        $('#booking-fee-pct-select, #driver-leg-select').on('change', updateBookingFee);
    }

    /** Call once the page has filled in its own values: brings every part in line with them. */
    function start() {
        togglePickup();
        toggleDestination();
        toggleCost();
        updateAirportNoticeHint();
        // Same-day round trip: Cost is the one-way fare and the total is shown under it
        AtSameDayFare.init({ discountPct: opts.discountPct, onChange: updateBookingFee });

        $('#startTime, #returnTime').on('change', updateAutoDuration);
        $('#sameDayReturn').on('change', function () {
            updateAutoDuration();
            updateDriverSections();
            updateBookingFee();
        });
        $('#returnTime, #startTime').on('change', function () {
            var problem = returnTimeProblem();
            if (!problem) return;
            if (this.id === 'returnTime') {
                $(this).val('');
                updateAutoDuration();
            }
            showReturnTimeModal(problem);
        });
        $('#returnTimeModal').on('click', function (e) {
            if (e.target === this || e.target.id === 'returnTimeModalOk') $(this).hide();
        });

        updateAutoDuration();
        updateDriverSections();
        updateBookingFee();
        checkOverlap();
    }

    window.AtBookingForm = { init: init, start: start, hasReturnProblem: hasReturnProblem, askAfterHours: askAfterHours };
})(window, jQuery);
