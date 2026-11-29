<?php
// services/client_addresses.php
// Location Services → Client Addresses: every active client's home address and how distances are measured
// from it (GPS pin, estate gate, saved Google place or the address as typed; see resolveClientLocation()).
// Check each address against Google or pick its exact place, row by row, on this page.
// Picking a place saves Google's place only; the address text stays as it was typed.
// Actions go to services/api/locations.php. Needs migration 20261030_1600_address_checking_columns.sql.

$page_title = 'Client Addresses';
$page_subtitle = 'Location Services';
$show_breadcrumb = true;

require_once __DIR__ . '/../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Location Services'],
    ['label' => 'Client Addresses'],
]);
include ROOT_DIR . '/includes/header.php';

$columnsReady = addressColumnsReady($pdo);
$rows = [];
if ($columnsReady) {
    $villageMatch = trim((string) getSystemVariable($pdo, 'village_match_text'));
    $villageGate  = trim((string) getSystemVariable($pdo, 'village_gate_address'));
    $clients = $pdo->query("
        SELECT id, name, address, pickup_lat, pickup_lng, address_place_id, address_verified_at
        FROM contacts
        WHERE is_archived = 0
        ORDER BY name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($clients as $c) {
        $address = trim((string) $c['address']);
        // Same order as resolveClientLocation(): pin, estate gate, saved place, then the address as typed
        if ($address === '') {
            $kind = 'none';
        } elseif ($c['pickup_lat'] !== null && $c['pickup_lng'] !== null && ((float) $c['pickup_lat'] !== 0.0 || (float) $c['pickup_lng'] !== 0.0)) {
            $kind = 'pin';
        } elseif ($villageMatch !== '' && $villageGate !== '' && stripos($address, $villageMatch) !== false) {
            $kind = 'village';
        } elseif (!empty($c['address_place_id'])) {
            $kind = 'place';
        } elseif (!empty($c['address_verified_at'])) {
            $kind = 'checked';
        } else {
            $kind = 'todo';
        }
        $rows[] = ['id' => (int) $c['id'], 'name' => $c['name'], 'address' => $address, 'kind' => $kind];
    }
}
$highlight = intval($_GET['highlight'] ?? 0);
?>

<?php if (!$columnsReady): ?>
<div class="form-container">
    <h2>🏠 Client Addresses</h2>
    <div class="error-message">Address checking is not set up yet. Run the pending updates in Services &rarr; <a href="<?= BASE_URL ?>/services/updates.php">Database Updates</a>, then reload this page.</div>
</div>
<?php else: ?>

<div class="form-container">
    <h2>🏠 Client Addresses</h2>
    <p><small>
        Search Google and pick the right place to save its exact location (the address text stays as typed), or press Check to see whether Google can find the address as it is saved.
        Clients with a GPS pin, or with a <?= e($villageMatch ?: 'estate') ?> address (measured from the estate gate), need no check.
        To change an address, use Edit: you come back here after saving.
    </small></p>

    <div class="at-loc-bar">
        <a href="<?= BASE_URL ?>/modules/Clients/add.php?return=client_addresses" class="page-action-btn save">➕ Add client</a>
        <button type="button" class="page-action-btn edit" id="checkAllBtn">▶ Check all unchecked</button>
        <button type="button" class="page-action-btn toggle" id="stopBtn" disabled>⏹ Stop</button>
        <label class="at-loc-filter">
            Show
            <select id="filter">
                <option value="all">All clients</option>
                <option value="todo">Needs attention</option>
            </select>
        </label>
        <span id="summary" class="at-addr-note"></span>
    </div>

    <table class="bookings-table at-loc-table" id="clientTable">
        <thead>
            <tr>
                <th>Client</th>
                <th>Address</th>
                <th>Status</th>
                <th>Google location</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody></tbody>
    </table>
</div>

<script src="<?= BASE_URL ?>/assets/js/address-check.js"></script>
<script>
$(document).ready(function () {
    var api = '<?= BASE_URL ?>/services/api/locations.php';
    var editUrl = '<?= BASE_URL ?>/modules/Clients/edit.php?return=client_addresses&id=';
    var rows = <?= json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var highlight = <?= $highlight ?>;
    var $tbody = $('#clientTable tbody');

    AtAddress.init('<?= e(GOOGLE_MAPS_BROWSER_KEY) ?>');

    function post(action, data, done) {
        $.ajax({
            type: 'POST', url: api + '?action=' + action, data: data, dataType: 'json',
            success: function (res) { done(res); },
            error: function () { done({ success: false, level: 'warn', message: 'The request failed. Please try again.' }); }
        });
    }

    var STATUS = {
        none:    '<span class="at-loc-status-todo">— No address</span>',
        pin:     '<span class="at-loc-status-ok">📌 GPS pin</span>',
        village: '<span class="at-loc-status-ok">🏘 Estate gate</span>',
        place:   '<span class="at-loc-status-ok">✅ Exact place saved</span>',
        checked: '<span class="at-loc-status-ok">✅ Checked</span>',
        todo:    '<span class="at-loc-status-todo">⚠️ Not checked</span>'
    };
    // Pin and estate addresses are measured without Google's help, so there is nothing to check
    function needsGoogle(c) { return c.kind === 'place' || c.kind === 'checked' || c.kind === 'todo'; }
    function needsAttention(c) { return c.kind === 'todo' || c.kind === 'none'; }

    function updateSummary() {
        var todo = rows.filter(function (c) { return c.kind === 'todo'; }).length;
        var none = rows.filter(function (c) { return c.kind === 'none'; }).length;
        $('#summary').text(rows.length + ' client' + (rows.length === 1 ? '' : 's') + ': ' +
            (todo === 0 ? 'all addresses checked' : todo + ' not checked yet') +
            (none > 0 ? ', ' + none + ' with no address' : '') + '.');
        $('#checkAllBtn').prop('disabled', running || todo === 0);
    }

    function applyFilter() {
        var onlyTodo = $('#filter').val() === 'todo';
        rows.forEach(function (c) { c.$tr.toggle(!onlyTodo || needsAttention(c)); });
    }

    function buildRow(c) {
        var $tr = $('<tr>').html(
            '<td data-label="Client" class="at-loc-name"></td>' +
            '<td data-label="Address" class="at-loc-address"></td>' +
            '<td data-label="Status" class="at-loc-status"></td>' +
            '<td data-label="Google location" class="at-loc-google"></td>' +
            '<td data-label="Actions" class="at-loc-actions"></td>'
        );
        $tr.find('.at-loc-name').text(c.name);
        $tr.find('.at-loc-address').text(c.address || '—');

        var $google = $tr.find('.at-loc-google');
        var $actions = $tr.find('.at-loc-actions');
        var $note = $('<div class="at-addr-note"></div>');

        if (needsGoogle(c)) {
            var $find = $('<input type="text" class="at-loc-find" autocomplete="off" placeholder="🔍 Search Google for this address">');
            $google.append($find, $note);

            AtAddress.attachSearch($find[0], function (p) {
                AtAddress.showNote($note, 'info', 'Saving…');
                post('save_client_location', { id: c.id, place_id: p.placeId }, function (res) {
                    if (res.success) {
                        c.kind = 'place';
                        $find.val('');
                        AtAddress.showNote($note, 'ok', '✅ Saved: ' + p.address);
                        refresh();
                    } else {
                        AtAddress.showNote($note, 'fail', res.message || 'Could not save.');
                    }
                });
            });

            var $check = $('<button type="button" class="action-btn edit-btn">📍 Check</button>');
            c.check = function (done) {
                $check.prop('disabled', true).text('Checking…');
                AtAddress.showNote($note, 'info', 'Asking Google…');
                post('check_client', { id: c.id }, function (res) {
                    $check.prop('disabled', false).text('📍 Check');
                    if (res.success && res.level === 'ok') {
                        if (c.kind === 'todo') { c.kind = 'checked'; }
                        AtAddress.showNote($note, 'ok', '✅ ' + res.message);
                        refresh();
                    } else {
                        AtAddress.showNote($note, res.level === 'fail' ? 'fail' : 'warn', '⚠️ ' + (res.message || 'The check could not be completed.'));
                    }
                    if (done) { done(res); }
                });
            };
            $check.on('click', function () { c.check(); });
            $actions.append($check, ' ');
        } else {
            $google.append($note);
            AtAddress.showNote($note, 'info',
                c.kind === 'pin' ? 'Distances use the GPS pin.' :
                c.kind === 'village' ? 'Distances are measured from the estate main gate.' :
                'Add an address with Edit.');
        }

        $actions.append($('<a class="action-btn edit-btn">✏️ Edit</a>').attr('href', editUrl + c.id));

        function refresh() {
            $tr.find('.at-loc-status').html(STATUS[c.kind]);
            updateSummary();
        }

        c.$tr = $tr;
        refresh();
        return $tr;
    }

    // ---- Check all unchecked, one row at a time so a long list never hits the host's time limit ----
    var running = false;
    function checkNext() {
        if (!running) { return; }
        var next = rows.filter(function (c) { return c.kind === 'todo' && !c.tried; })[0];
        if (!next) { stopRun(); return; }
        next.tried = true;
        next.check(function () { setTimeout(checkNext, 150); });
    }
    function stopRun() {
        running = false;
        rows.forEach(function (c) { c.tried = false; });
        $('#checkAllBtn').text('▶ Check all unchecked');
        $('#stopBtn').prop('disabled', true);
        updateSummary();
    }
    $('#checkAllBtn').on('click', function () {
        running = true;
        $(this).prop('disabled', true).text('Checking…');
        $('#stopBtn').prop('disabled', false);
        checkNext();
    });
    $('#stopBtn').on('click', stopRun);

    $('#filter').on('change', applyFilter);

    rows.forEach(function (c) { $tbody.append(buildRow(c)); });
    updateSummary();

    // Coming back from Edit or Add client: show that client's row
    if (highlight) {
        var hit = rows.filter(function (c) { return c.id === highlight; })[0];
        if (hit) {
            hit.$tr.addClass('at-loc-highlight');
            hit.$tr[0].scrollIntoView({ block: 'center' });
        }
    }
});

// The browser's Back button can show this page from its cache: reload it so the list is never out of date
window.addEventListener('pageshow', function (ev) { if (ev.persisted) { window.location.reload(); } });
</script>

<?php endif; ?>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
