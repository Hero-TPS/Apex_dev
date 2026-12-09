<?php
// modules/Costing/index.php
// Rate Check: what the Apex rate per km needs to be just to cover the fuel and the Uber shortfall (before profit),
// next to the Rate per Km you use today. Read only, from the fuel logs, Uber weeks and bookings.
// The figures come from modules/Costing/helper.php. No other module uses this page's figures.

$page_title = 'Rate Check';
$page_subtitle = 'Rate Check';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/helper.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Costing', 'url' => BASE_URL . '/modules/Costing/'],
    ['label' => 'Rate Check'],
]);

$weeks = (int) ($_GET['weeks'] ?? COSTING_WEEK_CHOICES[0]);
if (!in_array($weeks, COSTING_WEEK_CHOICES, true)) {
    $weeks = COSTING_WEEK_CHOICES[0];
}

$data = null;
try {
    $data = costingRateCheck($pdo, $weeks);
} catch (PDOException $e) {
    logError('COSTING', 'Rate Check could not be built', ['error' => $e->getMessage()]);
}

$h = fn($value): string => htmlspecialchars((string) $value);
$money = fn(float $value): string => 'R' . number_format($value, 2);
$rand = fn(float $value): string => 'R' . number_format($value, 0, '.', ' ');
$km = fn(float $value): string => number_format($value, 0, '.', ' ') . ' km';

/** One compact row: coloured edge, name with a small line under it, and the figures on the right */
$row = function (string $class, string $name, string $small, string $main, string $second = '') use ($h): void {
    ?>
    <div class="at-cost-row <?= $h($class) ?>">
        <div class="at-cost-row-name"><?= $h($name) ?><?= $small !== '' ? '<small>' . $h($small) . '</small>' : '' ?></div>
        <div class="at-cost-row-nums"><b><?= $h($main) ?></b><?= $second !== '' ? '<br>' . $h($second) : '' ?></div>
    </div>
    <?php
};

include ROOT_DIR . '/includes/header.php';
?>

<div class="at-cost">
    <h2>🧮 Rate Check</h2>

    <?php if ($data === null): ?>
        <div class="error-message">The Rate Check could not load. The reason is in Services → System Logs (category COSTING).</div>
    <?php else:
        $p = $data['period'];
        $f = $data['fuel'];
        ?>
        <p class="at-cost-sub">Last <?= $weeks ?> weeks · <?= $h($p['from']->format('D j M')) ?> to <?= $h($p['to']->format('D j M Y')) ?></p>
        <p class="at-cost-weeks">
            <?php foreach (COSTING_WEEK_CHOICES as $choice): ?>
                <a class="at-cost-week-btn<?= $choice === $weeks ? ' active' : '' ?>" href="?weeks=<?= $choice ?>"><?= $choice ?> weeks</a>
            <?php endforeach; ?>
        </p>

        <h3>1. Fuel for the whole car</h3>
        <div class="at-cost-card">
            <?php
            $row('', 'Car km driven', $f['fillups'] . ' fill-ups', $km($f['km']), $km($data['car_km_week']) . ' a week');
            $row('', 'Consumption', number_format($f['litres'], 0, '.', ' ') . ' l over ' . $km($f['km']),
                $data['consumption'] !== null ? number_format($data['consumption'] * 100, 1) . ' l / 100 km' : '—');
            $row('', 'Fuel price', $f['price_date'] ? 'latest fill-up, ' . $f['price_date']->format('D j M') : 'no fill-up yet',
                $f['price'] !== null ? $money($f['price']) . ' / l' : '—');
            $row('at-cost-sum', 'Fuel per week',
                $data['fuel_per_km'] !== null ? $money($data['fuel_per_km']) . ' per km' : 'needs fuel logs in these weeks',
                $data['fuel_week'] !== null ? $rand($data['fuel_week']) : '—');
            ?>
        </div>

        <h3>2. Uber shortfall (paid by Apex)</h3>
        <div class="at-cost-card">
            <?php
            $row('at-cost-uber', 'Car rental', $data['uber_logged'] . ' of ' . $weeks . ' weeks have an Uber entry', $rand($data['rental_total']));
            $row('at-cost-uber', 'Uber card income', 'income less cash received', $rand($data['card_total']));
            $row('at-cost-uber at-cost-sum', 'Shortfall per week', 'average of the weeks with an entry', $rand($data['shortfall_week']));
            ?>
        </div>
        <details class="at-cost-details">
            <summary>Week by week</summary>
            <div class="at-cost-card">
                <?php foreach ($data['uber_weeks'] as $w):
                    $s = $w['shortfall'];
                    $row('at-cost-uber at-cost-small', $w['monday']->format('j M'), '',
                        !$w['logged'] ? 'no entry' : ($s >= 0 ? $rand($s) . ' short' : $rand(-$s) . ' over'));
                endforeach; ?>
            </div>
        </details>

        <h3>3. Apex km charged</h3>
        <div class="at-cost-card">
            <?php
            $row('at-cost-apex', 'Booking km', $data['apex_bookings'] . ' of your own bookings, base to base',
                $km($data['apex_km']), $km($data['apex_km_week']) . ' a week');
            if ($data['apex_missing'] > 0) {
                $row('at-cost-apex at-cost-muted', 'Bookings without km', 'counted as 0 km, so the rate reads high', (string) $data['apex_missing']);
            }
            ?>
        </div>
        <details class="at-cost-details">
            <summary>Week by week</summary>
            <div class="at-cost-card">
                <?php foreach ($data['apex_weeks'] as $monday => $w):
                    $row('at-cost-apex at-cost-small', (new DateTime($monday))->format('j M'), $w['bookings'] . ' bookings', $km($w['km']));
                endforeach; ?>
            </div>
        </details>

        <h3>Basic rate (before profit)</h3>
        <div class="at-cost-card">
            <?php
            $row('', 'To cover per week',
                $data['fuel_week'] !== null ? 'fuel ' . $rand($data['fuel_week']) . ' + shortfall ' . $rand($data['shortfall_week']) : '',
                $data['cover_week'] !== null ? $rand($data['cover_week']) : '—');
            $row('at-cost-result', 'Basic rate',
                $data['cover_week'] !== null ? $rand($data['cover_week']) . ' ÷ ' . $km($data['apex_km_week']) : '',
                $data['basic_rate'] !== null ? $money($data['basic_rate']) . ' / km' : '—');
            $diff = $data['basic_rate'] !== null ? $data['current_rate'] - $data['basic_rate'] : null;
            $row('at-cost-apex', 'Your rate today', 'Rate per Km in System Variables', $money($data['current_rate']) . ' / km',
                $diff === null ? '' : ($diff >= 0 ? $money($diff) . ' above basic' : $money(-$diff) . ' below basic'));
            ?>
        </div>

        <details class="at-update-section">
            <summary>How these figures are worked out</summary>
            <ul>
                <li>The weeks are complete Monday to Sunday weeks, ending last Sunday.</li>
                <li>Car km and litres come from the fuel logs dated in those weeks (km since the previous fill-up, and the amount
                    paid ÷ the price). Consumption is litres ÷ km.</li>
                <li>The fuel price is the price of your latest fill-up, so the rate follows the month's price rather than an average
                    of old prices.</li>
                <li>Apex pays all the fuel, Uber's included, so the whole car's fuel counts here.</li>
                <li>Shortfall is the week's car rental (the week's own rental if you changed it, otherwise the rental as it stood that week)
                    less Uber card income (total income less cash received). A week where Uber was over counts as negative, so it cancels
                    out a short week. Fines and vehicle repairs are not included. Weeks with no Uber entry are left out of the average.</li>
                <li>Apex km are the distances saved on your own bookings (no other driver), which run from base to pickup, the trip, and
                    back to base.</li>
                <li>Nothing here is saved, and no other page uses these figures.</li>
            </ul>
        </details>
    <?php endif; ?>
</div>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
