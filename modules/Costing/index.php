<?php
// modules/Costing/index.php
// Rate Check: what the Apex rate per km needs to be just to cover the fuel and the Uber shortfall (before profit),
// next to the Rate per Km you use today. Read only, from the fuel logs, Uber weeks and bookings.
// The figures come from modules/Costing/helper.php. No other module uses this page's figures.
// "Check bookings" (POST) recalculates the km of suspect bookings in the chosen period, then the page lists the ones
// still over the Distance Warning, which are left out of the Apex km until fixed.

$page_title = 'Rate Check';
$page_subtitle = 'Rate Check';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/helper.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Location Services'],
    ['label' => 'Rate Check'],
]);

// Months from System Variables (Financial History), or the 12-month toggle; worked out in complete weeks
[$months, $defaultMonths] = costingMonths($pdo);
$weeks = costingWeeksForMonths($months);
$query = $months !== $defaultMonths ? '?months=' . $months : '';   // keeps the toggle across the page's own buttons

if (empty($_SESSION['costing_csrf'])) {
    $_SESSION['costing_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['costing_csrf'];

// Check bookings: recalculate, remember what this round has checked (so a second press carries on), then back to the page
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'recheck') {
    $token = $_POST['csrf'] ?? '';
    if (is_string($token) && hash_equals($csrf, $token)) {
        $period = costingPeriod($weeks);
        $round = $_SESSION['costing_recheck'] ?? [];
        $skip = (($round['weeks'] ?? 0) === $weeks && ($round['from'] ?? '') === $period['from']->format('Y-m-d')) ? ($round['ids'] ?? []) : [];
        try {
            $result = costingRecheckBookings($pdo, $period['from'], $period['to'], getDistanceWarningKm($pdo), $skip);
            $ids = array_merge($skip, $result['checked']);
            $_SESSION['costing_recheck'] = $result['left'] > 0
                ? ['weeks' => $weeks, 'from' => $period['from']->format('Y-m-d'), 'ids' => $ids]
                : [];
            $_SESSION['costing_flash'] = [
                'checked' => count($ids), 'changed' => $result['changed'], 'failed' => $result['failed'], 'left' => $result['left'],
                'pin_clients' => $result['pin_clients'], 'pin_bookings' => $result['pin_bookings'],
            ];
            logInfo('COSTING', 'Rate Check: bookings rechecked', ['weeks' => $weeks] + $_SESSION['costing_flash']);
        } catch (Throwable $e) {
            $_SESSION['costing_flash'] = ['error' => true];
            logError('COSTING', 'Rate Check: checking bookings failed', ['error' => $e->getMessage()]);
        }
    }
    header('Location: ' . BASE_URL . '/modules/Costing/' . $query . '#check');
    exit;
}
// Possible return trips: Mark as return trip / Not a return, one booking per press
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'return_answer') {
    $token = $_POST['csrf'] ?? '';
    if (is_string($token) && hash_equals($csrf, $token)) {
        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $verdict = (string) ($_POST['verdict'] ?? '');
        try {
            if (costingAnswerReturn($pdo, $bookingId, $verdict)) {
                logInfo('COSTING', 'Rate Check: return trip answer', ['booking_id' => $bookingId, 'verdict' => $verdict]);
            } else {
                $_SESSION['costing_return_flash'] = 'That booking could not be marked (it may already be a round trip, or have a driver).';
            }
        } catch (Throwable $e) {
            $_SESSION['costing_return_flash'] = 'Saving failed. The reason is in Services → System Logs (category COSTING).';
            logError('COSTING', 'Rate Check: return trip answer failed', ['booking_id' => $bookingId, 'error' => $e->getMessage()]);
        }
    }
    header('Location: ' . BASE_URL . '/modules/Costing/' . $query . '#returns');
    exit;
}
$returnFlash = $_SESSION['costing_return_flash'] ?? null;
unset($_SESSION['costing_return_flash']);
$flash = $_SESSION['costing_flash'] ?? null;
unset($_SESSION['costing_flash']);

$data = null;
try {
    $data = costingRateCheck($pdo, $weeks, $months);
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
        <?= renderMonthsOverrideToggle($months, $defaultMonths) ?>
        <p class="at-cost-sub">Last <?= $months ?> months (<?= $weeks ?> complete weeks) · <?= $h($p['from']->format('D j M Y')) ?> to <?= $h($p['to']->format('D j M Y')) ?></p>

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

        <h3>What goes into it</h3>
        <h4 class="at-cost-h4">1. Fuel for the whole car</h4>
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

        <h4 class="at-cost-h4">2. Uber shortfall (paid by Apex)</h4>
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

        <h4 class="at-cost-h4">3. Apex km charged</h4>
        <div class="at-cost-card">
            <?php
            $flaggedCount = count($data['flagged']);
            $row('at-cost-apex', 'Booking km', $data['apex_bookings'] . ' of your own bookings',
                $km($data['apex_km']), $km($data['apex_km_week']) . ' a week');
            if ($data['airport'] > 0) {
                $row('at-cost-apex at-cost-muted', 'Airport trips counted twice', $data['airport'] . ' one-way airport bookings, base to base',
                    '+' . $km($data['airport_km']), 'included above');
            }
            if ($flaggedCount > 0) {
                $row('at-cost-apex at-cost-muted', 'Left out, over ' . $km($data['limit']) . ' one way',
                    'listed under Clean up bookings', (string) $flaggedCount);
            }
            if ($data['apex_missing'] > 0) {
                $row('at-cost-apex at-cost-muted', 'Bookings without km', 'counted as 0 km, so the rate reads high', (string) $data['apex_missing']);
            }
            ?>
        </div>

        <details class="at-cost-details">
            <summary>Week by week</summary>
            <div class="at-cost-card">
                <?php foreach ($data['apex_weeks'] as $monday => $w):
                    $row('at-cost-apex at-cost-small', (new DateTime($monday))->format('j M'),
                        $w['bookings'] . ' bookings' . ($w['airport'] > 0 ? ', ' . $w['airport'] . ' airport' : ''), $km($w['km']));
                endforeach; ?>
            </div>
        </details>

        <details class="at-cost-details at-cost-section">
            <summary>⛽ Fuel insights</summary>
        <h4 class="at-cost-h4">Where the fuel goes</h4>
        <div class="at-cost-card">
            <?php
            // Apex fuel = Apex km (as counted above, airport trips twice) at the fuel per km; the rest of the car's km and fuel is
            // Uber and offline driving. A month is an average month (the week x 52 / 12).
            if ($data['fuel_per_km'] !== null && $data['car_km_week'] > 0) {
                $perMonth = 52 / 12;
                $carKm = $data['car_km_week'];
                $apexKm = $data['apex_km_week'];
                $restKm = $carKm - $apexKm;
                $share = fn(float $part): string => round($part / $carKm * 100) . '%';
                $fuelRow = function (string $class, string $name, float $kmWeek, string $small) use ($row, $rand, $data, $perMonth): void {
                    $cost = $kmWeek * $data['fuel_per_km'];
                    $row($class, $name, $small, $rand($cost) . ' a week', $rand($cost * $perMonth) . ' a month');
                };
                $fuelRow('at-cost-apex', 'Apex fuel', $apexKm, $km($apexKm) . ' a week · ' . $share($apexKm) . ' of the car\'s km');
                if ($restKm >= 0) {
                    $fuelRow('at-cost-uber', 'Uber and offline fuel', $restKm, $km($restKm) . ' a week · ' . $share($restKm) . ' of the car\'s km');
                } else {
                    $row('at-cost-uber at-cost-muted', 'Uber and offline fuel', 'Apex km are more than the car drove: check the bookings', '—');
                }
                $fuelRow('at-cost-sum', 'Whole car', $carKm, $km($carKm) . ' a week');
            } else {
                $row('', 'Not enough fuel logs in these weeks', '', '—');
            }
            ?>
        </div>
        <p class="at-cost-note">A month is an average month (the week × 52 ÷ 12). Apex pays all of it, so the basic rate uses the whole car's fuel.</p>

        <h4 class="at-cost-h4">Fuel price, month by month</h4>
            <div class="at-cost-card">
                <?php
                // Each month: pump price of the first fill-up from the first Thursday, the reference (rounded up to the next COSTING_FUEL_STEP),
                // the change against the month before, and how much the reference recovers above the pump price per litre.
                $prevPrice = null;
                $prevRef = null;
                foreach ($data['fuel_months'] as $m):
                    if ($m['price'] === null) {
                        $row('at-cost-small', $m['month']->format('M Y'), 'no fill-up from Thu ' . $m['start']->format('j M'), '—');
                        continue;
                    }
                    $change = $prevPrice === null ? '' : ($m['price'] >= $prevPrice ? '+' : '−') . $money(abs($m['price'] - $prevPrice)) . ' at the pump';
                    $refNote = $prevRef === null ? 'reference' : ($m['reference'] == $prevRef ? 'reference unchanged'
                        : 'reference ' . ($m['reference'] > $prevRef ? 'up' : 'down') . ' R' . number_format(abs($m['reference'] - $prevRef), 0));
                    $row(($prevRef !== null && $m['reference'] != $prevRef) ? 'at-cost-apex' : 'at-cost-small',
                        $m['month']->format('M Y') . ' · ' . $money($m['price']) . ' / l',
                        trim('filled ' . $m['date']->format('D j M') . ($change !== '' ? ' · ' . $change : '')),
                        'R' . number_format($m['reference'], 0) . ' ' . $refNote,
                        '+' . $money($m['reference'] - $m['price']) . ' / l recovered');
                    $prevPrice = $m['price'];
                    $prevRef = $m['reference'];
                endforeach;
                $known = array_filter($data['fuel_months'], fn($m) => $m['price'] !== null);
                if (count($known) > 1) {
                    $avgOver = array_sum(array_map(fn($m) => $m['reference'] - $m['price'], $known)) / count($known);
                    $changes = 0;
                    $last = null;
                    foreach ($known as $m) {
                        if ($last !== null && $m['reference'] != $last) {
                            $changes++;
                        }
                        $last = $m['reference'];
                    }
                    $row('at-cost-sum', 'Over these months', $changes . ' reference change' . ($changes === 1 ? '' : 's') . ' in ' . count($known) . ' months',
                        '+' . $money($avgOver) . ' / l', 'average recovered');
                }
                ?>
            </div>
            <p class="at-cost-note">Each month's pump price is that of the first fill-up from the first Thursday (the new price starts on the
                first Wednesday). Reference = that price rounded up to the next R<?= COSTING_FUEL_STEP ?>. A R<?= COSTING_FUEL_STEP ?> step is about
                <?= $data['consumption'] !== null ? $h($money($data['consumption'] * COSTING_FUEL_STEP)) : '—' ?> per km.
                Shown for interest: the fuel per km above still uses the pump price.</p>

        </details>

        <?php
        $toCheck = count($data['flagged']) + (is_array($data['returns']) ? count($data['returns']['list']) : 0);
        $openClean = ($flash !== null || $returnFlash !== null);
        ?>
        <details class="at-cost-details at-cost-section" id="check"<?= $openClean ? ' open' : '' ?>>
            <summary>🧹 Clean up bookings<?= $toCheck > 0 ? ' (' . $toCheck . ' to look at)' : '' ?></summary>
        <div class="at-cost-check">
            <form method="post" action="<?= $h($query) ?>">
                <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                <input type="hidden" name="action" value="recheck">
                <button type="submit" class="page-action-btn at-cost-check-btn">🔄 Check bookings</button>
            </form>
            <small>Recalculates the km of bookings in these weeks that are over <?= $h($km($data['limit'])) ?> one way or have
                no km, and the bookings of clients whose GPS pin was deleted or moved, the same way saving the booking does.</small>
            <?php if ($flash !== null): ?>
                <div class="at-cost-flash">
                    <?php if (!empty($flash['error'])): ?>
                        The check stopped with an error. The reason is in Services → System Logs (category COSTING).
                    <?php else: ?>
                        Checked <?= (int) $flash['checked'] ?> bookings, <?= (int) $flash['changed'] ?> got new km<?=
                        $flash['failed'] > 0 ? ', Google found no route for ' . (int) $flash['failed'] : '' ?>.
                        <?php if (!empty($flash['pin_clients'])): ?>
                            <?= (int) $flash['pin_bookings'] ?> of them belong to <?= (int) $flash['pin_clients'] ?>
                            client<?= $flash['pin_clients'] == 1 ? '' : 's' ?> whose pin was deleted or moved.
                        <?php endif; ?>
                        <?php if ($flash['left'] > 0): ?>
                            <strong><?= (int) $flash['left'] ?> still to check: press Check bookings again.</strong>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($flaggedCount > 0): ?>
            <h4 class="at-cost-h4">Check these bookings (<?= $flaggedCount ?>)</h4>
            <div class="at-cost-card">
                <?php foreach ($data['flagged'] as $b): ?>
                    <a data-return class="at-cost-row at-cost-apex at-cost-link" href="<?= BASE_URL ?>/modules/Bookings/edit.php?id=<?= $b['id'] ?>">
                        <div class="at-cost-row-name"><?= $h((new DateTime($b['trip_date']))->format('D j M y')) ?> · <?= $h($b['client']) ?>
                            <small><?= $h($b['pickup']) ?> → <?= $h($b['destination']) ?></small></div>
                        <div class="at-cost-row-nums"><b><?= $h($km($b['km'])) ?></b><?= $b['round_trip'] ? '<br>round trip' : '' ?><br>✏️ Edit</div>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <h4 class="at-cost-h4" id="returns">Possible return trips<?= is_array($data['returns']) ? ' (' . count($data['returns']['list']) . ')' : '' ?></h4>
        <?php if ($data['returns'] === null): ?>
            <div class="error-message">Run the pending update in Services → Database Updates to see possible return trips.</div>
        <?php else: ?>
            <p class="at-cost-note">One-way bookings whose price per km is <?= COSTING_RETURN_RATIO ?>× your rate of that day or more,
                highest first. A return trip charged in full shows about 2×.
                <?= $data['returns']['below'] > 0 ? (int) $data['returns']['below'] . ' other one-way bookings are below that and not listed.' : '' ?></p>
            <?php if ($returnFlash !== null): ?><div class="at-cost-flash"><?= $h($returnFlash) ?></div><?php endif; ?>
            <?php if ($data['returns']['list']): ?>
                <div class="at-cost-card">
                    <?php foreach ($data['returns']['list'] as $b): ?>
                        <div class="at-cost-return">
                            <a class="at-cost-row at-cost-apex at-cost-link" href="<?= BASE_URL ?>/modules/Bookings/view.php?id=<?= $b['id'] ?>">
                                <div class="at-cost-row-name"><?= $h((new DateTime($b['trip_date']))->format('D j M y')) ?> · <?= $h($b['client']) ?>
                                    <small><?= $h($b['pickup']) ?> → <?= $h($b['destination']) ?></small></div>
                                <div class="at-cost-row-nums"><b><?= number_format($b['ratio'], 1) ?>×</b><br><?= $h($money($b['price'])) ?> · <?= $h($km($b['km'])) ?>
                                    <br><?= $h($money($b['per_km'])) ?> / km</div>
                            </a>
                            <form method="post" action="<?= $h($query) ?>" class="at-cost-return-actions">
                                <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                                <input type="hidden" name="action" value="return_answer">
                                <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                                <button type="submit" name="verdict" value="return" class="page-action-btn">🔁 Mark as return trip</button>
                                <button type="submit" name="verdict" value="not_return" class="page-action-btn back">Not a return</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        </details>

        <details class="at-update-section">
            <summary>How these figures are worked out</summary>
            <ul>
                <li>The period is Financial History (months) in System Variables, or 12 months with the toggle, worked out as complete
                    Monday to Sunday weeks (52 ÷ 12 a month) ending last Sunday.</li>
                <li>Car km and litres come from the fuel logs dated in those weeks (km since the previous fill-up, and the amount
                    paid ÷ the price). Consumption is litres ÷ km.</li>
                <li>The fuel price is the price of your latest fill-up, so the rate follows the month's price rather than an average
                    of old prices.</li>
                <li>Apex pays all the fuel, Uber's included, so the whole car's fuel counts here.</li>
                <li>Shortfall is the week's car rental (the week's own rental if you changed it, otherwise the rental as it stood that week)
                    less Uber card income (total income less cash received). A week where Uber was over counts as negative, so it cancels
                    out a short week. Fines and vehicle repairs are not included. Weeks with no Uber entry are left out of the average.</li>
                <li>Apex km are the distances saved on your own bookings (no other driver): pickup to drop-off, doubled for a round trip.
                    A booking over <?= $h($km($data['limit'])) ?> one way (Distance Warning in System Variables) is left out and listed
                    to check, because its address is most likely wrong.</li>
                <li>An airport trip (the word "airport" in the pickup or destination, not marked as a round trip) counts its km twice:
                    you drive from base to the client, to the airport and back to base. Only the Rate Check counts it this way;
                    the booking is not changed. Airport trips are also left out of Possible return trips.</li>
                <li>Check bookings recalculates the km of those bookings, of bookings with no km, and of all bookings of a client
                    whose GPS pin was deleted or moved since the last check, with today's address rules,
                    exactly as opening and saving the booking would. Only the km changes, never the price.</li>
                <li>Possible return trips: Mark as return trip ticks round trip on the booking and doubles its km; the price stays
                    as it is. Not a return changes nothing on the booking. Either way the booking leaves the list for good.</li>
                <li>Apart from Check bookings and the return trip buttons nothing here is saved, and no other page uses these figures.</li>
            </ul>
        </details>
    <?php endif; ?>
</div>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
