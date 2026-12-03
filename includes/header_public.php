<?php // includes/header_public.php ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(BUSINESS_NAME) ?></title>
    <link rel="stylesheet" href="assets/css/styles.css">
    <link rel="stylesheet" href="assets/css/frontend.css">
    <link rel="icon" href="assets/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
    <?php include ROOT_DIR . '/includes/app_manifest.php'; ?>
    <script>window.APP_BASE_URL = "<?= BASE_URL ?>";</script>
    <script src="<?= BASE_URL ?>/assets/js/error-logging.js"></script>
</head>
<body class="pub-body">
<div class="pub-wrapper">
