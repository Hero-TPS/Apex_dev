<?php
// modules/Bookings/clashes.php
// Double Bookings: upcoming bookings whose times overlap, grouped by day, each linking
// to its booking. Same overlap rule as the ⚠️ on the bookings list (back-to-back
// bookings don't count). Tentative prebookings that clash with a booking are included
// too, counted as 1 hour like their ⚠️ on the calendar (buildPrebookingCalendarSummary).
$page_title = 'Double Bookings';
$page_subtitle = 'Upcoming clashes';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Bookings', 'url' => BASE_URL . '/modules/Bookings/'],
    ['label' => 'Double Bookings'],
]);
include ROOT_DIR . '/includes/header.php';

$tz = new DateTimeZone(TIME_ZONE);
$today = (new DateTime('now', $tz))->format('Y-m-d');

/** "HH:MM[:SS]" to minutes after midnight. */
function clashMinutes(string $time): int
{
    $parts = explode(':', $time);
    return (int) $parts[0] * 60 + (int) ($parts[1] ?? 0);
}

/** Minutes after midnight to "HH:MM". */
function clashTime(int $minutes): string
{
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

$groupsByDate = [];
$error = '';

try {
    $stmt = $pdo->prepare("
        SELECT b.id, b.trip_date, b.start_time, b.end_time, b.original_pickup, b.original_destination,
               b.was_swapped, c.name AS client_name, d.name AS driver_name
        FROM bookings b
        JOIN contacts c ON b.contact_id = c.id
        LEFT JOIN drivers d ON b.driver_id = d.id
        WHERE b.trip_date >= ?
        ORDER BY b.trip_date ASC, b.start_time ASC
    ");
    $stmt->execute([$today]);
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (empty($row['start_time']) || empty($row['end_time'])) {
            continue;
        }
        $row['kind'] = 'booking';
        $row['start'] = clashMinutes($row['start_time']);
        $row['end'] = clashMinutes($row['end_time']);
        $items[$row['trip_date']][] = $row;
    }

    // Tentative prebookings (not yet converted) with a start time, counted as 1 hour.
    $stmt = $pdo->prepare("
        SELECT p.id, p.trip_date, p.start_time, p.original_pickup, p.original_destination,
               p.was_swapped, c.name AS client_name, d.name AS driver_name
        FROM prebookings p
        JOIN contacts c ON p.contact_id = c.id
        LEFT JOIN drivers d ON p.driver_id = d.id
        WHERE p.converted_booking_id IS NULL
          AND p.trip_date >= ?
          AND p.start_time IS NOT NULL
        ORDER BY p.trip_date ASC, p.start_time ASC
    ");
    $stmt->execute([$today]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (empty($row['start_time'])) {
            continue;
        }
        $row['kind'] = 'prebooking';
        $row['start'] = clashMinutes($row['start_time']);
        $row['end'] = $row['start'] + 60;
        $items[$row['trip_date']][] = $row;
    }
    ksort($items);

    foreach ($items as $date => $dayItems) {
        // Link every clashing pair. Two tentatives clashing with each other don't count:
        // only a clash with a real booking does (same as the calendar ⚠️).
        $n = count($dayItems);
        $parent = range(0, $n - 1);
        $find = function ($i) use (&$parent) {
            while ($parent[$i] !== $i) {
                $i = $parent[$i] = $parent[$parent[$i]];
            }
            return $i;
        };
        $windows = [];
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = $dayItems[$i];
                $b = $dayItems[$j];
                if ($a['kind'] === 'prebooking' && $b['kind'] === 'prebooking') {
                    continue;
                }
                if ($a['start'] < $b['end'] && $a['end'] > $b['start']) {
                    $parent[$find($i)] = $find($j);
                    $windows[] = [$i, max($a['start'], $b['start']), min($a['end'], $b['end'])];
                }
            }
        }
        if (empty($windows)) {
            continue;
        }

        $groups = [];
        foreach ($windows as [$i, $from, $to]) {
            $root = $find($i);
            if (!isset($groups[$root])) {
                $groups[$root] = ['from' => $from, 'to' => $to, 'members' => []];
            }
            $groups[$root]['from'] = min($groups[$root]['from'], $from);
            $groups[$root]['to'] = max($groups[$root]['to'], $to);
        }
        for ($i = 0; $i < $n; $i++) {
            $root = $find($i);
            if (isset($groups[$root])) {
                $groups[$root]['members'][] = $dayItems[$i];
            }
        }
        foreach ($groups as &$group) {
            usort($group['members'], fn($x, $y) => $x['start'] <=> $y['start']);
        }
        unset($group);
        usort($groups, fn($x, $y) => $x['from'] <=> $y['from']);
        $groupsByDate[$date] = $groups;
    }
} catch (PDOException $e) {
    logError('BOOKINGS', 'Double bookings page failed to load', ['error' => $e->getMessage()]);
    $error = 'Could not load bookings. Please try again.';
}

$clashCount = array_sum(array_map('count', $groupsByDate));
$tomorrow = (new DateTime('tomorrow', $tz))->format('Y-m-d');
?>

<h2>⚠️ Double Bookings</h2>
<p class="at-clash-sub">Upcoming bookings whose times overlap<?= $clashCount ? ' · ' . $clashCount . ' clash' . ($clashCount === 1 ? '' : 'es') : '' ?></p>

<?php if ($error !== ''): ?>
    <div class="error-message"><?= htmlspecialchars($error) ?></div>
<?php elseif ($clashCount === 0): ?>
    <div class="at-clash-none">No double bookings coming up ✓</div>
<?php else: ?>
    <?php foreach ($groupsByDate as $date => $groups):
        $dateObj = new DateTime($date, $tz);
        $dayLabel = $dateObj->format('D j M');
        if ($date === $today) {
            $dayLabel = 'Today · ' . $dayLabel;
        } elseif ($date === $tomorrow) {
            $dayLabel = 'Tomorrow · ' . $dayLabel;
        }
    ?>
        <div class="at-clash-day"><?= htmlspecialchars($dayLabel) ?></div>
        <?php foreach ($groups as $group):
            $window = clashTime($group['from']) . '–' . clashTime($group['to']);
            $count = count($group['members']);
            $hasTentative = in_array('prebooking', array_column($group['members'], 'kind'), true);
            if ($hasTentative) {
                $problem = ($count === 2 ? 'Tentative clashes with a booking' : $count . ' bookings overlap, incl. tentative') . ' (' . $window . ')';
            } elseif ($count === 2) {
                $problem = 'Overlap ' . ($group['to'] - $group['from']) . ' min (' . $window . ')';
            } else {
                $problem = $count . ' bookings overlap (' . $window . ')';
            }
        ?>
            <div class="at-clash">
                <div class="at-clash-problem"><?= htmlspecialchars($problem) ?></div>
                <?php foreach ($group['members'] as $m):
                    $isTentative = $m['kind'] === 'prebooking';
                    $pickup = $m['was_swapped'] ? $m['original_destination'] : $m['original_pickup'];
                    $destination = $m['was_swapped'] ? $m['original_pickup'] : $m['original_destination'];
                    $url = $isTentative
                        ? BASE_URL . '/modules/Prebookings/edit.php?id=' . (int) $m['id']
                        : BASE_URL . '/modules/Bookings/view.php?id=' . (int) $m['id'];
                ?>
                    <a<?= $isTentative ? " data-return" : "" ?> class="at-clash-item<?= $isTentative ? ' at-clash-tentative' : '' ?>" href="<?= htmlspecialchars($url) ?>">
                        <span class="at-clash-time">
                            <?php if ($isTentative): ?>
                                <?= htmlspecialchars(clashTime($m['start'])) ?><br><span class="at-clash-tag">Tentative</span>
                            <?php else: ?>
                                <?= htmlspecialchars(clashTime($m['start']) . '–' . clashTime($m['end'])) ?>
                            <?php endif; ?>
                        </span>
                        <span class="at-clash-who">
                            <?= htmlspecialchars($m['client_name']) ?>
                            <?php if (!empty($m['driver_name'])): ?>
                                <span class="at-clash-driver">👤 <?= htmlspecialchars($m['driver_name']) ?></span>
                            <?php endif; ?>
                            <small><?= htmlspecialchars(($pickup ?: 'TBC') . ' → ' . ($destination ?: 'TBC')) ?></small>
                        </span>
                        <span class="at-clash-go"><?= $isTentative ? 'Open ›' : 'View ›' ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    <?php endforeach; ?>
<?php endif; ?>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
