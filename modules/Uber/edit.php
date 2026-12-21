<?php
// modules/Uber/edit.php
$page_title = 'Edit Uber Income';
$page_subtitle = 'Edit Weekly Record';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/helper.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Uber', 'url' => BASE_URL . '/modules/Uber/'],
    ['label' => 'Edit'],
]);
include ROOT_DIR . '/includes/header.php';

$id = intval($_GET['id'] ?? 0);
// After saving: back to the page the Edit link was on, else this week's report (Cancel: else the Uber list).
$returnTo = returnUrl('');
if ($id <= 0) {
    echo '<div class="content"><p class="error-message">Invalid record ID.</p></div>';
    include ROOT_DIR . '/includes/footer.php';
    exit;
}

// Fetch cost reasons for the dropdown — same list used on the Add form
$cost_reasons = fetchColumn($pdo, 'uber_cost_reasons', 'reason', 'reason ASC');

// Vehicle repairs a "Vehicle Repairs" cost row can be paid towards
$repair_options = getUberRepairOptions($pdo);
?>

<div class="content">
    <h2>✏️ Edit Uber Income</h2>
    <div id="edit-form-container">
        <p>Loading...</p>
    </div>
</div>

<script>
    const costReasons = <?= json_encode($cost_reasons) ?>;
    const repairs = <?= json_encode($repair_options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    // What this week already pays towards each repair, as saved. A repair's "paid" figure
    // includes it, so it is added back when checking what is still owing. Filled when the week loads.
    let savedByRepair = {};

    function escapeHtml(str) {
        return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    // Open repairs, plus the one already selected on this row (it may be paid off or closed by now)
    function buildRepairOptions(selected = '') {
        const usable = repairs.filter(r => r.status === 'open' || String(r.id) === String(selected));
        if (usable.length === 0) {
            return '<option value="">No open repairs — add it under Repairs Owed first</option>';
        }
        let options = '<option value="">Pays off which repair? *</option>';
        usable.forEach(r => {
            const label = r.status === 'open'
                ? `${r.description} — R${r.remaining.toFixed(2)} left`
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

    function costRowTemplate(reason, amount, repairId = '', paidOn = '') {
        // The repair select is always in the row (so the three cost_*[] lists stay
        // aligned when posted) but only shown for the "Vehicle Repairs" reason.
        return `
        <div class="cost-row" style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:8px;">
            <select name="cost_reasons[]" style="flex:2;">
                ${buildReasonOptions(reason)}
            </select>
            <input type="number" step="0.01" name="cost_amounts[]" placeholder="Amount" value="${amount}" style="flex:1;">
            <button type="button" class="action-btn delete-btn remove-cost-row">✖</button>
            <select name="cost_repair_ids[]" class="at-cost-repair-select ${reason === 'Vehicle Repairs' ? '' : 'hidden'}">
                ${buildRepairOptions(repairId)}
            </select>
            <label class="at-cost-paid-on ${reason === 'Vehicle Repairs' ? '' : 'hidden'}">Paid on
                <input type="date" name="cost_paid_on[]" value="${paidOn}">
            </label>
        </div>
    `;
    }

    $(document).ready(function() {
        const id = <?= $id ?>;

        // Load existing record
        $.ajax({
            url: '<?= BASE_URL ?>/modules/Uber/api/index.php?action=get_single&id=' + id,
            dataType: 'json',
            success: function(res) {
                if (!res.success) {
                    $('#edit-form-container').html('<p class="error-message">Record not found.</p>');
                    return;
                }
                const r = res.record;
                window.carRentalPrice = r.financials.car_rental;

                // Build additional cost rows
                let costRowsHtml = '';
                savedByRepair = {};
                if (r.additional_costs && r.additional_costs.length > 0) {
                    r.additional_costs.forEach(c => {
                        if (c.reason === 'Vehicle Repairs' && c.repair_id) {
                            savedByRepair[c.repair_id] = (savedByRepair[c.repair_id] || 0) + (parseFloat(c.amount) || 0);
                        }
                        costRowsHtml += costRowTemplate(c.reason, c.amount, c.repair_id || '', c.paid_on || '');
                    });
                } else {
                    costRowsHtml = costRowTemplate('', '');
                }

                $('#edit-form-container').html(`
                <form id="edit-uber-form">
                    <input type="hidden" name="id" value="${r.id}">

                    <div class="form-group">
                        <label>Total Income (R)</label>
                        <input type="number" step="0.01" name="total_income" id="total_income" value="${r.total_income}" required>
                    </div>
                    <div class="form-group">
                        <label>Cash Received (R)</label>
                        <input type="number" step="0.01" name="cash_received" id="cash_received" value="${r.cash_received}" required>
                    </div>
                    <div class="form-group">
                        <label>Total Trips</label>
                        <input type="number" name="total_trips" value="${r.total_trips}" required>
                    </div>
                    <div class="form-group">
                        <label>Time Online (hrs)</label>
                        <input type="number" step="0.1" name="total_time_online" value="${r.total_time_online}" required>
                    </div>

                    <h3>Additional Costs</h3>
                    <div id="cost-rows">${costRowsHtml}</div>
                    <button type="button" id="add-cost-row" class="action-btn">+ Add Cost</button>
                    <div id="repairWarning"></div>

                    <div class="form-group">
                        <h3>🏠 Rental Shortfall</h3>
                        <p class="at-help-text">Record-keeping only — never used in Financials reports.</p>

                        <div class="metric-row"><span>Card Income (Total Income − Cash)</span><span>R <span id="shortfallCardIncome">0.00</span></span></div>
                        <div class="metric-row"><span>Car Rental (weekly)</span><span>R <span id="shortfallCarRental">${r.financials.car_rental.toFixed(2)}</span></span></div>
                        <div class="metric-row"><span>Fines (Additional Costs)</span><span>R <span id="shortfallFines">0.00</span></span></div>
                        <div class="metric-row"><span>Repair payments (Additional Costs)</span><span>R <span id="shortfallRepairs">0.00</span></span></div>
                        <div class="metric-row"><span>Net This Week</span><strong>R <span id="shortfallNet">0.00</span></strong></div>

                        <div class="form-group">
                            <label for="shortfall_paid">Amount Paid In (R)</label>
                            <input type="number" id="shortfall_paid" name="shortfall_paid" step="0.01" min="0" value="${r.shortfall_paid}">
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="notes">Notes</label>
                        <textarea id="notes" name="notes" rows="3" placeholder="Optional comments about this week">${escapeHtml(r.notes)}</textarea>
                    </div>

                    <div class="form-actions" style="margin-top:20px;">
                        <button type="submit" class="action-btn edit-btn">💾 Save Changes</button>
                        <a href="<?= e($returnTo ?: BASE_URL . '/modules/Uber/index.php') ?>" class="action-btn">✖ Cancel</a>
                    </div>
                </form>
            `);

                recalcShortfall();
            },
            error: function() {
                $('#edit-form-container').html('<p class="error-message">Failed to load record.</p>');
            }
        });

        // Show the repair select only on "Vehicle Repairs" rows, show what each chosen
        // repair has left after this payment, and warn when it is being paid more than
        // is still owing. Overpaying only warns; a missing repair blocks saving (see submit).
        function updateRepairRows() {
            const entered = {};
            $('.cost-row').each(function() {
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
            Object.keys(entered).forEach(function(id) {
                const repair = repairs.find(r => String(r.id) === id);
                if (!repair) { return; }
                const allowed = Math.max(0, repair.total - repair.paid + (savedByRepair[id] || 0));
                if (entered[id] > allowed + 0.004) {
                    notes.append($('<p>').addClass('at-repair-warning')
                        .text(`⚠️ ${repair.description}: R${entered[id].toFixed(2)} entered, but only R${allowed.toFixed(2)} is still owing.`));
                } else {
                    const weekly = repair.weekly !== null ? ` (suggested weekly R${repair.weekly.toFixed(2)})` : '';
                    notes.append($('<p>').addClass('at-help-text')
                        .text(`🔧 ${repair.description}: R${(allowed - entered[id]).toFixed(2)} left after this${weekly}`));
                }
            });
        }

        function recalcShortfall() {
            const totalIncome = parseFloat($('#total_income').val()) || 0;
            const cashReceived = parseFloat($('#cash_received').val()) || 0;
            const cardIncome = totalIncome - cashReceived;

            let fines = 0;
            let repairs = 0;
            $('.cost-row').each(function() {
                const reason = $(this).find('select[name="cost_reasons[]"]').val();
                const amount = parseFloat($(this).find('input[name="cost_amounts[]"]').val()) || 0;
                if (reason === 'Fines') {
                    fines += amount;
                } else if (reason === 'Vehicle Repairs') {
                    repairs += amount;
                }
            });

            const deductions = (window.carRentalPrice || 0) + fines + repairs;
            const net = cardIncome - deductions;

            $('#shortfallCardIncome').text(cardIncome.toFixed(2));
            $('#shortfallFines').text(fines.toFixed(2));
            $('#shortfallRepairs').text(repairs.toFixed(2));
            $('#shortfallNet').text(net.toFixed(2));

            updateRepairRows();
        }

        // Add cost row
        $(document).on('click', '#add-cost-row', function() {
            $('#cost-rows').append(costRowTemplate('', ''));
        });

        // Remove cost row
        $(document).on('click', '.remove-cost-row', function() {
            $(this).closest('.cost-row').remove();
            recalcShortfall();
        });

        // Live-recalculate the shortfall as relevant fields change
        $(document).on('input change', '#total_income, #cash_received, #shortfall_paid, select[name="cost_reasons[]"], select[name="cost_repair_ids[]"], input[name="cost_amounts[]"]', recalcShortfall);

        // Submit
        $(document).on('submit', '#edit-uber-form', function(e) {
            e.preventDefault();
            if (markUnlinkedRepairRows()) {
                alert('❌ Choose which repair each Vehicle Repairs payment pays off. If it is a new repair, add it under Repairs Owed first.');
                return;
            }
            const formData = $(this).serialize() + '&action=update';

            $.ajax({
                url: '<?= BASE_URL ?>/modules/Uber/api/index.php',
                type: 'POST',
                data: formData,
                dataType: 'json',
                success: function(res) {
                    if (res.success) {
                        // Straight to this week's fleet report
                        window.location.href = <?= json_encode($returnTo) ?> || ('<?= BASE_URL ?>/modules/Uber/report.php?id=' + id);
                    } else {
                        alert('❌ ' + res.message);
                    }
                },
                error: function() {
                    alert('❌ Failed to save changes.');
                }
            });
        });
    });
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>