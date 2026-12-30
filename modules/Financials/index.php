<?php
// modules/Financials/index.php
// Financial Summary: one month at a time (?month=YYYY-MM, this month by default) with Next / Prev month, like Compare
// to Last Year. View Weeks loads the month's Mon-Sun weeks from the Financials API.

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/modules/Financials/helper.php';

$page_title    = 'Financial Summary';
$show_breadcrumb = true;
$breadcrumb    = buildBreadcrumb([['label' => 'Financials']]);

include ROOT_DIR . '/includes/header.php';

$tz        = new DateTimeZone(TIME_ZONE);
$thisMonth = new DateTime((new DateTime('now', $tz))->format('Y-m-01'), $tz);

// From the first month with any figures up to this month
$firstMonth = financialsFirstMonth($pdo);
if ($firstMonth === null || $firstMonth > $thisMonth) {
    $firstMonth = clone $thisMonth;
}
$month = monthFromRequest($firstMonth, $thisMonth);

// Calculate current working week boundaries (Mon–Sun)
$todayDt    = new DateTime('now', $tz);
$dayOfWeek  = (int) $todayDt->format('N'); // 1=Mon, 7=Sun
$currentWeekMonday = clone $todayDt;
$currentWeekMonday->modify('-' . ($dayOfWeek - 1) . ' days');
$currentWeekMonday->setTime(0, 0, 0);
$currentWeekSunday = clone $currentWeekMonday;
$currentWeekSunday->modify('+6 days');
$currentWeekSunday->setTime(23, 59, 59);
?>

<div class="financial-dashboard">
    <?= renderMonthNav($month, $firstMonth, $thisMonth) ?>

    <div id="monthBody">
    <?php
        $m       = ['year' => (int) $month->format('Y'), 'month' => (int) $month->format('n')];
        $metrics = getMonthlyMetrics($pdo, $m['year'], $m['month']);

        $monthEnd = clone $month;
        $monthEnd->modify('last day of this month');
        $monthEnd->setTime(23, 59, 59);
        $isInProgressMonth = ($currentWeekMonday <= $monthEnd && $currentWeekSunday >= $month);
    ?>
        <div class="financial-month-block<?= $isInProgressMonth ? ' week-in-progress-block' : '' ?>" data-year="<?= $m['year'] ?>" data-month="<?= $m['month'] ?>">
            <div class="month-header">
                <h3>Net profit<?= $isInProgressMonth ? ' <span class="week-in-progress">⏳ In Progress</span>' : '' ?></h3>
                <span class="net-amount <?= ($metrics['net_profit'] >= 0) ? 'profit' : 'loss' ?>">
                    <?= formatMoney($metrics['net_profit']) ?>
                </span>
            </div>

            <!-- INCOME -->
            <div class="metric-row"><span>Uber Income:</span>    <span><?= formatMoney($metrics['uber_income']) ?></span></div>
            <div class="metric-row"><span>Bookings:</span>       <span><?= formatMoney($metrics['booking_income']) ?></span></div>
            <div class="metric-row"><span>Total Income:</span>   <strong><?= formatMoney($metrics['total_income']) ?></strong></div>

            <!-- UBER PAYOUT -->
            <div class="metric-row"><span>Uber Cash Received:</span> <span><?= formatMoney($metrics['uber_cash']) ?></span></div>
            <div class="metric-row"><span>Uber Payout:</span>        <strong><?= formatMoney($metrics['uber_payout']) ?></strong></div>

            <!-- EXPENSES -->
            <div class="metric-row"><span>Fuel Cost:</span>            <span><?= formatMoney($metrics['fuel_cost']) ?></span></div>
            <div class="metric-row"><span>Fuel Litres:</span>          <span><?= formatNumber($metrics['fuel_liters'],            2) ?> l</span></div>
            <div class="metric-row"><span>Car Rental:</span>           <span><?= formatMoney($metrics['car_rental']) ?></span></div>
            <div class="metric-row"><span>Vehicle Costs:</span>        <span><?= formatMoney($metrics['uber_additional_costs']) ?></span></div>
            <div class="metric-row"><span>Total Expenses:</span>       <strong><?= formatMoney($metrics['total_expenses']) ?></strong></div>

            <!-- KPIs -->
            <div class="metric-row"><span>Booking Trips:</span> <span><?= (int) $metrics['booking_trips'] ?></span></div>
            <div class="metric-row"><span>Uber Trips:</span>    <span><?= (int) $metrics['uber_trips']    ?></span></div>
            <div class="metric-row"><span>Total Trips:</span>   <strong><?= (int) $metrics['total_trips']  ?></strong></div>
            <div class="metric-row"><span>Total km:</span>      <span><?= formatNumber($metrics['total_trip_km'], 1) ?> km</span></div>
            <div class="metric-row"><span>Income / Trip:</span> <span><?= formatMoney($metrics['income_per_trip']) ?></span></div>
            <div class="metric-row"><span>Cost / km:</span>     <span><?= formatMoney($metrics['cost_per_km']) ?></span></div>
            <div class="metric-row"><span>Income / km:</span>   <span><?= formatMoney($metrics['income_per_km']) ?></span></div>
            <div class="metric-row"><span>Fuel Cost / km:</span><span><?= formatMoney($metrics['fuel_cost_per_km']) ?></span></div>
            <div class="metric-row"><span>Fuel Efficiency:</span><span><?= formatNumber($metrics['fuel_km_per_l'], 2) ?> km/l (<?= formatNumber($metrics['fuel_l_per_100km'], 2) ?> l/100km)</span></div>

            <button class="toggle-weeks-btn" data-year="<?= $m['year'] ?>" data-month="<?= $m['month'] ?>">
                🔽 View Weeks
            </button>
            <div class="weeks-container hidden"></div>
        </div>
    </div>
</div>

<script src="<?= assetUrl('/assets/js/month-nav.js') ?>"></script>

<script>
    function buildWeekBlock(week) {
        const start       = new Date(week.monday * 1000);
        const end         = new Date((week.display_sunday ?? week.sunday) * 1000);
        const profitClass = parseFloat(week.net_profit) >= 0 ? 'profit' : 'loss';
        const inProgressBadge = week.in_progress
            ? '<span class="week-in-progress">⏳ In Progress</span>'
            : '';

        return `
            <div class="weekly-block${week.in_progress ? ' week-in-progress-block' : ''}">
                <div class="week-header">
                    <strong>Week: ${formatDate(start)} – ${formatDate(end)} ${inProgressBadge}</strong>
                    <span class="net-amount ${profitClass}">${formatMoney(week.net_profit)}</span>
                </div>

                <div class="metric-row"><span>Uber Income:</span>    <span>${formatMoney(week.uber_income)}</span></div>
                <div class="metric-row"><span>Bookings:</span>       <span>${formatMoney(week.booking_income)}</span></div>
                <div class="metric-row"><span>Total Income:</span>   <strong>${formatMoney(week.total_income)}</strong></div>

                <div class="metric-row"><span>Uber Cash Received:</span> <span>${formatMoney(week.uber_cash)}</span></div>
                <div class="metric-row"><span>Uber Payout:</span>        <strong>${formatMoney(week.uber_payout)}</strong></div>

                <div class="metric-row"><span>Fuel Cost:</span>            <span>${formatMoney(week.fuel_cost)}</span></div>
                <div class="metric-row"><span>Fuel Litres:</span>          <span>${parseFloat(week.fuel_liters || 0).toFixed(2)} l</span></div>
                <div class="metric-row"><span>Car Rental:</span>           <span>${formatMoney(week.car_rental)}</span></div>
                <div class="metric-row"><span>Vehicle Costs:</span>        <span>${formatMoney(week.uber_additional_costs)}</span></div>
                <div class="metric-row"><span>Total Expenses:</span>       <strong>${formatMoney(week.total_expenses)}</strong></div>

                <div class="metric-row"><span>Booking Trips:</span> <span>${week.booking_trips}</span></div>
                <div class="metric-row"><span>Uber Trips:</span>    <span>${week.uber_trips}</span></div>
                <div class="metric-row"><span>Total Trips:</span>   <strong>${week.total_trips}</strong></div>
                <div class="metric-row"><span>Total km:</span>      <span>${parseFloat(week.total_trip_km || 0).toFixed(1)} km</span></div>
                <div class="metric-row"><span>Income / Trip:</span> <span>${formatMoney(week.income_per_trip)}</span></div>
                <div class="metric-row"><span>Cost / km:</span>     <span>${formatMoney(week.cost_per_km)}</span></div>
                <div class="metric-row"><span>Income / km:</span>   <span>${formatMoney(week.income_per_km)}</span></div>
                <div class="metric-row"><span>Fuel Cost / km:</span><span>${formatMoney(week.fuel_cost_per_km)}</span></div>
                <div class="metric-row"><span>Fuel Efficiency:</span><span>${parseFloat(week.fuel_km_per_l || 0).toFixed(2)} km/l (${parseFloat(week.fuel_l_per_100km || 0).toFixed(2)} l/100km)</span></div>
            </div>
        `;
    }

    $(document).ready(function () {
        let currentlyOpenContainer = null;

        $(document).on('click', '.toggle-weeks-btn', function () {
            const button    = $(this);
            const year      = button.data('year');
            const month     = button.data('month');
            const container = button.next('.weeks-container');

            // Close any other open container
            if (currentlyOpenContainer && currentlyOpenContainer !== container[0]) {
                $(currentlyOpenContainer).addClass('hidden').empty();
                $(currentlyOpenContainer).prev('.toggle-weeks-btn').text('🔽 View Weeks');
            }

            if (container.hasClass('hidden')) {
                if (container.is(':empty')) {
                    container.html('<div class="at-loading-line">Loading weeks…</div>');
                    $.ajax({
                        url: '<?= BASE_URL ?>/modules/Financials/api/index.php',
                        method: 'GET',
                        data: { action: 'get_weeks', year: year, month: month },
                        dataType: 'json',
                        success: function (response) {
                            container.empty();
                            if (response.success && response.weeks.length > 0) {
                                response.weeks.forEach(function (week) {
                                    container.append(buildWeekBlock(week));
                                });
                            } else if (response.success) {
                                container.html('<div class="error-message">No weeks found for this month.</div>');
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
    });
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
