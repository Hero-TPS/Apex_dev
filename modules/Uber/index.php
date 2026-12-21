<?php
// modules/Uber/index.php
$page_title = 'Uber Reports';
$page_subtitle = 'Monthly Summary';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/helper.php';
$breadcrumb = buildBreadcrumb([['label' => 'Uber']]);

$monthsBack = (int) getSystemVariable($pdo, 'financial_months_back');
if ($monthsBack < 1) {
    $monthsBack = 3;
}
$defaultMonthsBack = $monthsBack;
$monthsBack = applyMonthsOverride($monthsBack);

$months = [];
$today        = new DateTime();
$firstOfMonth = new DateTime($today->format('Y-m-01'));
for ($i = 0; $i < $monthsBack; $i++) {
    $date  = clone $firstOfMonth;
    $date->modify("-$i months");
    $months[] = [
        'year'  => (int) $date->format('Y'),
        'month' => (int) $date->format('n'),
    ];
}
usort($months, function ($a, $b) {
    if ($a['year'] !== $b['year']) {
        return $b['year'] - $a['year'];
    }
    return $b['month'] - $a['month'];
});

// Calculate current working week boundaries (Mon–Sun)
$tz = new DateTimeZone(TIME_ZONE);
$todayDt    = new DateTime('now', $tz);
$dayOfWeek  = (int) $todayDt->format('N'); // 1=Mon, 7=Sun
$currentWeekMonday = clone $todayDt;
$currentWeekMonday->modify('-' . ($dayOfWeek - 1) . ' days');
$currentWeekMonday->setTime(0, 0, 0);
$currentWeekSunday = clone $currentWeekMonday;
$currentWeekSunday->modify('+6 days');
$currentWeekSunday->setTime(23, 59, 59);

include ROOT_DIR . '/includes/header.php';

// Computed once for the whole page — every month's "Balance" row looks
// up its own entry from this rather than recomputing.
$balanceWalk = calculateUberBalanceWalk($pdo);

// Vehicle repairs still being paid off. Empty (and logged) if the repairs
// migration has not been run yet, so the rest of the page keeps working.
$openRepairs = [];
$repairsOwing = 0.0;
try {
    $openRepairs = getUberRepairs($pdo, true);
    foreach ($openRepairs as $openRepair) {
        $repairsOwing += $openRepair['remaining'];
    }
} catch (PDOException $e) {
    logError('UBER', 'Could not load vehicle repairs for the reports page', ['error' => $e->getMessage()]);
}

// === EXPORT SINCE LAST CORRECTION ===
// Finds the most recent week with a correction set, then gathers every
// week from that point forward (inclusive) for the PDF and CSV export buttons.
$lastOverrideId = null;
foreach ($balanceWalk as $wid => $entry) {
    if ($entry['is_override']) {
        $lastOverrideId = $wid; // last one wins — walk is in week order
    }
}

$exportRows = [];
if ($lastOverrideId !== null) {
    $walkIds = array_keys($balanceWalk);
    $startIndex = array_search($lastOverrideId, $walkIds, true);
    $relevantIds = array_slice($walkIds, $startIndex);

    $placeholders = implode(',', array_fill(0, count($relevantIds), '?'));
    $exportStmt = $pdo->prepare("SELECT * FROM uber_income WHERE id IN ($placeholders) ORDER BY week_start ASC, id ASC");
    $exportStmt->execute($relevantIds);

    foreach ($exportStmt->fetchAll(PDO::FETCH_ASSOC) as $wr) {
        $fin = calculateUberWeekFinancials($pdo, $wr);

        $wStart = new DateTime();
        $wStart->setTimestamp((int) $wr['week_start']);
        $wStart->setTimezone($tz);
        $wEnd = new DateTime();
        $wEnd->setTimestamp((int) $wr['week_end']);
        $wEnd->setTimezone($tz);

        $balEntry = $balanceWalk[(int) $wr['id']];

        $exportRows[] = [
            'week_display'    => $wStart->format('d M Y') . ' – ' . $wEnd->format('d M Y'),
            'card_income'     => $fin['card_income'],
            'car_rental'      => $fin['car_rental'],
            'fines'           => $fin['fines'],
            'vehicle_repairs' => $fin['vehicle_repairs'],
            'net'             => $fin['net'],
            'shortfall_paid'  => $fin['shortfall_paid'],
            'balance'         => $balEntry['balance'],
            'is_override'     => $balEntry['is_override'],
            'notes'           => $wr['notes'] ?? null,
        ];
    }
}
?>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>

<?= renderMonthsOverrideToggle($monthsBack, $defaultMonthsBack) ?>

<div class="financial-dashboard">
    <h2>🚗 Uber Reports (Last <?= htmlspecialchars($monthsBack) ?> Months)</h2>

    <a href="<?= BASE_URL ?>/modules/Uber/report.php" class="action-btn view-details-btn">📋 Latest Fleet Report</a>

    <?php if (!empty($exportRows)): ?>
        <button type="button" id="viewSinceCorrectionBtn" class="action-btn export-since-correction-btn">👁️ View Since Last Correction</button>

        <div id="sinceCorrectionTableContainer" class="uber-since-correction-container hidden">
            <button type="button" id="exportSinceCorrectionBtn" class="action-btn export-since-correction-btn">📄 Export to PDF</button>
            <button type="button" id="exportSinceCorrectionCsvBtn" class="action-btn export-since-correction-btn">📊 Export to CSV</button>
            <div id="sinceCorrectionTable"></div>
        </div>
    <?php endif; ?>

    <?php if (!empty($openRepairs)): ?>
        <div class="at-repair-summary">
            <strong>🔧 Vehicle repairs still owing:</strong> R<?= number_format($repairsOwing, 2) ?>
            <ul class="at-repair-payments-list">
                <?php foreach ($openRepairs as $openRepair): ?>
                    <li>
                        <span><?= htmlspecialchars($openRepair['description']) ?></span>
                        <strong>R<?= number_format($openRepair['remaining'], 2) ?></strong>
                    </li>
                <?php endforeach; ?>
            </ul>
            <a class="at-repair-summary-link" href="<?= BASE_URL ?>/modules/Uber/repairs.php">Manage repairs →</a>
        </div>
    <?php endif; ?>

    <?php foreach ($months as $m):
        $startDate = new DateTime("{$m['year']}-{$m['month']}-01", $tz);
        $endDate   = clone $startDate;
        $endDate->modify('last day of this month');

        $startUnix = $startDate->getTimestamp();
        $endUnix   = $endDate->getTimestamp();

        // === INCOME TOTALS ===
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(total_income), 0)     AS total_income,
                    COALESCE(SUM(cash_received), 0)     AS cash_received,
                    COALESCE(SUM(total_trips), 0)       AS total_trips,
                    COALESCE(SUM(total_time_online), 0) AS total_time_online,
                    COALESCE(SUM(shortfall_paid), 0)    AS shortfall_paid,
                    COUNT(*)                            AS week_count
             FROM uber_income
             WHERE week_start BETWEEN ? AND ?"
        );
        $stmt->execute([$startUnix, $endUnix]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        // === ADDITIONAL COSTS (separate to avoid row multiplication) ===
        $costStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(uac.amount), 0) AS additional_costs
             FROM uber_additional_costs uac
             JOIN uber_income ui ON uac.uber_income_id = ui.id
             WHERE ui.week_start BETWEEN ? AND ?"
        );
        $costStmt->execute([$startUnix, $endUnix]);
        $row['additional_costs'] = (float) $costStmt->fetchColumn();

        // Fines + Vehicle Repairs only, for the Total Net calc — matches
        // calculateUberWeekFinancials() in helper.php
        $shortfallCostStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(uac.amount), 0) AS amount
             FROM uber_additional_costs uac
             JOIN uber_income ui ON uac.uber_income_id = ui.id
             WHERE ui.week_start BETWEEN ? AND ?
             AND uac.reason IN ('Fines', 'Vehicle Repairs')"
        );
        $shortfallCostStmt->execute([$startUnix, $endUnix]);
        $finesAndRepairs = (float) $shortfallCostStmt->fetchColumn();

        // Car rental per week, each priced as it stood that week (override, else the
        // historical rate) — the same rule as the weekly rows and the balance
        $rentalStmt = $pdo->prepare(
            "SELECT week_start, rental_override FROM uber_income WHERE week_start BETWEEN ? AND ?"
        );
        $rentalStmt->execute([$startUnix, $endUnix]);
        $monthRental = 0.0;
        foreach ($rentalStmt->fetchAll(PDO::FETCH_ASSOC) as $week) {
            $monthRental += resolveCarRentalForWeek($pdo, $week['rental_override'], resolveUberWeekSunday($week));
        }

        $cardIncome = $row['total_income'] - $row['cash_received'];
        $totalNet   = $cardIncome - $monthRental - $finesAndRepairs;
        $monthLabel = date('F Y', mktime(0, 0, 0, $m['month'], 1, $m['year']));

        // === BALANCE (last resolved week in this month, if any) ===
        $lastWeekStmt = $pdo->prepare(
            "SELECT id FROM uber_income WHERE week_start BETWEEN ? AND ? ORDER BY week_start DESC LIMIT 1"
        );
        $lastWeekStmt->execute([$startUnix, $endUnix]);
        $lastWeekId = $lastWeekStmt->fetchColumn();
        $monthBalance = $lastWeekId ? ($balanceWalk[(int) $lastWeekId]['balance'] ?? null) : null;

        $correctionStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM uber_income WHERE week_start BETWEEN ? AND ? AND balance_override IS NOT NULL"
        );
        $correctionStmt->execute([$startUnix, $endUnix]);
        $monthHasCorrection = (int) $correctionStmt->fetchColumn() > 0;

        $monthStart = new DateTime("{$m['year']}-{$m['month']}-01", $tz);
        $monthEnd   = clone $monthStart;
        $monthEnd->modify('last day of this month');
        $monthEnd->setTime(23, 59, 59);
        $isInProgressMonth = ($currentWeekMonday <= $monthEnd && $currentWeekSunday >= $monthStart);
    ?>
        <div class="financial-month-block<?= $isInProgressMonth ? ' week-in-progress-block' : '' ?>" data-year="<?= $m['year'] ?>" data-month="<?= $m['month'] ?>">
            <div class="month-header">
                <h3><?= htmlspecialchars($monthLabel) ?><?= $isInProgressMonth ? ' <span class="week-in-progress">⏳ In Progress</span>' : '' ?></h3>
                <span class="net-amount profit">R<?= number_format($row['total_income'], 2) ?></span>
            </div>

            <div class="metric-row"><span>Total Income:</span>      <strong>R<?= number_format($row['total_income'], 2) ?></strong></div>
            <div class="metric-row"><span>Cash Received:</span>     <span>R<?= number_format($row['cash_received'], 2) ?></span></div>
            <div class="metric-row"><span>Card Income:</span>        <span>R<?= number_format($cardIncome, 2) ?></span></div>
            <div class="metric-row"><span>Total Trips:</span>        <strong><?= (int) $row['total_trips'] ?></strong></div>
            <div class="metric-row"><span>Time Online:</span>        <span><?= number_format($row['total_time_online'], 1) ?> hrs</span></div>
            <div class="metric-row"><span>Additional Costs:</span>   <span>R<?= number_format($row['additional_costs'], 2) ?></span></div>
            <div class="metric-row"><span>Total Net:</span>          <strong class="net-amount <?= $totalNet >= 0 ? 'profit' : 'loss' ?>">R<?= number_format($totalNet, 2) ?></strong></div>
            <div class="metric-row"><span>Total Paid In:</span>      <span>R<?= number_format($row['shortfall_paid'], 2) ?></span></div>
            <?php if ($monthBalance !== null): ?>
                <div class="metric-row"><span>Balance:</span> <strong>R<?= number_format($monthBalance, 2) ?></strong></div>
            <?php endif; ?>
            <?php if ($monthHasCorrection): ?>
                <div class="metric-row"><span></span><span class="at-balance-flag">⚠️ Balance manually corrected this month</span></div>
            <?php endif; ?>

            <button class="toggle-weeks-btn" data-year="<?= $m['year'] ?>" data-month="<?= $m['month'] ?>">
                🔽 View Weeks
            </button>
            <div class="weeks-container hidden"></div>
        </div>
    <?php endforeach; ?>
</div>

<script>
    const exportRows = <?= json_encode($exportRows) ?>;

    function exportSinceLastCorrection() {
        const { jsPDF } = window.jspdf;
        const doc = new jsPDF({ orientation: 'landscape' });

        doc.setFontSize(14);
        doc.text('Uber Rental Balance — Since Last Correction', 14, 15);

        const rows = [];
        exportRows.forEach(function (w) {
            const balanceText = w.balance !== null
                ? 'R' + parseFloat(w.balance).toFixed(2) + (w.is_override ? ' (corrected)' : '')
                : '—';
            rows.push([
                w.week_display,
                'R' + parseFloat(w.card_income).toFixed(2),
                'R' + parseFloat(w.car_rental).toFixed(2),
                'R' + parseFloat(w.fines).toFixed(2),
                'R' + parseFloat(w.vehicle_repairs).toFixed(2),
                'R' + parseFloat(w.net).toFixed(2),
                'R' + parseFloat(w.shortfall_paid).toFixed(2),
                balanceText
            ]);
            if (w.notes) {
                rows.push([{ content: 'Notes: ' + w.notes, colSpan: 8, styles: { fontStyle: 'italic' } }]);
            }
        });

        doc.autoTable({
            startY: 22,
            head: [['Week', 'Card Income', 'Rental', 'Fines', 'Repairs', 'Net', 'Paid In', 'Balance']],
            body: rows,
            styles: { fontSize: 8 },
            headStyles: { fillColor: [60, 60, 60] },
            margin: { left: 14, right: 14 }
        });

        doc.save('uber-balance-since-last-correction.pdf');
    }

    // CSV export for opening in Google Sheets / LibreOffice (File > Import).
    // Amounts are plain numbers (no "R" prefix) so the sheet can sum them,
    // and notes get their own column instead of a separate row.
    function exportSinceLastCorrectionCsv() {
        const csvCell = function (value) {
            const text = String(value ?? '');
            return '"' + text.replace(/"/g, '""') + '"';
        };
        const money = function (value) {
            return parseFloat(value).toFixed(2);
        };

        const lines = [
            ['Week', 'Card Income', 'Rental', 'Fines', 'Repairs', 'Net', 'Paid In', 'Balance', 'Corrected', 'Notes']
                .map(csvCell).join(',')
        ];

        exportRows.forEach(function (w) {
            lines.push([
                csvCell(w.week_display),
                money(w.card_income),
                money(w.car_rental),
                money(w.fines),
                money(w.vehicle_repairs),
                money(w.net),
                money(w.shortfall_paid),
                w.balance !== null ? money(w.balance) : '',
                csvCell(w.is_override ? 'Yes' : ''),
                csvCell(w.notes)
            ].join(','));
        });

        // BOM so the en dash in the week range survives the import
        const blob = new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'uber-balance-since-last-correction.csv';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
    }

    function renderSinceCorrectionTable() {
        const rowsHtml = exportRows.map(function (w) {
            const balanceText = w.balance !== null
                ? 'R' + parseFloat(w.balance).toFixed(2) + (w.is_override ? ' (corrected)' : '')
                : '—';
            return `
                <tr>
                    <td>${w.week_display}</td>
                    <td>R${parseFloat(w.card_income).toFixed(2)}</td>
                    <td>R${parseFloat(w.car_rental).toFixed(2)}</td>
                    <td>R${parseFloat(w.fines).toFixed(2)}</td>
                    <td>R${parseFloat(w.vehicle_repairs).toFixed(2)}</td>
                    <td>R${parseFloat(w.net).toFixed(2)}</td>
                    <td>R${parseFloat(w.shortfall_paid).toFixed(2)}</td>
                    <td>${balanceText}</td>
                </tr>
                ${w.notes ? `<tr class="uber-since-correction-notes-row"><td colspan="8"><strong>Notes:</strong> ${escapeHtml(w.notes)}</td></tr>` : ''}
            `;
        }).join('');

        $('#sinceCorrectionTable').html(`
            <table class="uber-since-correction-table">
                <thead>
                    <tr>
                        <th>Week</th>
                        <th>Card Income</th>
                        <th>Rental</th>
                        <th>Fines</th>
                        <th>Repairs</th>
                        <th>Net</th>
                        <th>Paid In</th>
                        <th>Balance</th>
                    </tr>
                </thead>
                <tbody>${rowsHtml}</tbody>
            </table>
        `);
    }

    function escapeHtml(str) {
        return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function buildWeekBlock(log) {
        let costsHtml = '—';
        if (log.additional_costs && log.additional_costs.length > 0) {
            // A payment towards a vehicle repair also shows which repair it was for
            costsHtml = log.additional_costs.map(c =>
                `${c.reason}${c.repair_description ? ' (' + escapeHtml(c.repair_description) + ')' : ''}: R ${parseFloat(c.amount).toFixed(2)}`
            ).join('<br>');
        }
        const cardIncome = (parseFloat(log.total_income) - parseFloat(log.cash_received)).toFixed(2);
        const inProgressBadge = log.in_progress
            ? '<span class="week-in-progress">⏳ In Progress</span>'
            : '';

        let balanceRowsHtml = '';
        const bal = log.balance || { balance: null, is_override: false, override_at: null };
        if (bal.balance !== null) {
            balanceRowsHtml = `<div class="metric-row"><span>Balance:</span><strong>R${parseFloat(bal.balance).toFixed(2)}</strong></div>`;
            if (bal.is_override) {
                const d = bal.override_at ? new Date(bal.override_at.replace(' ', 'T')) : null;
                const dateStr = d ? d.toLocaleDateString() : '';
                balanceRowsHtml += `<div class="metric-row"><span></span><span class="at-balance-flag">⚠️ Balance manually corrected${dateStr ? ' on ' + dateStr : ''}</span></div>`;
            }
        }

        const currentBalanceForInput = bal.balance !== null ? bal.balance : '';

        return `
            <div class="weekly-block${log.in_progress ? ' week-in-progress-block' : ''}">
                <div class="week-header">
                    <strong>Week: ${log.week_display} ${inProgressBadge}</strong>
                    <span class="net-amount profit">R${parseFloat(log.total_income || 0).toFixed(2)}</span>
                </div>
                <div class="metric-row"><span>Total Income:</span>    <strong>R${parseFloat(log.total_income || 0).toFixed(2)}</strong></div>
                <div class="metric-row"><span>Cash Received:</span>   <span>R${parseFloat(log.cash_received || 0).toFixed(2)}</span></div>
                <div class="metric-row"><span>Card Income:</span>     <span>R${cardIncome}</span></div>
                <div class="metric-row"><span>Total Trips:</span>     <strong>${log.total_trips}</strong></div>
                <div class="metric-row"><span>Time Online:</span>     <span>${parseFloat(log.total_time_online || 0).toFixed(1)} hrs</span></div>
                <div class="metric-row"><span>Additional Costs:</span><span>${costsHtml}</span></div>
                <div class="metric-row"><span>Car Rental:</span><span>R${parseFloat(log.financials.car_rental || 0).toFixed(2)}</span></div>
                ${log.financials.car_rental_is_override ? `<div class="metric-row"><span></span><span class="at-balance-flag">⚠️ Rental overridden this week${log.financials.car_rental_override_at ? ' on ' + new Date(log.financials.car_rental_override_at.replace(' ', 'T')).toLocaleDateString() : ''}</span></div>` : ''}
                <div class="metric-row"><span>Fines:</span><span>R${parseFloat(log.financials.fines || 0).toFixed(2)}</span></div>
                <div class="metric-row"><span>Vehicle Repairs:</span><span>R${parseFloat(log.financials.vehicle_repairs || 0).toFixed(2)}</span></div>
                <div class="metric-row"><span>Net This Week:</span><strong class="net-amount ${parseFloat(log.financials.net || 0) >= 0 ? 'profit' : 'loss'}">R${parseFloat(log.financials.net || 0).toFixed(2)}</strong></div>
                <div class="metric-row"><span>Paid In:</span><span>R${parseFloat(log.financials.shortfall_paid || 0).toFixed(2)}</span></div>
                ${balanceRowsHtml}
                ${log.notes ? `<div class="metric-row"><span>Notes:</span><span class="at-uber-notes">${escapeHtml(log.notes)}</span></div>` : ''}
                <div class="metric-row">
                    <span></span>
                    <span class="at-uber-actions">
                        <button type="button" class="action-btn correct-balance-btn" data-id="${log.id}" data-current="${currentBalanceForInput}" data-has-override="${bal.is_override}">⚙️ Correct Balance</button>
                        <button type="button" class="action-btn correct-rental-btn" data-id="${log.id}" data-current="${log.financials.car_rental_is_override ? log.financials.car_rental : ''}" data-has-override="${log.financials.car_rental_is_override}">🔧 Override Rental</button>
                        <button type="button" class="action-btn note-btn" data-id="${log.id}" data-current="${escapeHtml(log.notes || '')}">📝 ${log.notes ? 'Edit' : 'Add'} Note</button>
                    </span>
                </div>
                <div class="balance-correction-form hidden" data-id="${log.id}">
                    <p class="at-balance-flag at-balance-correction-hint">Positive = you're ahead. Negative = you're behind.</p>
                    <input type="number" step="0.01" class="balance-correction-input" placeholder="Corrected balance">
                    <button type="button" class="action-btn save-correction-btn" data-id="${log.id}">💾 Save</button>
                    ${bal.is_override ? `<button type="button" class="action-btn delete-btn clear-correction-btn" data-id="${log.id}">🗑️ Clear</button>` : ''}
                    <button type="button" class="action-btn cancel-correction-btn">✖ Cancel</button>
                </div>
                <div class="rental-correction-form hidden" data-id="${log.id}">
                    <p class="at-balance-flag at-balance-correction-hint">One-off rental amount for this week only. Clears back to the normal rate.</p>
                    <input type="number" step="0.01" class="rental-correction-input" placeholder="Overridden rental for this week">
                    <button type="button" class="action-btn save-rental-btn" data-id="${log.id}">💾 Save</button>
                    ${log.financials.car_rental_is_override ? `<button type="button" class="action-btn delete-btn clear-rental-btn" data-id="${log.id}">🗑️ Clear</button>` : ''}
                    <button type="button" class="action-btn cancel-rental-btn">✖ Cancel</button>
                </div>
                <div class="note-form hidden" data-id="${log.id}">
                    <textarea class="note-input" rows="3" placeholder="Comments about this week"></textarea>
                    <button type="button" class="action-btn save-note-btn" data-id="${log.id}">💾 Save</button>
                    <button type="button" class="action-btn cancel-note-btn">✖ Cancel</button>
                </div>
                <div class="metric-row">
                    <span></span>
                    <span class="at-uber-actions">
                        <a href="<?= BASE_URL ?>/modules/Uber/report.php?id=${log.id}" class="action-btn view-details-btn">📋 Fleet Report</a>
                        <a data-return href="<?= BASE_URL ?>/modules/Uber/edit.php?id=${log.id}" class="action-btn edit-btn">✏️ Edit</a>
                        <button class="action-btn delete-btn" data-id="${log.id}">🗑️ Delete</button>
                    </span>
                </div>
            </div>
        `;
    }

    $(document).ready(function () {
        $('#exportSinceCorrectionBtn').on('click', exportSinceLastCorrection);
        $('#exportSinceCorrectionCsvBtn').on('click', exportSinceLastCorrectionCsv);
        $('#viewSinceCorrectionBtn').on('click', function () {
            const container = $('#sinceCorrectionTableContainer');
            if (container.hasClass('hidden')) {
                renderSinceCorrectionTable();
            }
            container.toggleClass('hidden');
        });
        let currentlyOpenContainer = null;

        $(document).on('click', '.toggle-weeks-btn', function () {
            const button    = $(this);
            const year      = button.data('year');
            const month     = button.data('month');
            const container = button.next('.weeks-container');

            if (currentlyOpenContainer && currentlyOpenContainer !== container[0]) {
                $(currentlyOpenContainer).addClass('hidden').empty();
                $(currentlyOpenContainer).prev('.toggle-weeks-btn').text('🔽 View Weeks');
            }

            if (container.hasClass('hidden')) {
                if (container.is(':empty')) {
                    container.html('<div style="text-align:center; padding:10px;">Loading weeks…</div>');
                    $.ajax({
                        url: '<?= BASE_URL ?>/modules/Uber/api/index.php',
                        method: 'GET',
                        data: { action: 'get_by_month', year: year, month: month },
                        dataType: 'json',
                        success: function (response) {
                            container.empty();
                            if (response.success && response.data.length > 0) {
                                response.data.forEach(function (log) {
                                    container.append(buildWeekBlock(log));
                                });
                            } else if (response.success) {
                                container.html('<div class="error-message">No Uber records found for this month.</div>');
                            } else {
                                container.html('<div class="error-message">⚠️ ' + (response.message || 'Failed to load weeks') + '</div>');
                            }
                        },
                        error: function (xhr, status, err) {
                            container.html('<div class="error-message">⚠️ Network error: ' + err + '</div>');
                        }
                    });
                }
                container.removeClass('hidden');
                button.text('🔼 Hide Weeks');
                currentlyOpenContainer = container[0];
            } else {
                container.addClass('hidden');
                button.text('🔽 View Weeks');
                currentlyOpenContainer = null;
            }
        });

        // Delete handler for Uber records inside weekly blocks
        $(document).on('click', '.delete-btn:not(.clear-correction-btn)', function () {
            if (!confirm('Delete this week\'s income?')) return;
            const id = $(this).data('id');

            $.ajax({
                url: '<?= BASE_URL ?>/modules/Uber/api/index.php',
                type: 'POST',
                data: { action: 'delete', id: id },
                dataType: 'json',
                success: function (res) {
                    if (res.success) {
                        // Remove the weekly-block and reset its container so it reloads next time
                        const weekBlock = $('button[data-id="' + id + '"]').closest('.weekly-block');
                        const container = weekBlock.closest('.weeks-container');
                        weekBlock.fadeOut(function () {
                            $(this).remove();
                            if (container.find('.weekly-block').length === 0) {
                                container.html('<div class="error-message">No Uber records found for this month.</div>');
                            }
                        });
                        showNotification('✓ ' + res.message, 'success');
                    } else {
                        showNotification('✗ ' + res.message, 'error');
                    }
                },
                error: function () {
                    showNotification('❌ Failed to delete record', 'error');
                }
            });
        });

        // Open the correction form for a week
        $(document).on('click', '.correct-balance-btn', function () {
            const id = $(this).data('id');
            const current = $(this).data('current');
            const form = $('.balance-correction-form[data-id="' + id + '"]');
            form.find('.balance-correction-input').val(current);
            form.removeClass('hidden');
        });

        $(document).on('click', '.cancel-correction-btn', function () {
            $(this).closest('.balance-correction-form').addClass('hidden');
        });

        $(document).on('click', '.save-correction-btn', function () {
            const id = $(this).data('id');
            const form = $(this).closest('.balance-correction-form');
            const value = form.find('.balance-correction-input').val();

            if (value === '' || isNaN(parseFloat(value))) {
                showNotification('✗ Enter a value first', 'error');
                return;
            }

            saveBalanceCorrection(id, value);
        });

        $(document).on('click', '.clear-correction-btn', function () {
            const id = $(this).data('id');
            if (!confirm('Clear this correction? The balance will go back to being calculated normally.')) return;
            saveBalanceCorrection(id, '');
        });

        function saveBalanceCorrection(id, value) {
            $.ajax({
                url: '<?= BASE_URL ?>/modules/Uber/api/index.php',
                type: 'POST',
                data: { action: 'set_balance_override', id: id, value: value },
                dataType: 'json',
                success: function (res) {
                    if (res.success) {
                        showNotification('✓ ' + res.message + ' — reloading…', 'success');
                        setTimeout(function () { location.reload(); }, 1200);
                    } else {
                        showNotification('✗ ' + res.message, 'error');
                    }
                },
                error: function () {
                    showNotification('❌ Failed to save correction', 'error');
                }
            });
        }

        // Open the rental override form for a week
        $(document).on('click', '.correct-rental-btn', function () {
            const id = $(this).data('id');
            const current = $(this).data('current');
            const form = $('.rental-correction-form[data-id="' + id + '"]');
            form.find('.rental-correction-input').val(current);
            form.removeClass('hidden');
        });

        $(document).on('click', '.cancel-rental-btn', function () {
            $(this).closest('.rental-correction-form').addClass('hidden');
        });

        $(document).on('click', '.save-rental-btn', function () {
            const id = $(this).data('id');
            const form = $(this).closest('.rental-correction-form');
            const value = form.find('.rental-correction-input').val();

            if (value === '' || isNaN(parseFloat(value))) {
                showNotification('✗ Enter a value first', 'error');
                return;
            }

            saveRentalOverride(id, value);
        });

        $(document).on('click', '.clear-rental-btn', function () {
            const id = $(this).data('id');
            if (!confirm('Clear this override? Rental for this week will go back to the normal rate.')) return;
            saveRentalOverride(id, '');
        });

        function saveRentalOverride(id, value) {
            $.ajax({
                url: '<?= BASE_URL ?>/modules/Uber/api/index.php',
                type: 'POST',
                data: { action: 'set_rental_override', id: id, value: value },
                dataType: 'json',
                success: function (res) {
                    if (res.success) {
                        showNotification('✓ ' + res.message + ' — reloading…', 'success');
                        setTimeout(function () { location.reload(); }, 1200);
                    } else {
                        showNotification('✗ ' + res.message, 'error');
                    }
                },
                error: function () {
                    showNotification('❌ Failed to save rental override', 'error');
                }
            });
        }

        // Open the note form for a week
        $(document).on('click', '.note-btn', function () {
            const id = $(this).data('id');
            const current = $(this).attr('data-current') || '';
            const form = $('.note-form[data-id="' + id + '"]');
            form.find('.note-input').val(current);
            form.removeClass('hidden');
        });

        $(document).on('click', '.cancel-note-btn', function () {
            $(this).closest('.note-form').addClass('hidden');
        });

        $(document).on('click', '.save-note-btn', function () {
            const id = $(this).data('id');
            const form = $(this).closest('.note-form');
            const value = form.find('.note-input').val().trim();

            $.ajax({
                url: '<?= BASE_URL ?>/modules/Uber/api/index.php',
                type: 'POST',
                data: { action: 'update_notes', id: id, notes: value },
                dataType: 'json',
                success: function (res) {
                    if (res.success) {
                        showNotification('✓ ' + res.message + ' — reloading…', 'success');
                        setTimeout(function () { location.reload(); }, 1200);
                    } else {
                        showNotification('✗ ' + res.message, 'error');
                    }
                },
                error: function () {
                    showNotification('❌ Failed to save note', 'error');
                }
            });
        });

        function showNotification(message, type) {
            const className = type === 'success' ? 'success-message' : 'error-message';
            const notification = $('<div class="' + className + '">' + message + '</div>');
            $('.financial-dashboard').before(notification);
            setTimeout(function () {
                notification.fadeOut(function () {
                    $(this).remove();
                });
            }, 5000);
        }
    });
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
