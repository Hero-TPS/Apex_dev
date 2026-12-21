<?php
// services/destinations.php
// Location Services → Destinations: the saved destinations used in the booking pickup/destination dropdowns.
// Add, rename, delete and merge them, and check each one against Google, row by row, on this page.
// Distances use a destination's saved Google place when it has one (see resolveDestinationLocation()).
// Each row shows the address Google matched it to, because a name can sound right but be found as another place.
// Actions go to services/api/locations.php. Needs migrations 20261030_1600 and 20261129_1930.

$page_title = 'Destinations';
$page_subtitle = 'Location Services';
$show_breadcrumb = true;

require_once __DIR__ . '/../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Location Services'],
    ['label' => 'Destinations'],
]);
include ROOT_DIR . '/includes/header.php';

$columnsReady = true;
$destinations = [];
try {
    $destinations = $pdo->query("SELECT id, name, place_id, latitude, longitude, google_address, verified_at FROM destinations ORDER BY name ASC")
        ->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    $columnsReady = false;
}

// Groups of names that look like the same place (ignoring capitals, spaces and punctuation)
$duplicateGroups = [];
if ($columnsReady) {
    $groups = [];
    foreach ($destinations as $d) {
        $groups[normalizeDestinationName($d['name'])][] = $d;
    }
    $duplicateGroups = array_values(array_filter($groups, fn($g) => count($g) > 1));
}

// How often each name is used, so the merge can suggest which one to keep
$usage = [];
if (!empty($duplicateGroups)) {
    $usageQueries = [
        "SELECT original_pickup AS n, COUNT(*) AS c FROM bookings GROUP BY original_pickup",
        "SELECT original_destination AS n, COUNT(*) AS c FROM bookings GROUP BY original_destination",
        "SELECT original_pickup AS n, COUNT(*) AS c FROM prebookings GROUP BY original_pickup",
        "SELECT original_destination AS n, COUNT(*) AS c FROM prebookings GROUP BY original_destination",
    ];
    foreach ($usageQueries as $sql) {
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $usage[$r['n']] = ($usage[$r['n']] ?? 0) + (int) $r['c'];
        }
    }
    // Most used first in each group, so the default pick is the name already in use
    foreach ($duplicateGroups as &$g) {
        usort($g, fn($a, $b) => ($usage[$b['name']] ?? 0) <=> ($usage[$a['name']] ?? 0));
    }
    unset($g);
}

// What the page script needs for each row
$rows = array_map(fn($d) => [
    'name'      => $d['name'],
    'has_place' => !empty($d['place_id']) || ($d['latitude'] !== null && $d['longitude'] !== null),
    'checked'   => !empty($d['verified_at']),
    'google'    => (string) ($d['google_address'] ?? ''),
], $destinations);
?>

<?php if (!$columnsReady): ?>
<div class="at-section">
    <div class="error-message">Address checking is not set up yet. Run the pending updates in Services &rarr; <a href="<?= BASE_URL ?>/services/updates.php">Database Updates</a>, then reload this page.</div>
</div>
<?php else: ?>

<?php if (!empty($duplicateGroups)): ?>
<!-- Only shown when duplicates exist -->
<div class="at-section">
    <h3>🔀 Duplicate destinations</h3>
    <p class="at-help-text">Pick the one to keep. Bookings still to come and prebookings move to it; past bookings stay as they were.</p>
    <div id="mergeResult"></div>
    <?php foreach ($duplicateGroups as $gi => $group): ?>
        <div class="at-loc-dup-group">
            <?php foreach ($group as $idx => $d): $used = (int) ($usage[$d['name']] ?? 0); ?>
                <label class="at-loc-dup-option">
                    <input type="radio" name="keep<?= (int) $gi ?>" value="<?= e($d['name']) ?>" <?= $idx === 0 ? 'checked' : '' ?>>
                    <strong><?= e($d['name']) ?></strong>
                    <small>(used <?= $used ?> time<?= $used === 1 ? '' : 's' ?><?= !empty($d['verified_at']) ? ', checked' : '' ?>)</small>
                </label>
            <?php endforeach; ?>
            <button type="button" class="page-action-btn edit at-loc-merge-btn">🔀 Merge into the selected one</button>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="at-section">
    <div class="at-loc-add">
        <input type="text" id="newDestName" maxlength="255" autocomplete="off" placeholder="New destination name, e.g. Mediclinic Vergelegen">
        <input type="text" id="newDestFind" autocomplete="off" placeholder="🔍 Optional: search Google for its exact place">
        <button type="button" class="page-action-btn save" id="addDestBtn">➕ Add destination</button>
    </div>
    <div id="addResult"></div>

    <div class="at-loc-bar">
        <button type="button" class="page-action-btn edit" id="checkAllBtn">▶ Check all without a Google address</button>
        <button type="button" class="page-action-btn toggle" id="stopBtn" disabled>⏹ Stop</button>
        <span id="summary" class="at-addr-note"></span>
    </div>

    <table class="bookings-table at-loc-table" id="destTable">
        <thead>
            <tr>
                <th>Destination</th>
                <th>Status</th>
                <th>Google location</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody></tbody>
    </table>
</div>

<script src=\"<?= assetUrl('/assets/js/address-check.js') ?>\"></script>
<script>
$(document).ready(function () {
    var api = '<?= BASE_URL ?>/services/api/locations.php';
    var rows = <?= json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var $tbody = $('#destTable tbody');

    AtAddress.init('<?= e(GOOGLE_MAPS_BROWSER_KEY) ?>');

    function esc(s) { return $('<div>').text(s === null || s === undefined ? '' : String(s)).html(); }

    function post(action, data, done) {
        $.ajax({
            type: 'POST', url: api + '?action=' + action, data: data, dataType: 'json',
            success: function (res) { done(res); },
            error: function () { done({ success: false, level: 'warn', message: 'The request failed. Please try again.' }); }
        });
    }

    function statusHtml(d) {
        if (d.has_place) { return '<span class="at-loc-status-ok">✅ Exact place saved</span>'; }
        if (d.checked)   { return '<span class="at-loc-status-ok">✅ Checked</span>'; }
        return '<span class="at-loc-status-todo">⚠️ Not checked</span>';
    }

    // Still to do: anything Google has not given an address for yet (new, unchecked, or checked before addresses were kept)
    function needsCheck(d) { return !d.google; }

    function updateSummary() {
        var todo = rows.filter(needsCheck).length;
        $('#summary').text(rows.length + ' destination' + (rows.length === 1 ? '' : 's') + ', ' +
            (todo === 0 ? 'all have a Google address.' : todo + ' without a Google address yet.'));
        $('#checkAllBtn').prop('disabled', running || todo === 0);
    }

    // One table row, with its search box, Check, Rename and Delete wired up
    function buildRow(d) {
        var $tr = $('<tr>').html(
            '<td data-label="Destination" class="at-loc-name"></td>' +
            '<td data-label="Status" class="at-loc-status"></td>' +
            '<td data-label="Google location">' +
                '<div class="at-loc-google"></div>' +
                '<input type="text" class="at-loc-find" autocomplete="off" placeholder="🔍 Search Google for this place">' +
                '<div class="at-addr-note"></div>' +
            '</td>' +
            '<td data-label="Actions">' +
                '<div class="actions-container">' +
                    '<button type="button" class="action-btn edit-btn at-loc-check">📍 Check</button>' +
                    '<button type="button" class="action-btn edit-btn at-loc-rename">✏️ Rename</button>' +
                    '<button type="button" class="action-btn delete-btn at-loc-delete">🗑 Delete</button>' +
                '</div>' +
            '</td>'
        );
        var $note = $tr.find('.at-addr-note');
        var $find = $tr.find('.at-loc-find');

        function refresh() {
            $tr.find('.at-loc-name').text(d.name);
            $tr.find('.at-loc-status').html(statusHtml(d));
            // The address Google matched this destination to: the thing to compare with the name
            var $g = $tr.find('.at-loc-google');
            if (d.google) {
                $g.attr('class', 'at-loc-google').text('📍 ' + d.google);
            } else {
                $g.attr('class', 'at-loc-google at-loc-google-none')
                  .text(d.checked || d.has_place ? 'Google address not saved yet. Press Check to see it.' : 'Not checked yet.');
            }
            updateSummary();
        }

        AtAddress.attachSearch($find[0], function (p) {
            AtAddress.showNote($note, 'info', 'Saving…');
            post('save_destination_location', { name: d.name, place_id: p.placeId, lat: p.lat, lng: p.lng, google_address: p.address }, function (res) {
                if (res.success) {
                    d.has_place = true; d.checked = true; d.google = p.address;
                    $find.val('');
                    AtAddress.showNote($note, '', '');
                    refresh();
                } else {
                    AtAddress.showNote($note, 'fail', res.message || 'Could not save.');
                }
            });
        });

        // Check asks Google about the name as saved, because that is what distances use; found = saved as checked
        d.check = function (done) {
            var $btn = $tr.find('.at-loc-check').prop('disabled', true).text('Checking…');
            AtAddress.showNote($note, 'info', 'Asking Google…');
            post('check_destination', { name: d.name }, function (res) {
                $btn.prop('disabled', false).text('📍 Check');
                if (res.success && res.level === 'ok') {
                    d.checked = true;
                    if (res.google_address) { d.google = res.google_address; }
                    // The address now shows above the search box, so the note can be cleared
                    AtAddress.showNote($note, '', '');
                    refresh();
                } else {
                    AtAddress.showNote($note, res.level === 'fail' ? 'fail' : 'warn', '⚠️ ' + (res.message || 'The check could not be completed.'));
                }
                if (done) { done(res); }
            });
        };
        $tr.find('.at-loc-check').on('click', function () { d.check(); });

        $tr.find('.at-loc-rename').on('click', function () {
            var $cell = $tr.find('.at-loc-name');
            if ($cell.find('input').length) { return; }
            var $input = $('<input type="text" maxlength="255" class="at-loc-rename-input">').val(d.name);
            var $save = $('<button type="button" class="action-btn edit-btn">💾 Save</button>');
            var $cancel = $('<button type="button" class="action-btn at-loc-cancel-btn">Cancel</button>');
            $cell.empty().append($input, ' ', $save, ' ', $cancel);
            $input.trigger('focus');

            $cancel.on('click', refresh);
            $input.on('keydown', function (ev) {
                if (ev.key === 'Enter') { ev.preventDefault(); $save.trigger('click'); }
                if (ev.key === 'Escape') { refresh(); }
            });
            $save.on('click', function () {
                var newName = $.trim($input.val());
                if (newName === '' || newName === d.name) { refresh(); return; }
                $save.prop('disabled', true).text('Saving…');
                post('rename_destination', { old_name: d.name, new_name: newName }, function (res) {
                    if (res.success) {
                        d.name = newName;
                        refresh();
                        AtAddress.showNote($note, 'ok', res.message);
                    } else {
                        $save.prop('disabled', false).text('💾 Save');
                        AtAddress.showNote($note, 'fail', res.message || 'Could not rename.');
                    }
                });
            });
        });

        $tr.find('.at-loc-delete').on('click', function () {
            if (!confirm('Delete "' + d.name + '" from the destinations list?\n\nBookings from past days keep the name they were made with.')) { return; }
            var $btn = $(this).prop('disabled', true);
            post('delete_destination', { name: d.name }, function (res) {
                if (res.success) {
                    rows.splice(rows.indexOf(d), 1);
                    $tr.fadeOut(200, function () { $tr.remove(); });
                    updateSummary();
                } else {
                    $btn.prop('disabled', false);
                    AtAddress.showNote($note, 'fail', res.message || 'Could not delete.');
                }
            });
        });

        d.$tr = $tr;
        refresh();
        return $tr;
    }

    // ---- Add ----
    var picked = null;   // the Google place picked for the new destination, if any
    AtAddress.attachSearch(document.getElementById('newDestFind'), function (p) {
        picked = p;
        $('#newDestFind').val(p.address);
        if ($.trim($('#newDestName').val()) === '') { $('#newDestName').val(p.name || p.address); }
    });
    $('#newDestFind').on('input', function () { picked = null; });

    function addDestination() {
        var name = $.trim($('#newDestName').val());
        if (name === '') { $('#addResult').html('<div class="error-message">Enter the destination name.</div>'); return; }
        var data = { name: name };
        if (picked) { data.place_id = picked.placeId; data.lat = picked.lat; data.lng = picked.lng; data.google_address = picked.address; }
        var $btn = $('#addDestBtn').prop('disabled', true);
        post('add_destination', data, function (res) {
            $btn.prop('disabled', false);
            if (!res.success) {
                $('#addResult').html('<div class="error-message">' + esc(res.message) + '</div>');
                return;
            }
            var d = {
                name: res.destination.name,
                has_place: !!res.destination.place_id,
                checked: !!res.destination.verified_at,
                google: res.destination.google_address || ''
            };
            rows.push(d);
            rows.sort(function (a, b) { return a.name.localeCompare(b.name); });
            var $tr = buildRow(d);
            var next = rows[rows.indexOf(d) + 1];
            if (next) { $tr.insertBefore(next.$tr); } else { $tbody.append($tr); }
            $('#newDestName, #newDestFind').val('');
            picked = null;
            $('#addResult').html('<div class="success-message">' + esc(res.message) + (d.checked ? '' : ' Pick its place from Google or press Check in its row.') + '</div>');
        });
    }
    $('#addDestBtn').on('click', addDestination);
    $('#newDestName').on('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); addDestination(); } });

    // ---- Check all unchecked, one row at a time so a long list never hits the host's time limit ----
    var running = false;
    function checkNext() {
        if (!running) { return; }
        var next = rows.filter(function (d) { return needsCheck(d) && !d.tried; })[0];
        if (!next) { stopRun(); return; }
        next.tried = true;
        next.check(function () { setTimeout(checkNext, 150); });
    }
    function stopRun() {
        running = false;
        rows.forEach(function (d) { d.tried = false; });
        $('#checkAllBtn').text('▶ Check all without a Google address');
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

    // ---- Merge duplicates (the page reloads after a merge, because names change) ----
    $('.at-loc-merge-btn').on('click', function () {
        var $g = $(this).closest('.at-loc-dup-group');
        var keep = $g.find('input[type=radio]:checked').val();
        var remove = [];
        $g.find('input[type=radio]').each(function () { if (this.value !== keep) { remove.push(this.value); } });
        if (!confirm('Keep "' + keep + '" and remove ' + remove.length + ' duplicate(s)?\n\nBookings still to come and prebookings that use a removed name change to the kept one.')) { return; }
        var $btn = $(this).prop('disabled', true).text('Merging…');
        post('merge_destinations', { keep: keep, remove: remove }, function (res) {
            if (res.success) {
                $('#mergeResult').html('<div class="success-message">' + esc(res.message) + ' Reloading…</div>');
                setTimeout(function () { window.location.reload(); }, 1200);
            } else {
                $btn.prop('disabled', false).text('🔀 Merge into the selected one');
                $('#mergeResult').html('<div class="error-message">' + esc(res.message) + '</div>');
            }
        });
    });

    rows.forEach(function (d) { $tbody.append(buildRow(d)); });
    updateSummary();
});

// The browser's Back button can show this page from its cache: reload it so the list is never out of date
window.addEventListener('pageshow', function (ev) { if (ev.persisted) { window.location.reload(); } });
</script>

<?php endif; ?>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
