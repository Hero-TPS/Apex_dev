<?php
// modules/Uber/add.php
$page_title = 'Log Uber Income';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/helper.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Uber', 'url' => BASE_URL . '/modules/Uber/'],
    ['label' => 'Add'],
]);
include ROOT_DIR . '/includes/header.php';

// Generate last 8 Mondays (2 months back), starting from the current week's Monday.
// This allows logging the current week on any day including Sunday.
$mondays = [];
$today = new DateTime('now', new DateTimeZone(TIME_ZONE));
$dayOfWeek = (int) $today->format('N'); // 1 = Monday, 7 = Sunday
$currentMonday = clone $today;
$currentMonday->modify('-' . ($dayOfWeek - 1) . ' days');
$currentMonday->setTime(0, 0, 0);
for ($i = 0; $i < 8; $i++) {
    $monday = clone $currentMonday;
    if ($i > 0) {
        $monday->modify("-{$i} weeks");
    }
    $mondays[] = $monday->format('Y-m-d');
}
// ?week= (the to-do line on the Dashboard) opens the form on that week
$default_monday = in_array($_GET['week'] ?? '', $mondays, true) ? $_GET['week'] : $mondays[0];

// Get existing weeks as Y-m-d strings
$stmt = $pdo->query("SELECT week_start FROM uber_income");
$existing_weeks_ymd = [];
while ($row = $stmt->fetch()) {
    $dt = new DateTime();
    $dt->setTimestamp($row['week_start']);
    $dt->setTimezone(new DateTimeZone(TIME_ZONE));
    $existing_weeks_ymd[] = $dt->format('Y-m-d');
}

// Fetch cost reasons for dropdown
$cost_reasons = fetchColumn($pdo, 'uber_cost_reasons', 'reason', 'reason ASC');

// Vehicle repairs a "Vehicle Repairs" cost row can be paid towards
$repair_options = getUberRepairOptions($pdo);

// Current car rental price, used for the shortfall calculation display
$car_rental_price = (float) getSystemVariable($pdo, 'car_rental_price');
?>

<div class="at-section">
    <form id="uberForm">
        <div class="form-group">
            <label>Week Start (Monday)</label>
            <select id="week_monday" name="week_monday" required>
                <?php foreach ($mondays as $monday): ?>
                    <?php
                    $dt = new DateTime($monday);
                    $display = formatDate($dt);
                    $exists = in_array($monday, $existing_weeks_ymd) ? ' (Exists)' : '';
                    $selected = ($monday == $default_monday) ? 'selected' : '';
                    ?>
                    <option value="<?= $monday ?>" <?= $selected ?>><?= $display ?><?= $exists ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="total_income">Total Uber Income (R) <span class="required">*</span></label>
            <input type="number" id="total_income" name="total_income" step="0.01" required>
        </div>

        <div class="form-group">
            <label for="cash_received">Cash Received (R) <span class="required">*</span></label>
            <input type="number" id="cash_received" name="cash_received" step="0.01" required>
        </div>

        <div class="form-group">
            <label for="total_trips">Total Trips <span class="required">*</span></label>
            <input type="number" id="total_trips" name="total_trips" min="0" required>
        </div>

        <div class="form-group">
            <label for="total_time_online">Total Time Online (hours) <span class="required">*</span></label>
            <input type="number" id="total_time_online" name="total_time_online" step="0.01" min="0" required>
        </div>

        <div class="form-group">
            <label>Additional Costs</label>
            <div id="additional-costs-container">
                <!-- Cost rows added dynamically -->
            </div>
            <button type="button" class="btn at-cost-add" id="addCostBtn">+ Add Cost</button>
            <div id="repairWarning"></div>
        </div>

        <div class="form-group">
            <h3>🏠 Rental Shortfall</h3>
            <p class="at-help-text">Record-keeping only — never used in Financials reports.</p>

            <div class="metric-row"><span>Card Income (Total Income − Cash)</span><span id="shortfallCardIncome">R0</span></div>
            <div class="metric-row"><span>Car Rental (weekly)</span><span id="shortfallCarRental"><?= formatMoney($car_rental_price) ?></span></div>
            <div class="metric-row"><span>Fines (Additional Costs)</span><span id="shortfallFines">R0</span></div>
            <div class="metric-row"><span>Repair payments (Additional Costs)</span><span id="shortfallRepairs">R0</span></div>
            <div class="metric-row"><span>Net This Week</span><strong id="shortfallNet">R0</strong></div>

            <div class="form-group">
                <label for="shortfall_paid">Amount Paid In (R)</label>
                <input type="number" id="shortfall_paid" name="shortfall_paid" step="0.01" min="0" value="0">
                <p class="at-help-text">Only fill this in if you actually paid money toward the rental company this week.</p>
            </div>
        </div>

        <div class="form-group">
            <label for="notes">Notes</label>
            <textarea id="notes" name="notes" rows="3" placeholder="Optional comments about this week"></textarea>
        </div>

        <button type="submit" class="btn" id="submitBtn">💾 Save Income</button>
    </form>
    <div id="result"></div>
</div>

<script src="<?= assetUrl('/assets/js/uber-costs.js') ?>"></script>
<script>
    const costReasons = <?= json_encode($cost_reasons) ?>;
    const carRentalPrice = <?= json_encode($car_rental_price) ?>;
    const repairs = <?= json_encode($repair_options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    // Nothing is saved yet on a new week, so no payments to add back when checking what is still owing
    const savedByRepair = {};

    function addCostRow(reason = '', amount = '', repairId = '', paidOn = '') {
        // The repair select is always in the row (so the three cost_*[] lists stay
        // aligned when posted) but only shown for the "Vehicle Repairs" reason.
        const row = $(`
            <div class="cost-row at-cost-entry">
                <select name="cost_reasons[]">
                    ${buildReasonOptions(reason)}
                </select>
                <input type="number" name="cost_amounts[]" step="0.01" min="0" placeholder="Amount (R)"
                    value="${amount}">
                <button type="button" class="remove-cost-btn action-btn delete-btn">✕</button>
                <select name="cost_repair_ids[]" class="at-cost-repair-select ${reason === 'Vehicle Repairs' ? '' : 'hidden'}">
                    ${buildRepairOptions(repairId)}
                </select>
                <label class="at-cost-paid-on ${reason === 'Vehicle Repairs' ? '' : 'hidden'}">Paid on
                    <input type="date" name="cost_paid_on[]" value="${paidOn}">
                </label>
            </div>
        `);
        $('#additional-costs-container').append(row);
    }

    $(document).ready(function () {

        $('#addCostBtn').on('click', function () {
            addCostRow();
        });

        $(document).on('click', '.remove-cost-btn', function () {
            $(this).closest('.cost-row').remove();
            recalcShortfall();
        });

        $(document).on('input change', '#total_income, #cash_received, #shortfall_paid, select[name="cost_reasons[]"], select[name="cost_repair_ids[]"], input[name="cost_amounts[]"]', recalcShortfall);

        // Initial calc on load (car rental already applies even with no income entered yet)
        recalcShortfall();

        $('#uberForm').on('submit', function (e) {
            e.preventDefault();

            const submitBtn = $('#submitBtn');
            const result = $('#result');

            if (markUnlinkedRepairRows()) {
                result.html('<div class="error-message">✗ Choose which repair each Vehicle Repairs payment pays off. If it is a new repair, add it under Repairs Owed first.</div>');
                return;
            }

            submitBtn.prop('disabled', true).text('Saving...');

            const formData = {
                action: 'add',
                week_monday: $('#week_monday').val(),
                total_income: $('#total_income').val(),
                cash_received: $('#cash_received').val(),
                total_trips: $('#total_trips').val(),
                total_time_online: $('#total_time_online').val(),
                shortfall_paid: $('#shortfall_paid').val(),
                notes: $('#notes').val().trim(),
                'cost_reasons[]': $('select[name="cost_reasons[]"]').map(function () { return $(this).val(); }).get(),
                'cost_amounts[]': $('input[name="cost_amounts[]"]').map(function () { return $(this).val(); }).get(),
                'cost_repair_ids[]': $('select[name="cost_repair_ids[]"]').map(function () { return $(this).val(); }).get(),
                'cost_paid_on[]': $('input[name="cost_paid_on[]"]').map(function () { return $(this).val(); }).get()
            };

            $.ajax({
                url: '<?= BASE_URL ?>/modules/Uber/api/index.php',
                type: 'POST',
                data: formData,
                dataType: 'json',
                success: function (response) {
                    if (response.success) {
                        result.html('<div class="success-message">✓ ' + response.message + '</div>');
                        $('#uberForm')[0].reset();
                        $('#additional-costs-container').empty();
                        setTimeout(() => {
                            // Straight to this week's fleet report
                            window.location.href = response.id
                                ? '<?= BASE_URL ?>/modules/Uber/report.php?id=' + response.id
                                : '<?= BASE_URL ?>/modules/Uber/';
                        }, 1500);
                    } else {
                        result.html('<div class="error-message">✗ ' + response.message + '</div>');
                    }
                },
                error: function (xhr) {
                    let errorMsg = 'Failed to save Uber income';
                    try {
                        const response = JSON.parse(xhr.responseText);
                        if (response.message) errorMsg = response.message;
                    } catch (e) {
                        errorMsg = xhr.responseText || 'Unknown error occurred';
                    }
                    result.html('<div class="error-message">✗ ' + errorMsg + '</div>');
                },
                complete: function () {
                    submitBtn.prop('disabled', false).text('💾 Save Income');
                }
            });
        });
    });
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
