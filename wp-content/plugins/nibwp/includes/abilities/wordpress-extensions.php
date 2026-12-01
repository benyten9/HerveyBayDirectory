<?php

declare(strict_types=1);

/**
 * Abilities: plugins, themes and updates — the everyday site-admin jobs.
 *
 * Install, activate, deactivate, update and delete plugins and themes, and
 * list what has an update waiting. Everything goes through WordPress's own
 * functions and upgraders, under the same capabilities wp-admin asks for, so
 * an AI tool can do no more here than the user it connects as.
 *
 * History records activation changes (and can undo them); on Pro the safety
 * net keeps a restore point and checks the site after each of these calls.
 * NibWP itself can't be switched off from here.
 */

if (!defined('ABSPATH')) {
    exit();
}

/* -------------------------------------------------------------- helpers -- */

function nibwp_wpx_admin_includes(): void
{
    foreach (['plugin.php', 'file.php', 'misc.php', 'theme.php', 'plugin-install.php', 'theme-install.php', 'update.php', 'class-wp-upgrader.php'] as $f) {
        require_once ABSPATH . 'wp-admin/includes/' . $f;
    }
}

/**
 * A plugin's file from what the AI gave: "akismet/akismet.php", the folder
 * slug "akismet", or the plugin's name.
 */
function nibwp_wpx_plugin_file(string $given): ?string
{
    nibwp_wpx_admin_includes();
    $given = trim($given);
    if ($given === '') {
        return null;
    }
    $all = get_plugins();
    if (isset($all[$given])) {
        return $given;
    }
    $low = strtolower($given);
    foreach ($all as $file => $data) {
        $slug = strtolower(str_contains($file, '/') ? dirname($file) : basename($file, '.php'));
        if ($slug === $low || strtolower((string) ($data['Name'] ?? '')) === $low) {
            return $file;
        }
    }

    return null;
}

/** @return WP_Error */
function nibwp_wpx_no_plugin(string $given): WP_Error
{
    return new WP_Error('nibwp_plugin_not_found', sprintf('No installed plugin matches "%s". Call nibwp/wp-list-plugins for the exact file names.', $given), ['status' => 404]);
}

/** NibWP (Free or Pro) can't be switched off or removed by the AI. */
function nibwp_wpx_is_own_plugin(string $file): bool
{
    $own = [plugin_basename(NIBWP_PLUGIN_FILE)];
    if (defined('NIBWP_PRO_PLUGIN_FILE')) {
        $own[] = plugin_basename(NIBWP_PRO_PLUGIN_FILE);
    }

    return in_array($file, $own, true) || str_starts_with($file, 'nibwp/') || str_starts_with($file, 'nibwp-pro/');
}

/**
 * The filesystem WordPress would install with. A host that needs FTP
 * details can only install from wp-admin, where the owner types them.
 *
 * @return true|WP_Error
 */
function nibwp_wpx_can_write_files()
{
    if (defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS) {
        return new WP_Error('nibwp_file_mods_off', 'This site does not allow installing or updating code (DISALLOW_FILE_MODS is set in wp-config.php). The owner has to change that themselves.', ['status' => 403]);
    }
    nibwp_wpx_admin_includes();
    if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
        return new WP_Error('nibwp_fs_credentials', 'This host needs FTP details to install or update code, which only the owner can enter. Ask them to do this one in wp-admin.', ['status' => 409]);
    }

    return true;
}

function nibwp_wpx_plugin_row(string $file): array
{
    $data = get_plugins()[$file] ?? [];

    return [
        'file' => $file,
        'name' => (string) ($data['Name'] ?? $file),
        'version' => (string) ($data['Version'] ?? ''),
        'active' => is_plugin_active($file),
    ];
}

/* -------------------------------------------------------------- plugins -- */

function nibwp_wp_activate_plugin(array $input)
{
    $file = nibwp_wpx_plugin_file((string) ($input['plugin'] ?? ''));
    if ($file === null) {
        return nibwp_wpx_no_plugin((string) ($input['plugin'] ?? ''));
    }
    if (is_plugin_active($file)) {
        return ['success' => true, 'already' => true, 'plugin' => nibwp_wpx_plugin_row($file)];
    }
    $r = activate_plugin($file);
    if (is_wp_error($r)) {
        return new WP_Error('nibwp_activate_failed', 'WordPress could not activate it: ' . $r->get_error_message(), ['status' => 500]);
    }

    return ['success' => true, 'plugin' => nibwp_wpx_plugin_row($file)];
}

function nibwp_wp_deactivate_plugin(array $input)
{
    $file = nibwp_wpx_plugin_file((string) ($input['plugin'] ?? ''));
    if ($file === null) {
        return nibwp_wpx_no_plugin((string) ($input['plugin'] ?? ''));
    }
    if (nibwp_wpx_is_own_plugin($file)) {
        return new WP_Error('nibwp_own_plugin', 'NibWP is how you reach this site, so it cannot be switched off from here. The owner can do it in wp-admin.', ['status' => 403]);
    }
    if (!is_plugin_active($file)) {
        return ['success' => true, 'already' => true, 'plugin' => nibwp_wpx_plugin_row($file)];
    }
    deactivate_plugins($file);

    return ['success' => !is_plugin_active($file), 'plugin' => nibwp_wpx_plugin_row($file)];
}

function nibwp_wp_delete_plugin(array $input)
{
    $file = nibwp_wpx_plugin_file((string) ($input['plugin'] ?? ''));
    if ($file === null) {
        return nibwp_wpx_no_plugin((string) ($input['plugin'] ?? ''));
    }
    if (nibwp_wpx_is_own_plugin($file)) {
        return new WP_Error('nibwp_own_plugin', 'NibWP cannot remove itself. The owner can do it in wp-admin.', ['status' => 403]);
    }
    if (is_plugin_active($file)) {
        return new WP_Error('nibwp_plugin_active', 'Deactivate it first with nibwp/wp-deactivate-plugin. WordPress only deletes inactive plugins.', ['status' => 409]);
    }
    $ok = nibwp_wpx_can_write_files();
    if (is_wp_error($ok)) {
        return $ok;
    }
    $name = nibwp_wpx_plugin_row($file)['name'];
    $r = delete_plugins([$file]);
    if (is_wp_error($r) || $r !== true) {
        return new WP_Error('nibwp_delete_failed', 'Delete failed: ' . (is_wp_error($r) ? $r->get_error_message() : 'WordPress could not remove the files.'), ['status' => 500]);
    }

    return ['success' => true, 'deleted' => $name, 'file' => $file];
}

/* --------------------------------------------------------------- themes -- */

function nibwp_wpx_theme_row(WP_Theme $t): array
{
    $updates = get_site_transient('update_themes');

    return [
        'stylesheet' => $t->get_stylesheet(),
        'name' => (string) $t->get('Name'),
        'version' => (string) $t->get('Version'),
        'active' => get_stylesheet() === $t->get_stylesheet(),
        'parent' => $t->parent() ? $t->parent()->get_stylesheet() : '',
        'is_parent_of_active' => get_template() === $t->get_stylesheet() && get_stylesheet() !== $t->get_stylesheet(),
        'update' => (string) ($updates->response[$t->get_stylesheet()]['new_version'] ?? ''),
        'block_theme' => method_exists($t, 'is_block_theme') ? $t->is_block_theme() : false,
    ];
}

/** @return WP_Theme|WP_Error */
function nibwp_wpx_theme(string $given)
{
    $given = trim($given);
    $t = wp_get_theme($given);
    if ($given !== '' && $t->exists()) {
        return $t;
    }
    foreach (wp_get_themes() as $theme) {
        if (strtolower((string) $theme->get('Name')) === strtolower($given)) {
            return $theme;
        }
    }

    return new WP_Error('nibwp_theme_not_found', sprintf('No installed theme matches "%s". Call nibwp/wp-list-themes for the exact names.', $given), ['status' => 404]);
}

function nibwp_wp_list_themes(array $input = []): array
{
    nibwp_wpx_admin_includes();

    return ['themes' => array_values(array_map('nibwp_wpx_theme_row', wp_get_themes())), 'active' => get_stylesheet()];
}

function nibwp_wp_activate_theme(array $input)
{
    $t = nibwp_wpx_theme((string) ($input['theme'] ?? ''));
    if (is_wp_error($t)) {
        return $t;
    }
    if (get_stylesheet() === $t->get_stylesheet()) {
        return ['success' => true, 'already' => true, 'theme' => nibwp_wpx_theme_row($t)];
    }
    if ($t->errors()) {
        return new WP_Error('nibwp_theme_broken', 'This theme is broken or incomplete: ' . $t->errors()->get_error_message(), ['status' => 409]);
    }
    $previous = get_stylesheet();
    switch_theme($t->get_stylesheet());

    return ['success' => get_stylesheet() === $t->get_stylesheet(), 'previous' => $previous, 'theme' => nibwp_wpx_theme_row(wp_get_theme())];
}

function nibwp_wp_delete_theme(array $input)
{
    $t = nibwp_wpx_theme((string) ($input['theme'] ?? ''));
    if (is_wp_error($t)) {
        return $t;
    }
    $sheet = $t->get_stylesheet();
    if ($sheet === get_stylesheet() || $sheet === get_template()) {
        return new WP_Error('nibwp_theme_in_use', 'This theme is in use (active, or the parent of the active theme). Switch to another theme first.', ['status' => 409]);
    }
    $ok = nibwp_wpx_can_write_files();
    if (is_wp_error($ok)) {
        return $ok;
    }
    $name = (string) $t->get('Name');
    $r = delete_theme($sheet);
    if (is_wp_error($r) || $r !== true) {
        return new WP_Error('nibwp_delete_failed', 'Delete failed: ' . (is_wp_error($r) ? $r->get_error_message() : 'WordPress could not remove the files.'), ['status' => 500]);
    }

    return ['success' => true, 'deleted' => $name, 'stylesheet' => $sheet];
}

/* -------------------------------------------------------------- updates -- */

function nibwp_wp_list_updates(array $input = []): array
{
    nibwp_wpx_admin_includes();
    if (!empty($input['refresh'])) {
        wp_version_check();
        wp_update_plugins();
        wp_update_themes();
    }
    $core = get_core_updates();
    $core_new = '';
    foreach ((array) $core as $c) {
        if (is_object($c) && ($c->response ?? '') === 'upgrade') {
            $core_new = (string) $c->version;
            break;
        }
    }
    $plugins = [];
    foreach (get_plugin_updates() as $file => $p) {
        $plugins[] = ['file' => $file, 'name' => (string) ($p->Name ?? $file), 'version' => (string) ($p->Version ?? ''), 'new_version' => (string) ($p->update->new_version ?? '')];
    }
    $themes = [];
    foreach (get_theme_updates() as $sheet => $t) {
        $themes[] = ['stylesheet' => (string) $sheet, 'name' => (string) $t->get('Name'), 'version' => (string) $t->get('Version'), 'new_version' => (string) ($t->update['new_version'] ?? '')];
    }

    return [
        'wordpress' => ['version' => get_bloginfo('version'), 'new_version' => $core_new],
        'plugins' => $plugins,
        'themes' => $themes,
        'total' => ($core_new !== '' ? 1 : 0) + count($plugins) + count($themes),
    ];
}

/* ---------------------------------------------------------- registration -- */

$nibwp_wpx = static function (string $name, string $label, string $description, array $props, array $required, string $callback, string $cap, array $ann): void {
    wp_register_ability($name, [
        'label' => $label,
        'description' => $description,
        'category' => 'wordpress',
        'input_schema' => [
            'type' => 'object',
            'properties' => $props === [] ? (object) [] : $props,
            'required' => $required,
            'additionalProperties' => false,
        ] + ($required === [] ? ['default' => []] : []),
        'execute_callback' => $callback,
        'permission_callback' => static fn(): bool => current_user_can($cap),
        'meta' => [
            'show_in_rest' => true,
            'mcp' => ['public' => true],
            'annotations' => $ann + ['readonly' => false, 'destructive' => false, 'idempotent' => true],
        ],
    ]);
};
$plugin_arg = ['plugin' => ['type' => 'string', 'description' => 'Plugin file ("akismet/akismet.php"), folder slug ("akismet") or name, from nibwp/wp-list-plugins.']];
$theme_arg = ['theme' => ['type' => 'string', 'description' => 'Theme folder ("twentytwentyfive") or name, from nibwp/wp-list-themes.']];

$nibwp_wpx('nibwp/wp-activate-plugin', __('Activate Plugin', 'nibwp'), 'Switch on an installed plugin. Undoable from History.', $plugin_arg, ['plugin'], 'nibwp_wp_activate_plugin', 'activate_plugins', []);
$nibwp_wpx('nibwp/wp-deactivate-plugin', __('Deactivate Plugin', 'nibwp'), 'Switch off an active plugin. Its settings and data stay. Undoable from History. NibWP itself cannot be switched off from here.', $plugin_arg, ['plugin'], 'nibwp_wp_deactivate_plugin', 'activate_plugins', []);
$nibwp_wpx('nibwp/wp-delete-plugin', __('Delete Plugin', 'nibwp'), 'Delete an inactive plugin\'s files from the site. This cannot be undone from History; ask the owner first.', $plugin_arg, ['plugin'], 'nibwp_wp_delete_plugin', 'delete_plugins', ['destructive' => true, 'idempotent' => false]);
$nibwp_wpx('nibwp/wp-list-themes', __('List Themes', 'nibwp'), 'Every installed theme: name, version, which one is active, its parent, and any update waiting.', [], [], 'nibwp_wp_list_themes', 'switch_themes', ['readonly' => true]);
$nibwp_wpx('nibwp/wp-activate-theme', __('Activate Theme', 'nibwp'), 'Switch the site to another installed theme. This changes how the whole site looks; ask the owner first. Undoable from History.', $theme_arg, ['theme'], 'nibwp_wp_activate_theme', 'switch_themes', []);
$nibwp_wpx('nibwp/wp-delete-theme', __('Delete Theme', 'nibwp'), 'Delete an installed theme that is not in use. This cannot be undone from History; ask the owner first.', $theme_arg, ['theme'], 'nibwp_wp_delete_theme', 'delete_themes', ['destructive' => true, 'idempotent' => false]);
$nibwp_wpx('nibwp/wp-list-updates', __('List Updates', 'nibwp'), 'What has an update waiting: WordPress itself, plugins and themes, with the version each would go to. refresh: true asks WordPress.org again first.', [
    'refresh' => ['type' => 'boolean', 'description' => 'Check WordPress.org now instead of using the last check.', 'default' => false],
], [], 'nibwp_wp_list_updates', 'update_plugins', ['readonly' => true]);
// Installing and updating code lives in its own file, which the WordPress.org
// build leaves out (that copy installs nothing).
if (file_exists(__DIR__ . '/wordpress-installer.php')) {
    require_once __DIR__ . '/wordpress-installer.php';
}
unset($nibwp_wpx, $plugin_arg, $theme_arg);
