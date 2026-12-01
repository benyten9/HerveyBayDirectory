<?php

declare(strict_types=1);

/**
 * Abilities: install and update plugins and themes from WordPress.org.
 *
 * Required from wordpress-extensions.php, inside its registration scope (it
 * uses $nibwp_wpx, $plugin_arg and $theme_arg from there). Kept apart so the
 * WordPress.org build can leave it out: that copy installs and updates no
 * code. Free and Pro ship it.
 */

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Run one upgrader job quietly and say what happened.
 *
 * @param callable(WP_Upgrader): mixed $job
 * @return array{ok: bool, messages: list<string>, error?: string}
 */
function nibwp_wpx_upgrade(string $class, callable $job): array
{
    $skin = new WP_Ajax_Upgrader_Skin();
    $upgrader = new $class($skin);
    $result = $job($upgrader);
    $messages = array_values(array_filter(array_map('wp_strip_all_tags', (array) $skin->get_upgrade_messages())));
    $error = '';
    if (is_wp_error($result)) {
        $error = $result->get_error_message();
    } elseif (is_wp_error($skin->result)) {
        $error = $skin->result->get_error_message();
    } elseif ($skin->get_errors()->has_errors()) {
        $error = $skin->get_error_messages();
    } elseif ($result === false || $result === null) {
        $error = 'WordPress reported that it could not finish. ' . implode(' ', array_slice($messages, -3));
    }

    return $error === '' ? ['ok' => true, 'messages' => $messages] : ['ok' => false, 'messages' => $messages, 'error' => trim($error)];
}

function nibwp_wp_install_plugin(array $input)
{
    $slug = sanitize_key((string) ($input['slug'] ?? ''));
    if ($slug === '') {
        return new WP_Error('nibwp_no_slug', 'Give the plugin\'s WordPress.org slug, e.g. "contact-form-7".', ['status' => 400]);
    }
    $ok = nibwp_wpx_can_write_files();
    if (is_wp_error($ok)) {
        return $ok;
    }
    $existing = nibwp_wpx_plugin_file($slug);
    if ($existing !== null) {
        return ['success' => true, 'already_installed' => true, 'plugin' => nibwp_wpx_plugin_row($existing), 'next' => 'Already installed. Use nibwp/wp-activate-plugin to switch it on.'];
    }
    $api = plugins_api('plugin_information', ['slug' => $slug, 'fields' => ['sections' => false]]);
    if (is_wp_error($api)) {
        return new WP_Error('nibwp_plugin_unknown', sprintf('WordPress.org has no plugin "%s": %s', $slug, $api->get_error_message()), ['status' => 404]);
    }
    $run = nibwp_wpx_upgrade('Plugin_Upgrader', static fn(WP_Upgrader $u) => $u->install((string) $api->download_link));
    if (!$run['ok']) {
        return new WP_Error('nibwp_install_failed', 'Install failed: ' . $run['error'], ['status' => 500]);
    }
    wp_clean_plugins_cache();
    $file = nibwp_wpx_plugin_file($slug);
    $out = ['success' => true, 'installed' => (string) $api->name, 'version' => (string) $api->version, 'plugin' => $file !== null ? nibwp_wpx_plugin_row($file) : null];
    if (!empty($input['activate']) && $file !== null) {
        $a = activate_plugin($file);
        $out['activated'] = !is_wp_error($a);
        if (is_wp_error($a)) {
            $out['activate_error'] = $a->get_error_message();
        }
        $out['plugin'] = nibwp_wpx_plugin_row($file);
    }

    return $out;
}

function nibwp_wp_update_plugin(array $input)
{
    $file = nibwp_wpx_plugin_file((string) ($input['plugin'] ?? ''));
    if ($file === null) {
        return nibwp_wpx_no_plugin((string) ($input['plugin'] ?? ''));
    }
    $ok = nibwp_wpx_can_write_files();
    if (is_wp_error($ok)) {
        return $ok;
    }
    wp_update_plugins();
    $updates = get_site_transient('update_plugins');
    if (empty($updates->response[$file])) {
        return ['success' => true, 'up_to_date' => true, 'plugin' => nibwp_wpx_plugin_row($file)];
    }
    $from = nibwp_wpx_plugin_row($file)['version'];
    $run = nibwp_wpx_upgrade('Plugin_Upgrader', static fn(WP_Upgrader $u) => $u->upgrade($file));
    wp_clean_plugins_cache();
    if (!$run['ok']) {
        return new WP_Error('nibwp_update_failed', 'Update failed: ' . $run['error'], ['status' => 500]);
    }

    return ['success' => true, 'from' => $from, 'plugin' => nibwp_wpx_plugin_row($file)];
}

function nibwp_wp_install_theme(array $input)
{
    $slug = sanitize_key((string) ($input['slug'] ?? ''));
    if ($slug === '') {
        return new WP_Error('nibwp_no_slug', 'Give the theme\'s WordPress.org slug, e.g. "twentytwentyfive".', ['status' => 400]);
    }
    $ok = nibwp_wpx_can_write_files();
    if (is_wp_error($ok)) {
        return $ok;
    }
    if (wp_get_theme($slug)->exists()) {
        return ['success' => true, 'already_installed' => true, 'theme' => nibwp_wpx_theme_row(wp_get_theme($slug))];
    }
    $api = themes_api('theme_information', ['slug' => $slug, 'fields' => ['sections' => false]]);
    if (is_wp_error($api)) {
        return new WP_Error('nibwp_theme_unknown', sprintf('WordPress.org has no theme "%s": %s', $slug, $api->get_error_message()), ['status' => 404]);
    }
    $run = nibwp_wpx_upgrade('Theme_Upgrader', static fn(WP_Upgrader $u) => $u->install((string) $api->download_link));
    if (!$run['ok']) {
        return new WP_Error('nibwp_install_failed', 'Install failed: ' . $run['error'], ['status' => 500]);
    }
    wp_clean_themes_cache();
    $t = wp_get_theme($slug);
    $out = ['success' => true, 'installed' => (string) $api->name, 'version' => (string) $api->version, 'theme' => $t->exists() ? nibwp_wpx_theme_row($t) : null];
    if (!empty($input['activate']) && $t->exists()) {
        switch_theme($t->get_stylesheet());
        $out['activated'] = get_stylesheet() === $t->get_stylesheet();
    }

    return $out;
}

function nibwp_wp_update_theme(array $input)
{
    $t = nibwp_wpx_theme((string) ($input['theme'] ?? ''));
    if (is_wp_error($t)) {
        return $t;
    }
    $ok = nibwp_wpx_can_write_files();
    if (is_wp_error($ok)) {
        return $ok;
    }
    wp_update_themes();
    $updates = get_site_transient('update_themes');
    $sheet = $t->get_stylesheet();
    if (empty($updates->response[$sheet])) {
        return ['success' => true, 'up_to_date' => true, 'theme' => nibwp_wpx_theme_row($t)];
    }
    $from = (string) $t->get('Version');
    $run = nibwp_wpx_upgrade('Theme_Upgrader', static fn(WP_Upgrader $u) => $u->upgrade($sheet));
    wp_clean_themes_cache();
    if (!$run['ok']) {
        return new WP_Error('nibwp_update_failed', 'Update failed: ' . $run['error'], ['status' => 500]);
    }

    return ['success' => true, 'from' => $from, 'theme' => nibwp_wpx_theme_row(wp_get_theme($sheet))];
}

$nibwp_wpx('nibwp/wp-install-plugin', __('Install Plugin', 'nibwp'), 'Install a plugin from WordPress.org by its slug, optionally activating it. Check with the owner before adding plugins to their site.', [
    'slug' => ['type' => 'string', 'description' => 'The WordPress.org slug, the last part of wordpress.org/plugins/<slug>/.'],
    'activate' => ['type' => 'boolean', 'description' => 'Activate it after installing.', 'default' => false],
], ['slug'], 'nibwp_wp_install_plugin', 'install_plugins', ['idempotent' => false]);
$nibwp_wpx('nibwp/wp-update-plugin', __('Update Plugin', 'nibwp'), 'Update one installed plugin to its newest version, if one is waiting. Active plugins stay active.', $plugin_arg, ['plugin'], 'nibwp_wp_update_plugin', 'update_plugins', ['idempotent' => false]);
$nibwp_wpx('nibwp/wp-install-theme', __('Install Theme', 'nibwp'), 'Install a theme from WordPress.org by its slug, optionally activating it.', [
    'slug' => ['type' => 'string', 'description' => 'The WordPress.org slug, the last part of wordpress.org/themes/<slug>/.'],
    'activate' => ['type' => 'boolean', 'description' => 'Switch the site to it after installing.', 'default' => false],
], ['slug'], 'nibwp_wp_install_theme', 'install_themes', ['idempotent' => false]);
$nibwp_wpx('nibwp/wp-update-theme', __('Update Theme', 'nibwp'), 'Update one installed theme to its newest version, if one is waiting.', $theme_arg, ['theme'], 'nibwp_wp_update_theme', 'update_themes', ['idempotent' => false]);
