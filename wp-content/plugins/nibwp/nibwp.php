<?php

declare(strict_types=1);

/**
 * Plugin Name: NIBWP
 * Plugin URI: https://www.nibwp.com
 * Update URI: https://www.nibwp.com
 * Description: Turns your WordPress site into a Model Context Protocol (MCP) server so AI agents like Claude Code and ChatGPT can read posts, terms, users, media, options, search, and a key-value memory store through a standard, permissioned interface. Documentation and guides at <a href="https://www.nibwp.com">nibwp.com</a>.
 * Version: 2.1.0
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * Author: NIBWP
 * Author URI: https://www.nibwp.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: nibwp
 * Domain Path: /languages
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, version 2, as
 * published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, see <https://www.gnu.org/licenses/gpl-2.0.html>.
 */

if (!defined('ABSPATH')) {
    exit();
}

define(constant_name: 'NIBWP_VERSION', value: '2.1.0');
define(constant_name: 'NIBWP_MAX_EXECUTION_TIME', value: 30);
define('NIBWP_PLUGIN_FILE', __FILE__);
define('NIBWP_PLUGIN_URL', plugin_dir_url(__FILE__));
define('NIBWP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('NIBWP_SANDBOX_DIR', WP_CONTENT_DIR . '/nibwp-sandbox/');
define(constant_name: 'NIBWP_VENDOR_AUTOLOAD', value: __DIR__ . '/vendor/autoload_packages.php');
define(constant_name: 'NIBWP_MCP_ADAPTER_CLASS', value: 'WP\\MCP\\Core\\McpAdapter');

/**
 * Load translations. Text domain `nibwp` is used across the Free plugin and
 * every paid add-on (nibwp-pro, nibwp-skill-*) so translators only maintain
 * one .pot file. The `init` hook is the earliest WordPress-approved point to
 * call load_plugin_textdomain() (see WP 6.7 deprecation of "just-in-time"
 * textdomain loading).
 */
add_action('init', static function (): void {
    load_plugin_textdomain('nibwp', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

// Premium build detection. The Free wp.org build ships without the
// includes/premium/ directory or the license client; nibwp_is_pro() therefore
// always returns false on a Free install. The standalone Pro plugin
// (nibwp-pro) and Skill plugins (nibwp-skill-*) ship their own license client
// + premium content. In the monorepo dev tree, premium/bootstrap.php is loaded
// from here so local development sees the full Pro experience.
define('NIBWP_PREMIUM_DIR', __DIR__ . '/includes/premium/');
define('NIBWP_HAS_PREMIUM_CODE', file_exists(NIBWP_PREMIUM_DIR . 'bootstrap.php'));

// In the monorepo dev tree the real license client lives at
// includes/license.php. Load it BEFORE the stubs below so the real functions
// register first. In the Free wp.org build, license.php is stripped at build
// time — this require is a no-op there and the stubs become live fallbacks.
$nibwp_license_client_path = __DIR__ . '/includes/license.php';
if (file_exists($nibwp_license_client_path)) {
    require_once $nibwp_license_client_path;
}
unset($nibwp_license_client_path);

if (NIBWP_HAS_PREMIUM_CODE) {
    require_once NIBWP_PREMIUM_DIR . 'bootstrap.php';
}

/**
 * Free-build stubs for license APIs.
 *
 * In the Free wp.org build the license client (includes/license.php) is
 * stripped at build time, so functions like nibwp_is_pro() are never defined.
 * Declare safe no-op stubs here, guarded with function_exists() so the real
 * implementations (shipped by the standalone Pro plugin / Skill plugins, or
 * loaded above in monorepo mode) win when present.
 */
if (!function_exists('nibwp_is_pro')) {
    function nibwp_is_pro(): bool { return false; }
}
if (!function_exists('nibwp_has_entitlement')) {
    function nibwp_has_entitlement(string $code): bool { return false; }
}
if (!function_exists('nibwp_entitlements')) {
    function nibwp_entitlements(): array { return []; }
}
if (!function_exists('nibwp_any_license_active')) {
    function nibwp_any_license_active(): bool { return false; }
}
if (!function_exists('nibwp_pricing_url')) {
    function nibwp_pricing_url(): string { return 'https://nibwp.com/pricing'; }
}
if (!function_exists('nibwp_item_url')) {
    function nibwp_item_url(string $slug = ''): string { return 'https://nibwp.com/item' . ($slug !== '' ? '/' . ltrim($slug, '/') : ''); }
}
if (!function_exists('nibwp_license_plan_label')) {
    function nibwp_license_plan_label(): string { return ''; }
}
if (!function_exists('nibwp_licenses_get')) {
    function nibwp_licenses_get(): array { return []; }
}
if (!function_exists('nibwp_license_server')) {
    function nibwp_license_server(): string { return 'https://nibwp.com'; }
}

/**
 * Render the pricing plans grid — two-tier (Pro vs Bundle) with full feature
 * lists. Auto-hides when the user already has the top tier (Bundle). Pro
 * holders see only the Bundle upgrade column.
 *
 * Shipped in Free + Pro so the License admin page can render upgrade CTAs.
 * The wp.org submission build (build-wporg.sh) writes its own minimal entry
 * file and never includes this nibwp.php, so the function does not need to
 * be premium-stripped here.
 */
if (!function_exists('nibwp_render_pricing_grid')) {
    /** What Pro adds and how to unlock it (includes/pro-offer.php); prices stay on nibwp.com. */
    function nibwp_render_pricing_grid(): void
    {
        if (function_exists('nibwp_offer_hero')) {
            nibwp_offer_hero();
        }
    }
}

/**
 * Load bundled Composer dependencies and report the common source-ZIP install mistake clearly.
 *
 * @return WP_Error|null
 */
function nibwp_load_bundled_dependencies()
{
    if (!file_exists(NIBWP_VENDOR_AUTOLOAD)) {
        return new WP_Error('nibwp_missing_vendor', __(
            'NIBWP is installed without its bundled vendor directory. This usually means the GitHub/source ZIP was installed instead of the NIBWP release build ZIP. The MCP Adapter cannot load, so NIBWP will not register an MCP endpoint. Install the NIBWP release build ZIP before using NIBWP.',
            'nibwp',
        ));
    }

    try {
        require_once NIBWP_VENDOR_AUTOLOAD;
    } catch (\Throwable $e) {
        return new WP_Error('nibwp_autoload_failed', sprintf(
            /* translators: %s: error message from the Composer autoloader */
            __(
                'NIBWP could not load its bundled Composer dependencies. The MCP Adapter cannot load, so NIBWP will not register an MCP endpoint. Reinstall the NIBWP release build ZIP. Error: %s',
                'nibwp',
            ),
            $e->getMessage(),
        ));
    }

    if (!class_exists(NIBWP_MCP_ADAPTER_CLASS)) {
        return new WP_Error('nibwp_mcp_adapter_missing', sprintf(
            /* translators: %s: PHP class name of the MCP Adapter */
            __(
                'NIBWP loaded its Composer autoloader, but the MCP Adapter class (%s) is not available. NIBWP will not register an MCP endpoint. Reinstall the NIBWP release build ZIP.',
                'nibwp',
            ),
            NIBWP_MCP_ADAPTER_CLASS,
        ));
    }

    return null;
}

/**
 * Store a runtime MCP dependency error.
 */
function nibwp_set_mcp_dependency_error(WP_Error $error): void
{
    nibwp_mcp_dependency_error($error);
}

/**
 * Return the current MCP dependency error, if any.
 *
 * @return WP_Error|null
 */
function nibwp_get_mcp_dependency_error()
{
    return nibwp_mcp_dependency_error();
}

/**
 * Shared storage for the current MCP dependency error.
 *
 * @return WP_Error|null
 */
function nibwp_mcp_dependency_error(?WP_Error $error = null)
{
    static $current = null;

    if ($error !== null) {
        $current = $error;
    }

    return $current;
}

/**
 * Whether the bundled MCP Adapter is available for NIBWP to initialize.
 */
function nibwp_is_mcp_adapter_available(): bool
{
    return nibwp_get_mcp_dependency_error() === null && class_exists(NIBWP_MCP_ADAPTER_CLASS);
}

/**
 * Block activation when the distributable dependencies are missing.
 */
register_activation_hook(__FILE__, 'nibwp_user_access_capture_owner');

function nibwp_activation_check(): void
{
    $error = nibwp_get_mcp_dependency_error();
    if ($error === null) {
        return;
    }

    if (function_exists('deactivate_plugins')) {
        deactivate_plugins(plugin_basename(__FILE__));
    }

    wp_die(
        '<p>' . esc_html($error->get_error_message()) . '</p>',
        esc_html__('NIBWP installation is incomplete', 'nibwp'),
        ['back_link' => true],
    );
}

/**
 * Show a persistent admin error when NIBWP cannot expose MCP.
 */
function nibwp_render_mcp_dependency_notice(): void
{
    if (function_exists('nibwp_user_access_shows_notices') && !nibwp_user_access_shows_notices()) {
        return;
    }

    if (!current_user_can('manage_options')) {
        return;
    }

    $page = $_GET['page'] ?? null;
    if (is_string($page) && in_array($page, ['nibwp-connect', 'nibwp', 'nibwp-sandbox'], strict: true)) {
        return;
    }

    $error = nibwp_get_mcp_dependency_error();
    if ($error === null) {
        return;
    }

    wp_admin_notice(esc_html($error->get_error_message()), [
        'type' => 'error',
        'dismissible' => false,
    ]);
}

/**
 * While AI tools are off, the MCP address says so (503) instead of "no route".
 */
function nibwp_register_switched_off_endpoint(): void
{
    if (nibwp_is_enabled() || nibwp_get_mcp_dependency_error() !== null) {
        return;
    }
    $message = nibwp_is_domain_mismatch()
        ? __('NibWP AI tools are switched off on this site because its address changed. The site owner can switch them back on in wp-admin → NibWP → Connect.', 'nibwp')
        : __('NibWP AI tools are switched off on this site. The site owner can switch them on in wp-admin → NibWP → Connect, then connect again.', 'nibwp');
    $routes = rest_get_server()->get_routes();
    foreach (['nibwp', 'mcp-adapter-default-server'] as $route_slug) {
        if (array_key_exists('/mcp/' . $route_slug, $routes)) {
            continue;
        }
        register_rest_route('mcp', '/' . $route_slug, [
            'methods' => WP_REST_Server::ALLMETHODS,
            'callback' => static fn() => new WP_Error('nibwp_ai_off', $message, ['status' => 503]),
            'permission_callback' => '__return_true',
        ]);
    }
}

/**
 * Return a clear REST error at the MCP endpoint when the adapter cannot register its own route.
 */
function nibwp_register_missing_mcp_endpoint(): void
{
    $error = nibwp_get_mcp_dependency_error();
    if ($error === null) {
        return;
    }

    $routes = rest_get_server()->get_routes();
    $callback = static fn() => new WP_Error('nibwp_mcp_adapter_unavailable', $error->get_error_message(), [
        'status' => 500,
    ]);

    foreach (['nibwp', 'mcp-adapter-default-server'] as $route_slug) {
        if (array_key_exists('/mcp/' . $route_slug, $routes)) {
            continue;
        }
        register_rest_route('mcp', '/' . $route_slug, [
            'methods' => WP_REST_Server::ALLMETHODS,
            'callback' => $callback,
            'permission_callback' => '__return_true',
        ]);
    }
}

/**
 * Initialize the MCP Adapter and convert runtime failures into visible admin notices.
 */
function nibwp_initialize_mcp_adapter(): bool
{
    if (!nibwp_is_mcp_adapter_available()) {
        return false;
    }

    try {
        \WP\MCP\Core\McpAdapter::instance();
        return true;
    } catch (\Throwable $e) {
        nibwp_set_mcp_dependency_error(
            new WP_Error('nibwp_mcp_adapter_init_failed', sprintf(
                /* translators: %s: error message from the MCP Adapter */
                __(
                    'NIBWP found the MCP Adapter, but it failed during initialization. NIBWP will not register an MCP endpoint. Error: %s',
                    'nibwp',
                ),
                $e->getMessage(),
            )),
        );
        return false;
    }
}

$nibwp_dependency_error = nibwp_load_bundled_dependencies();
if ($nibwp_dependency_error !== null) {
    nibwp_set_mcp_dependency_error($nibwp_dependency_error);
}

register_activation_hook(__FILE__, callback: 'nibwp_activation_check');
add_action('admin_notices', callback: 'nibwp_render_mcp_dependency_notice');
add_action('network_admin_notices', callback: 'nibwp_render_mcp_dependency_notice');
add_action('rest_api_init', callback: 'nibwp_register_missing_mcp_endpoint', priority: 999);

require_once __DIR__ . '/includes/admin-styles.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/i18n.php';
require_once __DIR__ . '/includes/acss-settings.php';
require_once __DIR__ . '/includes/design-system.php';
require_once __DIR__ . '/includes/render-check.php';
require_once __DIR__ . '/includes/oauth/oauth-scopes.php';
require_once __DIR__ . '/includes/oauth/oauth.php';
require_once __DIR__ . '/includes/oauth/oauth-server.php';
require_once __DIR__ . '/includes/oauth/oauth-consent.php';
require_once __DIR__ . '/includes/oauth/oauth-connect-tab.php';
require_once __DIR__ . '/includes/oauth/oauth-htaccess.php';

// The .htaccess fix is admin-consented on the way in; on the way out it must
// not need consent at all — deactivating the plugin removes its marker block
// so a switched-off NibWP leaves no fingerprints in server configuration.
register_deactivation_hook(__FILE__, 'nibwp_oauth_remove_htaccess_rules');
require_once __DIR__ . '/includes/addon-conflicts.php';
require_once __DIR__ . '/includes/cli-info.php';
require_once __DIR__ . '/includes/user-access.php';
require_once __DIR__ . '/includes/branding.php';
// Agent View is Pro-only: the requires sit in premium markers and
// build-free.sh leaves includes/visual, includes/studio and their assets out
// of the Free zip.
// @nibwp:premium-start
require_once __DIR__ . '/includes/visual/visual-bus.php';
require_once __DIR__ . '/includes/visual/visual-rest.php';
require_once __DIR__ . '/includes/visual/visual-abilities.php';
require_once __DIR__ . '/includes/visual/visual-icons.php';
require_once __DIR__ . '/includes/visual/visual-onboarding.php';
// Agent View — the person drives, the agent listens, and the agent's browser
// commands run in the same frame.
require_once __DIR__ . '/includes/studio/studio-store.php';
require_once __DIR__ . '/includes/studio/studio-rest.php';
require_once __DIR__ . '/includes/studio/studio-builder.php';
require_once __DIR__ . '/includes/studio/studio-export.php';
require_once __DIR__ . '/includes/studio/studio-abilities.php';
require_once __DIR__ . '/includes/studio/studio-page.php';
// @nibwp:premium-end
require_once __DIR__ . '/includes/user-defaults.php';
require_once __DIR__ . '/includes/integrations-catalog.php';
// License UI (admin page, lock modal, upsell). Paid-only — stripped from
// the Free wp.org build. Source-tree files live alongside the license client
// (license.php is already loaded near the top of this file). The require is
// done here, AFTER helpers.php, because the UI files reference admin helpers.
foreach ([
    __DIR__ . '/includes/license-page.php',
    __DIR__ . '/includes/lock-popup.php',
    __DIR__ . '/includes/pro-upsell.php',
] as $nibwp_optional_paid_file) {
    if (file_exists($nibwp_optional_paid_file)) {
        require_once $nibwp_optional_paid_file;
    }
}
unset($nibwp_optional_paid_file);
require_once __DIR__ . '/includes/updater.php';
require_once __DIR__ . '/includes/free-pro-notice.php';
require_once __DIR__ . '/includes/pro-offer.php';
require_once __DIR__ . '/includes/admin-page.php';
require_once __DIR__ . '/includes/connect-page.php';
require_once __DIR__ . '/includes/connect-flow.php';
require_once __DIR__ . '/includes/danger-zone.php';
require_once __DIR__ . '/includes/upload-link.php';
require_once __DIR__ . '/includes/integrations-page.php';
require_once __DIR__ . '/includes/memory-page.php';
require_once __DIR__ . '/includes/how-to-page.php';
require_once __DIR__ . '/includes/history/history-redact.php';
require_once __DIR__ . '/includes/history/history-store.php';
require_once __DIR__ . '/includes/history/history-recorder.php';
require_once __DIR__ . '/includes/history/history-protect.php';
require_once __DIR__ . '/includes/history/history-describe.php';
require_once __DIR__ . '/includes/history/history-undo.php';
require_once __DIR__ . '/includes/history/history-bin.php';
require_once __DIR__ . '/includes/history/history-page.php';
require_once __DIR__ . '/includes/history/history-rest.php';
require_once __DIR__ . '/includes/history/history-adminbar.php';
require_once __DIR__ . '/includes/audit-log.php';
require_once __DIR__ . '/includes/agent-guardrails.php';
require_once __DIR__ . '/includes/settings-page.php';
require_once __DIR__ . '/includes/affiliate-page.php';
require_once __DIR__ . '/includes/status-checks.php';
require_once __DIR__ . '/includes/status-page.php';
require_once __DIR__ . '/includes/user-access-page.php';
require_once __DIR__ . '/includes/dashboard-page.php';
require_once __DIR__ . '/includes/demo-data.php';
require_once __DIR__ . '/includes/workflows.php';
require_once __DIR__ . '/includes/workflow-sharing.php';
require_once __DIR__ . '/includes/workflows-page.php';
require_once __DIR__ . '/includes/jobs.php';
require_once __DIR__ . '/includes/jobs-executors.php';
require_once __DIR__ . '/includes/jobs-page.php';
require_once __DIR__ . '/includes/skills/registry.php';
// Figma integration — connect (token / OAuth / MCP) + local Figma→WP converter.
// @nibwp:premium-start
require_once __DIR__ . '/includes/integrations/figma/figma.php';
// paper.design bridge — no connect of its own to make: Paper's MCP server is on
// the designer's machine, so the agent carries the design over and this is the
// ingest, library and convert side of that handover.
require_once __DIR__ . '/includes/integrations/paper/paper.php';
// @nibwp:premium-end
// skills-page.php is the premium-skill marketplace UI — stripped from the
// Free wp.org build. The standalone Pro plugin ships it. The skills registry
// (skills/registry.php) stays in Free so skill plugins can hook
// `nibwp_skills_roots` without depending on Pro.
if (file_exists(__DIR__ . '/includes/skills-page.php')) {
    require_once __DIR__ . '/includes/skills-page.php';
}

// Seed demo data on first admin load.
add_action('admin_init', 'nibwp_seed_demo_data');

// Dependency check: Abilities API must be active.
if (!class_exists('WP_Ability')) {
    add_action('admin_notices', static function () {
        if (function_exists('nibwp_user_access_shows_notices') && !nibwp_user_access_shows_notices()) {
            return;
        }

        wp_admin_notice(
            esc_html__('NIBWP requires the Abilities API plugin to be installed and activated.', 'nibwp'),
            [
                'type' => 'error',
                'dismissible' => false,
            ],
        );
    });
    return;
}

// Add "Community" link to the plugin row meta on the Plugins page.
add_filter(
    'plugin_row_meta',
    /** @param string[] $plugin_meta */
    static function (array $plugin_meta, string $plugin_file): array {
        if ($plugin_file === plugin_basename(__FILE__)) {
            $plugin_meta[] =
                '<a href="https://www.facebook.com/groups/nibwp" target="_blank" rel="noopener noreferrer">'
                . esc_html__('Community', 'nibwp')
                . '</a>';
        }
        return $plugin_meta;
    },
    priority: 10,
    accepted_args: 2,
);

// Suppress noisy admin notices on NIBWP pages: tag <body> with the helper
// class .nibwp-suppress-foreign-notices and the rule in admin-pricing.css
// hides every non-NIBWP notice. Cheap + side-effect free, unlike iterating
// $wp_filter with Reflection (which causes memory blow-ups when Query
// Monitor captures every remove_action).
add_filter('admin_body_class', static function (string $classes): string {
    if (!in_array($_GET['page'] ?? null, nibwp_admin_page_slugs(), strict: true)) {
        return $classes;
    }
    return $classes . ' nibwp-suppress-foreign-notices';
});

/** Slugs of NIBWP's own admin pages (shared by the body-class + notice-hoist hooks). */
function nibwp_admin_page_slugs(): array
{
    return ['nibwp-dashboard', 'nibwp-how-to', 'nibwp-connect', 'nibwp', 'nibwp-sandbox', 'nibwp-integrations', 'nibwp-workflows', 'nibwp-memory', 'nibwp-history', 'nibwp-affiliate', 'nibwp-settings', 'nibwp-skills', 'nibwp-license', 'nibwp-status', 'nibwp-user-access'];
}

/**
 * Hoist WordPress + third-party admin notices OUT of the NIBWP UI panel into a
 * slot above the app shell, so the panel only shows NIBWP's own notices (saved,
 * updated, etc.). Foreign notices are tagged data-nibwp-foreign early (see
 * nibwp_render_admin_header) + caught here even after WP's common.js relocates
 * them below the page <h1> (which sits inside the panel). NIBWP notices render
 * inside .nibwp-wrap untagged, or carry .nibwp-keep / .nibwp-pro-notice, and stay.
 */
add_action('admin_footer', static function (): void {
    if (!in_array($_GET['page'] ?? null, nibwp_admin_page_slugs(), strict: true)) {
        return;
    }
    ?>
    <script>
    (function(){
        var body = document.getElementById('wpbody-content');
        if (!body) { return; }
        var slot = document.getElementById('nibwp-foreign-notices');
        if (!slot) { slot = document.createElement('div'); slot.id = 'nibwp-foreign-notices'; body.insertBefore(slot, body.firstChild); }
        function isKeep(n){ return n.classList.contains('nibwp-keep') || n.classList.contains('nibwp-pro-notice'); }
        function relocate(){
            document.querySelectorAll('[data-nibwp-foreign]').forEach(function(n){ if (!isKeep(n) && n.parentNode !== slot) { slot.appendChild(n); } });
            Array.prototype.slice.call(body.children).forEach(function(n){
                if (n === slot) { return; }
                if (n.matches && n.matches('.notice, .updated, .error, .update-nag') && !isKeep(n)) { n.setAttribute('data-nibwp-foreign', '1'); slot.appendChild(n); }
            });
        }
        relocate();
        window.addEventListener('load', relocate);
        setTimeout(relocate, 50); setTimeout(relocate, 400);
        try { new MutationObserver(function(){ relocate(); }).observe(body, { childList: true, subtree: true }); } catch (e) {}
    })();
    </script>
    <?php
}, 100);

// Handle form actions early (before headers are sent) for PRG redirect.
add_action('admin_init', static function () {
    $page = $_GET['page'] ?? null;
    if ($page === 'nibwp-sandbox') {
        nibwp_handle_sandbox_actions();
    }
    if ($page === 'nibwp-connect') {
        nibwp_handle_revoke_password();
        nibwp_handle_dismiss_production_warning();
    }
    if ($page === 'nibwp-memory') {
        nibwp_handle_memory_actions();
    }
    if ($page === 'nibwp-user-access' && function_exists('nibwp_handle_user_access_save')) {
        nibwp_handle_user_access_save();
    }

    if ($page === 'nibwp-settings') {
        nibwp_handle_settings_save();
        nibwp_handle_danger_reset();
    }
    if ($page === 'nibwp-skills') {
        nibwp_handle_skill_actions();
    }
});

// Create audit log table on activation.
register_activation_hook(__FILE__, static function () {
    if (function_exists('nibwp_audit_log_create_table')) {
        nibwp_audit_log_create_table();
    }
});

// Daily History prune. The event keeps its old name so existing sites don't
// end up with two; it used to delete every log row after 30 days, which would
// wipe History's trail, so it now runs History's own retention.
add_action('init', static function () {
    if (!wp_next_scheduled('nibwp_audit_log_daily_cleanup')) {
        wp_schedule_event(time(), 'daily', 'nibwp_audit_log_daily_cleanup');
    }
});
add_action('nibwp_audit_log_daily_cleanup', static function () {
    if (function_exists('nibwp_history_prune')) {
        nibwp_history_prune();
    }
});

// Register admin menus.
add_action('admin_menu', static function () {
    // Menu visibility (includes/user-access.php). Null means "no restriction",
    // which is the answer for the owner, for unlicensed sites, and whenever the
    // configuration is unusable — so the default path below is unchanged.
    //
    // A restricted page is registered with an empty parent rather than skipped:
    // that drops the row from the sidebar while keeping `admin.php?page=...`
    // routable, which is the whole point — the agency keeps its link. Skipping
    // registration instead would 404 the owner's own bookmarks.
    $nibwp_visible = function_exists('nibwp_user_access_visible_slugs')
        ? nibwp_user_access_visible_slugs()
        : null;
    $nibwp_parent = static function (string $slug) use ($nibwp_visible): string {
        return ($nibwp_visible === null || in_array($slug, $nibwp_visible, true))
            ? 'nibwp-dashboard'
            : '';
    };
    $nibwp_show_root = $nibwp_parent('nibwp-dashboard') !== '';

    // Top-level menu item — Dashboard is the main landing page.
    if ($nibwp_show_root) {
        add_menu_page(
            page_title: __('Dashboard', 'nibwp'),
            menu_title: 'NIBWP',
            capability: 'manage_options',
            menu_slug: 'nibwp-dashboard',
            callback: 'nibwp_render_dashboard_page',
            icon_url: 'data:image/svg+xml;base64,' . base64_encode((string) file_get_contents(__DIR__ . '/assets/nibwp-icon.svg')),
            position: 3,
        );

        // Dashboard (rename auto-created first submenu).
        add_submenu_page(
            parent_slug: 'nibwp-dashboard',
            page_title: __('Dashboard', 'nibwp'),
            menu_title: __('Dashboard', 'nibwp'),
            capability: 'manage_options',
            menu_slug: 'nibwp-dashboard',
            callback: 'nibwp_render_dashboard_page',
        );
    } else {
        // No top-level row, but the page still has to resolve for anyone
        // arriving on a shared link.
        add_submenu_page(
            parent_slug: '',
            page_title: __('Dashboard', 'nibwp'),
            menu_title: __('Dashboard', 'nibwp'),
            capability: 'manage_options',
            menu_slug: 'nibwp-dashboard',
            callback: 'nibwp_render_dashboard_page',
        );
    }

    // Connect / Configuration.
    add_submenu_page(
        parent_slug: $nibwp_parent('nibwp-connect'),
        page_title: __('Connect', 'nibwp'),
        menu_title: __('Connect', 'nibwp'),
        capability: 'manage_options',
        menu_slug: 'nibwp-connect',
        callback: 'nibwp_render_connect_page',
    );

    // Integrations & Skills.
    add_submenu_page(
        parent_slug: $nibwp_parent('nibwp-integrations'),
        page_title: __('Integrations', 'nibwp'),
        menu_title: __('Integrations', 'nibwp'),
        capability: 'manage_options',
        menu_slug: 'nibwp-integrations',
        callback: 'nibwp_render_integrations_page',
    );

    // AI Abilities.
    add_submenu_page(
        parent_slug: $nibwp_parent('nibwp'),
        page_title: __('AI Abilities', 'nibwp'),
        menu_title: __('AI Abilities', 'nibwp'),
        capability: 'manage_options',
        menu_slug: 'nibwp',
        callback: 'nibwp_render_settings_page',
    );

    // Skills — sits directly under AI Abilities. Only registers when the
    // skills-page renderer is present (shipped by the standalone Pro plugin)
    // OR at least one skill manifest is discovered (skill plugins register
    // additional roots via `nibwp_skills_roots`).
    if (function_exists('nibwp_render_skills_page')) {
        add_submenu_page(
            parent_slug: $nibwp_parent('nibwp-skills'),
            page_title: __('Skills', 'nibwp'),
            menu_title: __('Skills', 'nibwp'),
            capability: 'manage_options',
            menu_slug: 'nibwp-skills',
            callback: 'nibwp_render_skills_page',
        );
    }

    // Workflows — user/AI-authored operating playbooks. Always visible: Free /
    // unlicensed sites get a locked teaser (preview cards + how-it-works banner +
    // Pro/Bundle CTAs); the page self-gates the editing/abilities.
    if (function_exists('nibwp_render_workflows_page')) {
        add_submenu_page(
            parent_slug: $nibwp_parent('nibwp-workflows'),
            page_title: __('Workflows', 'nibwp'),
            menu_title: __('Workflows', 'nibwp'),
            capability: 'manage_options',
            menu_slug: 'nibwp-workflows',
            callback: 'nibwp_render_workflows_page',
        );
    } elseif (function_exists('nibwp_render_workflows_teaser')) {
        // Copies without Workflows (Free) show what it is, with the Pro offer.
        add_submenu_page(
            $nibwp_parent('nibwp-workflows'),
            __('Workflows', 'nibwp'),
            __('Workflows', 'nibwp') . ' <span style="margin-inline-start:4px;padding:0 5px;border-radius:4px;background:#d97706;color:#fff;font-size:9px;font-weight:700;vertical-align:1px;">PRO</span>',
            'manage_options',
            'nibwp-workflows',
            'nibwp_render_workflows_teaser'
        );
    }

    // Jobs — the outcome-first surface. Tell NIBWP what you want done (a job),
    // run it now or on a schedule, approve any risky steps, read a plain-English
    // report. Backed by skills + workflows; the AI machinery stays hidden.
    if (function_exists('nibwp_render_jobs_page')) {
        add_submenu_page(
            parent_slug: $nibwp_parent('nibwp-jobs'),
            page_title: __('Jobs', 'nibwp'),
            menu_title: __('Jobs', 'nibwp'),
            capability: 'manage_options',
            menu_slug: 'nibwp-jobs',
            callback: 'nibwp_render_jobs_page',
        );
    }

    // @nibwp:premium-start
    // Figma — sits right under Jobs, but only once the integration is activated
    // (toggled on + licensed). Otherwise it stays a hidden page so the connect
    // lightbox's "Open Figma library" link and direct URLs still resolve.
    if (function_exists('nibwp_figma_render_page')) {
        $nibwp_figma_visible = nibwp_figma_unlocked()
            && function_exists('nibwp_is_integration_enabled')
            && nibwp_is_integration_enabled('figma');
        add_submenu_page(
            parent_slug: $nibwp_figma_visible ? $nibwp_parent('nibwp-figma') : '',
            page_title: __('Figma', 'nibwp'),
            menu_title: __('Figma', 'nibwp'),
            capability: 'manage_options',
            menu_slug: 'nibwp-figma',
            callback: 'nibwp_figma_render_page',
        );
    }

    // paper.design — same treatment as Figma: visible once the integration is
    // activated, and a hidden page otherwise so the Integrations card's Connect
    // link still lands somewhere.
    if (function_exists('nibwp_paper_render_page')) {
        $nibwp_paper_visible = nibwp_paper_unlocked()
            && function_exists('nibwp_is_integration_enabled')
            && nibwp_is_integration_enabled('paper');
        add_submenu_page(
            parent_slug: $nibwp_paper_visible ? $nibwp_parent('nibwp-paper') : '',
            page_title: __('Paper.design', 'nibwp'),
            menu_title: __('Paper.design', 'nibwp'),
            capability: 'manage_options',
            menu_slug: 'nibwp-paper',
            callback: 'nibwp_paper_render_page',
        );
    }
    // @nibwp:premium-end

    // Memory.
    add_submenu_page(
        parent_slug: $nibwp_parent('nibwp-memory'),
        page_title: __('Memory', 'nibwp'),
        menu_title: __('Memory', 'nibwp'),
        capability: 'manage_options',
        menu_slug: 'nibwp-memory',
        callback: 'nibwp_render_memory_page',
    );

    // History (was the Audit Log; the old address redirects, see history-page.php).
    add_submenu_page(
        parent_slug: $nibwp_parent('nibwp-history'),
        page_title: __('History', 'nibwp'),
        menu_title: __('History', 'nibwp'),
        capability: 'manage_options',
        menu_slug: 'nibwp-history',
        callback: 'nibwp_render_history_page',
    );

    // Sandbox.
    add_submenu_page(
        parent_slug: $nibwp_parent('nibwp-sandbox'),
        page_title: __('Sandbox', 'nibwp'),
        menu_title: __('Sandbox', 'nibwp'),
        capability: 'manage_options',
        menu_slug: 'nibwp-sandbox',
        callback: 'nibwp_render_sandbox_page',
    );

    // How To (interactive walkthrough) — hidden from WP submenu; reachable via topbar button.
    add_submenu_page(
        parent_slug: null,
        page_title: __('How To', 'nibwp'),
        menu_title: __('How To', 'nibwp'),
        capability: 'manage_options',
        menu_slug: 'nibwp-how-to',
        callback: 'nibwp_render_how_to_page',
    );

    // Status & diagnostics.
    add_submenu_page(
        parent_slug: $nibwp_parent('nibwp-status'),
        page_title: __('Status', 'nibwp'),
        menu_title: __('Status', 'nibwp'),
        capability: 'manage_options',
        menu_slug: 'nibwp-status',
        callback: 'nibwp_render_status_page',
    );

    // User access — who sees NIBWP in wp-admin. Pro-only, and registered on the
    // same terms as License so the Free build never shows it.
    if (
        defined('NIBWP_LICENSE_CLIENT_LOADED')
        && function_exists('nibwp_render_user_access_page')
        && function_exists('nibwp_user_access_available')
        && nibwp_user_access_available()
    ) {
        add_submenu_page(
            parent_slug: $nibwp_parent('nibwp-user-access'),
            page_title: __('User access', 'nibwp'),
            menu_title: __('User access', 'nibwp'),
            capability: 'manage_options',
            menu_slug: 'nibwp-user-access',
            callback: 'nibwp_render_user_access_page',
        );
    }

    // Settings.
    add_submenu_page(
        parent_slug: $nibwp_parent('nibwp-settings'),
        page_title: __('Settings', 'nibwp'),
        menu_title: __('Settings', 'nibwp'),
        capability: 'manage_options',
        menu_slug: 'nibwp-settings',
        callback: 'nibwp_render_settings_page_view',
    );

    // Affiliate program — directly below Settings. The menu ITEM disappears
    // once the user dismisses it, or if nibwp.com reports the program as
    // paused; the page itself stays registered either way, so a dismissal is
    // reversible instead of being a door that locks behind you.
    if (function_exists('nibwp_render_affiliate_page')) {
        add_submenu_page(
            parent_slug: nibwp_affiliate_visible() ? $nibwp_parent('nibwp-affiliate') : '',
            page_title: __('Affiliate Program', 'nibwp'),
            menu_title: nibwp_affiliate_menu_label(),
            capability: 'manage_options',
            menu_slug: 'nibwp-affiliate',
            callback: 'nibwp_render_affiliate_page',
        );
    }

    // License submenu — registered only when the license client is loaded.
    // In the Free wp.org build, the license client + UI are stripped, so this
    // menu does not appear. The standalone Pro plugin (and Skill plugins)
    // each ship the license client and re-register this menu.
    if (defined('NIBWP_LICENSE_CLIENT_LOADED') && function_exists('nibwp_render_license_page')) {
        add_submenu_page(
            parent_slug: $nibwp_parent('nibwp-license'),
            page_title: __('License', 'nibwp'),
            menu_title: function_exists('nibwp_is_pro') && nibwp_is_pro()
                ? __('License', 'nibwp')
                : __('License', 'nibwp'),
            capability: 'manage_options',
            menu_slug: 'nibwp-license',
            callback: 'nibwp_render_license_page',
        );
    }
});

// @nibwp:premium-start
/**
 * Monorepo dev / Pro-bundled fallback for the License page. This entire block
 * is stripped from the wp.org Free build (see build/build-free.sh sed range).
 *
 * The real license-page.php (paid plugins) defines nibwp_render_license_page()
 * earlier, so this stub never runs in production. It exists so monorepo dev
 * boxes without an active license can still see the page if menu registration
 * is forced.
 */
if (!function_exists('nibwp_render_license_page')) {
    function nibwp_render_license_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        nibwp_render_admin_header();
        $pricing_url = nibwp_pricing_url();
        ?>
        <div class="wrap nibwp-wrap">
            <div class="nibwp-page-header">
                <div>
                    <h1><?php esc_html_e('License', 'nibwp'); ?></h1>
                    <p class="nibwp-subtitle"><?php esc_html_e('Unlock premium integrations, toolkits, and skills.', 'nibwp'); ?></p>
                </div>
            </div>

            <div class="nibwp-license-tab">
                <!-- HERO: identical visual to the Pro version so users see one consistent page -->
                <div class="nibwp-license-hero is-none">
                    <div class="nibwp-license-hero__status">
                        <span class="nibwp-license-hero__dot"></span>
                        <strong><?php esc_html_e('Have a license? Activate it.', 'nibwp'); ?></strong>
                        <span><?php esc_html_e('Paste your key below to unlock NIBWP Pro on this site.', 'nibwp'); ?></span>
                    </div>

                    <div class="nibwp-license-hero__form">
                        <label for="nibwp-license-paste-input" class="screen-reader-text">
                            <?php esc_html_e('License key', 'nibwp'); ?>
                        </label>
                        <input type="text"
                               id="nibwp-license-paste-input"
                               class="nibwp-license-hero__input"
                               placeholder="<?php esc_attr_e('Paste your license key here', 'nibwp'); ?>"
                               spellcheck="false"
                               autocomplete="off" />
                        <button type="button"
                                class="button button-primary nibwp-license-hero__btn"
                                id="nibwp-license-paste-activate">
                            <?php esc_html_e('Activate', 'nibwp'); ?>
                        </button>
                    </div>

                    <p class="nibwp-license-paste-msg" id="nibwp-license-paste-msg" hidden></p>

                    <p class="nibwp-license-hero__hint">
                        <?php esc_html_e('Don\'t have a license yet?', 'nibwp'); ?>
                        <a href="<?php echo esc_url($pricing_url); ?>" target="_blank" rel="noopener">
                            <?php esc_html_e('Unlock NibWP Pro', 'nibwp'); ?> <span class="nw-rtl-flip" aria-hidden="true">→</span>
                        </a>
                    </p>
                </div>

                <?php nibwp_render_pricing_grid(); ?>
            </div>

            <script>
            // Free build: the Activate button can't actually contact the license
            // server because premium/license.php (REST routes, JS handlers) is
            // not shipped. Show an inline guidance message instead.
            (function () {
                var btn = document.getElementById('nibwp-license-paste-activate');
                var msg = document.getElementById('nibwp-license-paste-msg');
                var input = document.getElementById('nibwp-license-paste-input');
                if (!btn || !msg || !input) return;
                btn.addEventListener('click', function () {
                    var key = (input.value || '').trim();
                    msg.hidden = false;
                    if (!key) {
                        msg.className = 'nibwp-license-paste-msg is-error';
                        msg.textContent = <?php echo wp_json_encode(__('Paste your license key first.', 'nibwp')); ?>;
                        return;
                    }
                    msg.className = 'nibwp-license-paste-msg is-info';
                    msg.innerHTML = <?php echo wp_json_encode(__('Key recorded. To activate, download and install the NIBWP Pro build from your nibwp.com account — your key will activate automatically on the first admin load.', 'nibwp')); ?>;
                });
            })();
            </script>
        </div>
        <?php
        nibwp_render_admin_footer();
    }
}
// @nibwp:premium-end

$is_enabled = nibwp_is_enabled();

// Switched off (or the site moved): answer at the MCP address with what to do,
// instead of WordPress's bare "no route", which tells a connecting assistant
// and its user nothing.
if (!$is_enabled) {
    add_action('rest_api_init', 'nibwp_register_switched_off_endpoint', 99);
}

if (!$is_enabled && nibwp_is_domain_mismatch()) {
    add_action('admin_notices', static function () {
        if (function_exists('nibwp_user_access_shows_notices') && !nibwp_user_access_shows_notices()) {
            return;
        }

        /** @var string $locked */
        $locked = get_option('nibwp_ai_abilities_domain', default_value: '');

        // A notice that only describes the problem leaves the reader hunting
        // for a switch. The button is the whole point: moving a site is the
        // ordinary cause, and confirming it was you is one click.
        $message = '<p>' . sprintf(
            /* translators: 1: domain abilities were enabled on, 2: domain the site answers on now */
            esc_html__(
                'NIBWP AI abilities are switched off because this site has moved. They were enabled on %1$s and it now answers on %2$s. Connected assistants can still sign in, but nothing they ask for will run until abilities are on for this address.',
                'nibwp',
            ),
            '<code>' . esc_html($locked !== '' ? $locked : __('another address', 'nibwp')) . '</code>',
            '<code>' . esc_html((string) wp_parse_url(home_url(), PHP_URL_HOST)) . '</code>',
        ) . '</p><p>' . nibwp_relock_domain_button() . '</p>';

        wp_admin_notice(
            $message,
            ['type' => 'warning', 'dismissible' => true, 'paragraph_wrap' => false],
        );
    });
}

if ($is_enabled) {
    // Brand the default MCP server. Usage instructions are returned from the
    // discover-abilities tool instead of the initialize handshake.
    add_filter('mcp_adapter_default_server_config', static function (mixed $config): mixed {
        if (!is_array($config)) {
            return $config;
        }
        $config['server_id'] = 'nibwp';
        $config['server_route'] = 'nibwp';
        $config['server_name'] = 'NIBWP';
        return $config;
    });

    // Register a legacy alias server at the old slug so configs that still point at
    // /wp-json/mcp/mcp-adapter-default-server keep working after the rename.
    add_action('mcp_adapter_init', callback: 'nibwp_register_legacy_mcp_server', priority: 20);

    // Initialize bundled MCP Adapter — its default server exposes our abilities automatically.
    if (!nibwp_initialize_mcp_adapter()) {
        $is_enabled = false;
    }
}

/**
 * Register a legacy alias of the canonical NIBWP MCP server at the pre-rename slug.
 *
 * The canonical server is registered under `/mcp/nibwp`. Older client configs may still
 * point at `/mcp/mcp-adapter-default-server` from before the rename — this alias keeps them
 * working with identical behavior (same tools, same auto-discovered resources and prompts).
 */
function nibwp_register_legacy_mcp_server(mixed $adapter): void
{
    if (!$adapter instanceof \WP\MCP\Core\McpAdapter) {
        return;
    }

    if ($adapter->get_server('nibwp') === null) {
        return;
    }

    $adapter->create_server(
        'mcp-adapter-default-server',
        'mcp',
        'mcp-adapter-default-server',
        'NIBWP (legacy alias)',
        'Legacy alias for the NIBWP MCP server. New client configurations should use /wp-json/mcp/nibwp.',
        'v1.0.0',
        [\WP\MCP\Transport\HttpTransport::class],
        \WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
        \WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
        // Filtered rather than listed outright. A server that names an ability
        // nothing registered logs a "not found" notice per lookup and then
        // advertises a tool that cannot be called — worse for a client than a
        // shorter list. The registration above should mean all three are
        // present; this is what stops a future timing change from becoming
        // dead entries in a tool list.
        nibwp_registered_only([
            'mcp-adapter/discover-abilities',
            'mcp-adapter/get-ability-info',
            'mcp-adapter/execute-ability',
        ]),
        nibwp_discover_public_abilities('resource'),
        nibwp_discover_public_abilities('prompt'),
    );
}

/**
 * Keep only the abilities that are actually registered.
 *
 * @param list<string> $names
 * @return list<string>
 */
function nibwp_registered_only(array $names): array
{
    return array_values(array_filter($names, 'nibwp_has_ability'));
}

/**
 * Replicate DefaultServerFactory::discover_abilities_by_type for reuse on the legacy alias.
 *
 * @return list<string>
 */
function nibwp_discover_public_abilities(string $type): array
{
    if (!function_exists('wp_get_abilities')) {
        return [];
    }

    $abilities = wp_get_abilities();
    $filtered = [];
    foreach ($abilities as $ability) {
        $meta = $ability->get_meta();
        if (!($meta['mcp']['public'] ?? false)) {
            continue;
        }
        $ability_type = (string) ($meta['mcp']['type'] ?? 'tool');
        if ($ability_type !== $type) {
            continue;
        }
        $filtered[] = $ability->get_name();
    }

    return $filtered;
}

if ($is_enabled) {
    // The `mcp-adapter/execute-ability` dispatcher wraps every ability return in
    // `{ success: true, data: <inner> }`. When the inner value is itself
    // `{ success: false, error: "..." }` the outer `success: true` masks a real
    // logical failure, and agents that check the top-level flag — a very
    // reasonable default — silently march past the error. Unwrap that shape
    // here so the adapter's backward-compat path (ToolsHandler) turns it into a
    // proper `isError: true` CallToolResult.
    //
    // ToolsHandler::create_error_result flattens the response to a bare
    // `content: [text(error)], structuredContent: null, isError: true` — every
    // sibling field on the ability's return is discarded. Validators attach
    // structured repair hints (`invalid_values`, `unknown_properties`,
    // `collision_paths`, `suggested_name`, `failed_paths`, `overwritten_paths`,
    // `errors`, `schemas`, `style_errors`, `dynamic_tag_errors`, `dropped_keys`,
    // `schema`, …) that the agent needs to self-correct without a
    // round-trip — so embed whatever else the ability returned as a JSON
    // suffix on the error message. The suffix rides inside the string and
    // survives the downstream flatten.
    add_filter(
        'mcp_adapter_tool_call_result',
        static function (mixed $result, array $args, string $tool_name): mixed {
            // Tool names are MCP-sanitized from ability slugs — `/` becomes `-`.
            if ($tool_name !== 'mcp-adapter-execute-ability') {
                return $result;
            }
            if (!is_array($result) || ($result['success'] ?? null) !== true) {
                return $result;
            }
            /** @var array<array-key, mixed>|null $data */
            $data = $result['data'] ?? null;
            if (!is_array($data) || ($data['success'] ?? null) !== false) {
                return $result;
            }
            /** @var string|null $error */
            $error = $data['error'] ?? null;
            if (!is_string($error) || trim($error) === '') {
                return $result;
            }

            $detail = $data;
            unset($detail['success'], $detail['error']);
            if ($detail !== []) {
                $encoded = wp_json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($encoded)) {
                    $data['error'] = $error . "\n\nStructured detail (JSON):\n" . $encoded;
                }
            }

            return $data;
        },
        priority: 10,
        accepted_args: 3,
    );

    // Fix empty "properties" in JSON Schema: PHP json_encode outputs [] instead of {}.
    // MCP clients reject tools with invalid schemas, so we fix this in the REST response.
    add_filter('rest_pre_echo_response', static function (mixed $result): mixed {
        if (!is_array($result)) {
            return $result;
        }
        /** @var \stdClass|null $resultObj */
        $resultObj = $result['result'] ?? null;
        if (!$resultObj instanceof \stdClass) {
            return $result;
        }
        /** @var list<array<string, mixed>>|null $tools */
        $tools = $resultObj->tools ?? null;
        if (!is_array($tools)) {
            return $result;
        }
        foreach ($tools as &$tool) {
            foreach (['inputSchema', 'outputSchema'] as $key) {
                /** @var array<string, mixed>|null $schema */
                $schema = $tool[$key] ?? null;
                if (!is_array($schema) || ($schema['properties'] ?? null) !== []) {
                    continue;
                }
                $schema['properties'] = new \stdClass();
                $tool[$key] = $schema;
            }
        }
        $resultObj->tools = $tools;
        return $result;
    });

    // Admin bar indicator when MCP is active.
    add_action(
        'admin_bar_menu',
        static function (\WP_Admin_Bar $wp_admin_bar) {
            if (!current_user_can('manage_options')) {
                return;
            }
            if (function_exists('nibwp_user_access_shows_chip') && !nibwp_user_access_shows_chip()) {
                return;
            }

            $wp_admin_bar->add_node([
                'id' => 'nibwp-mcp-status',
                'title' => esc_html__('NIBWP ON', 'nibwp'),
                'href' => admin_url('admin.php?page=nibwp-dashboard'),
                'meta' => ['class' => 'nibwp-mcp-on'],
            ]);
        },
        priority: 999,
    );

    add_action('admin_head', static function () {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (function_exists('nibwp_user_access_shows_chip') && !nibwp_user_access_shows_chip()) {
            return;
        }

        echo
            '<style>#wp-admin-bar-nibwp-mcp-status > .ab-item { background:#ff904d !important; color:#fff !important; }</style>'
        ;
    });

    add_action('wp_head', static function () {
        if (function_exists('nibwp_user_access_shows_chip') && !nibwp_user_access_shows_chip()) {
            return;
        }
        if (current_user_can('manage_options') && is_admin_bar_showing()) {
            echo
                '<style>#wp-admin-bar-nibwp-mcp-status > .ab-item { background:#ff904d !important; color:#fff !important; }</style>'
            ;
        }
    });

    // Info notice if the standalone MCP Adapter plugin is still active.
    if (function_exists('is_plugin_active') && is_plugin_active('mcp-adapter/mcp-adapter.php')) {
        add_action('admin_notices', static function () {
            if (function_exists('nibwp_user_access_shows_notices') && !nibwp_user_access_shows_notices()) {
                return;
            }

            wp_admin_notice(
                esc_html__(
                    'NIBWP bundles the MCP Adapter. You can safely deactivate the standalone MCP Adapter plugin.',
                    'nibwp',
                ),
                [
                    'type' => 'info',
                    'dismissible' => true,
                ],
            );
        });
    }

    // Register ability categories.
    add_action('wp_abilities_api_categories_init', static function () {
        wp_register_ability_category('code-execution', [
            'label' => __('Code Execution', 'nibwp'),
            'description' => __('Abilities that execute code on the WordPress server.', 'nibwp'),
        ]);

        wp_register_ability_category('filesystem', [
            'label' => __('Filesystem', 'nibwp'),
            'description' => __('Server filesystem operations.', 'nibwp'),
        ]);

        wp_register_ability_category('visual', [
            'label' => __('Visual workspace', 'nibwp'),
            'description' => __('Driving and reading real pages in a browser tab the user is watching.', 'nibwp'),
        ]);

        wp_register_ability_category('design', [
            'label' => __('Design', 'nibwp'),
            'description' => __('Deciding how this site should look, before anything is built.', 'nibwp'),
        ]);

        if (! nibwp_has_ability_category('mcp-adapter')) {
            wp_register_ability_category('mcp-adapter', [
                'label' => __('MCP Adapter', 'nibwp'),
                'description' => __('Meta-abilities for MCP protocol bridging.', 'nibwp'),
            ]);
        }

        wp_register_ability_category('elementor', [
            'label' => __('Elementor', 'nibwp'),
            'description' => __('Elementor page builder abilities.', 'nibwp'),
        ]);

        wp_register_ability_category('bricks', [
            'label' => __('Bricks', 'nibwp'),
            'description' => __('Bricks builder abilities.', 'nibwp'),
        ]);

        wp_register_ability_category('custom-fields', [
            'label' => __('Custom Fields', 'nibwp'),
            'description' => __('Custom field and content type management.', 'nibwp'),
        ]);

        wp_register_ability_category('memory', [
            'label' => __('Memory', 'nibwp'),
            'description' => __('Cross-session memory for AI agents.', 'nibwp'),
        ]);

        wp_register_ability_category('wordpress', [
            'label' => __('WordPress', 'nibwp'),
            'description' => __('Core WordPress content and site management.', 'nibwp'),
        ]);

        wp_register_ability_category('woocommerce', [
            'label' => __('WooCommerce', 'nibwp'),
            'description' => __('WooCommerce store management abilities.', 'nibwp'),
        ]);

        wp_register_ability_category('seo', [
            'label' => __('SEO', 'nibwp'),
            'description' => __('SEO plugin integrations (Yoast, Rank Math, AIOSEO).', 'nibwp'),
        ]);

        wp_register_ability_category('acss', [
            'label' => __('AutomaticCSS', 'nibwp'),
            'description' => __('AutomaticCSS framework variables, classes, and CSS regeneration.', 'nibwp'),
        ]);

        wp_register_ability_category('content', [
            'label' => __('Content', 'nibwp'),
            'description' => __('Content planning, scheduling, fetching, and rewriting.', 'nibwp'),
        ]);

        wp_register_ability_category('automaticcss', [
            'label' => __('Automatic.css', 'nibwp'),
            'description' => __('AutomaticCSS utility framework management.', 'nibwp'),
        ]);

        wp_register_ability_category('etchwp', [
            'label' => __('EtchWP', 'nibwp'),
            'description' => __('EtchWP unified development environment abilities.', 'nibwp'),
        ]);

        wp_register_ability_category('etchedy', [
            'label' => __('Etchedy', 'nibwp'),
            'description' => __('Etchedy component library — browse, save, edit, move and reuse components.', 'nibwp'),
        ]);

        wp_register_ability_category('bricksed', [
            'label' => __('Bricksed', 'nibwp'),
            'description' => __('Bricksed component library for Bricks — browse, save, edit, move and reuse components.', 'nibwp'),
        ]);

        wp_register_ability_category('etchwp-pro', [
            'label' => __('EtchWP Pro', 'nibwp'),
            'description' => __('Premium skill pack — image / HTML / Figma → EtchWP atomic components.', 'nibwp'),
        ]);

        wp_register_ability_category('acss-pro', [
            'label' => __('ACSS Pro', 'nibwp'),
            'description' => __('Premium skill pack — screenshot / HTML / URL → working Automatic.css configuration (palette, type ramp, space ramp, breakpoints) with WCAG contrast + modular scale validation.', 'nibwp'),
        ]);

        wp_register_ability_category('bricks-pro', [
            'label' => __('Bricks Pro', 'nibwp'),
            'description' => __('Premium skill pack — HTML / URL / image / Figma → validated Bricks template with element whitelist, global classes, ACSS tokens, query loops, dynamic data, native form / video elements, and per-breakpoint settings.', 'nibwp'),
        ]);

        wp_register_ability_category('security', [
            'label' => __('Security & Maintenance', 'nibwp'),
            'description' => __('Security scanning, malware detection, file repair, database cleanup, and site hardening.', 'nibwp'),
        ]);

        wp_register_ability_category('migration', [
            'label' => __('Migration', 'nibwp'),
            'description' => __('Export, import, clone, and migrate WordPress content and settings.', 'nibwp'),
        ]);

        wp_register_ability_category('notifications', [
            'label' => __('Notifications', 'nibwp'),
            'description' => __('Email, SMS, webhooks, and notification management with Twilio integration.', 'nibwp'),
        ]);

        // NIBWP meta abilities — skill playbook loader, marketplace helpers,
        // anything that doesn't belong to a specific integration / toolkit
        // category lives here. WP rejects ability registration with an
        // unregistered category, so this MUST exist before any ability under
        // category 'nibwp' tries to register.
        wp_register_ability_category('nibwp', [
            'label' => __('NIBWP', 'nibwp'),
            'description' => __('NIBWP meta abilities — skills marketplace, playbook loader, feedback.', 'nibwp'),
        ]);

        // Premium integration categories. Each integration ability file in
        // includes/premium/integrations/ declares a `'category'` on its
        // wp_register_ability() calls — without the matching category
        // registered here, WP rejects the ability silently. Add new
        // categories below whenever a new integration ships.
        foreach ([
            // Namespaced deliberately. Ninja Forms registers a bare `forms`
            // category WITHOUT checking whether one exists, so sharing the
            // slug produced a "already registered" notice on every request.
            // Relying on ITS registration instead would be worse: deactivating
            // Ninja Forms would take the category with it and silently
            // unregister every form ability we own.
            'nibwp-forms'   => ['Forms', 'Form plugins (Gravity, WPForms, Fluent, CF7, Ninja, Formidable, Forminator, Happy, JetFormBuilder, WS Form, Bit Form).'],
            'crm'           => ['CRM', 'CRM plugins (FluentCRM, Groundhogg, Mailchimp connector, etc.).'],
            'ecommerce'     => ['E-commerce', 'WooCommerce add-ons, FluentCart, Easy Digital Downloads.'],
            'affiliate'     => ['Affiliate', 'Affiliate program managers (FluentAffiliate, AffiliateWP).'],
            'directory'     => ['Directory', 'Business directory + classifieds plugins (Directorist, GeoDirectory).'],
            'events'        => ['Events', 'Event calendar / booking integrations.'],
            'community'     => ['Community', 'BuddyPress / bbPress / membership community.'],
            'lms'           => ['LMS', 'Learning management systems (LearnDash, LifterLMS, TutorLMS).'],
            'membership'    => ['Membership', 'Paid memberships (MemberPress, Restrict Content Pro).'],
            'donations'     => ['Donations', 'GiveWP and other donation managers.'],
            'wp-job-manager'=> ['WP Job Manager', 'WP Job Manager jobs / resumes / applications.'],
            'multilingual'  => ['Multilingual', 'Translation plugins (TranslatePress, WPML, Polylang).'],
            'utilities'     => ['Utilities', 'Generic utility plugins (Redirection, TablePress, etc.).'],
            'email'         => ['Email', 'Email delivery / SMTP (FluentSMTP and friends).'],
            'divi'          => ['Divi', 'Divi theme + Builder.'],
            'generatepress' => ['GeneratePress', 'GeneratePress theme + GP Premium.'],
            'kadence'       => ['Kadence', 'Kadence theme + Kadence Blocks.'],
            'voxel'         => ['Voxel', 'Voxel theme — listings, directories, commerce, community.'],
            'breakdance'    => ['Breakdance', 'Breakdance builder — pages, templates, global design. Covers Oxygen 6.'],
            'builderius'    => ['Builderius', 'Builderius builder — templates, components, design tokens.'],
            'mosaic'        => ['Mosaic', 'Mosaic theme builder — pages, templates, components, classes.'],
        ] as $slug => [$label, $desc]) {
            if (! nibwp_has_ability_category($slug)) {
                wp_register_ability_category($slug, [
                    'label'       => $label,
                    'description' => $desc,
                ]);
            }
        }

        // Skill packs use their skill id as the ability category (e.g.
        // 'tutorlms-builder', 'seo-pro'). Register one category per discovered
        // skill so any new skill works without editing this list.
        if (function_exists('nibwp_skills_discover')) {
            foreach (nibwp_skills_discover() as $skill_id => $manifest) {
                if (! nibwp_has_ability_category((string) $skill_id)) {
                    wp_register_ability_category((string) $skill_id, [
                        'label'       => (string) ($manifest['name'] ?? $skill_id),
                        'description' => (string) ($manifest['tagline'] ?? ($manifest['description'] ?? '')),
                    ]);
                }
            }
        }
    });

    // Register abilities.
    //
    // The Free build loads only the abilities that ship in includes/abilities/:
    // core file ops, execute-php, memory, wordpress-core, and WooCommerce.
    // ACF and every other plugin integration is Pro — see includes/premium/
    // bootstrap.php, which hooks the same `wp_abilities_api_init` action at
    // priority 20 and loads premium integrations + toolkits when both:
    //   • the premium/ directory ships (Pro build only)
    //   • the user has an active Pro / Bundle / matching skill license
    add_action('wp_abilities_api_init', static function () {
        // ── The adapter's own core abilities, registered on time ────────────
        //
        // The bundled MCP Adapter registers get-ability-info and
        // execute-ability on this very hook — but it only SUBSCRIBES to the
        // hook from McpAdapter::maybe_create_default_server(), which runs from
        // init(), which is hooked to rest_api_init priority 15.
        //
        // WordPress 6.9 fires wp_abilities_api_init lazily, the first time
        // anything touches the abilities registry (WP_Abilities_Registry::
        // get_instance()). NIBWP touches it long before rest_api_init, so by
        // the time the adapter subscribes this hook has already fired and its
        // listener never runs. The two abilities are then missing for the rest
        // of the request, and every server that names them — the adapter's own
        // default server and our legacy alias both do — logs
        // "Ability ... not found" once per lookup.
        //
        // discover-abilities never showed the symptom only because NIBWP
        // registers its own replacement a few lines below.
        //
        // Registered here through the adapter's OWN classes rather than a copy
        // of their definitions: a duplicated schema would drift from the
        // vendored adapter on its next update, and these two are the execution
        // path for every tool call an agent makes.
        foreach ([
            'mcp-adapter/get-ability-info' => '\\WP\\MCP\\Abilities\\GetAbilityInfoAbility',
            'mcp-adapter/execute-ability'  => '\\WP\\MCP\\Abilities\\ExecuteAbilityAbility',
        ] as $nibwp_ability => $nibwp_class) {
            if (nibwp_has_ability($nibwp_ability)) {
                continue;
            }
            if (!class_exists($nibwp_class) || !method_exists($nibwp_class, 'register')) {
                continue;
            }

            // The adapter's register() calls wp_register_ability() directly and
            // returns void, so a failure surfaces as the ability still being
            // absent rather than as a return value. Nothing else to check.
            $nibwp_class::register();
        }

        $dir = __DIR__ . '/includes/abilities/';

        // Safe read-only abilities (Free, wp.org-shipped).
        require_once $dir . 'read-file.php';
        require_once $dir . 'list-directory.php';
        require_once $dir . 'discover-abilities.php';
        require_once $dir . 'find-tools.php';
        require_once $dir . 'load-skill-playbook.php';
        require_once $dir . 'load-integration-playbook.php';
        require_once $dir . 'preferences.php';
        require_once $dir . 'templates.php';
        require_once $dir . 'skill-preflight.php';
        require_once $dir . 'multi-execute.php';
        require_once $dir . 'read-audit-log.php';
        require_once $dir . 'history.php';

        // Memory — Free, always available.
        require_once $dir . 'memory.php';

        // Visual workspace — the agent drives a browser tab the user is watching.
        if (function_exists('nibwp_visual_register_abilities')) {
            nibwp_visual_register_abilities();
        }

        // Agent Studio — requests the person sends from the Studio screen.
        if (function_exists('nibwp_studio_register_abilities')) {
            nibwp_studio_register_abilities();
        }

        // WordPress core abilities (posts/terms/users/media/options/menus CRUD) — Free.
        require_once $dir . 'wordpress-core.php';
        // Plugins, themes and updates — Free.
        require_once $dir . 'wordpress-extensions.php';

        // WooCommerce — only third-party integration that ships in Free.
        if (
            class_exists('WooCommerce')
            && function_exists('nibwp_is_integration_enabled')
            && nibwp_is_integration_enabled('woocommerce')
        ) {
            require_once $dir . 'woocommerce.php';
            require_once $dir . 'woocommerce-manage.php';
        }

        // Skill packs (auto-discover; gated by entitlements via skills/registry.php).
        if (function_exists('nibwp_skills_load_abilities')) {
            nibwp_skills_load_abilities();
        }
    });
}

// Sandbox + sandbox-loader live in the Pro plugin (nibwp-pro). When Pro is
// installed alongside, it owns NIBWP_SANDBOX_DIR creation and sandbox loading.
