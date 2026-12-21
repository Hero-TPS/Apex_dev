<?php
// modules/Clients/edit.php
$page_title = 'Edit Client';
$page_subtitle = 'Client Management';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Clients', 'url' => BASE_URL . '/modules/Clients/'],
    ['label' => 'Edit'],
]);
include ROOT_DIR . '/includes/header.php';

$client_id = intval($_GET['id'] ?? 0);

// Where Save and Back go: Location Services → Client Addresses when opened from there, else the page the
// Edit link was on (?return=, see returnUrl()), else the Clients list with this client highlighted.
if (($_GET['return'] ?? '') === 'client_addresses') {
    $backUrl = BASE_URL . '/services/client_addresses.php?highlight=' . $client_id;
    $backLabel = '← Back to Client Addresses';
} else {
    $listUrl = BASE_URL . '/modules/Clients/?highlight=' . $client_id;
    $backUrl = returnUrl($listUrl);
    $backLabel = $backUrl === $listUrl ? '← Back to Clients' : '← Back';
}

if ($client_id <= 0) {
    echo '<div class="error-message">Invalid client ID</div>';
    include ROOT_DIR . '/includes/footer.php';
    exit;
}
?>

<div id="loading" class="loading" style="display: block;">Loading client data...</div>

<form id="editClientForm" style="display: none;">
    <input type="hidden" id="client_id" name="id" value="<?= $client_id ?>">
    
    <div class="form-group">
        <label for="name">Full Name <span class="required">*</span></label>
        <input type="text" id="name" name="name" required placeholder="Enter full name">
    </div>
    <div class="form-group">
        <label for="phone">Phone Number <span class="required">*</span></label>
        <input type="tel" id="phone" name="phone" required placeholder="e.g., 082 123 4567">
        <div id="duplicate-warning" class="error-message" style="display:none;"></div>
    </div>
    <div class="form-group">
        <label for="email">Email Address</label>
        <input type="email" id="email" name="email" placeholder="email@example.com">
    </div>
    <div class="form-group">
        <label for="address">Address</label>
        <input type="text" id="addressFind" class="at-addr-find" autocomplete="off" placeholder="🔍 Search Google to fill in the address (optional)">
        <textarea id="address" name="address" placeholder="Full address for pickup location"></textarea>
        <input type="hidden" id="address_place_id" name="address_place_id" value="">
        <input type="hidden" id="address_verified" name="address_verified" value="0">
        <div class="at-addr-row">
            <button type="button" class="page-action-btn edit" id="addressCheckBtn">📍 Check address</button>
            <div id="addressStatus" class="at-addr-note"></div>
        </div>
    </div>
    <div class="form-group">
        <label for="additionalInfo">Additional Information</label>
        <textarea id="additionalInfo" name="additionalInfo" placeholder="Any special notes, preferences, or instructions"></textarea>
    </div>
    <div class="form-group">
        <label class="at-wa-check-label">
            <input type="checkbox" id="language" name="language" value="af">
            Afrikaans client (WhatsApp messages are sent in Afrikaans)
        </label>
    </div>

    <div class="form-group">
        <label>Pickup GPS</label>
        <div id="gps-status"></div>
        <div class="at-pin-delete-confirm" id="deleteGpsConfirm" hidden>
            Delete this client's GPS pin? Waze and distances will use the address as typed again.
            <div class="at-pin-delete-actions">
                <button type="button" class="page-action-btn delete" id="deleteGpsYes">Yes, delete</button>
                <button type="button" class="page-action-btn back" id="deleteGpsNo">Cancel</button>
            </div>
        </div>
        <div id="gps-result"></div>
    </div>
    
    <div class="action-buttons">
        <button type="submit" class="btn" id="submitBtn">
            💾 Update Client
        </button>
        <button type="button" class="page-action-btn toggle" id="archiveBtn" style="display:none;">
        </button>
        <a href="<?= e($backUrl) ?>" class="page-action-btn back">
            <?= e($backLabel) ?>
        </a>
        <a href="<?= BASE_URL ?>/modules/Clients/bookings.php?id=<?= $client_id ?>" class="page-action-btn edit">
            📅 View Bookings
        </a>
    </div>
</form>

<div id="result"></div>

<script src=\"<?= assetUrl('/assets/js/address-check.js') ?>\"></script>
<script>
$(document).ready(function() {
    var clientId = <?= $client_id ?>;

    // Pickup GPS status, with a Delete pin button when a pin exists (asks on the page first)
    function renderGpsStatus(hasPin) {
        if (hasPin) {
            $('#gps-status').html('<span class="at-pin-status"><span class="success-message">✅ GPS Marked</span>'
                + '<button type="button" id="deleteGpsBtn" class="page-action-btn delete">🗑️ Delete pin</button></span>');
        } else {
            $('#gps-status').html('<span style="color:#888;">— Not set</span>');
        }
        $('#deleteGpsConfirm').prop('hidden', true);
    }
    $(document).on('click', '#deleteGpsBtn', function () {
        $('#deleteGpsConfirm').prop('hidden', false);
    });
    $('#deleteGpsNo').on('click', function () {
        $('#deleteGpsConfirm').prop('hidden', true);
    });
    $('#deleteGpsYes').on('click', function () {
        var btn = $(this);
        btn.prop('disabled', true).text('Deleting…');
        $.ajax({
            url: '<?= BASE_URL ?>/modules/Clients/api/index.php',
            type: 'POST',
            data: { action: 'clear_pickup_gps', id: clientId },
            dataType: 'json',
            success: function (res) {
                if (res.success) {
                    renderGpsStatus(false);
                    addressField.setPin(false);
                    $('#gps-result').html('<span class="success-message">✓ Pin deleted</span>');
                } else {
                    $('#gps-result').html('<span class="error-message">✗ ' + $('<div>').text(res.message).html() + '</span>');
                }
            },
            error: function () {
                $('#gps-result').html('<span class="error-message">✗ Failed to delete the pin.</span>');
            },
            complete: function () {
                btn.prop('disabled', false).text('Yes, delete');
            }
        });
    });
    AtAddress.init('<?= e(GOOGLE_MAPS_BROWSER_KEY) ?>');
    var addressField = AtAddress.bindClientAddress({
        address: '#address', find: '#addressFind', placeId: '#address_place_id', verified: '#address_verified',
        status: '#addressStatus', checkBtn: '#addressCheckBtn',
        checkUrl: '<?= BASE_URL ?>/modules/Clients/api/index.php?action=check_address',
        villageMatch: '<?= e(getSystemVariable($pdo, 'village_match_text')) ?>',
        hasPin: false
    });

    var loading = $('#loading');
    var form = $('#editClientForm');
    var result = $('#result');
    var archiveBtn = $('#archiveBtn');
    var isArchived = false;

    function renderArchiveBtn() {
        archiveBtn.text(isArchived ? '♻️ Unarchive Client' : '📦 Archive Client').show();
    }

    // Load client data
    $.ajax({
        url: '<?= BASE_URL ?>/modules/Clients/api/index.php?action=get_single&id=' + clientId,
        method: 'GET',
        dataType: 'json',
        success: function(response) {
            loading.hide();
            if (response.success && response.client) {
                var client = response.client;
                $('#name').val(client.name || '');
                $('#phone').val(client.phone || '');
                $('#email').val(client.email || '');
                $('#address').val(client.address || '');
                $('#address_place_id').val(client.address_place_id || '');
                $('#address_verified').val(client.address_verified_at ? '1' : '0');
                $('#additionalInfo').val(client.additional_info || '');
                $('#language').prop('checked', client.language === 'af');
                addressField.setPin(!!(client.pickup_lat && client.pickup_lng));
                renderGpsStatus(!!(client.pickup_lat && client.pickup_lng));
                isArchived = !!parseInt(client.is_archived || 0);
                renderArchiveBtn();
                form.show();
            } else {
                result.html('<div class="error-message">Client not found</div>');
            }
        },
        error: function() {
            loading.hide();
            result.html('<div class="error-message">Failed to load client data</div>');
        }
    });

    archiveBtn.on('click', function () {
        if (!isArchived) {
            if (!confirm('Archive this client? Any future bookings for them will be deleted (past bookings are kept for records).')) {
                return;
            }
        }
        archiveBtn.prop('disabled', true);
        $.ajax({
            type: 'POST',
            url: '<?= BASE_URL ?>/modules/Clients/api/index.php',
            data: { action: 'toggle_archive', id: clientId },
            dataType: 'json',
            success: function (res) {
                archiveBtn.prop('disabled', false);
                if (res.success) {
                    isArchived = !!res.is_archived;
                    renderArchiveBtn();
                    result.html('<div class="success-message">' + res.message + '</div>');
                } else {
                    result.html('<div class="error-message">' + res.message + '</div>');
                }
            },
            error: function () {
                archiveBtn.prop('disabled', false);
                result.html('<div class="error-message">❌ Failed to update client.</div>');
            }
        });
    });

    // Handle form submission
    form.on('submit', function(e) {
        e.preventDefault();
        var submitBtn = $('#submitBtn');
        submitBtn.prop('disabled', true).text('Updating...');
        result.html('');

        $.ajax({
            type: 'POST',
            url: '<?= BASE_URL ?>/modules/Clients/api/index.php?action=update',
            data: $(this).serialize(),
            dataType: 'json',
            success: function(response) {
                submitBtn.prop('disabled', false).text('💾 Update Client');
                if (response.success) {
                    result.html('<div class="success-message">' + response.message + '. Redirecting...</div>');
                    setTimeout(function() {
                        window.location.href = <?= json_encode($backUrl) ?>;
                    }, 2000);
                } else {
                    result.html('<div class="error-message">' + response.message + '</div>');
                }
            },
            error: function() {
                submitBtn.prop('disabled', false).text('💾 Update Client');
                result.html('<div class="error-message">❌ An unexpected error occurred. Please try again.</div>');
            }
        });
    });

    // Duplicate warning on blur
    function checkDuplicates() {
        var name  = $('#name').val().trim();
        var phone = $('#phone').val().trim();
        if (!name && !phone) {
            $('#duplicate-warning').hide();
            return;
        }
        $.ajax({
            url: '<?= BASE_URL ?>/modules/Clients/duplicates/api/index.php',
            data: { action: 'check_duplicate', name: name, phone: phone, exclude_id: clientId },
            dataType: 'json',
            success: function (res) {
                if (res.success && res.matches && res.matches.length > 0) {
                    var html = '⚠️ Similar client(s) found: ';
                    var parts = [];
                    $.each(res.matches, function (i, m) {
                        parts.push('<strong>' + escHtml(m.name) + '</strong> — ' + escHtml(m.phone || '') + ' — ' + escHtml(m.address || '') +
                            ' <a href="<?= BASE_URL ?>/modules/Clients/bookings.php?id=' + parseInt(m.id) + '" target="_blank">[View]</a>');
                    });
                    html += parts.join(' &nbsp;|&nbsp; ');
                    $('#duplicate-warning').html(html).show();
                } else {
                    $('#duplicate-warning').hide();
                }
            }
        });
    }

    $('#name, #phone').on('blur', checkDuplicates);

    function escHtml(str) {
        var d = document.createElement('div');
        d.textContent = String(str || '');
        return d.innerHTML;
    }
});
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
