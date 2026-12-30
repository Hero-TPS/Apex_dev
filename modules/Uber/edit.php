<?php
// modules/Uber/edit.php
$page_title = 'Edit Uber Income';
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
    <div id="edit-form-container">
        <p>Loading...</p>
    </div>
</div>

<script src="<?= assetUrl('/assets/js/uber-costs.js') ?>"></script>
<script>
    const costReasons = <?= json_encode($cost_reasons) ?>;
    const repairs = <?= json_encode($repair_options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    // What this week already pays towards each repair, as saved. A repair's "paid" figure
    // includes it, so it is added back when checking what is still owing. Filled when the week loads.
    let savedByRepair = {};

    function costRowTemplate(reason, amount, repairId = '', paidOn = '') {
        // The repair select is always in the row (so the three cost_*[] lists stay
        // aligned when posted) but only shown for the "Vehicle Repairs" reason.
        return `
        <div class="cost-row at-cost-entry at-cost-entry--edit">
            <select name="cost_reasons[]">
                ${buildReasonOptions(reason)}
            </select>
            <input type="number" step="0.01" name="cost_amounts[]" placeholder="Amount" value="${amount}">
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
                    <button type="button" id="add-cost-row" class="action-btn save">+ Add Cost</button>
                    <div id="repairWarning"></div>

                    <div class="form-group">
                        <h3>🏠 Rental Shortfall</h3>
                        <p class="at-help-text">Record-keeping only — never used in Financials reports.</p>

                        <div class="metric-row"><span>Card Income (Total Income − Cash)</span><span id="shortfallCardIncome">R0</span></div>
                        <div class="metric-row"><span>Car Rental (weekly)</span><span id="shortfallCarRental">${formatMoney(r.financials.car_rental)}</span></div>
                        <div class="metric-row"><span>Fines (Additional Costs)</span><span id="shortfallFines">R0</span></div>
                        <div class="metric-row"><span>Repair payments (Additional Costs)</span><span id="shortfallRepairs">R0</span></div>
                        <div class="metric-row"><span>Net This Week</span><strong id="shortfallNet">R0</strong></div>

                        <div class="form-group">
                            <label for="shortfall_paid">Amount Paid In (R)</label>
                            <input type="number" id="shortfall_paid" name="shortfall_paid" step="0.01" min="0" value="${r.shortfall_paid}">
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="notes">Notes</label>
                        <textarea id="notes" name="notes" rows="3" placeholder="Optional comments about this week">${escapeHtml(r.notes)}</textarea>
                    </div>

                    <div class="form-actions at-uber-form-actions">
                        <button type="submit" class="action-btn save">💾 Save Changes</button>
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
                showAlert('❌ Choose which repair each Vehicle Repairs payment pays off. If it is a new repair, add it under Repairs Owed first.');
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
                        showAlert('❌ ' + res.message);
                    }
                },
                error: function() {
                    showAlert('❌ Failed to save changes.');
                }
            });
        });
    });
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>