<?php
// modules/Bookings/reports.php
$page_title = 'Booking Reports';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Bookings', 'url' => BASE_URL . '/modules/Bookings/'],
    ['label' => 'Reports'],
]);
include ROOT_DIR . '/includes/header.php';
$monthsBack = (int) getSystemVariable($pdo, 'financial_months_back');
if ($monthsBack < 1) {
    $monthsBack = 3;
}
$defaultMonthsBack = $monthsBack;
$monthsBack = applyMonthsOverride($monthsBack);

// Booking Reports also looks 3 months into the future, on top of the shared
// financial_months_back setting used for history. Hard-coded — this is scoped
// to Booking Reports only, not the shared setting used by Uber/Financials/Fuel.
$monthsAhead = 3;

$months = [];
$today        = new DateTime();
$firstOfMonth = new DateTime($today->format('Y-m-01'));
for ($i = -$monthsAhead; $i < $monthsBack; $i++) {
    $date = clone $firstOfMonth;
    $date->modify(($i <= 0 ? '+' . abs($i) : '-' . $i) . ' months');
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
?>

<?= renderMonthsOverrideToggle($monthsBack, $defaultMonthsBack) ?>

<div class="financial-dashboard">

    <?php foreach ($months as $m):
        $startDate = new DateTime("{$m['year']}-{$m['month']}-01");
        $endDate   = clone $startDate;
        $endDate->modify('last day of this month');

        // Same driver-commission-vs-cost rule as Financials: with a driver
        // assigned, income is the commission (booking_fee) even when it's
        // explicitly R0 — not the full trip cost, which goes to the driver.
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(
                CASE WHEN driver_id IS NOT NULL THEN COALESCE(booking_fee, 0) ELSE cost END
             ), 0) AS total_income, COUNT(*) AS booking_count
             FROM bookings WHERE trip_date BETWEEN ? AND ?"
        );
        $stmt->execute([$startDate->format('Y-m-d'), $endDate->format('Y-m-d')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $monthLabel = date('F Y', mktime(0, 0, 0, $m['month'], 1, $m['year']));

        $monthStart = new DateTime("{$m['year']}-{$m['month']}-01", $tz);
        $monthEnd   = clone $monthStart;
        $monthEnd->modify('last day of this month');
        $monthEnd->setTime(23, 59, 59);
        $isInProgressMonth = ($currentWeekMonday <= $monthEnd && $currentWeekSunday >= $monthStart);
    ?>
        <div class="financial-month-block<?= $isInProgressMonth ? ' week-in-progress-block' : '' ?>" data-year="<?= $m['year'] ?>" data-month="<?= $m['month'] ?>">
            <div class="month-header">
                <h3><?= htmlspecialchars($monthLabel) ?><?= $isInProgressMonth ? ' <span class="week-in-progress">⏳ In Progress</span>' : '' ?></h3>
                <span class="net-amount profit"><?= formatMoney($row['total_income']) ?></span>
            </div>

            <div class="metric-row"><span>Total Bookings:</span> <strong><?= (int) $row['booking_count'] ?></strong></div>
            <div class="metric-row"><span>Total Income:</span>   <strong><?= formatMoney($row['total_income']) ?></strong></div>

            <button class="toggle-weeks-btn" data-year="<?= $m['year'] ?>" data-month="<?= $m['month'] ?>">
                🔽 View Weeks
            </button>
            <div class="weeks-container hidden"></div>

            <button class="toggle-bookings-btn" data-year="<?= $m['year'] ?>" data-month="<?= $m['month'] ?>">
                📋 View Bookings
            </button>
            <div class="bookings-detail-container hidden"></div>
        </div>
    <?php endforeach; ?>
</div>

<script>
    function buildWeekBlock(week) {
        const inProgressBadge = week.in_progress
            ? '<span class="week-in-progress">⏳ In Progress</span>'
            : '';
        return `
            <div class="weekly-block${week.in_progress ? ' week-in-progress-block' : ''}">
                <div class="week-header">
                    <strong>Week: ${week.week_label} ${inProgressBadge}</strong>
                    <span class="net-amount profit">${formatMoney(week.total_income)}</span>
                </div>
                <div class="metric-row"><span>Bookings:</span>     <strong>${week.booking_count}</strong></div>
                <div class="metric-row"><span>Total Income:</span> <strong>${formatMoney(week.total_income)}</strong></div>
            </div>
        `;
    }

    var reportOverlapsById = {};

    function buildBookingsTable(bookings) {
        if (!bookings || bookings.length === 0) {
            return '<p class="at-report-empty">No bookings for this month.</p>';
        }
        var rows = bookings.map(function (b) {
            var driverCell = b.driver_name
                ? '<span class="at-report-driver">✓ ' + escapeHtml(b.driver_name) + '</span>'
                : '<span class="at-none">—</span>';
            var feeCell = b.booking_fee !== null && b.booking_fee !== undefined
                ? formatMoney(b.booking_fee)
                : '<span class="at-none">—</span>';
            var overlapBadge = '';
            if (b.overlaps && b.overlaps.length > 0) {
                reportOverlapsById[b.id] = b.overlaps;
                overlapBadge = ' <span class="at-overlap-badge" data-booking-id="' + b.id + '" title="Overlaps with another booking — tap for details">⚠️</span>';
            }
            return '<tr>' +
                '<td><a href="<?= BASE_URL ?>/modules/Bookings/view.php?id=' + b.id + '">' + escapeHtml(b.trip_date) + '</a></td>' +
                '<td>' + escapeHtml(b.start_time) + overlapBadge + '</td>' +
                '<td>' + escapeHtml(b.client_name) + '</td>' +
                '<td>' + escapeHtml(b.pickup) + '</td>' +
                '<td>' + escapeHtml(b.destination) + '</td>' +
                '<td>' + formatMoney(b.cost) + '</td>' +
                '<td>' + driverCell + '</td>' +
                '<td>' + escapeHtml(b.payment_badge) + (b.payment_received ? ' ✅' : ' ❌') + '</td>' +
                '<td>' + feeCell + '</td>' +
                '</tr>';
        }).join('');
        return '<table class="at-report-trips">' +
            '<thead><tr>' +
            '<th>Date</th>' +
            '<th>Time</th>' +
            '<th>Client</th>' +
            '<th>Pickup</th>' +
            '<th>Destination</th>' +
            '<th class="at-num">Cost</th>' +
            '<th>Driver</th>' +
            '<th>Payment</th>' +
            '<th class="at-num">Booking Fee</th>' +
            '</tr></thead>' +
            '<tbody>' + rows + '</tbody>' +
            '</table>';
    }

    $(document).ready(function () {
        // Scroll down to the current month on initial page load only —
        // future months now sort above it, so it's no longer the top block.
        var currentBlock = document.querySelector(
            '.financial-month-block[data-year="<?= (int) $today->format('Y') ?>"][data-month="<?= (int) $today->format('n') ?>"]'
        );
        if (currentBlock) {
            currentBlock.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        let currentlyOpenContainer = null;
        let currentlyOpenBookingsContainer = null;

        $(document).on('click', '.toggle-bookings-btn', function () {
            const button    = $(this);
            const year      = button.data('year');
            const month     = button.data('month');
            const container = button.next('.bookings-detail-container');

            if (currentlyOpenBookingsContainer && currentlyOpenBookingsContainer !== container[0]) {
                $(currentlyOpenBookingsContainer).addClass('hidden').empty();
                $(currentlyOpenBookingsContainer).prev('.toggle-bookings-btn').text('📋 View Bookings');
            }

            if (container.hasClass('hidden')) {
                if (container.is(':empty')) {
                    container.html('<div class="at-loading-line">Loading bookings…</div>');
                    $.ajax({
                        url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                        method: 'GET',
                        data: { action: 'monthly_bookings_list', year: year, month: month },
                        dataType: 'json',
                        success: function (response) {
                            container.empty();
                            if (response.success) {
                                container.html(buildBookingsTable(response.bookings));
                            } else {
                                container.html('<div class="error-message">⚠️ ' + (response.message || 'Failed to load') + '</div>');
                            }
                        },
                        error: function (xhr, status, err) {
                            container.html('<div class="error-message">⚠️ Network error: ' + err + '</div>');
                        }
                    });
                }
                container.removeClass('hidden');
                button.text('📋 Hide Bookings');
                currentlyOpenBookingsContainer = container[0];
            } else {
                container.addClass('hidden');
                button.text('📋 View Bookings');
                currentlyOpenBookingsContainer = null;
            }
        });

        $(document).on('click', '.at-overlap-badge', function () {
            var badge = $(this);
            var existing = badge.next('.at-overlap-detail');
            if (existing.length) {
                existing.remove();
                return;
            }
            $('.at-overlap-detail').remove();
            var overlaps = reportOverlapsById[badge.data('booking-id')] || [];
            var html = overlaps.map(function (o) {
                var driverText = o.driver_name ? ('Driver: ' + escapeHtml(o.driver_name)) : 'No driver assigned';
                return '<div>' + escapeHtml(o.start_time) + '–' + escapeHtml(o.end_time) +
                    ' — ' + escapeHtml(o.client_name) + ' (' + driverText + ')</div>';
            }).join('');
            badge.after('<div class="at-overlap-detail">' + html + '</div>');
        });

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
                    container.html('<div class="at-loading-line">Loading weeks…</div>');
                    $.ajax({
                        url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                        method: 'GET',
                        data: { action: 'weekly_bookings_by_month', year: year, month: month },
                        dataType: 'json',
                        success: function (response) {
                            container.empty();
                            if (response.success && response.data.length > 0) {
                                response.data.forEach(function (week) {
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
