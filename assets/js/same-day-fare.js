// assets/js/same-day-fare.js
// Same-day round trip pricing on the booking forms (modules/Bookings/add.php and edit.php).
// While "Same-day round trip" is ticked, the Cost field always means the ONE-WAY fare. The round-trip total is
// worked out from it live (fare × 2, less the round_trip_discount_pct, to the nearest R10) and shown under the
// box, so there is no earlier calculation to remember or go stale. An "Adjust total" box takes an agreed price
// instead. The server works the total out the same way when saving (resolveSameDayCost() in includes/helpers.php).
(function (window, $) {
    'use strict';

    var opts = {};
    var roundTripWasAuto = false;   // Round trip was ticked by this box, so unticking this box clears it again

    function isOn() { return $('#sameDayReturn').is(':checked'); }

    function fare() {
        return $('#cost').val() === 'other'
            ? parseFloat($('#otherCost').val()) || 0
            : parseFloat($('#cost').val()) || 0;
    }

    function adjusted() { return parseFloat($('#sameDayAdjust').val()) || 0; }

    function calculated(f) {
        var pct = Math.min(100, Math.max(0, opts.discountPct || 0));
        return Math.round(f * 2 * (1 - pct / 100) / 10) * 10;
    }

    // The amount the booking will be charged before any after-hours surcharge
    function total() {
        if (!isOn()) { return fare(); }
        if (adjusted() > 0) { return adjusted(); }
        return fare() > 0 ? calculated(fare()) : 0;
    }

    function money(v) { return 'R' + v.toFixed(2); }

    function render() {
        var on = isOn();
        $('#costLabelText').text(on ? 'One-way fare' : 'Cost');
        $('#sameDayTotalGroup').toggleClass('hidden', !on);
        $('#returnTimeGroup').toggleClass('hidden', !on);
        // With a total set by hand the fare may stay empty (an older booking whose fare was never stored)
        $('#cost').prop('required', !(on && adjusted() > 0));

        if (on) {
            var f = fare();
            var a = adjusted();
            var line;
            if (a > 0) {
                line = 'Round trip total: ' + money(a) + (f > 0
                    ? ' (adjusted; the calculation gives ' + money(calculated(f)) + ')'
                    : ' (kept as saved; select the one-way fare to calculate it)');
            } else if (f > 0) {
                line = 'Round trip total: ' + money(calculated(f)) + ' (' + money(f) + ' × 2, less ' +
                    opts.discountPct + '%, to the nearest R10)';
            } else {
                line = 'Select the one-way fare to see the round-trip total.';
            }
            $('#sameDayTotalLine').text(line);
        }

        if (opts.onChange) { opts.onChange(); }
    }

    // Text for a modal if the booking can't be saved as it is, otherwise ''
    function problem() {
        if (isOn() && total() <= 0) {
            return 'Select the one-way fare (or enter an adjusted total) for the same-day round trip.';
        }
        return '';
    }

    // opts: discountPct, onChange (called after every change, e.g. to refresh the booking fee preview)
    function init(o) {
        opts = o || {};

        $('#sameDayReturn').on('change', function () {
            if (isOn()) {
                roundTripWasAuto = !$('#roundTrip').is(':checked');
                $('#roundTrip').prop('checked', true).trigger('change');
            } else {
                if (roundTripWasAuto) { $('#roundTrip').prop('checked', false).trigger('change'); }
                roundTripWasAuto = false;
                $('#sameDayAdjust').val('');
            }
            render();
        });
        $('#cost').on('change', render);
        $('#otherCost, #sameDayAdjust').on('input', render);

        render();
    }

    window.AtSameDayFare = { init: init, total: total, problem: problem, isOn: isOn };
})(window, jQuery);
