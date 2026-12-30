<?php
// includes/header.php
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= !empty($page_title) ? htmlspecialchars($page_title) . ' · ' : '' ?><?= htmlspecialchars(BUSINESS_NAME) ?></title>
    <?php require_once ROOT_DIR . '/includes/assets.php'; ?>
    <?= stylesheetLinks() ?>
    <link rel="icon" href="<?= BASE_URL ?>/assets/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/apple-touch-icon.png">
    <?php include ROOT_DIR . '/includes/app_manifest.php'; ?>
    <script src="https://ajax.googleapis.com/ajax/libs/jquery/3.5.1/jquery.min.js" crossorigin="anonymous"></script>
    <!--        <script src="assets/js/jquery-3.7.1.min.js"></script>-->
    <script>window.APP_BASE_URL = "<?= BASE_URL ?>";</script>
    <script src="<?= assetUrl('/assets/js/error-logging.js') ?>"></script>
    <script src="<?= assetUrl('/assets/js/common.js') ?>"></script>
    <script src="<?= assetUrl('/assets/js/whatsapp-menu.js') ?>" defer></script>
    <script src="<?= assetUrl('/assets/js/whatsapp-preview.js') ?>" defer></script>
    <script src="<?= assetUrl('/assets/js/breadcrumb.js') ?>" defer></script>
    <script src="<?= assetUrl('/assets/js/return-link.js') ?>" defer></script>
</head>

<body>

    <div class="container">
        <?php // The Dashboard sets $full_header for the large header; every other page has the slim bar with its name ?>
        <?php if (!empty($full_header)): ?>
        <header class="header">
            <h1><?= htmlspecialchars(BUSINESS_NAME) ?></h1>
            <p class="subtitle">Management Dashboard</p>
        <?php else: ?>
        <header class="header at-header-slim">
            <a href="<?= BASE_URL ?>/dashboard/index.php" class="at-header-logo" title="Dashboard"><img src="<?= BASE_URL ?>/assets/android-chrome-192x192.png" alt="Dashboard" width="30" height="30"></a>
            <h1><?= htmlspecialchars($page_title ?? BUSINESS_NAME) ?></h1>
        <?php endif; ?>
            <a href="<?= BASE_URL ?>/logout.php" class="logout-link">🔓 Logout</a>
        </header>

        <?php
        // "Logging today" note while a GPS Log session is open. Skipped without a database connection, before the
        // GPS Log update has run, and on the GPS Log page itself.
        $gpsBannerSince = null;
        if (empty($hide_gps_banner) && isset($pdo) && $pdo instanceof PDO && is_file(ROOT_DIR . '/includes/gps_session.php')) {
            require_once ROOT_DIR . '/includes/gps_session.php';
            $gpsBannerSince = gpsSessionBannerSince($pdo);
        }
        ?>
        <?php if ($gpsBannerSince !== null): ?>
            <a class="at-gps-banner" href="<?= BASE_URL ?>/modules/GPS/">📍 Logging today since <?= htmlspecialchars($gpsBannerSince) ?> · open GPS Log</a>
        <?php endif; ?>

        <main class="content">
            <!-- Breadcrumb Navigation -->
            <?php if (isset($show_breadcrumb) && $show_breadcrumb): ?>
                <div class="breadcrumb">
                    <?php echo isset($breadcrumb) ? $breadcrumb : ''; ?>
                </div>
            <?php endif; ?>
