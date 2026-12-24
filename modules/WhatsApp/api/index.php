<?php
// modules/WhatsApp/api/index.php
// WhatsApp templates API: save (add or edit), delete and preview a message, and export all
// messages and snippets as a migration for live (dev only).
header('Content-Type: application/json');
require_once __DIR__ . '/../../../config.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/../helpers.php';
require_once ROOT_DIR . '/modules/Bookings/helpers.php'; // getBookingById() for the preview
require_once ROOT_DIR . '/includes/migrations.php'; // export for live
require_once ROOT_DIR . '/includes/auth_api.php';

$action = $_REQUEST['action'] ?? null;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($method !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    switch ($action) {
        case 'save':
            handleSaveTemplate();
            break;
        case 'delete':
            handleDeleteTemplate();
            break;
        case 'preview':
            handlePreviewTemplate();
            break;
        case 'export':
            handleExportTemplates();
            break;
        default:
            jsonResponse(['success' => false, 'message' => 'Unknown action.'], 400);
    }
} catch (Throwable $e) {
    logError('WHATSAPP', 'WhatsApp API error', [
        'action' => $action,
        'error' => $e->getMessage(),
    ]);
    jsonResponse(['success' => false, 'message' => 'An unexpected error occurred. Please try again.'], 500);
}

/**
 * Add a new message (no id posted) or update an existing one (id posted).
 * A new message always goes in the booking WhatsApp menu. Built-in messages keep their
 * key, placement and recipient; only the name, text and (for menu messages) visibility change.
 * Snippets (placement 'snippet') are checked against their own placeholders (WHATSAPP_SNIPPETS).
 * A link snippet (the review links) may be empty and has no Afrikaans text.
 * Your own menu messages can be sent to the client or to the booking's passenger.
 * A client menu message can also show on the Clients pages (show_on_clients), but then may only
 * use client placeholders, in English and Afrikaans.
 * Needs migrations 20261112_1640 (recipient) and 20261201_1300 (show_on_clients).
 */
function handleSaveTemplate(): void
{
    global $pdo;

    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
    $label = trim((string) ($_POST['label'] ?? ''));
    $body = trim(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['body'] ?? '')));
    $bodyAf = trim(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['body_af'] ?? '')));
    $active = !empty($_POST['active']) ? 1 : 0;
    $recipient = (string) ($_POST['recipient'] ?? 'client');
    $showOnClients = !empty($_POST['show_on_clients']) ? 1 : 0;

    if ($label === '') {
        jsonResponse(['success' => false, 'message' => 'Please give the message a name.'], 400);
    }
    if (mb_strlen($label) > 100) {
        jsonResponse(['success' => false, 'message' => 'The name is too long (max 100 characters).'], 400);
    }
    if (mb_strlen($body) > 2000) {
        jsonResponse(['success' => false, 'message' => 'The message is too long (max 2000 characters).'], 400);
    }

    if (mb_strlen($bodyAf) > 2000) {
        jsonResponse(['success' => false, 'message' => 'The Afrikaans message is too long (max 2000 characters).'], 400);
    }

    $existing = null;
    if ($id !== null) {
        $existing = getWhatsAppTemplateById($pdo, $id);
        if (!$existing) {
            jsonResponse(['success' => false, 'message' => 'Message not found.'], 404);
        }
    }

    $placement = $existing['placement'] ?? 'booking_menu';

    // A link snippet may be empty (its line is then left out of the message), otherwise it must be a full link
    if ($placement === 'snippet' && isWhatsAppLinkSnippet((string) $existing['template_key'])) {
        $bodyAf = '';
        if ($body !== '' && (preg_match('/\s/', $body) || !preg_match('#^https?://[^/]+#i', $body))) {
            jsonResponse(['success' => false, 'message' => 'Please paste the full link, starting with https://, or leave it empty.'], 400);
        }
    } elseif ($body === '') {
        jsonResponse(['success' => false, 'message' => 'The message cannot be empty.'], 400);
    }

    // Who the message is sent to. Only your own booking-menu messages can choose; built-in
    // messages keep their recipient. A passenger message has no Afrikaans text (always English).
    $canChooseRecipient = $placement === 'booking_menu' && empty($existing['is_builtin']);
    if ($canChooseRecipient) {
        if (!in_array($recipient, ['client', 'passenger'], true)) {
            jsonResponse(['success' => false, 'message' => 'Please choose who the message is sent to.'], 400);
        }
    } else {
        $recipient = $existing['recipient'] ?? 'client';
    }
    if ($recipient === 'passenger') {
        $bodyAf = '';
    }

    $templateKey = (string) ($existing['template_key'] ?? '');
    $error = validateWhatsAppTemplateBody($body, $placement, $templateKey);
    if ($error !== null) {
        jsonResponse(['success' => false, 'message' => $error], 400);
    }
    if ($bodyAf !== '') {
        $errorAf = validateWhatsAppTemplateBody($bodyAf, $placement, $templateKey);
        if ($errorAf !== null) {
            jsonResponse(['success' => false, 'message' => 'Afrikaans message: ' . $errorAf], 400);
        }
    }
    // The Clients pages have no booking, so a message shown there may only use client placeholders
    if ($placement !== 'booking_menu' || $recipient !== 'client') {
        $showOnClients = 0;
    }
    if ($showOnClients) {
        $bookingOnly = array_unique(array_merge(getWhatsAppNonClientPlaceholders($body), getWhatsAppNonClientPlaceholders($bodyAf)));
        if ($bookingOnly) {
            $names = implode(', ', array_map(fn($n) => '{' . $n . '}', $bookingOnly));
            jsonResponse([
                'success' => false,
                'message' => 'The Clients pages have no booking, so this message cannot use ' . $names . '. Remove them, or untick "Also show on the Clients pages".',
            ], 400);
        }
    }

    // Empty Afrikaans text is stored as NULL, meaning "send the English text".
    $bodyAfValue = $bodyAf !== '' ? $bodyAf : null;

    if ($existing) {
        // Only booking-menu messages can be hidden; the system messages are always in use.
        $newActive = $placement === 'booking_menu' ? $active : 1;
        $stmt = $pdo->prepare("UPDATE whatsapp_templates SET label = ?, recipient = ?, show_on_clients = ?, body = ?, body_af = ?, active = ? WHERE id = ?");
        $stmt->execute([$label, $recipient, $showOnClients, $body, $bodyAfValue, $newActive, $id]);

        logInfo('WHATSAPP', 'WhatsApp message updated', [
            'id' => $id,
            'template_key' => $existing['template_key'],
            'recipient' => $recipient,
        ]);
    } else {
        $key = generateWhatsAppTemplateKey($pdo, $label);
        $sortOrder = (int) $pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM whatsapp_templates WHERE placement = 'booking_menu'")->fetchColumn() + 10;

        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_templates (template_key, label, placement, recipient, show_on_clients, body, body_af, active, sort_order, is_builtin)
            VALUES (?, ?, 'booking_menu', ?, ?, ?, ?, ?, ?, 0)
        ");
        $stmt->execute([$key, $label, $recipient, $showOnClients, $body, $bodyAfValue, $active, $sortOrder]);

        logInfo('WHATSAPP', 'WhatsApp message added', ['template_key' => $key, 'recipient' => $recipient]);
    }

    jsonResponse([
        'success' => true,
        'message' => 'Message saved.',
        'redirect_url' => BASE_URL . '/modules/WhatsApp/',
    ]);
}

/**
 * Delete one of your own messages. Built-in messages cannot be deleted.
 */
function handleDeleteTemplate(): void
{
    global $pdo;

    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid message ID.'], 400);
    }

    $existing = getWhatsAppTemplateById($pdo, $id);
    if (!$existing) {
        jsonResponse(['success' => false, 'message' => 'Message not found.'], 404);
    }
    if (!empty($existing['is_builtin'])) {
        jsonResponse(['success' => false, 'message' => 'Built-in messages cannot be deleted.'], 400);
    }

    $stmt = $pdo->prepare("DELETE FROM whatsapp_templates WHERE id = ? AND is_builtin = 0");
    $stmt->execute([$id]);

    logInfo('WHATSAPP', 'WhatsApp message deleted', [
        'id' => $id,
        'template_key' => $existing['template_key'],
    ]);

    jsonResponse(['success' => true, 'message' => '"' . $existing['label'] . '" deleted.']);
}

/**
 * Preview the message text as typed in the form (not yet saved), filled in with a booking, in
 * English and in Afrikaans. No booking number posted = the most recent booking. Snippets use
 * sample values. English-only messages (driver, to passenger) return no Afrikaans preview.
 */
function handlePreviewTemplate(): void
{
    global $pdo;

    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
    $body = trim(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['body'] ?? '')));
    $bodyAf = trim(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['body_af'] ?? '')));
    $recipient = (string) ($_POST['recipient'] ?? 'client');

    $existing = $id !== null ? getWhatsAppTemplateById($pdo, $id) : null;
    $placement = $existing['placement'] ?? 'booking_menu';
    if ($existing && !($placement === 'booking_menu' && empty($existing['is_builtin']))) {
        $recipient = $existing['recipient'] ?? 'client';
    }
    if (!canPreviewWhatsAppPlacement($placement)) {
        jsonResponse(['success' => false, 'message' => 'This message cannot be previewed here.'], 400);
    }
    if ($body === '') {
        jsonResponse(['success' => false, 'message' => 'Type a message to preview.'], 400);
    }

    $booking = null;
    if ($placement !== 'snippet') {
        $bookingId = filter_var($_POST['booking_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
        if ($bookingId === null) {
            $bookingId = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM bookings")->fetchColumn();
        }
        $booking = getBookingById($pdo, (int) $bookingId);
        if (!$booking) {
            jsonResponse(['success' => false, 'message' => 'Booking #' . (int) $bookingId . ' not found.'], 404);
        }
        $booking['pickup_location'] = $booking['was_swapped'] ? $booking['original_destination'] : $booking['original_pickup'];
        $booking['destination'] = $booking['was_swapped'] ? $booking['original_pickup'] : $booking['original_destination'];
    }

    $englishOnly = isWhatsAppEnglishOnlyPlacement($placement) || $recipient === 'passenger';
    $en = renderWhatsAppTemplate($body, buildWhatsAppPreviewVars($pdo, $placement, $booking, 'en') ?? []);
    $af = null;
    if (!$englishOnly) {
        $af = renderWhatsAppTemplate($bodyAf !== '' ? $bodyAf : $body, buildWhatsAppPreviewVars($pdo, $placement, $booking, 'af') ?? []);
    }

    jsonResponse([
        'success'        => true,
        'booking'        => $booking ? '#' . (int) $booking['id'] . ' ' . ($booking['client_name'] ?? '') . ', ' . (string) ($booking['trip_date'] ?? '') : 'Sample values',
        'en'             => $en,
        'af'             => $af,
        'af_is_fallback' => !$englishOnly && $bodyAf === '',
    ]);
}

/**
 * Dev only: save every message and snippet as a migration file in this server's migrations folder,
 * record it here as applied, and send it back so the browser downloads it. Copy it into the repo
 * and push; live then shows it as pending. Refused while this database has pending updates, so an
 * export never writes columns that live would only get from a later file.
 */
function handleExportTemplates(): void
{
    global $pdo;

    if (defined('APP_ENV') && APP_ENV === 'production') {
        jsonResponse(['success' => false, 'message' => 'Exporting is only done on the dev site.'], 403);
    }
    if (countPendingMigrations($pdo) > 0) {
        jsonResponse(['success' => false, 'message' => 'Run the pending updates under Services → Database Updates first.'], 400);
    }

    $result = saveExportedMigration($pdo, 'whatsapp_messages_export', buildWhatsAppExportSql($pdo));
    if (!$result['success']) {
        jsonResponse($result, 500);
    }

    jsonResponse([
        'success'  => true,
        'message'  => $result['filename'] . ' downloaded and recorded as done here. Copy it into migrations/ in your local copy and push; live will show it as pending.',
        'filename' => $result['filename'],
        'content'  => $result['content'],
    ]);
}
