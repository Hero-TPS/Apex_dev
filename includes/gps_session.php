<?php
// includes/gps_session.php
// GPS logging sessions: the button presses made on modules/GPS/index.php while driving is being monitored.
// A session runs from "Start logging" to "End logging". Each press is stored as an event with the server time.
// A job has three steps, in this order: go to pickup, pickup, drop off. Each job is for Uber or for Apex.
// When a button is skipped or another job is started, the missing steps are filled in as "auto" events at the same
// moment as the press that caused them, so every job in the report has a start, a pickup and a drop off.
// An Apex job can be paused (pause_apex) and resumed later (resume_apex) as the same job, with other jobs in between.
// Several Apex jobs can be paused at once. Both events carry job_ref = the paused job's go-to-pickup event id
// (migration 20261209_1300_gps_events_job_ref.sql). Uber jobs are never paused. End logging ends the session as
// normal and leaves paused jobs as they were: each counts up to the moment it was paused.
// Nothing here reads or changes other modules. The GPS points stay in gps_log and are matched by time later.
// Used by: modules/GPS/index.php, modules/GPS/report.php, modules/GPS/api/index.php, includes/header.php (banner), dashboard/index.php
// gpsSessionState() also needs includes/gps_import.php for the time of the last upload.

/** Seconds within which the same button pressed again is taken as an accidental double tap */
const GPS_SESSION_DUPLICATE_SECONDS = 5;

/** Job step number to the first part of the event type */
const GPS_SESSION_STEPS = [1 => 'go', 2 => 'pickup', 3 => 'drop'];

/** Job code to its display name */
const GPS_SESSION_JOBS = ['uber' => 'Uber', 'apex' => 'Apex'];

/** Jobs that can be paused and resumed */
const GPS_SESSION_PAUSABLE = ['apex'];

/**
 * Split an event type such as "pickup_uber" into ['job' => 'uber', 'step' => 2].
 * Returns null for start, end and anything unknown.
 */
function gpsSessionParseType(string $type): ?array
{
    $parts = explode('_', $type);
    if (count($parts) !== 2 || !isset(GPS_SESSION_JOBS[$parts[1]])) {
        return null;
    }
    $step = array_search($parts[0], GPS_SESSION_STEPS, true);
    if ($step === false) {
        return null;
    }
    return ['job' => $parts[1], 'step' => (int) $step];
}

/** Split "pause_apex" or "resume_apex" into ['job' => 'apex', 'resume' => bool]. Null for anything else. */
function gpsSessionParsePause(string $type): ?array
{
    $parts = explode('_', $type);
    if (count($parts) !== 2 || !in_array($parts[1], GPS_SESSION_PAUSABLE, true)
        || ($parts[0] !== 'pause' && $parts[0] !== 'resume')) {
        return null;
    }
    return ['job' => $parts[1], 'resume' => $parts[0] === 'resume'];
}

/** Display text for an event type */
function gpsSessionLabel(string $type): string
{
    if ($type === 'start') {
        return 'Start logging';
    }
    if ($type === 'end') {
        return 'End logging';
    }
    $pause = gpsSessionParsePause($type);
    if ($pause !== null) {
        return ($pause['resume'] ? 'Resume ' : 'Pause ') . GPS_SESSION_JOBS[$pause['job']] . ' trip';
    }
    $parsed = gpsSessionParseType($type);
    if ($parsed === null) {
        return $type;
    }
    $job = GPS_SESSION_JOBS[$parsed['job']];
    return [1 => "Go to $job pickup", 2 => "$job pickup", 3 => "$job drop off"][$parsed['step']];
}

/** The session that is being logged now, or null */
function gpsSessionOpen(PDO $pdo): ?array
{
    $row = $pdo->query("SELECT * FROM gps_sessions WHERE ended_at IS NULL ORDER BY id DESC LIMIT 1")->fetch();
    return $row ?: null;
}

/** Every event of a session, in the order they were made */
function gpsSessionEvents(PDO $pdo, int $sessionId): array
{
    // In time order. Buttons inserted or filled in later from the GPS Report get a higher id than the ones around
    // them, so the id alone is not the order. At the same moment Start logging comes first and End logging last,
    // and filled-in steps come before the press they belong to.
    $stmt = $pdo->prepare(
        "SELECT * FROM gps_events WHERE session_id = ?
         ORDER BY occurred_at, event_type = 'start' DESC, event_type = 'end', source = 'press', id"
    );
    $stmt->execute([$sessionId]);
    return $stmt->fetchAll();
}

/**
 * The jobs after the given events: ['running' => job or null, 'paused' => [go event id => job]].
 * A job is ['job' => 'uber'|'apex', 'step' => 1 or 2, 'id' => its go-to-pickup event id, 'started_at' => time];
 * a paused job also has 'paused_at'. A job runs from its "go to pickup" until a drop off, start, end or pause comes
 * after it, or another job's button. A resume makes the paused job the running one again, at the step it was on.
 */
function gpsSessionJobs(array $events): array
{
    $running = null;
    $paused = [];
    foreach ($events as $event) {
        $pause = gpsSessionParsePause($event['event_type']);
        $ref = (int) ($event['job_ref'] ?? 0);
        if ($pause !== null) {
            if (!$pause['resume'] && $running !== null && $running['id'] === $ref) {
                $paused[$ref] = $running + ['paused_at' => $event['occurred_at']];
                $running = null;
            } elseif ($pause['resume'] && isset($paused[$ref])) {
                $running = $paused[$ref];
                unset($running['paused_at'], $paused[$ref]);
            }
            continue;
        }
        $parsed = gpsSessionParseType($event['event_type']);
        if ($parsed === null || $parsed['step'] === 3) {
            $running = null;
        } elseif ($parsed['step'] === 1 || $running === null || $running['job'] !== $parsed['job']) {
            $running = $parsed + ['id' => (int) $event['id'], 'started_at' => $event['occurred_at']];
        } else {
            $running['step'] = $parsed['step'];
        }
    }
    return ['running' => $running, 'paused' => $paused];
}

/** The job that is still running after the given events (see gpsSessionJobs()), or null */
function gpsSessionRunningJob(array $events): ?array
{
    return gpsSessionJobs($events)['running'];
}

/**
 * Insert the auto events first and the pressed event last, then link the auto events to the pressed one.
 * An auto event is a type, or [type, job_ref] for a pause. $jobRef is the pressed event's job_ref (pause/resume).
 * Returns the id of the pressed event.
 */
function gpsSessionInsertGroup(PDO $pdo, int $sessionId, array $autoTypes, string $type, string $when, ?int $jobRef = null): int
{
    $insert = $pdo->prepare(
        "INSERT INTO gps_events (session_id, event_type, occurred_at, source) VALUES (?, ?, ?, ?)"
    );
    // Only pause and resume use job_ref, so the other buttons keep working before the migration has run
    $insertRef = function (string $eventType, string $source, int $ref) use ($pdo, $sessionId, $when): void {
        $pdo->prepare("INSERT INTO gps_events (session_id, event_type, occurred_at, source, job_ref) VALUES (?, ?, ?, ?, ?)")
            ->execute([$sessionId, $eventType, $when, $source, $ref]);
    };
    $autoIds = [];
    foreach ($autoTypes as $autoType) {
        if (is_array($autoType)) {
            $insertRef($autoType[0], 'auto', $autoType[1]);
        } else {
            $insert->execute([$sessionId, $autoType, $when, 'auto']);
        }
        $autoIds[] = (int) $pdo->lastInsertId();
    }
    if ($jobRef !== null) {
        $insertRef($type, 'press', $jobRef);
    } else {
        $insert->execute([$sessionId, $type, $when, 'press']);
    }
    $eventId = (int) $pdo->lastInsertId();

    if ($autoIds) {
        $link = $pdo->prepare("UPDATE gps_events SET auto_for = ? WHERE id = ?");
        foreach ($autoIds as $autoId) {
            $link->execute([$eventId, $autoId]);
        }
    }
    return $eventId;
}

/**
 * A button was pressed. Returns ['ok' => bool, 'message' => string, 'event_id' => ?int].
 * event_id is the pressed event, so the page can attach the phone position to it. It is null when nothing was stored.
 * $switch: the job running is only going to its pickup and the press is for the other job. The page asked, and the
 * go to pickup was pressed for the wrong job: it becomes this job's go to pickup (same time) before the press is saved.
 */
function gpsSessionPress(PDO $pdo, string $type, ?int $now = null, bool $switch = false): array
{
    $now = $now ?? time();
    $when = date('Y-m-d H:i:s', $now);
    $pause = gpsSessionParsePause($type);
    if ($pause !== null && !$pause['resume']) {
        return gpsSessionPause($pdo, $pause['job'], $now);
    }
    $parsed = gpsSessionParseType($type);
    if ($type !== 'start' && $type !== 'end' && $parsed === null) {
        return ['ok' => false, 'message' => 'Unknown button.', 'event_id' => null];
    }

    $pdo->beginTransaction();
    try {
        $session = gpsSessionOpen($pdo);

        if ($type === 'start') {
            if ($session !== null) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Logging is already on.', 'event_id' => null];
            }
            $pdo->prepare("INSERT INTO gps_sessions (started_at) VALUES (?)")->execute([$when]);
            $sessionId = (int) $pdo->lastInsertId();
            $eventId = gpsSessionInsertGroup($pdo, $sessionId, [], 'start', $when);
            $pdo->commit();
            return ['ok' => true, 'message' => 'Logging started.', 'event_id' => $eventId];
        }

        if ($session === null) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Logging is not on. Press Start logging first.', 'event_id' => null];
        }
        $sessionId = (int) $session['id'];
        $events = gpsSessionEvents($pdo, $sessionId);
        $running = gpsSessionRunningJob($events);

        if ($type === 'end') {
            // A job still running is closed: with a drop off when the passenger is on board, as cancelled when
            // it only reached "go to pickup". The page asks before it sends End logging in either case.
            $autos = [];
            $message = 'Logging ended.';
            if ($running !== null && $running['step'] === 2) {
                $autos[] = 'drop_' . $running['job'];
                $message .= ' Also filled in: ' . gpsSessionLabel('drop_' . $running['job']) . '.';
            } elseif ($running !== null) {
                $message .= ' ' . gpsSessionLabel('go_' . $running['job']) . ' is counted as cancelled.';
            }
            $eventId = gpsSessionInsertGroup($pdo, $sessionId, $autos, 'end', $when);
            $pdo->prepare("UPDATE gps_sessions SET ended_at = ? WHERE id = ?")->execute([$when, $sessionId]);
            $pdo->commit();
            gpsSessionBackup($pdo, $sessionId);
            return ['ok' => true, 'message' => $message, 'event_id' => $eventId];
        }

        // A job button. Ignore the same button pressed twice within a few seconds.
        $lastPress = null;
        foreach ($events as $event) {
            if ($event['source'] === 'press') {
                $lastPress = $event;
            }
        }
        if ($lastPress !== null && $lastPress['event_type'] === $type
            && $now - strtotime($lastPress['occurred_at']) < GPS_SESSION_DUPLICATE_SECONDS) {
            $pdo->rollBack();
            return ['ok' => true, 'message' => 'Ignored: the same button was pressed a moment ago.', 'event_id' => null];
        }

        $job = $parsed['job'];
        $step = $parsed['step'];
        $autos = [];
        $switched = '';

        if ($switch && $running !== null && $running['step'] === 1 && $running['job'] !== $job) {
            $from = gpsSessionLabel('go_' . $running['job']);
            $pdo->prepare("UPDATE gps_events SET event_type = ? WHERE id = ?")->execute(['go_' . $job, $running['id']]);
            $running['job'] = $job;
            $switched = ' ' . $from . ' changed to ' . gpsSessionLabel('go_' . $job) . '.';
            if ($step === 1) {
                // The press was "go to pickup" itself: changing the job is all there is to do
                $pdo->commit();
                return ['ok' => true, 'message' => $from . ' changed to ' . gpsSessionLabel('go_' . $job) . '.', 'event_id' => null];
            }
        }

        // A job is running and this press belongs to another job, or to an earlier or the same step: close it first.
        if ($running !== null && ($running['job'] !== $job || $step <= $running['step'])) {
            if ($running['step'] === 2) {
                $autos[] = 'drop_' . $running['job'];
            }
            // A job that only reached "go to pickup" was cancelled. It needs no event, the report sees it
            $running = null;
        }

        // Fill the steps of this job that were skipped
        $firstMissing = ($running !== null) ? $running['step'] + 1 : 1;
        for ($i = $firstMissing; $i < $step; $i++) {
            $autos[] = GPS_SESSION_STEPS[$i] . '_' . $job;
        }

        $eventId = gpsSessionInsertGroup($pdo, $sessionId, $autos, $type, $when);
        $pdo->commit();
        $message = gpsSessionLabel($type) . ' saved.';
        if ($autos) {
            $message .= ' Also filled in: ' . implode(', ', array_map('gpsSessionLabel', $autos)) . '.';
        }
        $message .= $switched;
        return ['ok' => true, 'message' => $message, 'event_id' => $eventId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Pause the running job (Apex only, after its pickup, with the passenger on board). It stops counting until it is resumed; whatever is driven meanwhile counts as
 * between jobs or as the other jobs pressed. Returns the same shape as gpsSessionPress().
 */
function gpsSessionPause(PDO $pdo, string $job, ?int $now = null): array
{
    $now = $now ?? time();
    $name = GPS_SESSION_JOBS[$job] ?? $job;
    $pdo->beginTransaction();
    try {
        $session = gpsSessionOpen($pdo);
        $running = $session !== null ? gpsSessionRunningJob(gpsSessionEvents($pdo, (int) $session['id'])) : null;
        if ($running === null || $running['job'] !== $job || $running['step'] !== 2) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => "Pause works only after $name pickup, with the passenger on board.", 'event_id' => null];
        }
        $eventId = gpsSessionInsertGroup($pdo, (int) $session['id'], [], 'pause_' . $job, date('Y-m-d H:i:s', $now), $running['id']);
        $pdo->commit();
        return ['ok' => true, 'message' => "$name trip paused.", 'event_id' => $eventId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Resume a paused job ($jobRef = its go-to-pickup event id). It carries on at the step it was paused on.
 * A job running at that moment is closed the way any other job button closes it: drop off filled in when the
 * passenger is on board, cancelled when it only reached "go to pickup".
 */
function gpsSessionResume(PDO $pdo, int $jobRef, ?int $now = null): array
{
    $now = $now ?? time();
    $pdo->beginTransaction();
    try {
        $session = gpsSessionOpen($pdo);
        if ($session === null) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Logging is not on.', 'event_id' => null];
        }
        $jobs = gpsSessionJobs(gpsSessionEvents($pdo, (int) $session['id']));
        $paused = $jobs['paused'][$jobRef] ?? null;
        if ($paused === null) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'That trip is not paused any more.', 'event_id' => null];
        }
        $autos = [];
        $running = $jobs['running'];
        if ($running !== null && $running['step'] === 2) {
            $autos[] = 'drop_' . $running['job'];
        }
        $type = 'resume_' . $paused['job'];
        $eventId = gpsSessionInsertGroup($pdo, (int) $session['id'], $autos, $type, date('Y-m-d H:i:s', $now), $jobRef);
        $pdo->commit();
        $message = GPS_SESSION_JOBS[$paused['job']] . ' trip from ' . substr($paused['started_at'], 11, 5) . ' resumed.';
        if ($autos) {
            $message .= ' Also filled in: ' . implode(', ', array_map(
                fn($a) => gpsSessionLabel(is_array($a) ? $a[0] : $a), $autos)) . '.';
        }
        return ['ok' => true, 'message' => $message, 'event_id' => $eventId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Undo the last button pressed, together with the steps that were filled in for it.
 * Undoing End logging opens the session again and undoing Start logging removes the empty session.
 */
function gpsSessionUndo(PDO $pdo): array
{
    $session = gpsSessionOpen($pdo);
    if ($session === null) {
        $session = $pdo->query("SELECT * FROM gps_sessions ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    }
    if ($session === null) {
        return ['ok' => false, 'message' => 'Nothing to undo.'];
    }

    $sessionId = (int) $session['id'];
    $lastPress = null;
    foreach (gpsSessionEvents($pdo, $sessionId) as $event) {
        if ($event['source'] === 'press') {
            $lastPress = $event;
        }
    }
    if ($lastPress === null || ($session['ended_at'] !== null && $lastPress['event_type'] !== 'end')) {
        return ['ok' => false, 'message' => 'Nothing to undo.'];
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM gps_events WHERE auto_for = ?")->execute([$lastPress['id']]);
        $pdo->prepare("DELETE FROM gps_events WHERE id = ?")->execute([$lastPress['id']]);
        if ($lastPress['event_type'] === 'end') {
            $pdo->prepare("UPDATE gps_sessions SET ended_at = NULL WHERE id = ?")->execute([$sessionId]);
        } elseif ($lastPress['event_type'] === 'start') {
            $pdo->prepare("DELETE FROM gps_events WHERE session_id = ?")->execute([$sessionId]);
            $pdo->prepare("DELETE FROM gps_sessions WHERE id = ?")->execute([$sessionId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Undid: ' . gpsSessionLabel($lastPress['event_type']) . '.'];
}

/** Read a time typed on the page ("2026-11-26T14:05:09" or "2026-11-26 14:05") into a unix timestamp, or null */
function gpsSessionParseTime(string $input): ?int
{
    foreach (['Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
        $date = DateTime::createFromFormat('!' . $format, trim($input));
        $errors = DateTime::getLastErrors();
        if ($date !== false && (!$errors || ($errors['warning_count'] + $errors['error_count']) === 0)) {
            return $date->getTimestamp();
        }
    }
    return null;
}

/** Times of the pressed events just before and just after the given event in its session (null when there is none) */
function gpsSessionPressNeighbours(PDO $pdo, array $event): array
{
    $before = null;
    $after = null;
    $seen = false;
    foreach (gpsSessionEvents($pdo, (int) $event['session_id']) as $row) {
        if ((int) $row['id'] === (int) $event['id']) {
            $seen = true;
            continue;
        }
        if ($row['source'] !== 'press') {
            continue;
        }
        if (!$seen) {
            $before = $row['occurred_at'];
        } else {
            $after = $row['occurred_at'];
            break;
        }
    }
    return [$before, $after];
}

/**
 * A filled-in step that is edited from the GPS Report becomes a normal button: it no longer belongs to the press
 * it was filled in for, so it keeps its own time and is not removed with that press. Returns true when it was one.
 */
function gpsSessionDetach(PDO $pdo, int $eventId): bool
{
    $stmt = $pdo->prepare("UPDATE gps_events SET source = 'press', auto_for = NULL WHERE id = ? AND source = 'auto'");
    $stmt->execute([$eventId]);
    return $stmt->rowCount() > 0;
}

/** Fetch an event that was pressed by hand (not filled in), or null */
function gpsSessionPressedEvent(PDO $pdo, int $eventId): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM gps_events WHERE id = ? AND source = 'press'");
    $stmt->execute([$eventId]);
    return $stmt->fetch() ?: null;
}

/**
 * Change the time of a pressed event. The steps filled in for it move with it.
 * The time has to stay between the events pressed before and after it, and cannot be in the future.
 */
function gpsSessionEditTime(PDO $pdo, int $eventId, string $input, ?int $now = null): array
{
    $now = $now ?? time();
    $event = gpsSessionPressedEvent($pdo, $eventId);
    if ($event === null) {
        return ['ok' => false, 'message' => 'That event no longer exists.'];
    }
    $time = gpsSessionParseTime($input);
    if ($time === null) {
        return ['ok' => false, 'message' => 'That is not a valid date and time.'];
    }
    if ($time > $now + 60) {
        return ['ok' => false, 'message' => 'The time cannot be in the future.'];
    }

    [$before, $after] = gpsSessionPressNeighbours($pdo, $event);
    if ($before !== null && $time < strtotime($before)) {
        return ['ok' => false, 'message' => 'The time cannot be before the previous button (' . $before . ').'];
    }
    if ($after !== null && $time > strtotime($after)) {
        return ['ok' => false, 'message' => 'The time cannot be after the next button (' . $after . ').'];
    }

    $when = date('Y-m-d H:i:s', $time);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE gps_events SET occurred_at = ? WHERE id = ? OR auto_for = ?")
            ->execute([$when, $eventId, $eventId]);
        if ($event['event_type'] === 'start') {
            $pdo->prepare("UPDATE gps_sessions SET started_at = ? WHERE id = ?")->execute([$when, $event['session_id']]);
        } elseif ($event['event_type'] === 'end') {
            $pdo->prepare("UPDATE gps_sessions SET ended_at = ? WHERE id = ?")->execute([$when, $event['session_id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Time changed.'];
}

/** Columns of gps_events kept in a backup and put back on a reset */
const GPS_SESSION_BACKUP_COLUMNS = ['id', 'session_id', 'event_type', 'occurred_at', 'source', 'auto_for', 'job_ref',
    'latitude', 'longitude', 'accuracy_m'];

/**
 * Save the session's buttons as they are now as its backup (taken at End logging; a later one replaces it).
 * Never stops End logging: without the gps_session_backups table (migration not run) it only logs a warning.
 */
function gpsSessionBackup(PDO $pdo, int $sessionId): void
{
    try {
        $stmt = $pdo->prepare("SELECT * FROM gps_sessions WHERE id = ?");
        $stmt->execute([$sessionId]);
        $session = $stmt->fetch();
        if (!$session || $session['ended_at'] === null) {
            return;
        }
        $rows = [];
        foreach (gpsSessionEvents($pdo, $sessionId) as $row) {
            $rows[] = array_intersect_key($row, array_flip(GPS_SESSION_BACKUP_COLUMNS));
        }
        $pdo->prepare("DELETE FROM gps_session_backups WHERE session_id = ?")->execute([$sessionId]);
        $pdo->prepare("INSERT INTO gps_session_backups (session_id, started_at, ended_at, events, created_at) VALUES (?, ?, ?, ?, ?)")
            ->execute([$sessionId, $session['started_at'], $session['ended_at'], json_encode($rows), date('Y-m-d H:i:s')]);
    } catch (PDOException $e) {
        if (function_exists('logWarning')) {
            logWarning('GPS', 'GPS session backup not saved (run Services → Database Updates)', ['error' => $e->getMessage()]);
        }
    }
}

/** When the session's backup was taken (its End logging time), or null when it has none */
function gpsSessionBackupEnded(PDO $pdo, int $sessionId): ?string
{
    try {
        $stmt = $pdo->prepare("SELECT ended_at FROM gps_session_backups WHERE session_id = ?");
        $stmt->execute([$sessionId]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Put the session's buttons back as they were at End logging, throwing away the corrections made since. Income stays
 * on the trips that come back; income of trips that were inserted afterwards goes with them.
 */
function gpsSessionRestore(PDO $pdo, int $sessionId): array
{
    try {
        $stmt = $pdo->prepare("SELECT * FROM gps_session_backups WHERE session_id = ?");
        $stmt->execute([$sessionId]);
        $backup = $stmt->fetch();
    } catch (PDOException $e) {
        return ['ok' => false, 'message' => 'Backups are not set up yet. Run Services → Database Updates.'];
    }
    if (!$backup) {
        return ['ok' => false, 'message' => 'This session has no backup.'];
    }
    $rows = json_decode($backup['events'], true);
    if (!is_array($rows)) {
        return ['ok' => false, 'message' => 'The backup of this session cannot be read.'];
    }
    $keep = array_map(fn($row) => (int) $row['id'], $rows);
    $pdo->beginTransaction();
    try {
        foreach (gpsSessionEvents($pdo, $sessionId) as $row) {
            if (!in_array((int) $row['id'], $keep, true)) {
                $pdo->prepare("DELETE FROM gps_job_income WHERE go_event_id = ?")->execute([(int) $row['id']]);
            }
        }
        $pdo->prepare("DELETE FROM gps_events WHERE session_id = ?")->execute([$sessionId]);
        foreach ($rows as $row) {
            $row = array_intersect_key($row, array_flip(GPS_SESSION_BACKUP_COLUMNS));
            $columns = array_keys($row);
            $pdo->prepare("INSERT INTO gps_events (" . implode(', ', $columns) . ") VALUES ("
                . implode(', ', array_fill(0, count($columns), '?')) . ")")->execute(array_values($row));
        }
        $pdo->prepare("UPDATE gps_sessions SET started_at = ?, ended_at = ? WHERE id = ?")
            ->execute([$backup['started_at'], $backup['ended_at'], $sessionId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Session reset to its backup from ' . substr($backup['ended_at'], 11, 5) . '.'];
}

/** Delete an ended session for good: its buttons, income and backup. The GPS points stay (they are only the track). */
function gpsSessionDeleteSession(PDO $pdo, int $sessionId): array
{
    $stmt = $pdo->prepare("SELECT * FROM gps_sessions WHERE id = ?");
    $stmt->execute([$sessionId]);
    $session = $stmt->fetch();
    if (!$session) {
        return ['ok' => false, 'message' => 'That session no longer exists.'];
    }
    if ($session['ended_at'] === null) {
        return ['ok' => false, 'message' => 'This session is still logging. End logging first.'];
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM gps_job_income WHERE go_event_id IN (SELECT id FROM gps_events WHERE session_id = ?)")
            ->execute([$sessionId]);
        $pdo->prepare("DELETE FROM gps_events WHERE session_id = ?")->execute([$sessionId]);
        $pdo->prepare("DELETE FROM gps_sessions WHERE id = ?")->execute([$sessionId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    try {
        $pdo->prepare("DELETE FROM gps_session_backups WHERE session_id = ?")->execute([$sessionId]);
    } catch (PDOException $e) {
        // No backups table yet: nothing to remove
    }
    return ['ok' => true, 'message' => 'Session from ' . substr($session['started_at'], 0, 16) . ' deleted.'];
}

/**
 * Set the time of one button from the GPS Report. Unlike the GPS Log's time edit it may pass the buttons around it:
 * the list is in time order, so the button just moves to its new place. A job button has to stay inside the session;
 * Start logging cannot go after the first other button, End logging not before the last one. Nothing else moves.
 */
function gpsSessionSetTime(PDO $pdo, int $eventId, string $input, ?int $now = null): array
{
    $now = $now ?? time();
    $event = gpsSessionPressedEvent($pdo, $eventId);
    if ($event === null) {
        return ['ok' => false, 'message' => 'That row no longer exists. Reload the page.'];
    }
    $time = gpsSessionParseTime($input);
    if ($time === null) {
        return ['ok' => false, 'message' => 'That is not a valid date and time.'];
    }
    if ($time > $now + 60) {
        return ['ok' => false, 'message' => 'The time cannot be in the future.'];
    }
    $stmt = $pdo->prepare("SELECT * FROM gps_sessions WHERE id = ?");
    $stmt->execute([$event['session_id']]);
    $session = $stmt->fetch();
    $first = null;
    $last = null;
    foreach (gpsSessionEvents($pdo, (int) $event['session_id']) as $row) {
        if ((int) $row['id'] === $eventId || $row['event_type'] === 'start' || $row['event_type'] === 'end') {
            continue;
        }
        $at = strtotime($row['occurred_at']);
        $first = $first === null ? $at : min($first, $at);
        $last = $last === null ? $at : max($last, $at);
    }
    $start = strtotime($session['started_at']);
    $end = $session['ended_at'] !== null ? strtotime($session['ended_at']) : $now;
    $hm = fn(int $at): string => date('H:i', $at);
    if ($event['event_type'] === 'start') {
        if ($first !== null && $time > $first) {
            return ['ok' => false, 'message' => 'Start logging cannot be after the first trip row (' . $hm($first) . ').'];
        }
    } elseif ($event['event_type'] === 'end') {
        if ($last !== null && $time < $last) {
            return ['ok' => false, 'message' => 'End logging cannot be before the last trip row (' . $hm($last) . ').'];
        }
    } elseif ($time < $start || $time > $end) {
        return ['ok' => false, 'message' => 'The time has to be between Start logging (' . $hm($start) . ') and '
            . ($session['ended_at'] !== null ? 'End logging (' . $hm($end) . ')' : 'now') . '.'];
    }

    $when = date('Y-m-d H:i:s', $time);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE gps_events SET occurred_at = ? WHERE id = ?")->execute([$when, $eventId]);
        if ($event['event_type'] === 'start') {
            $pdo->prepare("UPDATE gps_sessions SET started_at = ? WHERE id = ?")->execute([$when, $event['session_id']]);
        } elseif ($event['event_type'] === 'end') {
            $pdo->prepare("UPDATE gps_sessions SET ended_at = ? WHERE id = ?")->execute([$when, $event['session_id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Time changed.'];
}

/**
 * Switch a pressed "go to pickup" to the other job (Uber <-> Apex), keeping its time, for a press made for the wrong job.
 * Allowed only while no pickup or drop off of the old job follows it. When the next job step is a "go to pickup" of the
 * new job that was filled in, it is removed: the switched press takes its place.
 */
function gpsSessionSwitchJob(PDO $pdo, int $eventId): array
{
    $event = gpsSessionPressedEvent($pdo, $eventId);
    $parsed = $event !== null ? gpsSessionParseType($event['event_type']) : null;
    if ($parsed === null || $parsed['step'] !== 1) {
        return ['ok' => false, 'message' => 'Only a go to pickup can be switched.'];
    }
    $old = $parsed['job'];
    $new = $old === 'uber' ? 'apex' : 'uber';

    $pdo->beginTransaction();
    try {
        $next = null;
        $seen = false;
        foreach (gpsSessionEvents($pdo, (int) $event['session_id']) as $row) {
            if ((int) $row['id'] === $eventId) {
                $seen = true;
                continue;
            }
            if (!$seen || gpsSessionParsePause($row['event_type']) !== null) {
                continue;
            }
            $next = $row;
            break;
        }
        $nextParsed = $next !== null ? gpsSessionParseType($next['event_type']) : null;
        if ($nextParsed !== null && $nextParsed['job'] === $old && $nextParsed['step'] > 1) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'It is followed by ' . gpsSessionLabel($next['event_type'])
                . ', so it cannot be switched on its own.'];
        }
        if ($next !== null && $next['source'] === 'auto' && $next['event_type'] === 'go_' . $new) {
            $pdo->prepare("DELETE FROM gps_events WHERE id = ?")->execute([(int) $next['id']]);
        }
        $pdo->prepare("UPDATE gps_events SET event_type = ? WHERE id = ?")->execute(['go_' . $new, $eventId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['ok' => true, 'message' => gpsSessionLabel('go_' . $old) . ' changed to ' . gpsSessionLabel('go_' . $new) . '.'];
}

/**
 * Change a pressed job button into another job button (any of go to pickup, pickup and drop off, Uber or Apex),
 * keeping its time. The steps filled in for it are removed; the report reads the buttons in their new order.
 */
function gpsSessionChangeType(PDO $pdo, int $eventId, string $type): array
{
    $event = gpsSessionPressedEvent($pdo, $eventId);
    if ($event === null || gpsSessionParseType($event['event_type']) === null) {
        return ['ok' => false, 'message' => 'Only a job button can be changed. Start, End, Pause and Resume keep their button.'];
    }
    if (gpsSessionParseType($type) === null) {
        return ['ok' => false, 'message' => 'Unknown button.'];
    }
    if ($type === $event['event_type']) {
        return ['ok' => true, 'message' => 'No change.'];
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM gps_events WHERE auto_for = ?")->execute([$eventId]);
        $pdo->prepare("UPDATE gps_events SET event_type = ? WHERE id = ?")->execute([$type, $eventId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['ok' => true, 'message' => gpsSessionLabel($event['event_type']) . ' changed to ' . gpsSessionLabel($type) . '.'];
}

/**
 * Add a job button to a session afterwards, at a time inside the session (a forgotten press). Nothing is filled in
 * around it; the report reads it in time order with the other buttons.
 */
function gpsSessionInsertEvent(PDO $pdo, int $sessionId, string $type, string $input, ?int $now = null): array
{
    $now = $now ?? time();
    if (gpsSessionParseType($type) === null) {
        return ['ok' => false, 'message' => 'Pick a button to insert.'];
    }
    $stmt = $pdo->prepare("SELECT * FROM gps_sessions WHERE id = ?");
    $stmt->execute([$sessionId]);
    $session = $stmt->fetch() ?: null;
    if ($session === null) {
        return ['ok' => false, 'message' => 'That session no longer exists. Reload the page.'];
    }
    $time = gpsSessionParseTime($input);
    if ($time === null) {
        return ['ok' => false, 'message' => 'That is not a valid date and time.'];
    }
    $start = strtotime($session['started_at']);
    $end = $session['ended_at'] !== null ? strtotime($session['ended_at']) : $now;
    if ($time < $start || $time > $end) {
        return ['ok' => false, 'message' => 'The time has to be between Start logging (' . date('H:i', $start) . ') and '
            . ($session['ended_at'] !== null ? 'End logging (' . date('H:i', $end) . ')' : 'now') . '.'];
    }
    $pdo->prepare("INSERT INTO gps_events (session_id, event_type, occurred_at, source) VALUES (?, ?, ?, 'press')")
        ->execute([$sessionId, $type, date('Y-m-d H:i:s', $time)]);
    return ['ok' => true, 'message' => gpsSessionLabel($type) . ' inserted at ' . date('H:i', $time) . '.'];
}

/** Delete a pressed job event and the steps filled in for it. Start, End, Pause and Resume are removed with Undo instead. */
function gpsSessionDeleteEvent(PDO $pdo, int $eventId): array
{
    $event = gpsSessionPressedEvent($pdo, $eventId);
    if ($event === null) {
        return ['ok' => false, 'message' => 'That event no longer exists.'];
    }
    if (gpsSessionParseType($event['event_type']) === null) {
        return ['ok' => false, 'message' => 'Start, End, Pause and Resume are removed with Undo last.'];
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM gps_events WHERE id = ? OR auto_for = ?")->execute([$eventId, $eventId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Deleted: ' . gpsSessionLabel($event['event_type']) . '.'];
}

/** Attach the phone position to a pressed event and to the steps filled in for it */
function gpsSessionSetLocation(PDO $pdo, int $eventId, float $lat, float $lon, ?float $accuracy): array
{
    if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
        return ['ok' => false, 'message' => 'That position is not valid.'];
    }
    if (gpsSessionPressedEvent($pdo, $eventId) === null) {
        return ['ok' => false, 'message' => 'That event no longer exists.'];
    }
    $accuracy = ($accuracy !== null && $accuracy >= 0 && $accuracy < 100000) ? round($accuracy, 1) : null;
    $pdo->prepare("UPDATE gps_events SET latitude = ?, longitude = ?, accuracy_m = ? WHERE id = ? OR auto_for = ?")
        ->execute([round($lat, 6), round($lon, 6), $accuracy, $eventId, $eventId]);
    return ['ok' => true, 'message' => 'Position saved.'];
}

/**
 * Everything the GPS Log page shows, in one array that is sent to the page as JSON.
 * The session shown is the one being logged, or the most recent finished one.
 */
function gpsSessionState(PDO $pdo, ?int $now = null): array
{
    $now = $now ?? time();
    $session = gpsSessionOpen($pdo);
    if ($session === null) {
        $session = $pdo->query("SELECT * FROM gps_sessions ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    }

    $events = [];
    $shown = null;
    $stage = ['code' => 'none', 'text' => 'Not logging', 'since' => null, 'job' => null];
    $canUndo = false;
    $pausedJobs = [];
    if ($session !== null) {
        $isOpen = ($session['ended_at'] === null);
        $rows = gpsSessionEvents($pdo, (int) $session['id']);
        $lastPress = null;
        // Pause and resume name the trip they belong to by the time of its go to pickup
        $goTimes = [];
        foreach ($rows as $row) {
            $goTimes[(int) $row['id']] = substr($row['occurred_at'], 11, 5);
        }
        foreach ($rows as $row) {
            if ($row['source'] === 'press') {
                $lastPress = $row;
            }
            $label = gpsSessionLabel($row['event_type']);
            if (gpsSessionParsePause($row['event_type']) !== null && isset($goTimes[(int) ($row['job_ref'] ?? 0)])) {
                $label .= ' (from ' . $goTimes[(int) $row['job_ref']] . ')';
            }
            $events[] = [
                'id'       => (int) $row['id'],
                'type'     => $row['event_type'],
                'label'    => $label,
                'time'     => $row['occurred_at'],
                'auto'     => $row['source'] === 'auto',
                'editable' => $row['source'] === 'press',
                'deletable' => $row['source'] === 'press' && gpsSessionParseType($row['event_type']) !== null,
                'switchable' => $row['source'] === 'press' && (gpsSessionParseType($row['event_type'])['step'] ?? 0) === 1,
                'has_location' => $row['latitude'] !== null,
                'accuracy_m'   => $row['accuracy_m'] !== null ? (float) $row['accuracy_m'] : null,
            ];
        }
        $end = $isOpen ? $now : strtotime($session['ended_at']);
        $shown = [
            'id'         => (int) $session['id'],
            'started_at' => $session['started_at'],
            'ended_at'   => $session['ended_at'],
            'open'       => $isOpen,
            'minutes'    => (int) floor(max(0, $end - strtotime($session['started_at'])) / 60),
        ];
        $canUndo = $lastPress !== null && ($isOpen || $lastPress['event_type'] === 'end');

        if ($isOpen) {
            $jobs = gpsSessionJobs($rows);
            $running = $jobs['running'];
            foreach ($jobs['paused'] as $id => $job) {
                $pausedJobs[] = [
                    'id'         => $id,
                    'job'        => GPS_SESSION_JOBS[$job['job']],
                    'started_at' => $job['started_at'],
                    'paused_at'  => $job['paused_at'],
                    'step_text'  => $job['step'] === 1 ? 'going to pickup' : 'passenger on board',
                ];
            }
            $since = $rows ? end($rows)['occurred_at'] : $session['started_at'];
            if ($running === null) {
                $stage = ['code' => 'between', 'text' => 'Between jobs', 'since' => $since, 'job' => null];
            } else {
                $jobName = GPS_SESSION_JOBS[$running['job']];
                $stage = $running['step'] === 1
                    ? ['code' => 'to_pickup', 'text' => "Going to $jobName pickup", 'since' => $since, 'job' => $jobName]
                    : ['code' => 'loaded', 'text' => "Carrying $jobName passenger", 'since' => $since, 'job' => $jobName];
            }
        }
        $shown['points'] = gpsSessionPointCount($pdo, strtotime($session['started_at']), $end);
    }

    $lastPoint = null;
    try {
        $value = $pdo->query("SELECT MAX(recorded_at) FROM gps_log")->fetchColumn();
        $lastPoint = $value !== false && $value !== null ? (int) $value : null;
    } catch (PDOException $e) {
        $lastPoint = null;
    }

    return [
        'now'            => $now,
        'session'        => $shown,
        'stage'          => $stage,
        'events'         => $events,
        'paused'         => $pausedJobs,
        'can_undo'       => $canUndo,
        'last_point_at'  => $lastPoint,
        'last_upload_at' => gpsSessionLastUpload(),
    ];
}

/**
 * How many GPS points were recorded between two unix times. 0 when gps_log cannot be read.
 * A session with a lot of driving and few points shows that GPSLogger was not recording or not uploading.
 */
function gpsSessionPointCount(PDO $pdo, int $from, int $to): int
{
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM gps_log WHERE recorded_at BETWEEN ? AND ?");
        $stmt->execute([$from, $to]);
        return (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

/**
 * When GPSLogger last uploaded: the modified time of the newest CSV file in the inbox, or null when there is none.
 * Unlike the newest GPS point, this should keep moving while the car is parked, as long as GPSLogger uploads
 * on its interval even when it recorded nothing new (still to be confirmed on the phone).
 * Needs includes/gps_import.php.
 */
function gpsSessionLastUpload(): ?int
{
    if (!function_exists('gpsImportScan')) {
        return null;
    }
    $latest = null;
    foreach (gpsImportScan()['csv'] as $file) {
        if ($latest === null || $file['modified'] > $latest) {
            $latest = $file['modified'];
        }
    }
    return $latest;
}

/**
 * Start time of the session being logged, formatted for the banner, or null when none is open or the table is
 * missing. Used on every page, so it never throws and never logs.
 */
function gpsSessionBannerSince(PDO $pdo): ?string
{
    try {
        $startedAt = $pdo->query("SELECT started_at FROM gps_sessions WHERE ended_at IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
    } catch (PDOException $e) {
        return null;
    }
    if ($startedAt === false || $startedAt === null) {
        return null;
    }
    $time = strtotime($startedAt);
    return date('Y-m-d', $time) === date('Y-m-d') ? date('H:i', $time) : date('j M H:i', $time);
}
