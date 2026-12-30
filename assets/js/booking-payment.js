// assets/js/booking-payment.js
// The Prepaid tick box (.at-paid-check) and the payment method list (.at-payment-method-select) of a booking.
// Both save straight away and go back to what they were if saving fails.
// Used by: modules/Bookings/index.php (each row) and modules/Bookings/view.php (the booking page).

/**
 * area: jQuery element that holds the controls, also for rows added later. Each control has data-id (the booking),
 * and the list also data-previous (the saved method).
 * messageArea: jQuery element for the green / red message.
 * onSaved: optional, called after a change is saved.
 */
function atBookingPayments(area, messageArea, onSaved) {
    function save(control, data, texts, undo) {
        control.prop('disabled', true);
        $.ajax({
            type: 'POST',
            url: window.APP_BASE_URL + '/modules/Bookings/api/index.php',
            data: $.extend({ id: control.data('id') }, data),
            dataType: 'json',
            success: function (res) {
                if (res.success) {
                    showNotification('✓ ' + texts.saved, 'success', messageArea, 3000);
                    if (onSaved) onSaved();
                } else {
                    undo();
                    showNotification('✗ ' + (escapeHtml(res.message) || texts.failed), 'error', messageArea, 3000);
                }
            },
            error: function () {
                undo();
                showNotification('❌ ' + texts.failed, 'error', messageArea, 3000);
            },
            complete: function () {
                control.prop('disabled', false);
            }
        });
    }

    area.on('change', '.at-paid-check', function () {
        var box = $(this);
        var wanted = box.is(':checked');
        save(box, { action: 'update_paid', payment_received: wanted ? 1 : 0 }, {
            saved: wanted ? 'Marked as prepaid' : 'Marked as not prepaid',
            failed: 'Failed to update payment'
        }, function () { box.prop('checked', !wanted); });
    });

    area.on('change', '.at-payment-method-select', function () {
        var select = $(this);
        var previous = select.data('previous');
        select.data('previous', select.val());
        save(select, { action: 'update_payment', payment_method: select.val() }, {
            saved: 'Payment method updated',
            failed: 'Failed to update payment method'
        }, function () { select.val(previous).data('previous', previous); });
    });
}
