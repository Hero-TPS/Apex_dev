<?php
// includes/app_manifest.php
// Lets Chrome install the live site as a phone app (own window and icon). Only output on production, so the dev
// site stays a normal web page. No service worker: Chrome no longer requires one, and nothing is cached.
// use-credentials makes Chrome send cookies with the manifest request, so the host's cookie check lets it through.
if (defined('APP_ENV') && APP_ENV === 'production'): ?>
    <link rel="manifest" href="<?= BASE_URL ?>/assets/site.webmanifest" crossorigin="use-credentials">
    <meta name="theme-color" content="#667eea">
<?php endif; ?>
