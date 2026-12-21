<?php
// modules/Clients/bookings.php
$page_title = 'Client Bookings';
$page_subtitle = 'View Client Bookings';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/modules/WhatsApp/helpers.php';
require_once ROOT_DIR . '/modules/Bookings/helpers.php'; // booking fee options for Assign driver
$breadcrumb = buildBreadcrumb([
    ['label' => 'Clients', 'url' => BASE_URL . '/modules/Clients/'],
    ['label' => 'Bookings'],
]);
include ROOT_DIR . '/includes/header.php';

$client_id = intval($_GET['id'] ?? 0);

if ($client_id <= 0) {
    echo '<div class="error-message">Invalid client ID</div>';
    include ROOT_DIR . '/includes/footer.php';
    exit;
}

// Get client info
try {
    $stmt = $pdo->prepare("SELECT * FROM contacts WHERE id = ?");
    $stmt->execute([$client_id]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$client) {
        echo '<div class="error-message">Client not found</div>';
        include ROOT_DIR . '/includes/footer.php';
        exit;
    }
    
    // Get client's bookings
    $stmt = $pdo->prepare("
        SELECT 
            b.*,
            d.name AS driver_name,
            d.phone AS driver_phone,
            CASE 
                WHEN b.status = 'completed' THEN '✓ Completed'
                WHEN b.trip_date < CURDATE() THEN '⚠ Overdue'
                WHEN b.trip_date = CURDATE() THEN '📍 Today'
                ELSE '📅 Upcoming'
            END as status_display
        FROM bookings b
        LEFT JOIN drivers d ON b.driver_id = d.id
        WHERE b.contact_id = ?
        ORDER BY b.trip_date DESC, b.start_time DESC
    ");
    $stmt->execute([$client_id]);
    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Tentative bookings (prebookings) not yet converted to a booking, newest first like the bookings
    $preStmt = $pdo->prepare("
        SELECT p.*, d.name AS driver_name
        FROM prebookings p
        LEFT JOIN drivers d ON p.driver_id = d.id
        WHERE p.contact_id = ? AND p.converted_booking_id IS NULL
        ORDER BY p.trip_date DESC, p.start_time DESC
    ");
    $preStmt->execute([$client_id]);
    $prebookings = $preStmt->fetchAll(PDO::FETCH_ASSOC);

    // Get linked contacts (friends, family, household). Once the links migration has run each link also
    // carries the client it was made from, so a relationship can be read the right way round.
    $linksReady = contactLinksReady($pdo);
    $linkedStmt = $pdo->prepare("
        SELECT c.id, c.name, c.phone, cl.link_type" . ($linksReady ? ", cl.linked_from_id" : ", NULL AS linked_from_id") . ",
               (SELECT COUNT(*) FROM bookings b WHERE b.contact_id = c.id) AS booking_count
        FROM contact_links cl
        JOIN contacts c ON c.id = CASE
            WHEN cl.contact_id_a = ? THEN cl.contact_id_b
            ELSE cl.contact_id_a
        END
        WHERE cl.contact_id_a = ? OR cl.contact_id_b = ?
        ORDER BY c.name ASC
    ");
    $linkedStmt->execute([$client_id, $client_id, $client_id]);
    $linkedContacts = $linkedStmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    logError('CLIENT', 'Failed to fetch client bookings', [
        'error' => $e->getMessage(),
        'client_id' => $client_id
    ]);
    echo '<div class="error-message">Database error occurred</div>';
    include ROOT_DIR . '/includes/footer.php';
    exit;
}
?>

<div class="client-info-card">
    <h3>👤 <?= htmlspecialchars($client['name']) ?></h3>
    
    <?php if ($client['phone']): ?>
        <div class="client-detail">
            <strong>📱 Phone:</strong>
            <span><?= htmlspecialchars($client['phone']) ?></span>
        </div>
    <?php endif; ?>
    
    <?php if ($client['email']): ?>
        <div class="client-detail">
            <strong>✉️ Email:</strong>
            <span><?= htmlspecialchars($client['email']) ?></span>
        </div>
    <?php endif; ?>
    
    <?php if ($client['address']): ?>
        <div class="client-detail">
            <strong>📍 Address:</strong>
            <span><?= htmlspecialchars($client['address']) ?></span>
        </div>
    <?php endif; ?>
    
    <?php if ($client['additional_info']): ?>
        <div class="client-detail">
            <strong>📝 Notes:</strong>
            <span><?= htmlspecialchars($client['additional_info']) ?></span>
        </div>
    <?php endif; ?>
    
    <div class="action-buttons">
        <a href="<?= BASE_URL ?>/modules/Clients/" class="page-action-btn back">
            ← Back to Clients
        </a>
        <a href="<?= BASE_URL ?>/modules/Clients/edit.php?id=<?= $client_id ?>" class="page-action-btn save">
            ✏️ Edit Client
        </a>
        <a href="<?= BASE_URL ?>/modules/Bookings/add.php?contact_id=<?= $client_id ?>&contact_name=<?= urlencode($client['name']) ?>" class="page-action-btn primary">
            + New Booking
        </a>
    </div>
</div>

<?php
$clientFirstName = strtok(trim($client['name']), ' ') ?: $client['name'];
// What the linked person is to this client. A link made from the other client's page reads the other way round.
$linkLabel = function (array $lc) use ($client_id, $clientFirstName): string {
    $type = trim((string) ($lc['link_type'] ?? ''));
    $type = ($type === '' || strtolower($type) === 'household') ? 'Household' : $type;
    if ($lc['linked_from_id'] !== null && (int) $lc['linked_from_id'] === (int) $lc['id'] && $type !== 'Household') {
        return $clientFirstName . ' is their ' . mb_strtolower($type);
    }
    return $type;
};
?>
<div class="menu-section at-links-section">
    <h3>🔗 Linked Contacts</h3>
    <?php if (!empty($linkedContacts)): ?>
    <table class="bookings-table">
        <thead>
            <tr>
                <th>Name</th>
                <th>Link</th>
                <th>Phone</th>
                <th>Bookings</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($linkedContacts as $lc): ?>
            <tr>
                <td data-label="Name"><?= htmlspecialchars($lc['name']) ?></td>
                <td data-label="Link"><span class="at-link-tag"><?= htmlspecialchars($linkLabel($lc)) ?></span></td>
                <td data-label="Phone"><?= htmlspecialchars($lc['phone'] ?? '—') ?></td>
                <td data-label="Bookings"><?= (int)$lc['booking_count'] ?></td>
                <td data-label="Actions">
                    <a href="<?= BASE_URL ?>/modules/Clients/bookings.php?id=<?= (int)$lc['id'] ?>" class="action-btn view-details-btn">View Client</a>
                    <button type="button" class="action-btn at-unlink-btn" data-id="<?= (int)$lc['id'] ?>" data-name="<?= htmlspecialchars($lc['name']) ?>" title="Unlink">✖</button>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?>
    <p class="client-subline">No friends or family linked yet.</p>
    <?php endif; ?>

    <?php if ($linksReady): ?>
    <div class="at-link-actions">
        <a href="<?= BASE_URL ?>/modules/Clients/add.php?link_to=<?= $client_id ?>" class="page-action-btn primary">+ Add friend / family</a>
        <button type="button" id="linkExistingBtn" class="page-action-btn back">🔗 Link existing client</button>
    </div>
    <div id="linkExistingPanel" class="at-link-panel" style="display:none;">
        <label for="linkSearch">Find a client (name or phone)</label>
        <input type="text" id="linkSearch" autocomplete="off" placeholder="Start typing…">
        <div id="linkResults" class="at-link-results"></div>
        <div id="linkPicked" style="display:none;">
            <p>Link <strong id="linkPickedName"></strong> to <?= htmlspecialchars($client['name']) ?></p>
            <label for="linkRelationship">Who are they to <?= htmlspecialchars($client['name']) ?>?</label>
            <select id="linkRelationship">
                <?php foreach (getClientRelationships($pdo) as $rel): ?>
                    <option value="<?= htmlspecialchars($rel) ?>"><?= htmlspecialchars($rel) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="button" id="linkSaveBtn" class="page-action-btn save">🔗 Link</button>
        </div>
        <div id="linkNotice"></div>
    </div>
    <?php else: ?>
    <p class="client-subline">To add friends and family, run Services → Database Updates first.</p>
    <?php endif; ?>
</div>

<?php if (!empty($prebookings)): ?>
<h2>📋 Tentative / Prebookings (<?= count($prebookings) ?>)</h2>
<div id="prebookingNotice"></div>
<table class="bookings-table">
    <thead>
        <tr>
            <th>Date</th>
            <th>Time</th>
            <th>Pickup</th>
            <th>Destination</th>
            <th>Cost</th>
            <th>Notes</th>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($prebookings as $pre): ?>
            <?php
            $prePickup = !empty($pre['was_swapped']) ? ($pre['original_destination'] ?? '') : ($pre['original_pickup'] ?? '');
            $preDest   = !empty($pre['was_swapped']) ? ($pre['original_pickup'] ?? '') : ($pre['original_destination'] ?? '');
            $preFlight = trim((string) ($pre['flight_number'] ?? ''));
            if (strcasecmp($preFlight, 'TBC') === 0) {
                $preFlight = '';
            }
            ?>
            <tr id="pre-row-<?= (int) $pre['id'] ?>" class="prebooking-row-info">
                <td data-label="Date"><?= date('d/m/Y', strtotime($pre['trip_date'])) ?></td>
                <td data-label="Time"><?= $pre['start_time'] ? e(substr($pre['start_time'], 0, 5)) : '<em>TBC</em>' ?></td>
                <td data-label="Pickup">
                    <?= $prePickup !== '' ? e($prePickup) : '<em>TBC</em>' ?>
                    <?php if ($preFlight !== ''): ?>
                        <div class="at-flight-line">✈️ <?= e($preFlight) ?> <a href="<?= e(buildFlightradarUrl($preFlight)) ?>" target="_blank" rel="noopener" class="map-link">Track Flight</a></div>
                    <?php endif; ?>
                </td>
                <td data-label="Destination"><?= $preDest !== '' ? e($preDest) : '<em>TBC</em>' ?></td>
                <td data-label="Cost"><?= $pre['cost'] ? 'R' . number_format((float) $pre['cost'], 2) : '<em>TBC</em>' ?></td>
                <td data-label="Notes">
                    <span class="prebooking-label">Tentative</span>
                    <?php if (!empty($pre['description'])): ?>
                        <div class="prebooking-description"><?= e($pre['description']) ?></div>
                    <?php endif; ?>
                </td>
                <td data-label="Actions">
                    <div class="actions-container">
                        <a href="<?= BASE_URL ?>/modules/Prebookings/edit.php?id=<?= (int) $pre['id'] ?>" class="action-btn edit-btn">✏️ Edit</a>
                        <button type="button" class="action-btn convert-btn at-convert-prebooking" data-id="<?= (int) $pre['id'] ?>">🚗 Convert</button>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<h2>📅 Bookings (<?= count($bookings) ?>)</h2>

<?php if (empty($bookings)): ?>
    <div class="no-bookings">
        <h3>📋 No bookings found</h3>
        <p>This client doesn't have any bookings yet.</p>
        <a href="<?= BASE_URL ?>/modules/Bookings/add.php?contact_id=<?= $client_id ?>&contact_name=<?= urlencode($client['name']) ?>" class="page-action-btn primary">
            + Create First Booking
        </a>
    </div>
<?php else: ?>
    <?php
    $clientWhatsAppPhone = formatPhoneNumberForWhatsApp($client['phone'] ?? '');
    // The combined message only needs a phone number on file, not a number that passes the formatter
    $clientHasPhone = trim((string) ($client['phone'] ?? '')) !== '';

    // Assign driver: one driver for every ticked booking, then the combined message to that driver
    $groupDrivers = $pdo->query("SELECT id, name, phone FROM drivers WHERE active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $groupFeePctOptions = getBookingFeePctOptions();
    $groupDefaultFeePct = getDefaultBookingFeePct($pdo);
    ?>
    <div class="at-group-wa-bar">
        <button type="button" id="groupWaBtn" class="page-action-btn whatsapp" disabled
            <?= !$clientHasPhone ? 'title="No phone number on file"' : '' ?>>
            💬 Send combined message (<span id="groupWaCount">0</span>)
        </button>
        <button type="button" id="driverGroupBtn" class="page-action-btn primary" disabled>
            🚗 Assign driver (<span id="driverGroupCount">0</span>)
        </button>
        <label class="at-wa-preview-first"><input type="checkbox" id="waPreviewFirst"> Preview first</label>
        <span class="client-subline">Tick two or more bookings to send them as one WhatsApp message, or tick bookings to give them one driver and send that driver one message.</span>
    </div>
    <div id="groupWaNotice"></div>
    <table class="bookings-table">
        <thead>
            <tr>
                <th><input type="checkbox" id="groupWaAll" class="at-group-wa-check" aria-label="Tick all bookings"></th>
                <th>Date</th>
                <th>Time</th>
                <th>Pickup</th>
                <th>Destination</th>
                <th>Cost</th>
                <th>Payment</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php $waPassengerTemplates = getWhatsAppPassengerTemplates($pdo); // loaded once for every row ?>
            <?php foreach ($bookings as $booking): ?>
                <?php
                $pickup = $booking['was_swapped'] ? $booking['original_destination'] : $booking['original_pickup'];
                $destination = $booking['was_swapped'] ? $booking['original_pickup'] : $booking['original_destination'];

                // Same WhatsApp menu as the booking page: confirmation, bank details, pickup message, ...,
                // the "To passenger" messages and, for a trip tomorrow, the tomorrow reminders
                $waBooking = $booking + [
                    'client_name'     => $client['name'] ?? '',
                    'client_phone'    => $client['phone'] ?? '',
                    'client_pickup_lat' => $client['pickup_lat'] ?? null,
                    'client_pickup_lng' => $client['pickup_lng'] ?? null,
                    'pickup_location' => $pickup,
                    'destination'     => $destination,
                ];
                ?>
                <tr>
                    <td data-label="Select"><input type="checkbox" class="at-group-wa-check at-group-wa-row" value="<?= (int) $booking['id'] ?>" aria-label="Tick booking of <?= e(date('d/m/Y', strtotime($booking['trip_date']))) ?>"
                        data-trip="<?= e(date('d/m/y', strtotime($booking['trip_date'])) . ' ' . date('H:i', strtotime($booking['start_time'])) . ' – ' . $pickup . ' → ' . $destination) ?>"
                        data-driver="<?= e($booking['driver_name'] ?? '') ?>"
                        data-payment="<?= e(normalizePaymentMethod($booking['payment_method'] ?? '')) ?>"></td>
                    <td data-label="Date"><?= date('d/m/Y', strtotime($booking['trip_date'])) ?></td>
                    <td data-label="Time"><?= date('H:i', strtotime($booking['start_time'])) ?></td>
                    <td data-label="Pickup"><?= htmlspecialchars($pickup) ?></td>
                    <td data-label="Destination"><?= htmlspecialchars($destination) ?></td>
                    <td data-label="Cost">R<?= number_format($booking['cost'], 2) ?></td>
                    <td data-label="Payment"><?= e(paymentMethodBadge($booking['payment_method'] ?? '')) ?> <?= !empty($booking['payment_received']) ? '<span title="Prepaid / paid">✅</span>' : '<span title="Not paid yet">❌</span>' ?></td>
                    <td data-label="Status"><?= $booking['status_display'] ?></td>
                    <td data-label="Actions">
                        <div class="actions-container">
                            <a href="<?= BASE_URL ?>/modules/Bookings/view.php?id=<?= $booking['id'] ?>" class="action-btn view-details-btn">View</a>
                            <a href="<?= BASE_URL ?>/modules/Bookings/edit.php?id=<?= $booking['id'] ?>" class="action-btn edit-btn">Edit</a>
                            <?php if ($clientWhatsAppPhone): ?>
                            <?= renderWhatsAppMenu($clientWhatsAppPhone, addWhatsAppTomorrowReminders($pdo, $waBooking, array_merge(getWhatsAppBookingMessages($pdo, $waBooking), getWhatsAppPassengerMessages($pdo, $waBooking, $waPassengerTemplates))), (int) $booking['id'], (int) $client_id, 'action-btn whatsapp-btn', 'WhatsApp ▾') ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <!-- Assign driver modal: one driver for every ticked booking, then the combined message to that driver -->
    <div id="driverGroupModal" class="modal-overlay">
        <div class="modal-content">
            <h3>🚗 Assign driver</h3>
            <p>The driver you pick replaces any driver on these bookings, then WhatsApp opens with one message to them.</p>
            <div class="at-driver-group-fields">
                <label for="driverGroupSelect">Driver</label>
                <select id="driverGroupSelect">
                    <option value="">— Choose a driver —</option>
                    <?php foreach ($groupDrivers as $driver): ?>
                        <option value="<?= (int) $driver['id'] ?>" data-name="<?= e($driver['name']) ?>"><?= e($driver['name']) ?><?= $driver['phone'] ? ' (' . e($driver['phone']) . ')' : '' ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="driverGroupFeeSelect">Booking Fee</label>
                <select id="driverGroupFeeSelect">
                    <?php foreach ($groupFeePctOptions as $opt): ?>
                        <option value="<?= $opt ?>"<?= $opt === $groupDefaultFeePct ? ' selected' : '' ?>><?= $opt === 0 ? '0% — No booking fee' : $opt . '%' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div id="driverGroupList" class="at-group-wa-list"></div>
            <div id="driverGroupNotice"></div>
            <div class="modal-buttons">
                <button type="button" id="driverGroupSendBtn" class="modal-btn confirm-btn">Assign and send WhatsApp</button>
                <button type="button" id="driverGroupCancelBtn" class="modal-btn cancel-btn">Cancel</button>
            </div>
        </div>
    </div>

    <!-- WhatsApp preview ("Preview first" ticked): the message as it will be sent, before WhatsApp opens -->
    <div id="waPreviewModal" class="modal-overlay">
        <div class="modal-content at-wa-preview-content">
            <h3 id="waPreviewTitle">WhatsApp preview</h3>
            <div id="waPreviewText" class="at-wa-preview-text"></div>
            <div id="waPreviewNotice"></div>
            <div class="modal-buttons">
                <button type="button" id="waPreviewSendBtn" class="modal-btn confirm-btn">💬 Send to WhatsApp</button>
                <button type="button" id="waPreviewBackBtn" class="modal-btn cancel-btn">Back</button>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Message History -->
<div class="menu-section" style="margin-top:20px;">
    <h3 class="menu-toggle" data-target="client-msg-history-section" style="cursor:pointer;">📨 Message History</h3>
    <div id="client-msg-history-section" style="display:none; padding:10px 0;">
        <div id="client-msg-history-loading" style="color:#666;">Loading...</div>
        <div id="client-msg-history-list"></div>
    </div>
</div>

<script>
    $(document).ready(function () {
        // Friend / family links: link an existing client, or unlink one
        var linksApi = '<?= BASE_URL ?>/modules/Clients/api/index.php';
        var linkClientId = <?= (int) $client_id ?>;
        var linkPickedId = 0;
        var linkTimer = null;
        function linkEsc(str) {
            var d = document.createElement('div');
            d.textContent = String(str || '');
            return d.innerHTML;
        }
        $('#linkExistingBtn').on('click', function () {
            $('#linkExistingPanel').toggle();
            $('#linkSearch').trigger('focus');
        });
        $('#linkSearch').on('input', function () {
            var q = $.trim(this.value);
            linkPickedId = 0;
            $('#linkPicked').hide();
            clearTimeout(linkTimer);
            if (q.length < 2) {
                $('#linkResults').empty();
                return;
            }
            linkTimer = setTimeout(function () {
                $.getJSON(linksApi, { action: 'link_search', client_id: linkClientId, q: q }, function (res) {
                    var html = '';
                    $.each(res.clients || [], function (i, c) {
                        html += '<button type="button" class="at-link-result" data-id="' + parseInt(c.id) + '" data-name="' + linkEsc(c.name) + '">' +
                            '<strong>' + linkEsc(c.name) + '</strong> <small>' + linkEsc(c.phone || '') + (c.address ? ' · ' + linkEsc(c.address) : '') + '</small></button>';
                    });
                    $('#linkResults').html(html || '<p class="client-subline">No match (or already linked).</p>');
                });
            }, 250);
        });
        $(document).on('click', '.at-link-result', function () {
            linkPickedId = parseInt($(this).data('id'));
            $('#linkPickedName').text($(this).data('name'));
            $('#linkResults').empty();
            $('#linkPicked').show();
        });
        $('#linkSaveBtn').on('click', function () {
            if (!linkPickedId) {
                return;
            }
            var btn = $(this).prop('disabled', true);
            $.post(linksApi + '?action=link', { client_id: linkClientId, other_id: linkPickedId, relationship: $('#linkRelationship').val() }, function (res) {
                if (res.success) {
                    location.reload();
                } else {
                    btn.prop('disabled', false);
                    $('#linkNotice').html('<div class="error-message">' + linkEsc(res.message) + '</div>');
                }
            }, 'json').fail(function () {
                btn.prop('disabled', false);
                $('#linkNotice').html('<div class="error-message">Could not link. Please try again.</div>');
            });
        });
        $('.at-unlink-btn').on('click', function () {
            var btn = $(this);
            if (!confirm('Unlink ' + btn.data('name') + '? Both clients stay; only the link is removed.')) {
                return;
            }
            $.post(linksApi + '?action=unlink', { client_id: linkClientId, other_id: btn.data('id') }, function (res) {
                if (res.success) {
                    btn.closest('tr').remove();
                }
            }, 'json');
        });

        var clientId = <?= (int) $client_id ?>;

        // Convert a tentative booking: same as on the Bookings index (opens the booking form prefilled)
        $('.at-convert-prebooking').on('click', function () {
            if (!confirm('Convert this tentative booking? The calendar event will be removed and the booking form will open prefilled.')) {
                return;
            }
            var btn = $(this).prop('disabled', true).text('Converting…');
            $.post('<?= BASE_URL ?>/modules/Prebookings/api/index.php?action=convert', { id: btn.data('id') }, function (res) {
                if (res.success && res.redirect_url) {
                    window.location.href = res.redirect_url;
                } else {
                    btn.prop('disabled', false).text('🚗 Convert');
                    $('#prebookingNotice').html($('<div>').addClass('error-message').text(res.message || 'Could not convert the prebooking.'));
                }
            }, 'json').fail(function () {
                btn.prop('disabled', false).text('🚗 Convert');
                $('#prebookingNotice').html($('<div>').addClass('error-message').text('Request failed. Please try again.'));
            });
        });

        // Combined WhatsApp message: tick two or more bookings, then send them as one message
        var groupBtn = $('#groupWaBtn');
        var groupRows = $('.at-group-wa-row');

        var clientHasPhone = <?= !empty($clientHasPhone) ? 'true' : 'false' ?>;

        function updateGroupButton() {
            var ticked = groupRows.filter(':checked').length;
            $('#groupWaCount').text(ticked);
            groupBtn.prop('disabled', ticked < 2 || !clientHasPhone);
            $('#driverGroupCount').text(ticked);
            $('#driverGroupBtn').prop('disabled', ticked < 1);
            $('#groupWaAll').prop('checked', ticked > 0 && ticked === groupRows.length);
        }

        $('#groupWaAll').on('change', function () {
            groupRows.prop('checked', this.checked);
            updateGroupButton();
        });
        groupRows.on('change', updateGroupButton);

        // Sending a combined message (to the client or the driver). With "Preview first" ticked, the
        // message is built without saving anything and shown in a popup; nothing is assigned or logged
        // until Send to WhatsApp is pressed there.
        var previewModal = $('#waPreviewModal');
        var previewSendBtn = $('#waPreviewSendBtn');
        var previewPending = null;

        try {
            $('#waPreviewFirst').prop('checked', localStorage.getItem('apexWaPreviewFirst') === '1');
        } catch (e) { /* storage unavailable: start unticked */ }
        $('#waPreviewFirst').on('change', function () {
            try { localStorage.setItem('apexWaPreviewFirst', this.checked ? '1' : '0'); } catch (e) { /* ignore */ }
        });

        function showWaError(notice, xhr, res, fallback) {
            var msg = (res && res.message) || (xhr && xhr.responseJSON && xhr.responseJSON.message) || fallback;
            notice.html($('<div>').addClass('error-message').text(msg));
        }

        // Builds, saves and logs the message for real, then points WhatsApp at it
        function sendWaNow(opts) {
            // Open the tab straight from the click so the browser does not block it; it is pointed at WhatsApp once the message is ready.
            var waTab = window.open('', '_blank');
            opts.btn.prop('disabled', true);
            opts.notice.empty();
            $.ajax({
                type: 'POST',
                url: '<?= BASE_URL ?>/modules/Clients/api/index.php',
                data: opts.data,
                dataType: 'json',
                success: function (res) {
                    if (res.success && res.url) {
                        if (waTab) {
                            waTab.location.href = res.url;
                            if (opts.onSent) { opts.onSent(); }
                        } else {
                            window.location.href = res.url;
                        }
                    } else {
                        if (waTab) { waTab.close(); }
                        showWaError(opts.notice, null, res, opts.errorText);
                    }
                },
                error: function (xhr) {
                    if (waTab) { waTab.close(); }
                    showWaError(opts.notice, xhr, null, opts.errorText + ' Please try again.');
                },
                complete: function () { opts.btn.prop('disabled', false); if (opts.after) { opts.after(); } }
            });
        }

        function sendWa(opts) {
            if (!$('#waPreviewFirst').is(':checked')) {
                sendWaNow(opts);
                return;
            }
            opts.btn.prop('disabled', true);
            opts.notice.empty();
            $.ajax({
                type: 'POST',
                url: '<?= BASE_URL ?>/modules/Clients/api/index.php',
                data: $.extend({}, opts.data, { preview: 1 }),
                dataType: 'json',
                success: function (res) {
                    if (res.success) {
                        previewPending = $.extend({}, opts, { notice: $('#waPreviewNotice'), btn: previewSendBtn });
                        $('#waPreviewTitle').text(opts.title);
                        $('#waPreviewText').text(res.text);
                        $('#waPreviewNotice').empty();
                        if (opts.hideWhilePreviewing) { opts.hideWhilePreviewing.hide(); }
                        previewModal.css('display', 'flex');
                    } else {
                        showWaError(opts.notice, null, res, opts.errorText);
                    }
                },
                error: function (xhr) {
                    showWaError(opts.notice, xhr, null, opts.errorText + ' Please try again.');
                },
                complete: function () { opts.btn.prop('disabled', false); if (opts.after) { opts.after(); } }
            });
        }

        function closePreview(goBack) {
            previewModal.hide();
            if (goBack && previewPending && previewPending.hideWhilePreviewing) {
                previewPending.hideWhilePreviewing.css('display', 'flex');
            }
            previewPending = null;
        }

        previewSendBtn.on('click', function () {
            if (previewPending) {
                var pending = previewPending;
                var onSent = pending.onSent;
                sendWaNow($.extend({}, pending, { onSent: function () { closePreview(false); if (onSent) { onSent(); } } }));
            }
        });
        $('#waPreviewBackBtn').on('click', function () { closePreview(true); });
        previewModal.on('click', function (e) {
            if (e.target === this) {
                closePreview(true);
            }
        });
        $(document).on('keydown', function (e) {
            if (e.key === 'Escape' && previewModal.is(':visible')) {
                closePreview(true);
            }
        });

        groupBtn.on('click', function () {
            var ids = groupRows.filter(':checked').map(function () { return this.value; }).get();
            if (ids.length < 2) {
                return;
            }
            sendWa({
                title: '💬 Message to ' + <?= json_encode((string) ($client['name'] ?? 'client'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                data: { action: 'group_message', contact_id: clientId, booking_ids: ids },
                btn: groupBtn,
                notice: $('#groupWaNotice'),
                errorText: 'Could not build the message.',
                after: updateGroupButton
            });
        });

        // Assign driver: the ticked bookings get one driver, then WhatsApp opens with one message to them
        var driverModal = $('#driverGroupModal');
        var driverSendBtn = $('#driverGroupSendBtn');

        function tickedDriverRows() {
            return groupRows.filter(':checked');
        }

        // The distinct values of a data attribute over the ticked rows
        function tickedValues(name) {
            var seen = [];
            tickedDriverRows().each(function () {
                var v = String($(this).data(name) || '');
                if (seen.indexOf(v) === -1) {
                    seen.push(v);
                }
            });
            return seen;
        }

        // Each ticked trip with its current driver, and what changes with the driver picked
        function renderDriverGroupList() {
            var picked = $('#driverGroupSelect option:selected').data('name') || '';
            var list = $('#driverGroupList').empty();
            tickedDriverRows().each(function () {
                var current = $(this).data('driver') || '';
                var item = $('<div>').addClass('at-group-wa-item').append($('<span>').text($(this).data('trip')));
                var who = $('<small>').addClass('at-driver-group-who');
                if (picked && current && current !== picked) {
                    who.addClass('at-driver-group-who--change').text(current + ' → ' + picked);
                } else if (current) {
                    who.text('🚗 ' + current);
                } else {
                    who.text('No driver yet');
                }
                list.append(item.append(who));
            });
            driverSendBtn.prop('disabled', !$('#driverGroupSelect').val() || tickedValues('payment').length > 1);
        }

        function closeDriverModal() {
            driverModal.hide();
        }

        $('#driverGroupBtn').on('click', function () {
            var rows = tickedDriverRows();
            if (!rows.length) {
                return;
            }
            // When every ticked booking already has the same driver, start with that driver
            var names = tickedValues('driver');
            $('#driverGroupSelect').val('');
            if (names.length === 1 && names[0] !== '') {
                $('#driverGroupSelect option').filter(function () { return $(this).data('name') === names[0]; }).prop('selected', true);
            }
            $('#driverGroupNotice').empty();
            if (tickedValues('payment').length > 1) {
                $('#driverGroupNotice').html($('<div>').addClass('error-message').text("The ticked bookings don't all have the same payment method. Fix the odd one before sending."));
            }
            renderDriverGroupList();
            driverModal.css('display', 'flex');
        });
        $('#driverGroupSelect').on('change', renderDriverGroupList);
        $('#driverGroupCancelBtn').on('click', closeDriverModal);
        driverModal.on('click', function (e) {
            if (e.target === this) {
                closeDriverModal();
            }
        });
        $(document).on('keydown', function (e) {
            if (e.key === 'Escape' && driverModal.is(':visible')) {
                closeDriverModal();
            }
        });

        driverSendBtn.on('click', function () {
            var ids = tickedDriverRows().map(function () { return this.value; }).get();
            var driverId = $('#driverGroupSelect').val();
            if (!ids.length || !driverId) {
                return;
            }
            sendWa({
                title: '🚗 Message to ' + ($('#driverGroupSelect option:selected').data('name') || 'driver'),
                data: { action: 'assign_driver_group', contact_id: clientId, booking_ids: ids, driver_id: driverId, booking_fee_pct: $('#driverGroupFeeSelect').val() },
                btn: driverSendBtn,
                notice: $('#driverGroupNotice'),
                errorText: 'Could not assign the driver.',
                hideWhilePreviewing: driverModal,
                // Reload so the bookings show their new driver
                onSent: function () { location.reload(); }
            });
        });

        // Message history section toggle
        $('.menu-toggle[data-target="client-msg-history-section"]').on('click', function () {
            var section = $('#client-msg-history-section');
            if (section.is(':hidden')) {
                section.slideDown(200);
                loadClientMessageHistory();
            } else {
                section.slideUp(200);
            }
        });

        function loadClientMessageHistory() {
            $('#client-msg-history-loading').show().text('Loading...');
            $('#client-msg-history-list').empty();
            $.ajax({
                type: 'GET',
                url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                data: { action: 'get_whatsapp_log', contact_id: clientId },
                dataType: 'json',
                success: function (res) {
                    $('#client-msg-history-loading').hide();
                    if (!res.success || res.logs.length === 0) {
                        $('#client-msg-history-list').html('<p style="color:#999; font-style:italic;">No messages logged yet.</p>');
                        return;
                    }
                    var html = '';
                    $.each(res.logs, function (i, log) {
                        var preview = log.message_content.substring(0, 80) + (log.message_content.length > 80 ? '…' : '');
                        html += '<div style="border-bottom:1px solid #eee; padding:8px 0;">' +
                                '<span style="color:#888; font-size:0.85em;">' + escapeHtml(log.sent_at) + '</span> ' +
                                '<span style="background:#3498db; color:#fff; border-radius:3px; padding:1px 6px; font-size:0.8em;">' + escapeHtml(log.message_type) + '</span>' +
                                (log.booking_id ? ' <span style="font-size:0.8em; color:#666;">Booking #' + parseInt(log.booking_id) + '</span>' : '') +
                                '<div class="msg-preview" style="margin-top:4px; font-size:0.9em;">' + escapeHtml(preview) + '</div>' +
                                (log.message_content.length > 80
                                    ? '<a href="#" class="view-full-msg" style="font-size:0.8em;" data-full="' + escapeHtmlAttr(log.message_content) + '">View Full ▼</a>'
                                    : '') +
                                '</div>';
                    });
                    $('#client-msg-history-list').html(html);
                },
                error: function () {
                    $('#client-msg-history-loading').hide();
                    $('#client-msg-history-list').html('<p style="color:#e74c3c;">Failed to load message history.</p>');
                }
            });
        }

        // View full message toggle
        $('#client-msg-history-list').on('click', '.view-full-msg', function (e) {
            e.preventDefault();
            var fullText = $(this).data('full');
            var previewEl = $(this).prev('.msg-preview');
            if ($(this).text().indexOf('▼') > -1) {
                previewEl.text(fullText);
                $(this).text('Show Less ▲');
            } else {
                var preview = fullText.substring(0, 80) + (fullText.length > 80 ? '…' : '');
                previewEl.text(preview);
                $(this).text('View Full ▼');
            }
        });

        function escapeHtml(text) {
            var div = document.createElement('div');
            div.textContent = text || '';
            return div.innerHTML;
        }

        function escapeHtmlAttr(text) {
            return (text || '').replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
        }
    });
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
