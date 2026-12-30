// assets/js/uber-costs.js
// Additional-cost rows and the rental shortfall on the weekly Uber form, shared by modules/Uber/add.php and edit.php.
// The page sets these before calling anything here: costReasons, repairs, savedByRepair, carRentalPrice.
// Needs assets/js/common.js (escapeHtml).

// Open repairs, plus the one already selected on this row (it may be paid off or closed by now)
function buildRepairOptions(selected = '') {
    const usable = repairs.filter(r => r.status === 'open' || String(r.id) === String(selected));
    if (usable.length === 0) {
        return '<option value="">No open repairs — add it under Repairs Owed first</option>';
    }
    let options = '<option value="">Pays off which repair? *</option>';
    usable.forEach(r => {
        const label = r.status === 'open'
            ? `${r.description} — ${formatMoney(r.remaining)} left`
            : `${r.description} (${r.status === 'closed' ? 'closed' : 'paid off'})`;
        options += `<option value="${r.id}" ${String(r.id) === String(selected) ? 'selected' : ''}>${escapeHtml(label)}</option>`;
    });
    return options;
}

// Every Vehicle Repairs payment must say which repair it pays off. Marks the rows
// that do not and returns true when there are any, so saving can be stopped.
function markUnlinkedRepairRows() {
    let missing = false;
    $('.cost-row').each(function () {
        const reason = $(this).find('select[name="cost_reasons[]"]').val();
        const amount = parseFloat($(this).find('input[name="cost_amounts[]"]').val()) || 0;
        const repairSelect = $(this).find('select[name="cost_repair_ids[]"]');
        const isMissing = reason === 'Vehicle Repairs' && amount > 0 && !repairSelect.val();
        repairSelect.toggleClass('at-cost-repair-missing', isMissing);
        missing = missing || isMissing;
    });
    return missing;
}

function buildReasonOptions(selected = '') {
    let options = '<option value="">Select reason</option>';
    costReasons.forEach(r => {
        options += `<option value="${r}" ${r === selected ? 'selected' : ''}>${r}</option>`;
    });
    return options;
}

// Show the repair select only on "Vehicle Repairs" rows, show what each chosen
// repair has left after this payment, and warn when it is being paid more than
// is still owing. Overpaying only warns; a missing repair blocks saving (see submit).
function updateRepairRows() {
    const entered = {};
    $('.cost-row').each(function () {
        const reason = $(this).find('select[name="cost_reasons[]"]').val();
        const repairSelect = $(this).find('select[name="cost_repair_ids[]"]');
        const paidOnLabel = $(this).find('.at-cost-paid-on');
        if (reason === 'Vehicle Repairs') {
            repairSelect.removeClass('hidden');
            paidOnLabel.removeClass('hidden');
            const repairId = repairSelect.val();
            if (repairId) {
                repairSelect.removeClass('at-cost-repair-missing');
                const amount = parseFloat($(this).find('input[name="cost_amounts[]"]').val()) || 0;
                entered[repairId] = (entered[repairId] || 0) + amount;
            }
        } else {
            repairSelect.addClass('hidden').removeClass('at-cost-repair-missing').val('');
            paidOnLabel.addClass('hidden').find('input').val('');
        }
    });

    const notes = $('#repairWarning').empty();
    Object.keys(entered).forEach(function (id) {
        const repair = repairs.find(r => String(r.id) === id);
        if (!repair) { return; }
        const allowed = Math.max(0, repair.total - repair.paid + (savedByRepair[id] || 0));
        if (entered[id] > allowed + 0.004) {
            notes.append($('<p>').addClass('at-repair-warning')
                .text(`⚠️ ${repair.description}: ${formatMoney(entered[id])} entered, but only ${formatMoney(allowed)} is still owing.`));
        } else {
            const weekly = repair.weekly !== null ? ` (suggested weekly ${formatMoney(repair.weekly)})` : '';
            notes.append($('<p>').addClass('at-help-text')
                .text(`🔧 ${repair.description}: ${formatMoney(allowed - entered[id])} left after this${weekly}`));
        }
    });
}

function recalcShortfall() {
    const totalIncome = parseFloat($('#total_income').val()) || 0;
    const cashReceived = parseFloat($('#cash_received').val()) || 0;
    const cardIncome = totalIncome - cashReceived;

    let fines = 0;
    let repairs = 0;
    $('.cost-row').each(function () {
        const reason = $(this).find('select[name="cost_reasons[]"]').val();
        const amount = parseFloat($(this).find('input[name="cost_amounts[]"]').val()) || 0;
        if (reason === 'Fines') {
            fines += amount;
        } else if (reason === 'Vehicle Repairs') {
            repairs += amount;
        }
    });

    const deductions = (typeof carRentalPrice === 'undefined' ? 0 : carRentalPrice) + fines + repairs;
    const net = cardIncome - deductions;

    $('#shortfallCardIncome').text(formatMoney(cardIncome));
    $('#shortfallFines').text(formatMoney(fines));
    $('#shortfallRepairs').text(formatMoney(repairs));
    $('#shortfallNet').text(formatMoney(net));

    updateRepairRows();
}
