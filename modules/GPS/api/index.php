<?php
// modules/GPS/api/index.php
// JSON API for modules/GPS/index.php (GPS Log buttons). POST only, login and CSRF token required.
// Every action answers with the full page state, so the page draws itself from one code path.
// Actions: state, press (type; pause_apex pauses the running Apex trip), resume (job = the paused trip's go event id), undo, location (event_id, lat, lon, acc), edit_time (event_id, time), delete (event_id),
// income (job_id = the trip's go-to-pickup event id, amount; an empty amount clears it) for the GPS Report,
// map (session_id) for the GPS Report map: answers with the map data only (gpsReportSessionMap()), not the state.
require_once __DIR__ . '/../../../config.php';
require_once ROOT_DIR . '/includes/auth_api.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/includes/gps_import.php';
require_once ROOT_DIR . '/includes/gps_session.php';
require_once ROOT_DIR . '/includes/gps_report.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => false, 'message' => 'Unsupported method.'], 405);
}

$token = $_POST['csrf'] ?? '';
if (empty($_SESSION['gps_session_csrf']) || !is_string($token) || !hash_equals($_SESSION['gps_session_csrf'], $token)) {
    jsonResponse(['success' => false, 'message' => 'Your session token has expired. Reload the page and try again.'], 403);
}

$action = $_GET['action'] ?? '';
$eventId = (int) ($_POST['event_id'] ?? 0);

try {
    $result = ['ok' => true, 'message' => '', 'event_id' => null];

    switch ($action) {
        case 'state':
            // Points that arrived by FTP since the last look, so the "last GPS point" shown is current
            gpsImportOnDemand($pdo);
            break;

        case 'press':
            $type = (string) ($_POST['type'] ?? '');
            $result = gpsSessionPress($pdo, $type, null, ($_POST['switch'] ?? '') === '1');
            if ($result['ok'] && ($type === 'start' || $type === 'end')) {
                logInfo('GPS', $type === 'start' ? 'GPS logging started' : 'GPS logging ended');
            }
            break;

        case 'resume':
            $result = gpsSessionResume($pdo, (int) ($_POST['job'] ?? 0));
            break;

        case 'undo':
            $result = gpsSessionUndo($pdo);
            break;

        case 'location':
            $accuracy = isset($_POST['acc']) && is_numeric($_POST['acc']) ? (float) $_POST['acc'] : null;
            if (!isset($_POST['lat'], $_POST['lon']) || !is_numeric($_POST['lat']) || !is_numeric($_POST['lon'])) {
                $result = ['ok' => false, 'message' => 'That position is not valid.'];
                break;
            }
            $result = gpsSessionSetLocation($pdo, $eventId, (float) $_POST['lat'], (float) $_POST['lon'], $accuracy);
            break;

        case 'edit_time':
            $result = gpsSessionEditTime($pdo, $eventId, (string) ($_POST['time'] ?? ''));
            break;

        case 'edit_event':
            // The GPS Report's ✏️ panel: income of the trip, then the button, then the time. Only what changed is sent.
            $result = ['ok' => true, 'message' => 'Saved.'];
            $messages = [];
            // Every row of the report stands on its own: a filled-in step that is changed becomes a normal button,
            // and the steps filled in for a changed button stay where they are (they are not moved or removed with it)
            if ($eventId > 0 && (($_POST['type'] ?? '') !== '' || ($_POST['time'] ?? '') !== '')) {
                gpsSessionDetach($pdo, $eventId);
                $pdo->prepare("UPDATE gps_events SET auto_for = NULL WHERE auto_for = ?")->execute([$eventId]);
            }
            if (isset($_POST['amount'])) {
                $raw = trim(str_replace(',', '.', (string) $_POST['amount']));
                $result = ($raw !== '' && !is_numeric($raw))
                    ? ['ok' => false, 'message' => 'The income is not a number.']
                    : gpsReportSetIncome($pdo, (int) ($_POST['job_id'] ?? 0), $raw === '' ? null : (float) $raw);
                $messages[] = $result['message'];
            }
            if ($result['ok'] && ($_POST['type'] ?? '') !== '') {
                $result = gpsSessionChangeType($pdo, $eventId, (string) $_POST['type']);
                $messages[] = $result['message'];
            }
            if ($result['ok'] && ($_POST['time'] ?? '') !== '') {
                $result = gpsSessionSetTime($pdo, $eventId, (string) $_POST['time']);
                $messages[] = $result['message'];
            }
            if ($result['ok'] && $messages) {
                $result['message'] = implode(' ', $messages);
            }
            break;

        case 'restore_session':
            $result = gpsSessionRestore($pdo, (int) ($_POST['session_id'] ?? 0));
            break;

        case 'delete_session':
            $result = gpsSessionDeleteSession($pdo, (int) ($_POST['session_id'] ?? 0));
            if ($result['ok']) {
                logInfo('GPS', $result['message']);
            }
            break;

        case 'insert_event':
            $result = gpsSessionInsertEvent($pdo, (int) ($_POST['session_id'] ?? 0), (string) ($_POST['type'] ?? ''), (string) ($_POST['time'] ?? ''));
            break;

        case 'switch_job':
            $result = gpsSessionSwitchJob($pdo, $eventId);
            break;

        case 'delete':
            if (($_POST['from'] ?? '') === 'report') {
                // Only that row goes: the steps filled in for it stay
                gpsSessionDetach($pdo, $eventId);
                $pdo->prepare("UPDATE gps_events SET auto_for = NULL WHERE auto_for = ?")->execute([$eventId]);
            }
            $result = gpsSessionDeleteEvent($pdo, $eventId);
            break;

        case 'map':
            $map = gpsReportSessionMap($pdo, (int) ($_POST['session_id'] ?? 0));
            jsonResponse($map === null
                ? ['success' => false, 'message' => 'That logging session no longer exists.']
                : ['success' => true, 'message' => ''] + $map);
            break;

        case 'income':
            $raw = trim(str_replace(',', '.', (string) ($_POST['amount'] ?? '')));
            if ($raw !== '' && !is_numeric($raw)) {
                $result = ['ok' => false, 'message' => 'Type the income as a number, for example 250.'];
                break;
            }
            $result = gpsReportSetIncome($pdo, (int) ($_POST['job_id'] ?? 0), $raw === '' ? null : (float) $raw);
            break;

        default:
            jsonResponse(['success' => false, 'message' => 'Unsupported action.'], 400);
    }

    jsonResponse([
        'success'  => $result['ok'],
        'message'  => $result['message'],
        'event_id' => $result['event_id'] ?? null,
        'state'    => gpsSessionState($pdo),
    ]);
} catch (PDOException $e) {
    logError('GPS', 'GPS Log action failed', ['action' => $action, 'error' => $e->getMessage()]);
    jsonResponse([
        'success' => false,
        'message' => 'That could not be saved. If a table is missing, run Services → Database Updates.',
    ]);
}
