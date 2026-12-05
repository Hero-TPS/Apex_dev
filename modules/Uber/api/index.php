<?php
// modules/Uber/api/index.php

require_once __DIR__ . '/../../../config.php';
require_once ROOT_DIR . '/includes/helpers.php'; 
require_once __DIR__ . '/../helper.php';

header('Content-Type: application/json');
require_once ROOT_DIR . '/includes/auth_api.php';

$action = $_REQUEST['action'] ?? 'get_all';

try {
    switch ($action) {
        case 'get_all':
            handleGetAll();
            break;
        case 'get_single':
            handleGetSingle();
            break;
        case 'check_exists':
            handleCheckExists();
            break;
        case 'add':
            handleAdd();
            break;
        case 'update':
            handleUpdate();
            break;
        case 'delete':
            handleDelete();
            break;
        case 'get_by_month':
            handleGetByMonth();
            break;
        case 'set_balance_override':
            handleSetBalanceOverride();
            break;
        case 'set_rental_override':
            handleSetRentalOverride();
            break;
        case 'update_notes':
            handleUpdateNotes();
            break;
        default:
            jsonResponse(['success' => false, 'message' => 'Unknown action'], 400);
    }
} catch (Exception $e) {
    logCritical('UBER_API', 'Unhandled exception', [
        'error' => $e->getMessage(),
        'action' => $action
    ]);
    jsonResponse(['success' => false, 'message' => 'Server error occurred'], 500);
}

// ========== HANDLERS ==========

function handleGetAll()
{
    global $pdo;

    try {
        $stmt = $pdo->query("SELECT * FROM uber_income ORDER BY week_start DESC");
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Computed once per request, not per record.
        $balanceWalk = calculateUberBalanceWalk($pdo);

        // For each record, add week_display and fetch additional costs
        foreach ($records as &$record) {
            if (isset($record['week_start']) && $record['week_start'] > 0) {
                $start = new DateTime();
                $start->setTimestamp((int) $record['week_start']);
                $start->setTimezone(new DateTimeZone(TIME_ZONE));
                $end = clone $start;
                $end->modify('+6 days');
                $record['week_display'] = $start->format('d M Y') . ' – ' . $end->format('d M Y');
            } else {
                $record['week_display'] = 'Invalid Date';
            }

            // Fetch additional costs for this record
            $costStmt = $pdo->prepare("SELECT id, reason, amount FROM uber_additional_costs WHERE uber_income_id = ? ORDER BY id ASC");
            $costStmt->execute([$record['id']]);
            $record['additional_costs'] = $costStmt->fetchAll(PDO::FETCH_ASSOC);

            $record['financials'] = calculateUberWeekFinancials($pdo, $record);
            $record['balance'] = $balanceWalk[(int) $record['id']]
                ?? ['balance' => null, 'is_override' => false, 'override_at' => null];
        }

        jsonResponse(['success' => true, 'data' => $records]);

    } catch (PDOException $e) {
        logError('UBER', 'Failed to fetch Uber income records', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Database error'], 500);
    }
}

function handleGetSingle()
{
    global $pdo;

    $id = intval($_GET['id'] ?? 0);

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid record ID'], 400);
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM uber_income WHERE id = ?");
        $stmt->execute([$id]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$record) {
            jsonResponse(['success' => false, 'message' => 'Record not found'], 404);
        }

        // Fetch additional costs (repair_id lets the Edit form show which repair a payment is towards)
        $paidOnSql = uberCostsHavePaidOn($pdo) ? 'paid_on' : 'NULL AS paid_on';
        $costStmt = $pdo->prepare("SELECT id, reason, amount, repair_id, $paidOnSql FROM uber_additional_costs WHERE uber_income_id = ? ORDER BY id ASC");
        $costStmt->execute([$id]);
        $record['additional_costs'] = $costStmt->fetchAll(PDO::FETCH_ASSOC);

        $record['financials'] = calculateUberWeekFinancials($pdo, $record);

        $balanceWalk = calculateUberBalanceWalk($pdo);
        $record['balance'] = $balanceWalk[(int) $record['id']]
            ?? ['balance' => null, 'is_override' => false, 'override_at' => null];

        jsonResponse(['success' => true, 'record' => $record]);

    } catch (PDOException $e) {
        logError('UBER', 'Failed to fetch single Uber record', ['error' => $e->getMessage(), 'record_id' => $id]);
        jsonResponse(['success' => false, 'message' => 'Database error'], 500);
    }
}

function handleCheckExists()
{
    global $pdo;

    $weekStart = intval($_POST['week_monday_unix'] ?? 0);

    try {
        $stmt = $pdo->prepare("SELECT id FROM uber_income WHERE week_start = ?");
        $stmt->execute([$weekStart]);
        $exists = $stmt->fetch() !== false;

        jsonResponse(['exists' => $exists]);

    } catch (PDOException $e) {
        logError('UBER', 'Failed to check if week exists', ['error' => $e->getMessage(), 'week_start' => $weekStart]);
        jsonResponse(['success' => false, 'message' => 'Database error'], 500);
    }
}

function handleAdd()
{
    global $pdo;

    try {
        $weekMonday    = trim($_POST['week_monday'] ?? '');
        $totalIncome   = floatval($_POST['total_income'] ?? 0);
        $cashReceived  = floatval($_POST['cash_received'] ?? 0);
        $totalTrips    = intval($_POST['total_trips'] ?? 0);
        $totalTimeOnline = floatval($_POST['total_time_online'] ?? 0);
        $shortfallPaid      = floatval($_POST['shortfall_paid'] ?? 0);
        $notes         = trim($_POST['notes'] ?? '') ?: null;

        // Additional costs come in as two parallel arrays: reasons[] and amounts[]
        $reasons = $_POST['cost_reasons'] ?? [];
        $amounts = $_POST['cost_amounts'] ?? [];
        $repairIds = $_POST['cost_repair_ids'] ?? [];
        $paidOnDates = $_POST['cost_paid_on'] ?? [];

        if (empty($weekMonday)) {
            jsonResponse(['success' => false, 'message' => 'Week start date is required'], 400);
        }

        if ($totalIncome <= 0) {
            jsonResponse(['success' => false, 'message' => 'Total income must be greater than zero'], 400);
        }

        $repairError = findUnlinkedRepairPayment($pdo, $reasons, $amounts, $repairIds);
        if ($repairError !== null) {
            jsonResponse(['success' => false, 'message' => $repairError], 400);
        }

        $tz = new DateTimeZone(TIME_ZONE);
        $dt = new DateTime($weekMonday, $tz);
        $dt->setTime(0, 0, 0);
        $weekStart = $dt->getTimestamp();

        $endDt = clone $dt;
        $endDt->modify('+6 days')->setTime(23, 59, 59);
        $weekEnd = $endDt->getTimestamp();

        $pdo->beginTransaction();

        // Insert uber_income record
        $stmt = $pdo->prepare("
            INSERT INTO uber_income 
            (week_start, week_end, total_income, cash_received, total_trips, total_time_online, shortfall_paid, notes, created_at) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$weekStart, $weekEnd, $totalIncome, $cashReceived, $totalTrips, $totalTimeOnline, $shortfallPaid, $notes]);

        $uberIncomeId = $pdo->lastInsertId();

        // Insert additional costs
        saveAdditionalCosts($pdo, $uberIncomeId, $reasons, $amounts, $repairIds, $paidOnDates);

        $pdo->commit();

        logInfo('UBER', 'Uber income created', [
            'record_id'  => $uberIncomeId,
            'week_start' => date('Y-m-d', $weekStart),
            'total_income' => $totalIncome
        ]);

        // id lets the Add form go straight to this week's fleet report
        jsonResponse(['success' => true, 'message' => 'Uber income saved successfully', 'id' => (int) $uberIncomeId]);

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        logError('UBER', 'Failed to create Uber income', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Failed to save Uber income'], 500);
    }
}

function handleUpdate()
{
    global $pdo;

    try {
        $id            = intval($_POST['id'] ?? 0);
        $totalIncome   = floatval($_POST['total_income'] ?? 0);
        $cashReceived  = floatval($_POST['cash_received'] ?? 0);
        $totalTrips    = intval($_POST['total_trips'] ?? 0);
        $totalTimeOnline = floatval($_POST['total_time_online'] ?? 0);
        $shortfallPaid      = floatval($_POST['shortfall_paid'] ?? 0);
        $notes         = trim($_POST['notes'] ?? '') ?: null;

        // Additional costs come in as two parallel arrays: reasons[] and amounts[]
        $reasons = $_POST['cost_reasons'] ?? [];
        $amounts = $_POST['cost_amounts'] ?? [];
        $repairIds = $_POST['cost_repair_ids'] ?? [];
        $paidOnDates = $_POST['cost_paid_on'] ?? [];

        if ($id <= 0 || $totalIncome <= 0) {
            jsonResponse(['success' => false, 'message' => 'Invalid data'], 400);
        }

        $repairError = findUnlinkedRepairPayment($pdo, $reasons, $amounts, $repairIds);
        if ($repairError !== null) {
            jsonResponse(['success' => false, 'message' => $repairError], 400);
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            UPDATE uber_income 
            SET total_income = ?, cash_received = ?, total_trips = ?, total_time_online = ?, shortfall_paid = ?, notes = ?
            WHERE id = ?
        ");
        $stmt->execute([$totalIncome, $cashReceived, $totalTrips, $totalTimeOnline, $shortfallPaid, $notes, $id]);

        // Delete existing additional costs and re-save
        $pdo->prepare("DELETE FROM uber_additional_costs WHERE uber_income_id = ?")->execute([$id]);
        saveAdditionalCosts($pdo, $id, $reasons, $amounts, $repairIds, $paidOnDates);

        $pdo->commit();

        logInfo('UBER', 'Uber income updated', ['record_id' => $id]);

        jsonResponse(['success' => true, 'message' => 'Uber income updated successfully']);

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        logError('UBER', 'Failed to update Uber income', ['error' => $e->getMessage(), 'record_id' => $id ?? null]);
        jsonResponse(['success' => false, 'message' => 'Failed to update Uber income'], 500);
    }
}

/**
 * Lightweight standalone update for just the notes field — used by the inline
 * "Add/Edit Note" button on the weekly view, so a note can be added or fixed
 * without opening the full Edit form.
 * Used by: modules/Uber/index.php
 */
function handleUpdateNotes()
{
    global $pdo;

    $id    = intval($_POST['id'] ?? 0);
    $notes = trim($_POST['notes'] ?? '') ?: null;

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid record ID'], 400);
    }

    try {
        $stmt = $pdo->prepare("UPDATE uber_income SET notes = ? WHERE id = ?");
        $stmt->execute([$notes, $id]);

        logInfo('UBER', 'Uber income note updated', ['record_id' => $id]);

        jsonResponse(['success' => true, 'message' => 'Note saved']);

    } catch (PDOException $e) {
        logError('UBER', 'Failed to update Uber income note', ['error' => $e->getMessage(), 'record_id' => $id]);
        jsonResponse(['success' => false, 'message' => 'Failed to save note'], 500);
    }
}

function handleDelete()
{
    global $pdo;

    $id = intval($_POST['id'] ?? 0);

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid record ID'], 400);
    }

    try {
        // Delete additional costs first (no foreign key cascade)
        $pdo->prepare("DELETE FROM uber_additional_costs WHERE uber_income_id = ?")->execute([$id]);

        $stmt = $pdo->prepare("DELETE FROM uber_income WHERE id = ?");
        $stmt->execute([$id]);

        if ($stmt->rowCount() > 0) {
            logInfo('UBER', 'Uber income deleted', ['record_id' => $id]);
            jsonResponse(['success' => true, 'message' => 'Uber income deleted successfully']);
        } else {
            jsonResponse(['success' => false, 'message' => 'Record not found'], 404);
        }

    } catch (PDOException $e) {
        logError('UBER', 'Failed to delete Uber income', ['error' => $e->getMessage(), 'record_id' => $id]);
        jsonResponse(['success' => false, 'message' => 'Failed to delete Uber income'], 500);
    }
}

/**
 * Save (or clear) a manual balance correction on a single week. This is
 * deliberately narrow — it only ever touches balance_override and
 * balance_override_at, never total_income, cash_received, or any other
 * field on the record.
 *
 * POST id: the uber_income record to correct
 * POST value: the corrected balance, or '' (empty string) to clear an
 *             existing correction back to none
 */
function handleSetBalanceOverride()
{
    global $pdo;

    $id = intval($_POST['id'] ?? 0);
    $valueRaw = $_POST['value'] ?? '';

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid record ID'], 400);
    }

    try {
        if ($valueRaw === '') {
            $stmt = $pdo->prepare("UPDATE uber_income SET balance_override = NULL, balance_override_at = NULL WHERE id = ?");
            $stmt->execute([$id]);

            logInfo('UBER', 'Balance correction cleared', ['record_id' => $id]);
            jsonResponse(['success' => true, 'message' => 'Balance correction cleared']);
            return;
        }

        $value = floatval($valueRaw);

        $stmt = $pdo->prepare("UPDATE uber_income SET balance_override = ?, balance_override_at = NOW() WHERE id = ?");
        $stmt->execute([$value, $id]);

        logInfo('UBER', 'Balance correction set', ['record_id' => $id, 'value' => $value]);
        jsonResponse(['success' => true, 'message' => 'Balance correction saved']);

    } catch (PDOException $e) {
        logError('UBER', 'Failed to save balance correction', ['error' => $e->getMessage(), 'record_id' => $id]);
        jsonResponse(['success' => false, 'message' => 'Database error'], 500);
    }
}

/**
 * Save (or clear) a one-off car rental override on a single week. This
 * overrides that week's rental figure outright (e.g. a discounted week
 * for repairs/service) — it takes precedence over both the historical
 * rate and the current live rate for that week only. Deliberately
 * narrow — it only ever touches rental_override and rental_override_at,
 * never any other field on the record.
 *
 * Set only here in Uber, but read by both Uber and Financials
 * (see resolveCarRentalForWeek() in includes/helpers.php) so the
 * override is automatically reflected in Financials too.
 *
 * POST id: the uber_income record to override
 * POST value: the overridden rental amount, or '' (empty string) to
 *             clear an existing override back to none
 */
function handleSetRentalOverride()
{
    global $pdo;

    $id = intval($_POST['id'] ?? 0);
    $valueRaw = $_POST['value'] ?? '';

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid record ID'], 400);
    }

    try {
        if ($valueRaw === '') {
            $stmt = $pdo->prepare("UPDATE uber_income SET rental_override = NULL, rental_override_at = NULL WHERE id = ?");
            $stmt->execute([$id]);

            logInfo('UBER', 'Rental override cleared', ['record_id' => $id]);
            jsonResponse(['success' => true, 'message' => 'Rental override cleared']);
            return;
        }

        $value = floatval($valueRaw);

        $stmt = $pdo->prepare("UPDATE uber_income SET rental_override = ?, rental_override_at = NOW() WHERE id = ?");
        $stmt->execute([$value, $id]);

        logInfo('UBER', 'Rental override set', ['record_id' => $id, 'value' => $value]);
        jsonResponse(['success' => true, 'message' => 'Rental override saved']);

    } catch (PDOException $e) {
        logError('UBER', 'Failed to save rental override', ['error' => $e->getMessage(), 'record_id' => $id]);
        jsonResponse(['success' => false, 'message' => 'Database error'], 500);
    }
}

// ========== HELPERS ==========

/**
 * Every "Vehicle Repairs" cost row is a payment towards a repair on the Repairs Owed
 * page, so it must say which one. Returns a message for the first row that does not
 * (no repair chosen, or a repair that no longer exists), or null when all are fine.
 * Rows that will not be saved (no reason or no amount) are ignored, as in saveAdditionalCosts().
 */
function findUnlinkedRepairPayment(PDO $pdo, array $reasons, array $amounts, array $repairIds): ?string
{
    $wanted = [];
    foreach ($reasons as $i => $reason) {
        if (trim($reason) !== 'Vehicle Repairs' || floatval($amounts[$i] ?? 0) <= 0) {
            continue;
        }
        $repairId = intval($repairIds[$i] ?? 0);
        if ($repairId <= 0) {
            return 'Choose which repair each Vehicle Repairs payment pays off. If it is a new repair, add it under Repairs Owed first.';
        }
        $wanted[] = $repairId;
    }

    if (empty($wanted)) {
        return null;
    }

    $wanted = array_values(array_unique($wanted));
    $placeholders = implode(',', array_fill(0, count($wanted), '?'));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM uber_vehicle_repairs WHERE id IN ($placeholders)");
    $stmt->execute($wanted);
    if ((int) $stmt->fetchColumn() !== count($wanted)) {
        return 'One of the chosen repairs no longer exists. Reload the page and choose again.';
    }

    return null;
}

/**
 * Save a week's Additional Cost rows. $repairIds and $paidOnDates are parallel
 * arrays (same index as $reasons / $amounts): the vehicle repair a "Vehicle Repairs"
 * row is paying towards, and the date that payment was made (Y-m-d). Only
 * "Vehicle Repairs" rows can be linked or dated, and only to a repair that exists —
 * anything else is saved unlinked. A missing or invalid date is saved as empty
 * (the reports then show the week instead of a day).
 */
function saveAdditionalCosts(PDO $pdo, int $uberIncomeId, array $reasons, array $amounts, array $repairIds = [], array $paidOnDates = []): void
{
    $linked = [];
    foreach ($reasons as $i => $reason) {
        $repairId = intval($repairIds[$i] ?? 0);
        if (trim($reason) === 'Vehicle Repairs' && $repairId > 0) {
            $linked[$i] = $repairId;
        }
    }

    $validRepairIds = [];
    if (!empty($linked)) {
        $wanted = array_values(array_unique($linked));
        $placeholders = implode(',', array_fill(0, count($wanted), '?'));
        $repairStmt = $pdo->prepare("SELECT id FROM uber_vehicle_repairs WHERE id IN ($placeholders)");
        $repairStmt->execute($wanted);
        $validRepairIds = array_map('intval', $repairStmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $hasPaidOn = uberCostsHavePaidOn($pdo);
    $stmt = $pdo->prepare("INSERT INTO uber_additional_costs (uber_income_id, reason, amount) VALUES (?, ?, ?)");
    $linkedStmt = null;
    foreach ($reasons as $i => $reason) {
        $reason = trim($reason);
        $amount = floatval($amounts[$i] ?? 0);
        if ($reason === '' || $amount <= 0) {
            continue;
        }

        $repairId = $linked[$i] ?? null;
        if ($repairId !== null && in_array($repairId, $validRepairIds, true)) {
            $paidOn = null;
            $rawDate = trim((string) ($paidOnDates[$i] ?? ''));
            if ($hasPaidOn && $rawDate !== '') {
                $parsed = DateTime::createFromFormat('!Y-m-d', $rawDate);
                if ($parsed && $parsed->format('Y-m-d') === $rawDate) {
                    $paidOn = $rawDate;
                }
            }

            if ($hasPaidOn) {
                $linkedStmt ??= $pdo->prepare(
                    "INSERT INTO uber_additional_costs (uber_income_id, reason, amount, repair_id, paid_on) VALUES (?, ?, ?, ?, ?)"
                );
                $linkedStmt->execute([$uberIncomeId, $reason, $amount, $repairId, $paidOn]);
            } else {
                $linkedStmt ??= $pdo->prepare(
                    "INSERT INTO uber_additional_costs (uber_income_id, reason, amount, repair_id) VALUES (?, ?, ?, ?)"
                );
                $linkedStmt->execute([$uberIncomeId, $reason, $amount, $repairId]);
            }
        } else {
            $stmt->execute([$uberIncomeId, $reason, $amount]);
        }
    }
}

function handleGetByMonth()
{
    global $pdo;

    $year  = $_GET['year']  ?? null;
    $month = $_GET['month'] ?? null;

    if (!$year || !$month || !checkdate((int) $month, 1, (int) $year)) {
        jsonResponse(['success' => false, 'message' => 'Invalid date'], 400);
        return;
    }

    try {
        $tz        = new DateTimeZone(TIME_ZONE);
        $startDate = new DateTime(sprintf('%04d-%02d-01', (int) $year, (int) $month), $tz);
        $endDate   = clone $startDate;
        $endDate->modify('last day of this month');

        $startUnix = $startDate->getTimestamp();
        $endUnix   = $endDate->getTimestamp();

        $stmt = $pdo->prepare(
            "SELECT * FROM uber_income WHERE week_start BETWEEN ? AND ? ORDER BY week_start ASC"
        );
        $stmt->execute([$startUnix, $endUnix]);
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $today   = new DateTime('now', $tz);
        $todayTs = $today->getTimestamp();

        // Computed once per request, not per record.
        $balanceWalk = calculateUberBalanceWalk($pdo);

        foreach ($records as &$record) {
            if (isset($record['week_start']) && $record['week_start'] > 0) {
                $start = new DateTime();
                $start->setTimestamp((int) $record['week_start']);
                $start->setTimezone($tz);
                $end = clone $start;
                $end->modify('+6 days');
                $record['week_display'] = $start->format('d M Y') . ' – ' . $end->format('d M Y');
            } else {
                $record['week_display'] = 'Invalid Date';
            }

            $record['in_progress'] = isset($record['week_end']) && ((int) $record['week_end'] > $todayTs);

            // repair_description: which vehicle repair a payment was towards, if any
            $costStmt = $pdo->prepare(
                "SELECT uac.id, uac.reason, uac.amount, uac.repair_id, r.description AS repair_description
                 FROM uber_additional_costs uac
                 LEFT JOIN uber_vehicle_repairs r ON r.id = uac.repair_id
                 WHERE uac.uber_income_id = ?
                 ORDER BY uac.id ASC"
            );
            $costStmt->execute([$record['id']]);
            $record['additional_costs'] = $costStmt->fetchAll(PDO::FETCH_ASSOC);

            $record['financials'] = calculateUberWeekFinancials($pdo, $record);
            $record['balance'] = $balanceWalk[(int) $record['id']]
                ?? ['balance' => null, 'is_override' => false, 'override_at' => null];
        }

        jsonResponse(['success' => true, 'data' => $records]);

    } catch (PDOException $e) {
        logError('UBER', 'Failed to fetch Uber records by month', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Database error'], 500);
    }
}
