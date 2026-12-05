<?php
// modules/Uber/helper.php
//
// Rental shortfall record-keeping — per-week, independent of history.
//
// Each week:
//   card_income = total_income - cash_received   (the portion Uber pays
//                 the rental company directly)
//   deductions  = car_rental + fines + vehicle_repairs
//   net         = card_income - deductions
//
// No running balance is tracked — each week stands on its own. Amount
// Paid In is still recorded (shortfall_paid) for your own reference, but
// nothing carries forward or accumulates across weeks.
//
// IMPORTANT: This is Uber-module record-keeping only. It must NOT be
// pulled into Financials or any other reporting module.

/**
 * Resolve the Sunday date (Y-m-d) for a week record — used as the
 * as-of date for historical rate lookups. Uber reporting treats each
 * week's Sunday as "the date this week's figures belong to."
 *
 * @param array $week  A row from uber_income (must include week_start,
 *                      a Unix timestamp for that week's Monday)
 */
function resolveUberWeekSunday(array $week): string
{
    $sunday = new DateTime();
    $sunday->setTimestamp((int) $week['week_start']);
    $sunday->setTimezone(new DateTimeZone(TIME_ZONE));
    $sunday->modify('+6 days');
    return $sunday->format('Y-m-d');
}

/**
 * Compute the rental shortfall figures for a single uber_income record.
 *
 * @param PDO   $pdo
 * @param array $record  A row from uber_income (must include id,
 *                        total_income, cash_received, shortfall_paid)
 * @return array{
 *     car_rental: float,
 *     fines: float,
 *     vehicle_repairs: float,
 *     card_income: float,
 *     deductions: float,
 *     net: float,
 *     shortfall_paid: float
 * }
 */
function calculateUberWeekFinancials(PDO $pdo, array $record): array
{
    $asOfDate  = resolveUberWeekSunday($record);
    $carRental = resolveCarRentalForWeek($pdo, $record['rental_override'] ?? null, $asOfDate);

    // Fines and Vehicle Repairs are whatever has been logged under
    // Additional Costs for this week with those exact reasons.
    $costStmt = $pdo->prepare("
        SELECT reason, amount
        FROM uber_additional_costs
        WHERE uber_income_id = ?
        AND reason IN ('Fines', 'Vehicle Repairs')
    ");
    $costStmt->execute([$record['id'] ?? 0]);

    $fines = 0.0;
    $repairs = 0.0;
    foreach ($costStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['reason'] === 'Fines') {
            $fines += (float) $row['amount'];
        } elseif ($row['reason'] === 'Vehicle Repairs') {
            $repairs += (float) $row['amount'];
        }
    }

    $cardIncome = (float) ($record['total_income'] ?? 0) - (float) ($record['cash_received'] ?? 0);
    $deductions = $carRental + $fines + $repairs;
    $net        = $cardIncome - $deductions;

    return [
        'car_rental'             => $carRental,
        'car_rental_is_override' => ($record['rental_override'] ?? null) !== null,
        'car_rental_override_at' => $record['rental_override_at'] ?? null,
        'fines'                  => $fines,
        'vehicle_repairs'        => $repairs,
        'card_income'            => $cardIncome,
        'deductions'             => $deductions,
        'net'                    => $net,
        'shortfall_paid'         => (float) ($record['shortfall_paid'] ?? 0),
    ];
}

/**
 * List vehicle repairs with how much has been paid off so far.
 *
 * Paid = the sum of Additional Cost rows linked to the repair through
 * uber_additional_costs.repair_id. It is calculated every time and never
 * stored, so editing or deleting a week corrects the balance by itself.
 *
 * Status: 'closed' (closed by hand), 'paid_off' (nothing left owing) or
 * 'open'. Payments above the total are allowed — remaining never goes
 * below zero.
 *
 * Needs migrations/20261114_1130_uber_vehicle_repairs.sql — throws a
 * PDOException if it has not been run yet.
 *
 * @param PDO  $pdo
 * @param bool $openOnly  Only repairs that are still open (not closed, still owing)
 * @return array<int, array<string, mixed>>  Oldest repair first. Each row has
 *     the table columns plus paid_amount, payment_count, remaining and status.
 */
function getUberRepairs(PDO $pdo, bool $openOnly = false): array
{
    $rows = $pdo->query("
        SELECT r.id, r.description, r.repair_date, r.total_amount,
               r.weekly_amount, r.is_closed, r.notes,
               (SELECT COALESCE(SUM(uac.amount), 0)
                  FROM uber_additional_costs uac
                 WHERE uac.repair_id = r.id) AS paid_amount,
               (SELECT COUNT(*)
                  FROM uber_additional_costs uac
                 WHERE uac.repair_id = r.id) AS payment_count
        FROM uber_vehicle_repairs r
        ORDER BY r.repair_date ASC, r.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $result = [];
    foreach ($rows as $row) {
        $row['paid_amount']    = (float) $row['paid_amount'];
        $row['payment_count']  = (int) $row['payment_count'];
        $row['total_amount']   = (float) $row['total_amount'];
        $row['weekly_amount']  = $row['weekly_amount'] !== null ? (float) $row['weekly_amount'] : null;
        $row['remaining']      = max(0.0, round($row['total_amount'] - $row['paid_amount'], 2));

        if ((int) $row['is_closed'] === 1) {
            $row['status'] = 'closed';
        } elseif ($row['remaining'] <= 0.004) {
            $row['status'] = 'paid_off';
        } else {
            $row['status'] = 'open';
        }

        if ($openOnly && $row['status'] !== 'open') {
            continue;
        }
        $result[] = $row;
    }

    return $result;
}

/**
 * Whether uber_additional_costs already has the paid_on column
 * (migrations/20261115_1340_uber_payment_dates.sql). Lets the weekly forms and
 * reports keep working until that migration has been run.
 */
function uberCostsHavePaidOn(PDO $pdo): bool
{
    static $has = null;
    if ($has === null) {
        try {
            $has = $pdo->query("SHOW COLUMNS FROM uber_additional_costs LIKE 'paid_on'")->fetch() !== false;
        } catch (PDOException $e) {
            $has = false;
        }
    }
    return $has;
}

/**
 * Every payment made towards a vehicle repair, grouped by repair.
 *
 * date_display is the day the payment was made when it was entered, otherwise
 * the week it was paid in ("w/e" + that week's Sunday). exact_date says which.
 *
 * @param PDO $pdo
 * @return array<int, array<int, array{id: int, uber_income_id: int, amount: float, week_display: string, date_display: string, exact_date: bool}>>
 *     Keyed by repair id, each list oldest first.
 */
function getUberRepairPayments(PDO $pdo): array
{
    $paidOnSql = uberCostsHavePaidOn($pdo) ? 'uac.paid_on' : 'NULL AS paid_on';
    $rows = $pdo->query("
        SELECT uac.id, uac.uber_income_id, uac.repair_id, uac.amount, $paidOnSql, ui.week_start
        FROM uber_additional_costs uac
        JOIN uber_income ui ON uac.uber_income_id = ui.id
        WHERE uac.repair_id IS NOT NULL
        ORDER BY ui.week_start ASC, uac.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $tz     = new DateTimeZone(TIME_ZONE);
    $result = [];
    foreach ($rows as $row) {
        $start = new DateTime();
        $start->setTimestamp((int) $row['week_start']);
        $start->setTimezone($tz);
        $end = clone $start;
        $end->modify('+6 days');

        $exact = $row['paid_on'] !== null && $row['paid_on'] !== '';
        $result[(int) $row['repair_id']][] = [
            'id'             => (int) $row['id'],
            'uber_income_id' => (int) $row['uber_income_id'],
            'amount'         => (float) $row['amount'],
            'week_display' => $start->format('d M Y') . ' – ' . $end->format('d M Y'),
            'date_display' => $exact
                ? (new DateTime($row['paid_on'], $tz))->format('d M Y')
                : 'w/e ' . $end->format('d M Y'),
            'exact_date'   => $exact,
        ];
    }

    return $result;
}

/**
 * "Vehicle Repairs" Additional Cost rows that are not linked to any repair —
 * mostly payments saved before a repair had to be chosen. They count in the
 * weekly figures but do not lower any repair's balance.
 *
 * @return array<int, array{uber_income_id: int, amount: float, week_display: string}>  Oldest week first
 */
function getUberUnlinkedRepairPayments(PDO $pdo): array
{
    $stmt = $pdo->query("
        SELECT uac.uber_income_id, uac.amount, ui.week_start
        FROM uber_additional_costs uac
        JOIN uber_income ui ON ui.id = uac.uber_income_id
        WHERE uac.reason = 'Vehicle Repairs' AND uac.repair_id IS NULL
        ORDER BY ui.week_start ASC, uac.id ASC
    ");

    $tz = new DateTimeZone(TIME_ZONE);
    $result = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $monday = (new DateTime('@' . (int) $row['week_start']))->setTimezone($tz);
        $result[] = [
            'uber_income_id' => (int) $row['uber_income_id'],
            'amount'         => (float) $row['amount'],
            'week_display'   => $monday->format('d M Y'),
        ];
    }

    return $result;
}

/**
 * Repairs in the shape the weekly Add/Edit forms need for their repair
 * dropdown (all statuses — the forms decide which ones to offer).
 *
 * Returns an empty list, and logs, when the vehicle repairs table does not
 * exist yet, so the weekly forms keep working before the migration has run.
 *
 * @param PDO $pdo
 * @return array<int, array{id: int, description: string, status: string,
 *     total: float, paid: float, remaining: float, weekly: ?float}>
 */
function getUberRepairOptions(PDO $pdo): array
{
    try {
        $options = [];
        foreach (getUberRepairs($pdo) as $repair) {
            $options[] = [
                'id'          => (int) $repair['id'],
                'description' => $repair['description'],
                'status'      => $repair['status'],
                'total'       => $repair['total_amount'],
                'paid'        => $repair['paid_amount'],
                'remaining'   => $repair['remaining'],
                'weekly'      => $repair['weekly_amount'],
            ];
        }
        return $options;
    } catch (PDOException $e) {
        logError('UBER', 'Could not load vehicle repairs for the weekly form', ['error' => $e->getMessage()]);
        return [];
    }
}

/**
 * Everything the fleet manager report shows for one Uber week.
 *
 * One place builds these figures so the report page and the WhatsApp text
 * (same numbers, two layouts) can never disagree.
 *
 * Vehicle repair balances are "as at the end of this week": the repair's
 * total minus payments made in this week and earlier weeks. Looking back at
 * an older week therefore shows what was owing then, not what is owing today.
 * A repair is listed when it was paid this week, or it already existed by the
 * end of this week and still had a balance (and is not closed by hand).
 *
 * @param PDO      $pdo
 * @param int|null $uberIncomeId  The week to report on. Null = the most recent week entered.
 * @return array<string, mixed>|null  Null when there is no such week.
 *     Keys: id, week_display, card_income, car_rental, fines, vehicle_repairs,
 *     net, paid_in, brought_forward (last week's balance, null when there is none),
 *     balance (null before the first correction), balance_is_override,
 *     notes, repairs (list of description / original / payments / paid_this_week / remaining),
 *     repairs_unlinked, repairs_owing, odo (km + date, or null), prev_id, next_id.
 */
function getUberWeekReport(PDO $pdo, ?int $uberIncomeId = null): ?array
{
    if ($uberIncomeId === null) {
        $stmt = $pdo->query("SELECT * FROM uber_income ORDER BY week_start DESC, id DESC LIMIT 1");
    } else {
        $stmt = $pdo->prepare("SELECT * FROM uber_income WHERE id = ?");
        $stmt->execute([$uberIncomeId]);
    }
    $week = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$week) {
        return null;
    }

    $id = (int) $week['id'];
    $tz = new DateTimeZone(TIME_ZONE);

    $start = new DateTime();
    $start->setTimestamp((int) $week['week_start']);
    $start->setTimezone($tz);
    $end = clone $start;
    $end->modify('+6 days');
    $weekSunday = $end->format('Y-m-d');

    $fin     = calculateUberWeekFinancials($pdo, $week);
    $walk    = calculateUberBalanceWalk($pdo);
    $balance = $walk[$id] ?? ['balance' => null, 'is_override' => false];

    // Vehicle repairs, balance as at the end of this week
    $repairStmt = $pdo->prepare("
        SELECT r.id, r.description, r.repair_date, r.total_amount, r.is_closed,
               (SELECT COALESCE(SUM(uac.amount), 0)
                  FROM uber_additional_costs uac
                  JOIN uber_income ui ON ui.id = uac.uber_income_id
                 WHERE uac.repair_id = r.id AND ui.week_start <= ?) AS paid_to_date,
               (SELECT COALESCE(SUM(uac.amount), 0)
                  FROM uber_additional_costs uac
                 WHERE uac.repair_id = r.id AND uac.uber_income_id = ?) AS paid_this_week
        FROM uber_vehicle_repairs r
        ORDER BY r.repair_date ASC, r.id ASC
    ");
    $repairStmt->execute([(int) $week['week_start'], $id]);

    // Every payment made up to the end of this week, oldest first, for the per-repair history
    $paidOnSql = uberCostsHavePaidOn($pdo) ? 'uac.paid_on' : 'NULL AS paid_on';
    $payStmt = $pdo->prepare("
        SELECT uac.repair_id, uac.amount, $paidOnSql, ui.week_start
        FROM uber_additional_costs uac
        JOIN uber_income ui ON ui.id = uac.uber_income_id
        WHERE uac.repair_id IS NOT NULL AND ui.week_start <= ?
        ORDER BY ui.week_start ASC, uac.id ASC
    ");
    $payStmt->execute([(int) $week['week_start']]);
    $paymentsByRepair = [];
    foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $pWeekEnd = new DateTime();
        $pWeekEnd->setTimestamp((int) $p['week_start']);
        $pWeekEnd->setTimezone($tz);
        $pWeekEnd->modify('+6 days');

        $exact = $p['paid_on'] !== null && $p['paid_on'] !== '';
        $sortDate = $exact ? $p['paid_on'] : $pWeekEnd->format('Y-m-d');
        $paymentsByRepair[(int) $p['repair_id']][] = [
            'sort'         => $sortDate,
            'date_display' => $exact
                ? (new DateTime($p['paid_on'], $tz))->format('d M Y')
                : 'w/e ' . $pWeekEnd->format('d M Y'),
            'exact_date'   => $exact,
            'amount'       => (float) $p['amount'],
        ];
    }

    $repairs = [];
    $repairsOwing = 0.0;
    foreach ($repairStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $paidThisWeek = (float) $r['paid_this_week'];
        $remaining    = max(0.0, round((float) $r['total_amount'] - (float) $r['paid_to_date'], 2));
        $stillOpen    = $remaining > 0.004 && (int) $r['is_closed'] === 0 && $r['repair_date'] <= $weekSunday;

        if ($paidThisWeek > 0 || $stillOpen) {
            $payments = $paymentsByRepair[(int) $r['id']] ?? [];
            usort($payments, fn($a, $b) => strcmp($a['sort'], $b['sort']));
            $repairs[] = [
                'description'    => $r['description'],
                'original'       => (float) $r['total_amount'],
                'payments'       => array_map(fn($x) => [
                    'date_display' => $x['date_display'],
                    'exact_date'   => $x['exact_date'],
                    'amount'       => $x['amount'],
                ], $payments),
                'paid_this_week' => $paidThisWeek,
                'remaining'      => $remaining,
            ];
            $repairsOwing += $remaining;
        }
    }

    // Vehicle Repairs money this week that is not linked to any repair
    $unlinkedStmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM uber_additional_costs
        WHERE uber_income_id = ? AND reason = 'Vehicle Repairs' AND repair_id IS NULL
    ");
    $unlinkedStmt->execute([$id]);
    $repairsUnlinked = (float) $unlinkedStmt->fetchColumn();

    // Last odometer reading from the fuel log (informative only)
    $odo = null;
    $odoRow = $pdo->query("SELECT odo_km, log_timestamp FROM fuel_logs ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($odoRow) {
        $odoDate = new DateTime();
        $odoDate->setTimestamp((int) $odoRow['log_timestamp']);
        $odoDate->setTimezone($tz);
        $odo = ['km' => (float) $odoRow['odo_km'], 'date' => $odoDate->format('d M Y')];
    }

    // Neighbouring weeks, for browsing back through reports
    $prevStmt = $pdo->prepare("SELECT id FROM uber_income WHERE week_start < ? ORDER BY week_start DESC, id DESC LIMIT 1");
    $prevStmt->execute([(int) $week['week_start']]);
    $prevId = $prevStmt->fetchColumn();
    $nextStmt = $pdo->prepare("SELECT id FROM uber_income WHERE week_start > ? ORDER BY week_start ASC, id ASC LIMIT 1");
    $nextStmt->execute([(int) $week['week_start']]);
    $nextId = $nextStmt->fetchColumn();

    // Balance brought forward = last week's closing balance
    $broughtForward = $prevId !== false ? ($walk[(int) $prevId]['balance'] ?? null) : null;

    return [
        'id'                  => $id,
        'week_display'        => $start->format('d M Y') . ' – ' . $end->format('d M Y'),
        'card_income'         => $fin['card_income'],
        'car_rental'          => $fin['car_rental'],
        'fines'               => $fin['fines'],
        'vehicle_repairs'     => $fin['vehicle_repairs'],
        'net'                 => $fin['net'],
        'paid_in'             => $fin['shortfall_paid'],
        'brought_forward'     => $broughtForward,
        'balance'             => $balance['balance'],
        'balance_is_override' => (bool) $balance['is_override'],
        'notes'               => trim((string) ($week['notes'] ?? '')),
        'repairs'             => $repairs,
        'repairs_unlinked'    => $repairsUnlinked,
        'repairs_owing'       => $repairsOwing,
        'odo'                 => $odo,
        'prev_id'             => $prevId !== false ? (int) $prevId : null,
        'next_id'             => $nextId !== false ? (int) $nextId : null,
    ];
}

/**
 * Every time the fleet report for a week was sent, newest first. The exact text
 * that was sent is kept, for looking back if there is ever a dispute.
 *
 * Needs migrations/20261115_0610_uber_fleet_report.sql — throws a PDOException
 * if it has not been run yet.
 *
 * @param PDO $pdo
 * @param int $uberIncomeId
 * @return array<int, array{id: int, recipient_phone: string, message_content: string, sent_display: string}>
 */
function getUberReportLog(PDO $pdo, int $uberIncomeId): array
{
    $stmt = $pdo->prepare("
        SELECT id, recipient_phone, message_content, sent_at
        FROM uber_report_log
        WHERE uber_income_id = ?
        ORDER BY sent_at DESC, id DESC
    ");
    $stmt->execute([$uberIncomeId]);

    $tz   = new DateTimeZone(TIME_ZONE);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sent = new DateTime();
        $sent->setTimestamp((int) $row['sent_at']);
        $sent->setTimezone($tz);

        $rows[] = [
            'id'              => (int) $row['id'],
            'recipient_phone' => $row['recipient_phone'],
            'message_content' => $row['message_content'],
            'sent_display'    => $sent->format('d M Y H:i'),
        ];
    }

    return $rows;
}

/**
 * Walk every week in order and resolve the Balance shown for each one.
 *
 * Sign convention: POSITIVE = you're ahead (in credit with the rental
 * company), NEGATIVE = you're behind (you owe them).
 *
 * Balance is blank until the first manual correction ("seed") is set on
 * some week. From that week onward:
 *   - a week WITH its own correction shows that value, full stop —
 *     Net/Paid In for that week are ignored for balance purposes once a
 *     correction is set on it
 *   - a week WITHOUT one shows: previous week's resolved balance
 *     + this week's Net + this week's Paid In (a good week or a payment
 *     both move you further ahead / less behind)
 *
 * This intentionally does NOT touch total_income, cash_received, or any
 * other field — it only reads balance_override / balance_override_at,
 * and this module's own Net/Paid In figures.
 *
 * @param PDO $pdo
 * @return array<int, array{
 *     balance: float|null,
 *     is_override: bool,
 *     override_at: string|null
 * }>  Keyed by uber_income.id, in week order. balance is null for every
 *     week before the first correction is set.
 */
function calculateUberBalanceWalk(PDO $pdo): array
{
    $stmt = $pdo->query("
        SELECT id, week_start, total_income, cash_received, shortfall_paid,
               balance_override, balance_override_at, rental_override
        FROM uber_income
        ORDER BY week_start ASC, id ASC
    ");
    $weeks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$weeks) {
        return [];
    }

    // Batch-fetch Fines and Vehicle Repairs for all weeks in one query.
    $ids = array_column($weeks, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $costStmt = $pdo->prepare("
        SELECT uber_income_id, reason, amount
        FROM uber_additional_costs
        WHERE uber_income_id IN ($placeholders)
        AND reason IN ('Fines', 'Vehicle Repairs')
    ");
    $costStmt->execute($ids);

    $costsByWeek = [];
    foreach ($costStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $costsByWeek[$row['uber_income_id']][$row['reason']]
            = ($costsByWeek[$row['uber_income_id']][$row['reason']] ?? 0.0) + (float) $row['amount'];
    }

    $seeded  = false;
    $current = null;
    $result  = [];

    foreach ($weeks as $week) {
        $id = (int) $week['id'];

        if ($week['balance_override'] !== null) {
            $seeded  = true;
            $current = (float) $week['balance_override'];
            $result[$id] = [
                'balance'     => $current,
                'is_override' => true,
                'override_at' => $week['balance_override_at'],
            ];
            continue;
        }

        if (!$seeded) {
            $result[$id] = ['balance' => null, 'is_override' => false, 'override_at' => null];
            continue;
        }

        $fines      = $costsByWeek[$id]['Fines'] ?? 0.0;
        $repairs    = $costsByWeek[$id]['Vehicle Repairs'] ?? 0.0;
        $cardIncome = (float) $week['total_income'] - (float) $week['cash_received'];
        $asOfDate   = resolveUberWeekSunday($week);
        $carRental  = resolveCarRentalForWeek($pdo, $week['rental_override'] ?? null, $asOfDate);
        $net        = $cardIncome - ($carRental + $fines + $repairs);
        $paid       = (float) $week['shortfall_paid'];

        $current = $current + $net + $paid;

        $result[$id] = [
            'balance'     => $current,
            'is_override' => false,
            'override_at' => null,
        ];
    }

    return $result;
}
