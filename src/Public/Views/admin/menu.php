<?php

/**
 * Bootstrap 5 vertical sidebar menu, driven by NavbarRegistry.
 *
 * Included by header.php (which defines the shared _xc_nav_visible() /
 * _xc_nav_label() helpers). Renders the same registry tree the legacy top
 * navigation uses, so core + module nav entries appear automatically.
 *
 * The tree is produced by XcNewuiMenuBuilder in a single pass: each node
 * renders its own subtree first and reports back whether it (or a descendant)
 * is the current page, so ancestors can mark themselves `open active` without
 * re-walking the tree.
 */

use XcVm\Core\Module\NavbarItem;
use XcVm\Core\Module\NavbarRegistry;
use XcVm\Core\Util\AdminHelpers;

if (count(array_values(array_diff(get_included_files(), [realpath((string) ini_get('auto_prepend_file') ?: '/nonexistent')]))) == 1) {
    exit();
}

/**
 * Map a registry nav icon to a bundled Bootstrap 5 (iconify Tabler) icon so every
 * sidebar glyph renders in one system: `ti tabler-*`. Legacy FontAwesome
 * (`fas fa-*`) / Feather (`fe-*`) classes from CoreNavbarProvider and modules
 * are translated here; the builder wraps the result in `menu-icon icon-base`.
 */
if (!function_exists('_xc_newui_icon')) {
    function _xc_newui_icon(string $icon): string {
        $icon = trim($icon);
        if ($icon === '') return 'ti tabler-circle';
        if (str_starts_with($icon, 'ti ')) return $icon; // already Tabler

        // Exact matches for the core top-level nav icons.
        static $map = [
            'fe-activity'    => 'ti tabler-smart-home',
            'fas fa-server'  => 'ti tabler-server',
            'fas fa-desktop' => 'ti tabler-device-desktop',
            'fas fa-play'    => 'ti tabler-player-play',
            'fas fa-film'    => 'ti tabler-movie',
            'fas fa-sitemap' => 'ti tabler-sitemap',
            'fas fa-spa'     => 'ti tabler-flower',
            'fas fa-wrench'  => 'ti tabler-tool',
            'fas fa-users'   => 'ti tabler-users',
            'fas fa-clipboard-list' => 'ti tabler-clipboard-list',
            'fas fa-cog'     => 'ti tabler-settings',
            'fas fa-key'     => 'ti tabler-key',
            'fas fa-shield-alt' => 'ti tabler-shield-lock',
            'fas fa-ticket-alt' => 'ti tabler-ticket',
        ];
        if (isset($map[$icon])) return $map[$icon];

        // Heuristic fallback for other fa-*/fe-* icons modules may register.
        static $needles = [
            'film'     => 'ti tabler-movie',
            'tv'       => 'ti tabler-device-tv',
            'wrench'   => 'ti tabler-tool',
            'cog'      => 'ti tabler-settings',
            'gear'     => 'ti tabler-settings',
            'list'     => 'ti tabler-list',
            'chart'    => 'ti tabler-chart-bar',
            'folder'   => 'ti tabler-folder',
            'database' => 'ti tabler-database',
            'server'   => 'ti tabler-server',
            'user'     => 'ti tabler-users',
        ];
        foreach ($needles as $needle => $tabler) {
            if (str_contains($icon, $needle)) return $tabler;
        }
        return 'ti tabler-point';
    }
}

/**
 * Builds the Bootstrap 5 vertical menu markup from the NavbarRegistry tree.
 *
 * Every render*() returns [html, isActive] so the active leaf and its ancestor
 * groups are resolved in one traversal. Only depth-0 items carry an icon, and
 * top-level dividers that carry a label become Bootstrap 5 section headers.
 */
if (!class_exists('XcNewuiMenuBuilder')) {
    final class XcNewuiMenuBuilder {
        /**
         * Edit / detail pages that have no menu entry of their own map to the
         * list page whose menu item should stay highlighted while they are open.
         * (Most singular add/edit pages — line, mag, stream, … — ARE their own
         * menu url, so they are absent here.)
         */
        private const PAGE_ALIASES = [
            'group'           => 'groups',
            'server'          => 'servers',
            'server_view'     => 'servers',
            'stream_view'     => 'streams',
            'stream_review'   => 'streams',
            'stream_category' => 'stream_categories',
            'episode'         => 'episodes',
            'bouquet_sort'    => 'bouquets',
            'package'         => 'packages',
            'profile'         => 'profiles',
            'ip'              => 'ips',
            'isp'             => 'isps',
            'rtmp_ip'         => 'rtmp_ips',
            'useragent'       => 'useragents',
            'ticket'          => 'tickets',
            'ticket_view'     => 'tickets',
        ];

        public function __construct(
            private bool $mobile,
            private array $settings,
            private string $language,
            private string $page,
        ) {
            // Resolve an edit/detail page to its list page so the sidebar keeps
            // the correct item highlighted (and its group expanded).
            $this->page = self::PAGE_ALIASES[$this->page] ?? $this->page;
        }

        /**
         * Full contents of <ul class="menu-inner"> for the registry top level.
         *
         * $sections is an ordered list of ['title' => string, 'keys' => string[]]
         * groups; each renders a Bootstrap 5 `menu-header` (when titled) followed by
         * the listed top-level items in the given order. Any visible top-level
         * item not placed in a section — e.g. one a module registered — falls
         * into a trailing catch-all group, so nothing silently disappears.
         */
        public function renderInner(array $sections = []): string {
            $top = [];
            foreach (NavbarRegistry::getTopLevel() as $item) {
                if (_xc_nav_visible($item, $this->mobile, $this->settings)) {
                    $top[$item->key] = $item;
                }
            }

            $html = '';
            $used = [];
            foreach ($sections as $section) {
                $body = '';
                foreach ($section['keys'] ?? [] as $key) {
                    if (!isset($top[$key])) {
                        continue;
                    }
                    [$node] = $this->renderNode($top[$key], 0);
                    $body .= $node;
                    $used[$key] = true;
                }
                if ($body === '') {
                    continue; // no visible items in this section
                }
                $html .= $this->sectionHeader($section['title'] ?? '') . $body;
            }

            // Trailing catch-all for top-level items no section claimed.
            $rest = '';
            foreach ($top as $key => $item) {
                if (isset($used[$key])) {
                    continue;
                }
                [$node] = $this->renderNode($item, 0);
                $rest .= $node;
            }
            if ($rest !== '') {
                $html .= ($sections ? $this->sectionHeader('More') : '') . $rest;
            }

            return $html;
        }

        /** A Bootstrap 5 sidebar section caption (empty title renders nothing). */
        private function sectionHeader(string $title): string {
            if ($title === '') {
                return '';
            }
            return '<li class="menu-header small"><span class="menu-header-text">'
                . htmlspecialchars($title, ENT_QUOTES) . '</span></li>';
        }

        /**
         * Render a single menu node.
         *
         * @return array{0:string,1:bool} [html, isActive]
         */
        private function renderNode(NavbarItem $item, int $depth): array {
            if ($item->divider) {
                $label = _xc_nav_label($item, $this->language);
                if ($depth === 0 && $label !== '') {
                    return ['<li class="menu-header small"><span class="menu-header-text">' . $label . '</span></li>', false];
                }
                return ['', false]; // inline dividers are not a vertical-menu construct
            }

            $hasKids = NavbarRegistry::hasChildren($item->key) && !($item->noMobileSubmenu && $this->mobile);

            $childHtml = '';
            $childActive = false;
            if ($hasKids) {
                [$childHtml, $childActive] = $this->renderList($item, $depth + 1);
                if ($childHtml === '') {
                    $hasKids = false; // every child was filtered out
                }
            }

            // Match the current page by the item's URL basename OR its registry
            // key (the landing item's url is 'index' while its route/key is
            // 'dashboard', so a URL-only check would never light it up).
            $selfActive = ($item->url !== '#' && $item->url !== '' && basename($item->url) === $this->page)
                || $item->key === $this->page;
            $active     = $selfActive || ($hasKids && $childActive);

            $liClass = 'menu-item' . ($active ? ' active' : '') . ($hasKids && $active ? ' open' : '');
            $href    = htmlspecialchars($hasKids ? 'javascript:void(0);' : $item->url, ENT_QUOTES);
            $icon    = $depth === 0
                ? '<i class="menu-icon icon-base ' . _xc_newui_icon((string) $item->icon) . '"></i>'
                : '';

            $html  = '<li class="' . $liClass . '">';
            $html .= '<a href="' . $href . '" class="menu-link' . ($hasKids ? ' menu-toggle' : '') . '">';
            $html .= $icon . '<div>' . _xc_nav_label($item, $this->language) . '</div>';
            $html .= '</a>' . $childHtml . '</li>';

            return [$html, $active];
        }

        /**
         * Render the <ul class="menu-sub"> for a parent's visible children.
         *
         * @return array{0:string,1:bool} [html, anyChildActive]
         */
        private function renderList(NavbarItem $parent, int $depth): array {
            $items = '';
            $anyActive = false;
            foreach (NavbarRegistry::getChildren($parent->key) as $child) {
                if (!_xc_nav_visible($child, $this->mobile, $this->settings)) {
                    continue;
                }
                [$node, $active] = $this->renderNode($child, $depth);
                $items .= $node;
                $anyActive = $anyActive || $active;
            }
            return $items === '' ? ['', false] : ['<ul class="menu-sub">' . $items . '</ul>', $anyActive];
        }
    }
}

$_menu = new XcNewuiMenuBuilder($rMobile, $rSettings, (string) $language, AdminHelpers::getPageName());

/**
 * Sidebar sections (view-level presentation, Bootstrap 5 `menu-header` captions).
 * Keys are NavbarRegistry top-level keys — reorder/regroup/rename freely.
 * Any visible top-level item not listed here (e.g. one a module registers)
 * automatically lands in a trailing "More" section, so nothing is lost.
 */
$_menuSections = [
    ['title' => '',               'keys' => ['dashboard']],
    ['title' => 'Users',          'keys' => ['lines', 'active_codes', 'mag', 'e2', 'reseller']],
    ['title' => 'Catalog',        'keys' => ['content', 'vod', 'distribution', 'category_templates']],
    ['title' => 'Infrastructure', 'keys' => ['servers', 'logs', 'management.service_setup', 'management.access_codes', 'management.security', 'management.tools', 'management.tickets']],
];
?>
<!-- Vertical menu -->
<aside id="layout-menu" class="layout-menu menu-vertical menu">
    <div class="app-brand demo">
        <a href="dashboard" class="app-brand-link">
            <!-- XC_DM v066: brand mark (bolt + name, shown once), with the installed XC_DM version -->
            <style>
/* XC_DM v066: brand mark: a bolt and the name in a warm gradient, with a light sweep every few seconds. */
.xcdm-bolt{display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:9px;background:linear-gradient(145deg,#2f8cff 0%,#17408f 100%);box-shadow:0 2px 10px rgba(47,140,255,.45);color:#fff;flex:0 0 auto}
.xcdm-bolt svg{filter:drop-shadow(0 1px 1px rgba(0,0,0,.3))}
.xcdm-name{position:relative;display:inline-block;font-weight:800;letter-spacing:.5px;background:linear-gradient(90deg,#ffffff 0%,#bfe0ff 40%,#ffb020 75%,#ffffff 100%);background-size:200% 100%;-webkit-background-clip:text;background-clip:text;color:transparent;animation:xcdm-flow 6s linear infinite}
.xcdm-name::after{content:"";position:absolute;inset:0;background:linear-gradient(100deg,transparent 30%,rgba(255,255,255,.85) 50%,transparent 70%);background-size:250% 100%;background-position:150% 0;-webkit-background-clip:text;background-clip:text;color:transparent;-webkit-text-fill-color:transparent;pointer-events:none;animation:xcdm-shine 4s ease-in-out infinite}
.xcdm-name::after{content:attr(data-text)}
@keyframes xcdm-flow{to{background-position:200% 0}}
@keyframes xcdm-shine{0%,60%{background-position:150% 0}100%{background-position:-50% 0}}
@media (prefers-reduced-motion:reduce){.xcdm-name,.xcdm-name::after{animation:none}}
</style>
            <span class="app-brand-logo demo"><span class="xcdm-bolt"><svg width="18" height="18" viewBox="0 0 24 24" fill="#fff" aria-hidden="true"><path d="M13 2 4 14h6l-1 8 9-12h-6z"/></svg></span></span>
            <span class="app-brand-text demo menu-text ms-2"><span class="xcdm-name" data-text="<?= htmlspecialchars($rSettings['server_name'] ?: 'XC_DM'); ?>"><?= htmlspecialchars($rSettings['server_name'] ?: 'XC_DM'); ?></span><?php if (defined('XC_VM_BUILD')): ?> <small class="badge align-middle ms-1" style="font-size:.62rem;background:#2f8cff;color:#fff;" title="Installed iStream version"><?= htmlspecialchars(preg_replace('/^selfhosted-/', '', (string) XC_VM_BUILD)); ?></small><?php endif; ?></span>
        </a>
        <a href="javascript:void(0);" class="layout-menu-toggle menu-link text-large ms-auto">
            <i class="icon-base ti menu-toggle-icon d-none d-xl-block"></i>
            <i class="icon-base ti tabler-x d-block d-xl-none"></i>
        </a>
    </div>

    <div class="menu-inner-shadow"></div>

    <ul class="menu-inner py-1">
        <?= $_menu->renderInner($_menuSections); ?>
    </ul>
</aside>
<!-- / Vertical menu -->