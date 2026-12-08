<?php
// modules/Financials/balance_sheet.php
$page_title      = 'Balance Sheet';
$page_subtitle   = 'Last 12 months, monthly summaries and details';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/modules/Financials/helper.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Financials', 'url' => BASE_URL . '/modules/Financials/'],
    ['label' => 'Balance Sheet'],
]);

$monthsBack = (int) getSystemVariable($pdo, 'financial_months_back');
if ($monthsBack < 1) {
    $monthsBack = 3;
}
$defaultMonthsBack = $monthsBack;
$monthsBack = applyMonthsOverride($monthsBack);

$tz           = new DateTimeZone(TIME_ZONE);
$today        = new DateTime('now', $tz);
$firstOfMonth = new DateTime($today->format('Y-m-01'), $tz);

// A month is only "closed" once the Sunday of the last Mon–Sun week that started
// within that month has fully passed.
$isClosedMonth = function (array $m) use ($tz, $today): bool {
    $lastDay = new DateTime("{$m['year']}-{$m['month']}-01", $tz);
    $lastDay->modify('last day of this month');

    // Last Monday on or before the last day of the month
    $lastMonday = clone $lastDay;
    if ($lastMonday->format('N') !== '1') {
        $lastMonday->modify('last monday');
    }

    // Closing Sunday of that week = last Monday + 6 days
    $closingSunday = clone $lastMonday;
    $closingSunday->modify('+6 days');
    $closingSunday->setTime(23, 59, 59);

    return $closingSunday <= $today;
};

// The most recent $monthsBack closed months, newest first. Months still open
// are skipped, so the page always shows the full number of months.
$months = [];
for ($i = 1; count($months) < $monthsBack && $i <= $monthsBack + 2; $i++) {
    $date = clone $firstOfMonth;
    $date->modify("-$i months");
    $candidate = [
        'year'  => (int) $date->format('Y'),
        'month' => (int) $date->format('n'),
    ];
    if ($isClosedMonth($candidate)) {
        $months[] = $candidate;
    }
}

// Car rental per billing week (Mon–Sun weeks that start in the month): the
// weekly override set in Uber if there is one, otherwise the rate in effect
// that week from the rate history — same rule as getMonthlyMetrics().
$carRentalWeeksForMonth = function (int $year, int $month) use ($pdo, $tz): array {
    $monday = new DateTime("$year-$month-01", $tz);
    if ($monday->format('N') !== '1') {
        $monday->modify('next monday');
    }
    $lastDay = new DateTime("$year-$month-01", $tz);
    $lastDay->modify('last day of this month');

    $overrideStmt = $pdo->prepare("SELECT rental_override FROM uber_income WHERE week_start = ?");
    $weeks   = [];
    $weekNum = 1;
    while ($monday <= $lastDay) {
        $sunday = clone $monday;
        $sunday->modify('+6 days');

        $overrideStmt->execute([$monday->getTimestamp()]);
        $override = $overrideStmt->fetchColumn();

        $weeks[] = [
            'date'   => $monday->format('d M Y'),
            'label'  => 'Car Rental – Week ' . $weekNum,
            'amount' => resolveCarRentalForWeek(
                $pdo,
                ($override === false) ? null : $override,
                $sunday->format('Y-m-d')
            ),
        ];
        $monday->modify('+1 week');
        $weekNum++;
    }
    return $weeks;
};

// === LAST 12 MONTHS SUMMARY ===
// The 12 most recent closed months, independent of the months-back setting.
$yearMonths = [];
$probe = clone $firstOfMonth;
for ($i = 0; $i < 3 && count($yearMonths) === 0; $i++) {
    $probe->modify('-1 month');
    $candidate = ['year' => (int) $probe->format('Y'), 'month' => (int) $probe->format('n')];
    if ($isClosedMonth($candidate)) {
        $yearMonths[] = $candidate;
    }
}
if ($yearMonths) {
    for ($i = 1; $i < 12; $i++) {
        $date = clone $probe;
        $date->modify("-$i months");
        $yearMonths[] = ['year' => (int) $date->format('Y'), 'month' => (int) $date->format('n')];
    }
}

$yearSummary = null;
if ($yearMonths) {
    $latest   = $yearMonths[0];
    $earliest = $yearMonths[count($yearMonths) - 1];

    $yStart = new DateTime("{$earliest['year']}-{$earliest['month']}-01", $tz);
    $yEnd   = new DateTime("{$latest['year']}-{$latest['month']}-01", $tz);
    $yEnd->modify('last day of this month');
    $yEndFull = clone $yEnd;
    $yEndFull->setTime(23, 59, 59);
    $yStartTs = $yStart->getTimestamp();
    $yEndTs   = $yEndFull->getTimestamp();

    $stmt = $pdo->prepare(
        "SELECT UPPER(COALESCE(payment_method, 'CASH')) AS pay_method,
                SUM(CASE WHEN driver_id IS NOT NULL THEN COALESCE(booking_fee, 0) ELSE cost END) AS total
         FROM bookings
         WHERE trip_date BETWEEN ? AND ?
         GROUP BY pay_method
         ORDER BY pay_method ASC"
    );
    $stmt->execute([$yStart->format('Y-m-d'), $yEnd->format('Y-m-d')]);
    $ySummaryBookings = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ySummaryBookings[$row['pay_method']] = (float) $row['total'];
    }

    $stmt = $pdo->prepare(
        "SELECT total_income, cash_received
         FROM uber_income
         WHERE week_start BETWEEN ? AND ?"
    );
    $stmt->execute([$yStartTs, $yEndTs]);
    $ySummaryUberEft  = 0.0;
    $ySummaryUberCash = 0.0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $ySummaryUberEft  += max(0.0, (float) $u['total_income'] - (float) $u['cash_received']);
        $ySummaryUberCash += (float) $u['cash_received'];
    }

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(total_cost), 0)
         FROM fuel_logs
         WHERE log_timestamp BETWEEN ? AND ?"
    );
    $stmt->execute([$yStartTs, $yEndTs]);
    $ySummaryFuel = (float) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COALESCE(uac.reason, 'Other') AS cost_reason, SUM(uac.amount) AS total
         FROM uber_additional_costs uac
         JOIN uber_income ui ON uac.uber_income_id = ui.id
         WHERE ui.week_start BETWEEN ? AND ?
         GROUP BY cost_reason
         ORDER BY cost_reason ASC"
    );
    $stmt->execute([$yStartTs, $yEndTs]);
    $ySummaryUberCosts = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ySummaryUberCosts[$row['cost_reason']] = (float) $row['total'];
    }

    $ySummaryCarRental = 0.0;
    foreach ($yearMonths as $ym) {
        foreach ($carRentalWeeksForMonth($ym['year'], $ym['month']) as $cr) {
            $ySummaryCarRental += $cr['amount'];
        }
    }

    $ySummaryTotalIncome   = array_sum($ySummaryBookings) + $ySummaryUberEft + $ySummaryUberCash;
    $ySummaryTotalExpenses = $ySummaryFuel + array_sum($ySummaryUberCosts) + $ySummaryCarRental;

    $yearSummary = [
        'range'      => $yStart->format('M Y') . ' – ' . $yEnd->format('M Y'),
        'bookings'   => $ySummaryBookings,
        'uberEft'    => $ySummaryUberEft,
        'uberCash'   => $ySummaryUberCash,
        'fuel'       => $ySummaryFuel,
        'uberCosts'  => $ySummaryUberCosts,
        'carRental'  => $ySummaryCarRental,
        'income'     => $ySummaryTotalIncome,
        'expenses'   => $ySummaryTotalExpenses,
        'net'        => $ySummaryTotalIncome - $ySummaryTotalExpenses,
    ];
}

// === PER-MONTH DATA (used by both the summaries and the details sections) ===
$monthData = [];
foreach ($months as $m) {

    $startDate    = new DateTime("{$m['year']}-{$m['month']}-01", $tz);
    $endDate      = clone $startDate;
    $endDate->modify('last day of this month');

    $startDateStr = $startDate->format('Y-m-d');
    $endDateStr   = $endDate->format('Y-m-d');

    $endDateFull  = clone $endDate;
    $endDateFull->setTime(23, 59, 59);

    $fuelStart    = $startDate->getTimestamp();
    $fuelEnd      = $endDateFull->getTimestamp();
    $uberStart    = $fuelStart;
    $uberEnd      = $fuelEnd;

    $monthLabel   = date('F Y', mktime(0, 0, 0, $m['month'], 1, $m['year']));

    // === BOOKINGS ===
    $stmt = $pdo->prepare(
        "SELECT b.id, b.trip_date, b.start_time, b.cost, b.payment_method, b.driver_id, b.booking_fee
         FROM bookings b
         WHERE b.trip_date BETWEEN ? AND ?
         ORDER BY b.trip_date ASC, b.start_time ASC"
    );
    $stmt->execute([$startDateStr, $endDateStr]);
    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // === UBER INCOME ===
    $stmt = $pdo->prepare(
        "SELECT week_start, week_end, total_income, cash_received
         FROM uber_income
         WHERE week_start BETWEEN ? AND ?
         ORDER BY week_start ASC"
    );
    $stmt->execute([$uberStart, $uberEnd]);
    $uberRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // === FUEL LOGS ===
    $stmt = $pdo->prepare(
        "SELECT log_timestamp, total_cost, payment_method
         FROM fuel_logs
         WHERE log_timestamp BETWEEN ? AND ?
         ORDER BY log_timestamp ASC"
    );
    $stmt->execute([$fuelStart, $fuelEnd]);
    $fuelRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // === UBER ADDITIONAL COSTS ===
    $stmt = $pdo->prepare(
        "SELECT uac.amount, uac.reason, ui.week_start
         FROM uber_additional_costs uac
         JOIN uber_income ui ON uac.uber_income_id = ui.id
         WHERE ui.week_start BETWEEN ? AND ?
         ORDER BY ui.week_start ASC, uac.id ASC"
    );
    $stmt->execute([$uberStart, $uberEnd]);
    $uberCosts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // === CAR RENTAL (per billing week: override, else historical rate) ===
    $carRentalWeeks = $carRentalWeeksForMonth($m['year'], $m['month']);

    // With a driver assigned, only the driver booking fee is our income (even an
    // explicit R0 fee), never the full trip cost — same rule as helper.php.
    foreach ($bookings as $bk => $b) {
        $bookings[$bk]['income'] = !empty($b['driver_id'])
            ? (float) ($b['booking_fee'] ?? 0)
            : (float) $b['cost'];
    }

    // === TOTALS ===
    $totalCredits = 0.0;
    foreach ($bookings  as $b) { $totalCredits += $b['income'];               }
    foreach ($uberRows  as $u) { $totalCredits += (float) $u['total_income']; }

    $totalDebits = 0.0;
    foreach ($fuelRows       as $f)  { $totalDebits += (float) $f['total_cost']; }
    foreach ($uberCosts      as $uc) { $totalDebits += (float) $uc['amount'];    }
    foreach ($carRentalWeeks as $cr) { $totalDebits += $cr['amount'];            }

    $netBalance = $totalCredits - $totalDebits;

    // === MONTHLY SUMMARY (grouped totals for this month) ===
    $mSummaryBookings = [];
    foreach ($bookings as $b) {
        $mMethod = strtoupper($b['payment_method'] ?? 'CASH');
        $mSummaryBookings[$mMethod] = ($mSummaryBookings[$mMethod] ?? 0.0) + $b['income'];
    }
    ksort($mSummaryBookings);

    $mSummaryUberEft  = 0.0;
    $mSummaryUberCash = 0.0;
    foreach ($uberRows as $u) {
        $mSummaryUberEft  += max(0.0, (float) $u['total_income'] - (float) $u['cash_received']);
        $mSummaryUberCash += (float) $u['cash_received'];
    }

    $mSummaryFuel = 0.0;
    foreach ($fuelRows as $f) {
        $mSummaryFuel += (float) $f['total_cost'];
    }

    $mSummaryUberCosts = [];
    foreach ($uberCosts as $uc) {
        $reason = $uc['reason'] ?? 'Other';
        $mSummaryUberCosts[$reason] = ($mSummaryUberCosts[$reason] ?? 0.0) + (float) $uc['amount'];
    }
    ksort($mSummaryUberCosts);

    $mSummaryCarRental = array_sum(array_column($carRentalWeeks, 'amount'));

    $mSummaryTotalIncome   = array_sum($mSummaryBookings) + $mSummaryUberEft + $mSummaryUberCash;
    $mSummaryTotalExpenses = $mSummaryFuel + array_sum($mSummaryUberCosts) + $mSummaryCarRental;

    $monthData[] = compact(
        'monthLabel',
        'netBalance',
        'bookings',
        'uberRows',
        'fuelRows',
        'uberCosts',
        'carRentalWeeks',
        'totalCredits',
        'totalDebits',
        'mSummaryBookings',
        'mSummaryUberEft',
        'mSummaryUberCash',
        'mSummaryFuel',
        'mSummaryUberCosts',
        'mSummaryCarRental',
        'mSummaryTotalIncome',
        'mSummaryTotalExpenses',
    );
}

include ROOT_DIR . '/includes/header.php';
?>

<div class="balance-sheet-page">

    <div class="bs-top-bar no-print">
        <h2>📊 Balance Sheet</h2>
        <button onclick="window.print()" class="bs-print-btn">🖨️ Print / Save as PDF</button>
    </div>

    <?php if ($yearSummary): $ys = $yearSummary; ?>
    <div class="bs-section-title"><span>Last 12 Months</span></div>
    <div class="bs-month-block bs-year-block">

        <div class="bs-month-title">
            <div class="bs-month-name">
                Total <span class="bs-year-range"><?= htmlspecialchars($ys['range']) ?></span>
            </div>
            <div class="bs-net <?= $ys['net'] >= 0 ? 'profit' : 'loss' ?>">
                Net: R <?= number_format(abs($ys['net']), 2) ?> <?= $ys['net'] >= 0 ? '(Credit)' : '(Debit)' ?>
            </div>
        </div>

        <div class="bs-summary-tables">

            <table class="bs-summary-table">
                <thead>
                    <tr>
                        <th colspan="2" class="bs-section-head bs-credit-head">INCOME SUMMARY</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($ys['bookings'] as $yMethod => $yTotal): ?>
                    <tr>
                        <td>Bookings (<?= htmlspecialchars($yMethod) ?>)</td>
                        <td class="bs-amt"><?= number_format($yTotal, 2) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (round($ys['uberEft'], 2) > 0): ?>
                    <tr>
                        <td>Uber Payouts (EFT)</td>
                        <td class="bs-amt"><?= number_format($ys['uberEft'], 2) ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (round($ys['uberCash'], 2) > 0): ?>
                    <tr>
                        <td>Uber Cash</td>
                        <td class="bs-amt"><?= number_format($ys['uberCash'], 2) ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (empty($ys['bookings']) && round($ys['uberEft'], 2) <= 0 && round($ys['uberCash'], 2) <= 0): ?>
                    <tr>
                        <td colspan="2" class="bs-empty">No income recorded in the last 12 months.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bs-total-row">
                        <td class="bs-total-label">TOTAL INCOME</td>
                        <td class="bs-amt bs-total-amt"><?= number_format($ys['income'], 2) ?></td>
                    </tr>
                </tfoot>
            </table>

            <table class="bs-summary-table">
                <thead>
                    <tr>
                        <th colspan="2" class="bs-section-head bs-debit-head">EXPENSE SUMMARY</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (round($ys['fuel'], 2) > 0): ?>
                    <tr>
                        <td>Fuel Fill-ups</td>
                        <td class="bs-amt"><?= number_format($ys['fuel'], 2) ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php foreach ($ys['uberCosts'] as $yReason => $yCostTotal): ?>
                    <tr>
                        <td>Vehicle Cost – <?= htmlspecialchars($yReason) ?></td>
                        <td class="bs-amt"><?= number_format($yCostTotal, 2) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (round($ys['carRental'], 2) > 0): ?>
                    <tr>
                        <td>Car Rental</td>
                        <td class="bs-amt"><?= number_format($ys['carRental'], 2) ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (round($ys['fuel'], 2) <= 0 && empty($ys['uberCosts']) && round($ys['carRental'], 2) <= 0): ?>
                    <tr>
                        <td colspan="2" class="bs-empty">No expenses recorded in the last 12 months.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bs-total-row">
                        <td class="bs-total-label">TOTAL EXPENSES</td>
                        <td class="bs-amt bs-total-amt"><?= number_format($ys['expenses'], 2) ?></td>
                    </tr>
                </tfoot>
            </table>

        </div><!-- .bs-summary-tables -->

        <div class="bs-net-summary <?= $ys['net'] >= 0 ? 'profit' : 'loss' ?>">
            <span class="bs-net-label">NET BALANCE · 12 MONTHS</span>
            <span class="bs-net-value">
                R <?= number_format(abs($ys['net']), 2) ?>
                <?= $ys['net'] >= 0 ? 'CREDIT' : 'DEBIT' ?>
            </span>
        </div>

    </div><!-- .bs-year-block -->
    <?php endif; ?>

    <!-- ============ MONTHLY SUMMARIES ============ -->
    <div class="bs-section-title<?= $yearSummary ? ' bs-page-break' : '' ?>">
        <span>Monthly Summaries</span>
        <span class="no-print"><?= renderMonthsOverrideToggle($monthsBack, $defaultMonthsBack) ?></span>
    </div>
    <p class="bs-section-note">Last <?= count($monthData) ?> closed <?= count($monthData) === 1 ? 'month' : 'months' ?>, newest first.</p>

    <?php foreach ($monthData as $md): extract($md); ?>
    <div class="bs-month-block">

        <!-- Month Title Bar -->
        <div class="bs-month-title">
            <div class="bs-month-name"><?= htmlspecialchars($monthLabel) ?></div>
            <div class="bs-net <?= $netBalance >= 0 ? 'profit' : 'loss' ?>">
                Net: R <?= number_format(abs($netBalance), 2) ?> <?= $netBalance >= 0 ? '(Credit)' : '(Debit)' ?>
            </div>
        </div>


        <!-- ============ MONTHLY SUMMARY ============ -->
        <div class="bs-summary-tables">

            <!-- Income Summary -->
            <table class="bs-summary-table">
                <thead>
                    <tr>
                        <th colspan="2" class="bs-section-head bs-credit-head">INCOME SUMMARY</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($mSummaryBookings as $mMethod => $mTotal): ?>
                    <tr>
                        <td>Bookings (<?= htmlspecialchars($mMethod) ?>)</td>
                        <td class="bs-amt"><?= number_format($mTotal, 2) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (round($mSummaryUberEft, 2) > 0): ?>
                    <tr>
                        <td>Uber Payouts (EFT)</td>
                        <td class="bs-amt"><?= number_format($mSummaryUberEft, 2) ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (round($mSummaryUberCash, 2) > 0): ?>
                    <tr>
                        <td>Uber Cash</td>
                        <td class="bs-amt"><?= number_format($mSummaryUberCash, 2) ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (empty($mSummaryBookings) && round($mSummaryUberEft, 2) <= 0 && round($mSummaryUberCash, 2) <= 0): ?>
                    <tr>
                        <td colspan="2" class="bs-empty">No income recorded for this month.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bs-total-row">
                        <td class="bs-total-label">TOTAL INCOME</td>
                        <td class="bs-amt bs-total-amt"><?= number_format($mSummaryTotalIncome, 2) ?></td>
                    </tr>
                </tfoot>
            </table>

            <!-- Expense Summary -->
            <table class="bs-summary-table">
                <thead>
                    <tr>
                        <th colspan="2" class="bs-section-head bs-debit-head">EXPENSE SUMMARY</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (round($mSummaryFuel, 2) > 0): ?>
                    <tr>
                        <td>Fuel Fill-ups</td>
                        <td class="bs-amt"><?= number_format($mSummaryFuel, 2) ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php foreach ($mSummaryUberCosts as $mReason => $mCostTotal): ?>
                    <tr>
                        <td>Vehicle Cost – <?= htmlspecialchars($mReason) ?></td>
                        <td class="bs-amt"><?= number_format($mCostTotal, 2) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (round($mSummaryCarRental, 2) > 0): ?>
                    <tr>
                        <td>Car Rental</td>
                        <td class="bs-amt"><?= number_format($mSummaryCarRental, 2) ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (round($mSummaryFuel, 2) <= 0 && empty($mSummaryUberCosts) && round($mSummaryCarRental, 2) <= 0): ?>
                    <tr>
                        <td colspan="2" class="bs-empty">No expenses recorded for this month.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bs-total-row">
                        <td class="bs-total-label">TOTAL EXPENSES</td>
                        <td class="bs-amt bs-total-amt"><?= number_format($mSummaryTotalExpenses, 2) ?></td>
                    </tr>
                </tfoot>
            </table>

        </div><!-- .bs-summary-tables -->

    </div><!-- .bs-month-block -->
    <?php endforeach; ?>

    <!-- ============ MONTHLY DETAILS ============ -->
    <div class="bs-section-title bs-page-break"><span>Monthly Details</span></div>
    <p class="bs-section-note">Every transaction for the same months.</p>

    <?php foreach ($monthData as $idx => $md): extract($md); ?>
    <div class="bs-month-block<?= $idx > 0 ? ' bs-page-break' : '' ?>">

        <!-- Month Title Bar -->
        <div class="bs-month-title">
            <div class="bs-month-name"><?= htmlspecialchars($monthLabel) ?></div>
            <div class="bs-net <?= $netBalance >= 0 ? 'profit' : 'loss' ?>">
                Net: R <?= number_format(abs($netBalance), 2) ?> <?= $netBalance >= 0 ? '(Credit)' : '(Debit)' ?>
            </div>
        </div>

        <!-- ============ CREDITS TABLE ============ -->
        <table class="bs-table">
            <thead>
                <tr>
                    <th colspan="4" class="bs-section-head bs-credit-head">CREDITS — MONEY IN</th>
                </tr>
                <tr class="bs-col-head">
                    <th class="bs-col-date">Date</th>
                    <th class="bs-col-desc">Description</th>
                    <th class="bs-col-method">Method</th>
                    <th class="bs-col-amt">Amount (R)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($bookings as $b):
                    $method  = strtoupper($b['payment_method'] ?? 'cash');
                    $desc    = !empty($b['driver_id']) ? 'Driver booking fee' : 'Booked trip';
                    $amount  = $b['income'];
                ?>
                <tr>
                    <td><?= htmlspecialchars(date('d M Y', strtotime($b['trip_date']))) ?></td>
                    <td><?= htmlspecialchars($desc) ?> <a href="<?= BASE_URL ?>/modules/Bookings/view.php?id=<?= (int) $b['id'] ?>">#<?= (int) $b['id'] ?></a></td>
                    <td class="bs-method <?= ['EFT' => 'bs-eft', 'CARD' => 'bs-card'][$method] ?? 'bs-cash' ?>"><?= $method ?></td>
                    <td class="bs-amt"><?= number_format($amount, 2) ?></td>
                </tr>
                <?php endforeach; ?>

                <?php foreach ($uberRows as $u):
                    $wStart  = new DateTime('@' . $u['week_start']);
                    $wStart->setTimezone($tz);
                    $wEnd    = new DateTime('@' . $u['week_end']);
                    $wEnd->setTimezone($tz);
                    $wLabel  = $wStart->format('d M') . ' – ' . $wEnd->format('d M Y');
                    $eftAmt  = (float) $u['total_income'] - (float) $u['cash_received'];
                    $cashAmt = (float) $u['cash_received'];
                ?>
                <?php if ($eftAmt > 0.001): ?>
                <tr>
                    <td><?= htmlspecialchars($wStart->format('d M Y')) ?></td>
                    <td>Uber Payout – <?= htmlspecialchars($wLabel) ?></td>
                    <td class="bs-method bs-eft">EFT</td>
                    <td class="bs-amt"><?= number_format($eftAmt, 2) ?></td>
                </tr>
                <?php endif; ?>
                <?php if ($cashAmt > 0.001): ?>
                <tr>
                    <td><?= htmlspecialchars($wStart->format('d M Y')) ?></td>
                    <td>Uber Cash – <?= htmlspecialchars($wLabel) ?></td>
                    <td class="bs-method bs-cash">CASH</td>
                    <td class="bs-amt"><?= number_format($cashAmt, 2) ?></td>
                </tr>
                <?php endif; ?>
                <?php endforeach; ?>

                <?php if (empty($bookings) && empty($uberRows)): ?>
                <tr>
                    <td colspan="4" class="bs-empty">No income recorded for this month.</td>
                </tr>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr class="bs-total-row">
                    <td colspan="3" class="bs-total-label">TOTAL CREDITS</td>
                    <td class="bs-amt bs-total-amt"><?= number_format($totalCredits, 2) ?></td>
                </tr>
            </tfoot>
        </table>

        <!-- ============ DEBITS TABLE ============ -->
        <div class="bs-page-break">
        <table class="bs-table">
            <thead>
                <tr>
                    <th colspan="4" class="bs-section-head bs-debit-head">DEBITS — MONEY OUT</th>
                </tr>
                <tr class="bs-col-head">
                    <th class="bs-col-date">Date</th>
                    <th class="bs-col-desc">Description</th>
                    <th class="bs-col-method">Method</th>
                    <th class="bs-col-amt">Amount (R)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($fuelRows as $f):
                    $fDate   = new DateTime('@' . $f['log_timestamp']);
                    $fDate->setTimezone($tz);
                    $fMethod = strtoupper($f['payment_method'] ?? 'cash');
                ?>
                <tr>
                    <td><?= htmlspecialchars($fDate->format('d M Y')) ?></td>
                    <td>Fuel Fill-up</td>
                    <td class="bs-method <?= $fMethod === 'EFT' ? 'bs-eft' : 'bs-cash' ?>"><?= $fMethod ?></td>
                    <td class="bs-amt"><?= number_format((float) $f['total_cost'], 2) ?></td>
                </tr>
                <?php endforeach; ?>

                <?php foreach ($uberCosts as $uc):
                    $cDate = new DateTime('@' . $uc['week_start']);
                    $cDate->setTimezone($tz);
                ?>
                <tr>
                    <td><?= htmlspecialchars($cDate->format('d M Y')) ?></td>
                    <td>Vehicle Cost – <?= htmlspecialchars($uc['reason'] ?? '') ?></td>
                    <td class="bs-method">—</td>
                    <td class="bs-amt"><?= number_format((float) $uc['amount'], 2) ?></td>
                </tr>
                <?php endforeach; ?>

                <?php foreach ($carRentalWeeks as $cr): ?>
                <tr>
                    <td><?= htmlspecialchars($cr['date']) ?></td>
                    <td><?= htmlspecialchars($cr['label']) ?></td>
                    <td class="bs-method">—</td>
                    <td class="bs-amt"><?= number_format($cr['amount'], 2) ?></td>
                </tr>
                <?php endforeach; ?>

                <?php if (empty($fuelRows) && empty($uberCosts) && empty($carRentalWeeks)): ?>
                <tr>
                    <td colspan="4" class="bs-empty">No expenses recorded for this month.</td>
                </tr>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr class="bs-total-row">
                    <td colspan="3" class="bs-total-label">TOTAL DEBITS</td>
                    <td class="bs-amt bs-total-amt"><?= number_format($totalDebits, 2) ?></td>
                </tr>
            </tfoot>
        </table>
        </div><!-- .bs-page-break -->
        
        <!-- Net Balance Summary -->
        <div class="bs-net-summary <?= $netBalance >= 0 ? 'profit' : 'loss' ?>">
            <span class="bs-net-label">NET BALANCE</span>
            <span class="bs-net-value">
                R <?= number_format(abs($netBalance), 2) ?>
                <?= $netBalance >= 0 ? 'CREDIT' : 'DEBIT' ?>
            </span>
        </div>

    </div><!-- .bs-month-block -->
    <?php endforeach; ?>

</div><!-- .balance-sheet-page -->

<?php include ROOT_DIR . '/includes/footer.php'; ?>
