<?php
// modules/Clients/add.php
$page_title = 'Add New Client';
$page_subtitle = 'Client Management';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Clients', 'url' => BASE_URL . '/modules/Clients/'],
    ['label' => 'Add'],
]);
include ROOT_DIR . '/includes/header.php';
// Opened from Location Services → Client Addresses: go back there after saving
$returnUrl = (($_GET['return'] ?? '') === 'client_addresses') ? BASE_URL . '/services/client_addresses.php' : null;

// Opened with "+ Add friend / family" on a client's page: the new client is linked to that one
$linkFrom = null;
$linkToId = intval($_GET['link_to'] ?? 0);
if ($linkToId > 0 && contactLinksReady($pdo)) {
    $cols = addressColumnsReady($pdo) ? ', address_place_id, address_verified_at' : '';
    $stmt = $pdo->prepare("SELECT id, name, address{$cols} FROM contacts WHERE id = ?");
    $stmt->execute([$linkToId]);
    $linkFrom = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
if ($linkFrom) {
    $returnUrl = BASE_URL . '/modules/Clients/bookings.php?id=' . (int) $linkFrom['id'];
}
$linkFromAddress = trim((string) ($linkFrom['address'] ?? ''));
$linkFromPlaceId = (string) ($linkFrom['address_place_id'] ?? '');
$linkFromVerified = !empty($linkFrom['address_verified_at']) || $linkFromPlaceId !== '';
?>

<?php if ($linkFrom): ?>
<div class="at-link-banner">
    🔗 Adding a friend or family member of <strong><?= e($linkFrom['name']) ?></strong>. They will be linked on both client pages.
</div>
<?php endif; ?>

<form id="contactForm">
    <?php if ($linkFrom): ?>
    <input type="hidden" name="link_to" value="<?= (int) $linkFrom['id'] ?>">
    <div class="form-group">
        <label for="relationship">Who are they to <?= e($linkFrom['name']) ?>?</label>
        <select id="relationship" name="relationship">
            <?php foreach (getClientRelationships($pdo) as $rel): ?>
                <option value="<?= e($rel) ?>"><?= e($rel) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php endif; ?>
    <div class="form-group">
        <label for="name">Full Name <span class="required">*</span></label>
        <input type="text" id="client-name" name="name" required placeholder="Enter full name">
    </div>
    <div class="form-group">
        <label for="phone">Phone Number <span class="required">*</span></label>
        <input type="tel" id="client-phone" name="phone" required placeholder="e.g., 082 123 4567">
        <div id="duplicate-warning" class="error-message" style="display:none;"></div>
    </div>
    <div class="form-group">
        <label for="email">Email Address</label>
        <input type="email" id="email" name="email" placeholder="email@example.com">
    </div>
    <div class="form-group">
        <label for="address">Address</label>
        <?php if ($linkFrom && $linkFromAddress !== ''): ?>
        <label class="at-wa-check-label at-link-copy">
            <input type="checkbox" id="copyAddress" checked>
            Same address as <?= e($linkFrom['name']) ?>
        </label>
        <?php endif; ?>
        <input type="text" id="addressFind" class="at-addr-find" autocomplete="off" placeholder="🔍 Search Google to fill in the address (optional)">
        <textarea id="address" name="address" placeholder="Full address for pickup location"><?= $linkFrom ? e($linkFromAddress) : '' ?></textarea>
        <input type="hidden" id="address_place_id" name="address_place_id" value="<?= $linkFrom ? e($linkFromPlaceId) : '' ?>">
        <input type="hidden" id="address_verified" name="address_verified" value="<?= ($linkFrom && $linkFromAddress !== '' && $linkFromVerified) ? '1' : '0' ?>">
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
    <button type="submit" class="btn" id="submitBtn">
        <?= $linkFrom ? '💾 Save &amp; Link' : '👤 Add Client' ?>
    </button>
    <button type="submit" name="save_and_book" value="1" class="page-action-btn save">
        <?= $linkFrom ? '💾 Save, Link &amp; Book' : '💾 Save & Create Booking' ?>
    </button>
</form>

<div id="loading" class="loading"></div>
<div id="result"></div>

<script src=\"<?= assetUrl('/assets/js/address-check.js') ?>\"></script>
<script>
$(document).ready(function() {
    AtAddress.init('<?= e(GOOGLE_MAPS_BROWSER_KEY) ?>');
    var addressField = AtAddress.bindClientAddress({
        address: '#address', find: '#addressFind', placeId: '#address_place_id', verified: '#address_verified',
        status: '#addressStatus', checkBtn: '#addressCheckBtn',
        checkUrl: '<?= BASE_URL ?>/modules/Clients/api/index.php?action=check_address',
        villageMatch: '<?= e(getSystemVariable($pdo, 'village_match_text')) ?>',
        hasPin: false
    });
    addressField.refresh();

    // "Same address as ..." (adding a friend / family member): ticked fills in that client's address, unticked clears it
    var linkAddress = <?= json_encode($linkFromAddress) ?>;
    var linkPlaceId = <?= json_encode($linkFromPlaceId) ?>;
    var linkVerified = <?= json_encode($linkFromVerified ? '1' : '0') ?>;
    $('#copyAddress').on('change', function () {
        if (this.checked) {
            $('#address').val(linkAddress);
            $('#address_place_id').val(linkPlaceId);
            $('#address_verified').val(linkVerified);
        } else {
            $('#address').val('');
            $('#address_place_id').val('');
            $('#address_verified').val('0');
        }
        addressField.refresh();
    });
    // Typing a different address, or picking one from Google, means it is no longer the same address
    $('#address').on('input', function () { $('#copyAddress').prop('checked', false); });
    $('#addressFind').on('input', function () { $('#copyAddress').prop('checked', false); });

    $('#contactForm').on('submit', function(e) {
        e.preventDefault();
        var submitBtn = $('#submitBtn');
        var loading = $('#loading');
        var result = $('#result');
        submitBtn.hide();
        loading.show();
        result.html('');

        var isSaveAndBook = e.originalEvent.submitter && e.originalEvent.submitter.name === 'save_and_book';

        $.ajax({
            type: 'POST',
            url: '<?= BASE_URL ?>/modules/Clients/api/index.php?action=add',
            data: $(this).serialize(),
            dataType: 'json',
            success: function(response) {
                loading.hide();
                submitBtn.show();
                if (response.success) {
                    if (isSaveAndBook && response.contact_id) {
                        // Redirect to AddBooking with client pre-filled
                        window.location.href = '<?= BASE_URL ?>/modules/Bookings/add.php?contact_id=' + response.contact_id + '&contact_name=' + encodeURIComponent($('#client-name').val());
                    } else {
                        result.html('<div class="success-message">' + response.message + '. Redirecting...</div>');
                        
                        // Redirect to clients list after 2 seconds (or back to the client they were added from)
                        setTimeout(function() {
                            <?php if ($linkFrom): ?>
                            window.location.href = <?= json_encode($returnUrl) ?>;
                            <?php else: ?>
                            window.location.href = <?= $returnUrl ? json_encode($returnUrl . '?highlight=') : "'" . BASE_URL . "/modules/Clients/?highlight='" ?> + response.contact_id;
                            <?php endif; ?>
                        }, 2000);
                    }
                } else {
                    result.html('<div class="error-message">' + response.message + '</div>');
                }
            },
            error: function() {
                loading.hide();
                submitBtn.show();
                result.html('<div class="error-message">❌ An unexpected error occurred. Please try again.</div>');
            }
        });
    });

    // Duplicate warning on blur
    function checkDuplicates() {
        var name  = $('#client-name').val().trim();
        var phone = $('#client-phone').val().trim();
        if (!name && !phone) {
            $('#duplicate-warning').hide();
            return;
        }
        $.ajax({
            url: '<?= BASE_URL ?>/modules/Clients/duplicates/api/index.php',
            data: { action: 'check_duplicate', name: name, phone: phone },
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

    $('#client-name, #client-phone').on('blur', checkDuplicates);

    function escHtml(str) {
        var d = document.createElement('div');
        d.textContent = String(str || '');
        return d.innerHTML;
    }
});
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>