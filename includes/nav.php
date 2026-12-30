<?php
// includes/nav.php
// The intranet's page list: each section and its pages, in Dashboard order.
// Read by buildBreadcrumb() (includes/helpers.php) for the Home menu and section dropdowns, and by
// navRenderBottomBar() for the floating bar's Menu, so a page added here shows up in both on its own.

/**
 * All sections with their pages. 'url' values are relative to BASE_URL.
 * 'main' is the page a section opens from the Home dropdown.
 * 'dirs' are folders whose other pages (add, edit, view...) belong to the section.
 * Used by: buildBreadcrumb(), navRenderBottomBar()
 */
function navSections(): array
{
    return [
        'bookings' => [
            'label' => 'Bookings', 'icon' => '📅', 'main' => '/modules/Bookings/',
            'dirs'  => ['/modules/Bookings/', '/modules/Prebookings/'],
            'pages' => [
                ['label' => 'View Bookings',    'url' => '/modules/Bookings/'],
                ['label' => 'Add Booking',      'url' => '/modules/Bookings/add.php'],
                ['label' => 'View Prebookings', 'url' => '/modules/Prebookings/'],
                ['label' => 'Add Prebooking',   'url' => '/modules/Prebookings/add.php'],
                ['label' => 'Booking Reports',  'url' => '/modules/Bookings/reports.php'],
                ['label' => 'Double Bookings',  'url' => '/modules/Bookings/clashes.php'],
            ],
        ],
        'invoices' => [
            'label' => 'Invoices', 'icon' => '🧾', 'main' => '/modules/Invoices/',
            'dirs'  => ['/modules/Invoices/'],
            'pages' => [
                ['label' => 'Create Invoice', 'url' => '/modules/Invoices/create.php'],
                ['label' => 'View Invoices',  'url' => '/modules/Invoices/'],
            ],
        ],
        'clients' => [
            'label' => 'Clients', 'icon' => '👥', 'main' => '/modules/Clients/',
            'dirs'  => ['/modules/Clients/'],
            'pages' => [
                ['label' => 'View Clients',      'url' => '/modules/Clients/'],
                ['label' => 'Add Client',        'url' => '/modules/Clients/add.php'],
                ['label' => 'Manage Duplicates', 'url' => '/modules/Clients/duplicates/'],
            ],
        ],
        'fuel' => [
            'label' => 'Fuel', 'icon' => '⛽', 'main' => '/modules/Fuel/',
            'dirs'  => ['/modules/Fuel/'],
            'pages' => [
                ['label' => 'Log Fuel',     'url' => '/modules/Fuel/add.php'],
                ['label' => 'Fuel Reports', 'url' => '/modules/Fuel/'],
            ],
        ],
        'uber' => [
            'label' => 'Uber', 'icon' => '🚗', 'main' => '/modules/Uber/',
            'dirs'  => ['/modules/Uber/'],
            'pages' => [
                ['label' => 'Log Uber Income', 'url' => '/modules/Uber/add.php'],
                ['label' => 'Uber Reports',    'url' => '/modules/Uber/'],
                ['label' => 'Fleet Report',    'url' => '/modules/Uber/report.php'],
                ['label' => 'Repairs Owed',    'url' => '/modules/Uber/repairs.php'],
            ],
        ],
        'financials' => [
            'label' => 'Financials', 'icon' => '💰', 'main' => '/modules/Financials/',
            'dirs'  => ['/modules/Financials/'],
            'pages' => [
                ['label' => 'Financial Summary', 'url' => '/modules/Financials/'],
                ['label' => 'Balance Sheet',     'url' => '/modules/Financials/balance_sheet.php'],
                ['label' => 'Compare to Last Year', 'url' => '/modules/Financials/last_year.php'],
            ],
        ],
        'location' => [
            'label' => 'Location Services', 'icon' => '📍', 'main' => '/modules/DistanceCalculator/',
            'dirs'  => ['/modules/DistanceCalculator/', '/modules/GPS/', '/modules/Costing/'],
            'pages' => [
                ['label' => 'Destinations',             'url' => '/services/destinations.php'],
                ['label' => 'Client Addresses',         'url' => '/services/client_addresses.php'],
                ['label' => 'Trip Distance Calculator', 'url' => '/modules/DistanceCalculator/'],
                ['label' => 'GPS Log',                  'url' => '/modules/GPS/'],
                ['label' => 'GPS Report',               'url' => '/modules/GPS/report.php'],
                ['label' => 'Rate Check',               'url' => '/modules/Costing/'],
            ],
        ],
        'services' => [
            'label' => 'Services', 'icon' => '⚙️', 'main' => '/services/lists.php',
            'dirs'  => ['/services/', '/modules/WhatsApp/'],
            'pages' => [
                ['label' => 'Dropdown Lists',    'url' => '/services/lists.php'],
                ['label' => 'System Variables',  'url' => '/services/variables.php'],
                ['label' => 'Cleanup Tools',     'url' => '/services/cleanup.php'],
                ['label' => 'Drivers',           'url' => '/services/drivers.php'],
                ['label' => 'System Logs',       'url' => '/services/logs.php'],
                ['label' => 'Database Updates',  'url' => '/services/updates.php'],
                ['label' => 'WhatsApp Messages', 'url' => '/modules/WhatsApp/'],
            ],
        ],
    ];
}

/**
 * Path of the current request relative to BASE_URL, with a trailing "index.php" dropped
 * (so /modules/Uber/index.php and /modules/Uber/ compare equal).
 * Used by: navFindCurrent()
 */
function navCurrentPath(): string
{
    $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $base = rtrim((string) parse_url(BASE_URL, PHP_URL_PATH), '/');
    if ($base !== '' && strpos($path, $base) === 0) {
        $path = substr($path, strlen($base));
    }
    return navNormalisePath($path);
}

/**
 * Drop a trailing "index.php" from a path.
 * Used by: navCurrentPath(), navFindCurrent()
 */
function navNormalisePath(string $path): string
{
    return preg_replace('#/index\.php$#', '/', $path);
}

/**
 * Find the section (and the page in it, if listed) for the current request.
 * An exact page match wins; otherwise the section whose folder is the longest match.
 * Used by: buildBreadcrumb(), navRenderBottomBar()
 *
 * @return array{0: ?string, 1: ?string}  [section key, current page url] — either may be null
 */
function navFindCurrent(array $sections): array
{
    $current = navCurrentPath();

    foreach ($sections as $key => $section) {
        foreach ($section['pages'] as $page) {
            if (navNormalisePath($page['url']) === $current) {
                return [$key, $page['url']];
            }
        }
    }

    $bestKey = null;
    $bestLen = 0;
    foreach ($sections as $key => $section) {
        foreach ($section['dirs'] as $dir) {
            if (strpos($current, $dir) === 0 && strlen($dir) > $bestLen) {
                $bestKey = $key;
                $bestLen = strlen($dir);
            }
        }
    }
    return [$bestKey, null];
}

/**
 * Render one breadcrumb dropdown: a toggle button and its list of links.
 * Used by: buildBreadcrumb()
 *
 * @param string  $toggleLabel  Already-escaped button text
 * @param array   $links        Each: ['label' => ..., 'url' => full URL, 'current' => bool]
 * @param ?string $heading      Small heading shown at the top of the list
 */
function navRenderDropdown(string $toggleLabel, array $links, ?string $heading = null): string
{
    $html = '<span class="bc-drop">'
        . '<button type="button" class="bc-toggle" aria-expanded="false" aria-haspopup="true">'
        . $toggleLabel . '<span class="bc-caret" aria-hidden="true">▾</span></button>'
        . '<span class="bc-menu" hidden>';
    if ($heading !== null) {
        $html .= '<span class="bc-menu-head">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</span>';
    }
    foreach ($links as $link) {
        $html .= '<a href="' . htmlspecialchars($link['url'], ENT_QUOTES, 'UTF-8') . '"'
            . (!empty($link['current']) ? ' class="bc-here" aria-current="page"' : '') . '>'
            . htmlspecialchars($link['label'], ENT_QUOTES, 'UTF-8') . '</a>';
    }
    return $html . '</span></span>';
}

/**
 * Render the Home dropdown: the Dashboard, then every section with its pages nested under it.
 * On a computer, hovering Home opens it and hovering a section flies its pages out sideways;
 * clicking Home or a section goes to the Dashboard or the section's main page.
 * On a touch screen, tapping Home opens it and tapping a section opens its pages underneath
 * (the current section starts open). Behaviour in assets/js/breadcrumb.js.
 * Used by: buildBreadcrumb()
 */
function navRenderHomeMenu(array $sections, ?string $sectionKey, ?string $currentUrl): string
{
    $esc = function (string $s): string {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    };

    $html = '<span class="bc-drop bc-home">'
        . '<a href="' . $esc(BASE_URL . '/dashboard/index.php') . '" class="bc-toggle" aria-expanded="false" aria-haspopup="true">'
        . 'Home<span class="bc-caret" aria-hidden="true">▾</span></a>'
        . '<span class="bc-menu" hidden>'
        . '<a href="' . $esc(BASE_URL . '/dashboard/index.php') . '">🏠 Dashboard</a>';

    foreach ($sections as $key => $section) {
        $isCurrent = $key === $sectionKey;
        $html .= '<span class="bc-sec' . ($isCurrent ? ' bc-sec-open bc-sec-current' : '') . '">'
            . '<a href="' . $esc(BASE_URL . $section['main']) . '" class="bc-sec-toggle" aria-expanded="' . ($isCurrent ? 'true' : 'false') . '">'
            . $esc($section['icon'] . ' ' . $section['label'])
            . '<span class="bc-sec-arrow" aria-hidden="true"></span></a>'
            . '<span class="bc-sub">';
        foreach ($section['pages'] as $page) {
            $here = $page['url'] === $currentUrl;
            $html .= '<a href="' . $esc(BASE_URL . $page['url']) . '"'
                . ($here ? ' class="bc-here" aria-current="page"' : '') . '>'
                . $esc($page['label']) . '</a>';
        }
        $html .= '</span></span>';
    }
    return $html . '</span></span>';
}

/**
 * Render the floating bar at the bottom of every page (Today, Bookings, +, Fuel, Menu) and the
 * panel its Menu button opens: quick adds, then every section with its pages (the current section starts open).
 * Behaviour in assets/js/bottom-bar.js.
 * Used by: includes/footer.php
 */
function navRenderBottomBar(): string
{
    $esc = function (string $s): string {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    };
    $sections = navSections();
    [$sectionKey, $currentUrl] = navFindCurrent($sections);
    $onDashboard = strpos(navCurrentPath(), '/dashboard/') === 0;

    $tab = function (string $icon, string $label, string $url, bool $on) use ($esc): string {
        return '<a href="' . $esc(BASE_URL . $url) . '" class="at-bar-item' . ($on ? ' at-bar-on' : '') . '">'
            . '<span class="at-bar-icon" aria-hidden="true">' . $icon . '</span>' . $esc($label) . '</a>';
    };

    $html = '<div class="at-bar-space no-print"></div>'
        . '<div class="at-bar-shade no-print" id="atBarShade" hidden></div>'
        . '<div class="at-bar-panel no-print" id="atBarPanel" hidden><div class="at-bar-quick">'
        . '<a href="' . $esc(BASE_URL . '/modules/Prebookings/add.php') . '">+ Prebooking</a>'
        . '<a href="' . $esc(BASE_URL . '/modules/Clients/add.php') . '">+ Client</a>'
        . '<a href="' . $esc(BASE_URL . '/modules/Uber/add.php') . '">+ Uber week</a></div>';

    foreach ($sections as $key => $section) {
        $open = $key === $sectionKey;
        $html .= '<button type="button" class="at-bar-section" aria-expanded="' . ($open ? 'true' : 'false') . '">'
            . $esc($section['icon'] . ' ' . $section['label']) . '</button>'
            . '<div class="at-bar-pages"' . ($open ? '' : ' hidden') . '>';
        foreach ($section['pages'] as $page) {
            $here = $page['url'] === $currentUrl;
            $html .= '<a href="' . $esc(BASE_URL . $page['url']) . '"'
                . ($here ? ' class="at-bar-here" aria-current="page"' : '') . '>' . $esc($page['label']) . '</a>';
        }
        $html .= '</div>';
    }

    return $html . '</div>'
        . '<nav class="at-bar no-print" aria-label="Main menu">'
        . $tab('🏠', 'Today', '/dashboard/index.php', $onDashboard)
        . $tab('📅', 'Bookings', '/modules/Bookings/', $sectionKey === 'bookings')
        . '<a href="' . $esc(BASE_URL . '/modules/Bookings/add.php') . '" class="at-bar-add" title="Add Booking" aria-label="Add Booking">+</a>'
        . $tab('⛽', 'Fuel', '/modules/Fuel/add.php', $sectionKey === 'fuel')
        . '<button type="button" class="at-bar-item" id="atBarMenu" aria-expanded="false" aria-controls="atBarPanel">'
        . '<span class="at-bar-icon" aria-hidden="true">☰</span>Menu</button>'
        . '</nav>';
}
