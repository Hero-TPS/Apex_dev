<?php
// includes/assets.php
// Links to the site's own scripts and stylesheets. Each address carries the file's change time (?v=...), so after a
// deploy the installed phone app sees a new address and fetches the new file instead of keeping its cached old copy.

/** Module stylesheets in assets/css/modules/, in load order. They load before styles.css, as the old @import did. */
const MODULE_STYLESHEETS = [
    'bookings', 'dashboard', 'financials', 'clients', 'uber', 'maintenance',
    'gps', 'outreach', 'distcalc', 'invoices', 'whatsapp', 'costing',
];

/** Full address of a local file with its version stamp, e.g. assetUrl('/assets/js/trip-map.js'). */
function assetUrl(string $path): string
{
    return BASE_URL . $path . '?v=' . (@filemtime(ROOT_DIR . $path) ?: '0');
}

/** The <link> tags for every module stylesheet followed by styles.css. */
function stylesheetLinks(): string
{
    $html = '';
    foreach (MODULE_STYLESHEETS as $module) {
        $html .= '<link rel="stylesheet" href="' . htmlspecialchars(assetUrl('/assets/css/modules/' . $module . '.css')) . "\">\n";
    }
    return $html . '<link rel="stylesheet" href="' . htmlspecialchars(assetUrl('/assets/css/styles.css')) . "\">\n";
}
