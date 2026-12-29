<?php
// modules/Financials/last_year.php
// Compare to Last Year: one month against the same month last year (?month=YYYY-MM, this month by default), also for
// months ahead (Apex booked so far). Actual figures only, no estimates or advice. Read only; the sums are in
// last_year_helper.php.
$page_title      = 'Compare to Last Year';
$page_subtitle   = 'Compare to Last Year';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/modules/Financials/helper.php';
require_once ROOT_DIR . '/modules/Financials/last_year_helper.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Financials', 'url' => BASE_URL . '/modules/Financials/'],
    ['label' => 'Last Year'],
]);

$tz        = new DateTimeZone(TIME_ZONE);
$now       = new DateTime('now', $tz);
$thisMonth = new DateTime($now->format('Y-m-01'), $tz);

// From the first month with a last year to compare, up to 11 months ahead (after that, last year has not happened yet)
$firstMonth = lastYearFirstMonth($pdo);
if ($firstMonth === null || $firstMonth > $thisMonth) {
    $firstMonth = clone $thisMonth;
}
$lastMonth = (clone $thisMonth)->modify('+11 months');

$month = clone $thisMonth;
if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) ($_GET['month'] ?? ''))) {
    $month = new DateTime($_GET['month'] . '-01', $tz);
}
$month = max($firstMonth, min($lastMonth, $month));
$prev  = (clone $month)->modify('-1 month');
$next  = (clone $month)->modify('+1 month');

$weeks    = lastYearWeeks($pdo, $month, $now);
$counted  = array_values(array_filter($weeks, fn($w) => $w['status'] === 'done'));
$waiting  = array_values(array_filter($weeks, fn($w) => $w['status'] === 'waiting'));
$closed   = count($counted) === count($weeks);

$monthName = $month->format('F');
$yearNow   = $month->format('Y');
$yearLast  = (string) ((int) $yearNow - 1);

// The totals: the counted weeks. A month with none yet shows what is booked for Apex against the whole month last year.
$lastAll    = lastYearTotals($weeks, 'last');
$booked     = lastYearTotals($weeks, 'now')['booking_income'];
$totals     = lastYearTotals($counted, 'now');
$totalsLast = $counted ? lastYearTotals($counted, 'last') : $lastAll;
$difference = round($totals['income'] - $totalsLast['income']);
$noLastYear = $lastAll['booking_income'] + $lastAll['uber_income'] + $lastAll['fuel_cost'] <= 0;

// The bar: income so far against last year's whole month, or Apex booked while no week is counted yet
$barNow  = $counted ? $totals['income'] : $booked;
$barLast = $counted ? $lastAll['income'] : $lastAll['booking_income'];
$percent = $barLast > 0 ? max(0, min(100, $barNow / $barLast * 100)) : null;

$notes = ['waiting' => 'no Uber yet', 'running' => 'running', 'done' => '', 'future' => ''];
$bars = function (string $key) use ($weeks, $notes): array {
    return array_map(fn($w) => [
        $w['monday']->format('j M'), $notes[$w['status']], $w['last'][$key], $w['now'][$key],
    ], $weeks);
};
$changeCell = function (float $change, int $sign): string {
    $change = round($change);
    $class = $change == 0 ? '' : ($change * $sign > 0 ? 'at-ly-good' : 'at-ly-bad');
    return '<td class="' . $class . '">' . ($change > 0 ? '+' : '') . lastYearRand($change) . '</td>';
};

include ROOT_DIR . '/includes/header.php';
?>

<div class="at-ly">
    <div class="at-day-nav">
        <span class="at-ly-nav-side">
            <?php if ($prev >= $firstMonth): ?>
                <a class="page-action-btn back" href="?month=<?= $prev->format('Y-m') ?>">← <?= $prev->format('M') ?></a>
            <?php endif; ?>
        </span>
        <span class="at-ly-month">
            <strong><?= $month->format('F Y') ?></strong>
            <small>vs <?= $month->format('M') . ' ' . $yearLast ?> ·
                <?= $closed ? 'finished' : ($counted ? count($counted) . ' of ' . count($weeks) . ' weeks' : 'looking ahead') ?></small>
        </span>
        <span class="at-ly-nav-side">
            <?php if ($next <= $lastMonth): ?>
                <a class="page-action-btn back" href="?month=<?= $next->format('Y-m') ?>"><?= $next->format('M') ?> →</a>
            <?php endif; ?>
        </span>
    </div>

    <?php if ($noLastYear): ?>
        <div class="at-ly-note">There are no figures for these weeks last year, so there is nothing to compare with yet.</div>
    <?php endif; ?>
    <?php if ($waiting): ?>
        <div class="at-ly-note">⏳ Uber is not entered yet for <?= implode(' and ', array_map(fn($w) => lastYearRange($w['monday'], $w['sunday']), $waiting)) ?>.
            <a href="<?= BASE_URL ?>/modules/Uber/add.php">Add it</a> to count that week.</div>
    <?php endif; ?>

    <?php if (!$noLastYear): ?>
        <div class="at-ly-target">
            <?php if ($counted): ?>
                <div>Income after costs<?= $closed ? '' : ', ' . count($counted) . ' week' . (count($counted) === 1 ? '' : 's') . ' so far' ?></div>
                <strong><?= lastYearRand($totals['income']) ?>,
                    <?= $difference == 0 ? 'the same as last year' : lastYearRand(abs($difference)) . ($difference > 0 ? ' higher' : ' lower') . ' than last year' ?></strong>
            <?php else: ?>
                <div>Apex booked so far</div>
                <strong><?= lastYearRand($booked) ?> of <?= lastYearRand($lastAll['booking_income']) ?> last year</strong>
            <?php endif; ?>
            <?php if (!$closed && $percent !== null): ?>
                <div class="at-ly-bar"><i style="width:<?= round($percent) ?>%"></i></div>
                <div class="at-ly-bar-text"><span><?= $counted ? 'Whole of last ' . $monthName . ': ' . lastYearRand($lastAll['income'])
                    : 'Last ' . $monthName . "'s income after costs: " . lastYearRand($lastAll['income']) ?></span><span><?= round($percent) ?>%</span></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <table class="at-ly-table at-ly-totals">
        <tr><th><?= $counted ? count($counted) . ' week' . (count($counted) === 1 ? '' : 's') : $monthName ?></th>
            <th><?= $counted ? $yearNow : 'Booked' ?></th><th><?= $yearLast ?><?= $counted && !$closed ? '<small>same weeks</small>' : '' ?></th><th>Difference</th></tr>
        <?php foreach (LASTYEAR_LINES as $key => [$label, $sign]): ?>
            <tr><td><?= $label ?></td>
                <?php $value = $counted ? $totals[$key] : ($key === 'booking_income' ? $booked : null); ?>
                <td><?= $value === null ? '–' : lastYearRand($sign * $value) ?></td>
                <td><?= lastYearRand($sign * $totalsLast[$key]) ?></td>
                <?= $value === null ? '<td>–</td>' : $changeCell($value - $totalsLast[$key], $sign) ?></tr>
        <?php endforeach; ?>
        <tr class="at-ly-sum"><td>Income</td><td><?= $counted ? lastYearRand($totals['income']) : '–' ?></td><td><?= lastYearRand($totalsLast['income']) ?></td>
            <?= $counted ? $changeCell($difference, 1) : '<td>–</td>' ?></tr>
    </table>

    <div class="at-ly-panels">
        <?php
        $panels = ['booking_income' => ['Apex income', '#1a56b0']];
        if ($counted) {
            $panels += ['uber_income' => ['Uber income', '#c0392b'], 'fuel_cost' => ['Fuel', '#7d5ba6']];
        }
        foreach ($panels as $key => [$title, $color]): ?>
            <div class="at-ly-panel">
                <div class="at-ly-panel-head"><b><?= $title ?></b>
                    <span><i style="background:#9aa3ab"></i><?= $yearLast ?> <i style="background:<?= $color ?>"></i><?= $counted ? $yearNow : 'Booked' ?></span></div>
                <?= lastYearChart($bars($key), $color, $title . ' per week, ' . $yearNow . ' against ' . $yearLast) ?>
            </div>
        <?php endforeach; ?>
    </div>

    <h3>Week by week</h3>
    <table class="at-ly-table at-ly-weeks">
        <tr><th>Week</th><th>Apex</th><th>Uber</th><th>Fuel</th><th>Income</th></tr>
        <?php foreach ($weeks as $w):
            $done = $w['status'] === 'done';
            $cells = [
                [lastYearRand($w['now']['booking_income']), $w['last']['booking_income']],
                [$w['now']['uber_income'] > 0 || $done ? lastYearRand($w['now']['uber_income']) : '–', $w['last']['uber_income']],
                [$w['status'] === 'future' ? '–' : lastYearRand($w['now']['fuel_cost']), $w['last']['fuel_cost']],
                [$done ? lastYearRand($w['now']['net_profit']) : '–', $w['last']['net_profit']],
            ]; ?>
            <tr class="<?= $done ? '' : 'at-ly-open' ?>">
                <td><?= lastYearRange($w['monday'], $w['sunday']) ?><?= in_array($w['status'], ['running', 'waiting'], true) ? ' ⏳' : '' ?>
                    <small><?= lastYearRange($w['last_monday'], $w['last_sunday']) . ' ' . $w['last_sunday']->format('Y') ?></small></td>
                <?php foreach ($cells as [$value, $last]): ?>
                    <td><?= $value ?><small><?= lastYearRand($last) ?></small></td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
    </table>

    <p class="at-ly-foot">Income = Apex + Uber, less fuel, car rental and vehicle costs. Weeks run Monday to Sunday and are matched with the
        same week last year, so the totals differ from the calendar months on the Financial Summary.</p>
</div>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
