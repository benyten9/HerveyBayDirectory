<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Protected actions: a short list of things AI tools may never do, however
 * they try — through WordPress's functions or through raw SQL. The owner can
 * still do all of them by hand in wp-admin.
 *
 * Only active while an AI call runs (a History set is open), so normal site
 * traffic pays nothing. Where WordPress offers no way to cancel an action,
 * the hook throws NibWP_History_Blocked: the call fails before the action
 * runs, and History records the refusal.
 *
 * Blocked for AI tools; code you let the AI run could still get around it
 * (that is what the Run code approval is for). Never "impossible".
 */

class NibWP_History_Blocked extends RuntimeException
{
}

/** Options AI tools may not change. Filter: nibwp_history_protected_options. */
const NIBWP_HISTORY_PROTECTED_OPTIONS = [
    'admin_email' => 'admin_email', 'new_admin_email' => 'admin_email',
    'siteurl' => 'address', 'home' => 'address',
    'users_can_register' => 'register', 'default_role' => 'default_role',
    'nibwp_disabled_tools' => 'own', 'nibwp_force_draft' => 'own', 'nibwp_ip_whitelist' => 'own',
    'nibwp_rate_limit_per_minute' => 'own', 'nibwp_user_access' => 'own',
];

/** Plain words for what was refused. */
function nibwp_history_block_label(string $what): string
{
    $map = [
        'admin_email' => __('changing the site’s admin email', 'nibwp'),
        'address' => __('changing the site’s address', 'nibwp'),
        'register' => __('changing who can register on the site', 'nibwp'),
        'default_role' => __('changing the role new users get', 'nibwp'),
        'own' => __('changing NibWP’s safety settings', 'nibwp'),
        'promote' => __('making someone an administrator', 'nibwp'),
        'demote' => __('changing an administrator’s role', 'nibwp'),
        'admin_login' => __('changing an administrator’s password or email', 'nibwp'),
        'admin_delete' => __('deleting an administrator', 'nibwp'),
        'nibwp_off' => __('turning off NibWP', 'nibwp'),
        'app_passwords' => __('deleting connection keys (application passwords)', 'nibwp'),
        'super_admin' => __('changing the network’s super admins', 'nibwp'),
        'roles' => __('giving a role administrator powers', 'nibwp'),
        'own_files' => __('changing NibWP’s own files', 'nibwp'),
    ];

    return $map[$what] ?? __('a protected action', 'nibwp');
}

/** Which protection an option falls under, or ''. */
function nibwp_history_protected_option(string $name): string
{
    static $list = null;
    if ($list === null) {
        $list = (array) apply_filters('nibwp_history_protected_options', NIBWP_HISTORY_PROTECTED_OPTIONS);
    }
    if (isset($list[$name])) {
        return (string) $list[$name];
    }

    return str_starts_with($name, 'nibwp_history_') ? 'own' : '';
}

/** Note the refusal on the open set (no throw): for SQL that is simply dropped. */
function nibwp_history_block_note(string $what): string
{
    $label = nibwp_history_block_label($what);
    if (function_exists('nibwp_history_flag')) {
        nibwp_history_flag('blocked', $label);
    }

    return $label;
}

/** Refuse: record it, then stop the call. */
function nibwp_history_block(string $what): void
{
    $label = nibwp_history_block_note($what);
    /* translators: %s: what was refused, e.g. "changing the site's admin email" */
    throw new NibWP_History_Blocked(sprintf(__('Blocked for AI tools: %s. The site owner can do this in wp-admin.', 'nibwp'), $label));
}

/**
 * Whether protections apply now: while an AI call runs. An undo the owner
 * started (History screen, Agent View, rescue) is the owner acting and is
 * never blocked; an undo the AI asked for, inside its call, still is.
 */
function nibwp_history_protect_on(): bool
{
    if (!function_exists('nibwp_history_on') || !nibwp_history_on()) {
        return false;
    }
    $set = nibwp_history_current_set();

    return empty($GLOBALS['nibwp_history_undo_sets'][$set]) || !empty($GLOBALS['nibwp_history_calls']);
}

/** Capabilities that amount to running the site: granting any of them is making an admin. */
const NIBWP_HISTORY_ADMIN_CAPS = [
    'manage_options', 'promote_users', 'edit_users', 'create_users', 'delete_users',
    'activate_plugins', 'install_plugins', 'delete_plugins', 'edit_plugins', 'update_plugins',
    'install_themes', 'edit_themes', 'delete_themes', 'switch_themes', 'update_themes', 'update_core',
    'unfiltered_upload', 'manage_network', 'manage_sites', 'manage_network_users', 'manage_network_options',
];

/** Whether a capability list grants admin-level power that the old one did not. */
function nibwp_history_grants_admin($old, $new): bool
{
    // A user's list names roles as well as capabilities: count what each role gives.
    $expand = static function ($caps): array {
        $caps = is_array($caps) ? $caps : [];
        foreach (array_keys(array_filter($caps)) as $key) {
            $role = function_exists('wp_roles') ? wp_roles()->get_role((string) $key) : null;
            if ($role && $key !== 'administrator') {
                $caps += array_filter((array) $role->capabilities);
            }
        }
        return $caps;
    };
    $old = $expand($old);
    $new = $expand($new);
    if (!empty($new['administrator']) && empty($old['administrator'])) {
        return true;
    }
    foreach (NIBWP_HISTORY_ADMIN_CAPS as $cap) {
        if (!empty($new[$cap]) && empty($old[$cap])) {
            return true;
        }
    }

    return false;
}

/**
 * Whether another plugin is setting itself up (activating, deactivating or
 * updating): plugins add their own roles and capabilities then, and that is
 * the plugin's doing, not the AI's.
 */
function nibwp_history_in_plugin_setup(): bool
{
    $own = nibwp_history_own_plugins();
    foreach ((array) ($GLOBALS['wp_current_filter'] ?? []) as $hook) {
        $hook = (string) $hook;
        if ($hook === 'upgrader_process_complete') {
            return true;
        }
        foreach (['activate_', 'deactivate_'] as $pre) {
            if (str_starts_with($hook, $pre) && !in_array(substr($hook, strlen($pre)), $own, true)) {
                return true;
            }
        }
    }

    return false;
}

/** NibWP's own plugin folders (Free and Pro), as normalized paths. */
function nibwp_history_own_dirs(): array
{
    $dirs = [];
    foreach (nibwp_history_own_plugins() as $file) {
        $d = dirname($file);
        if ($d !== '.' && $d !== '') {
            $dirs[] = wp_normalize_path(WP_PLUGIN_DIR . '/' . $d);
        }
    }

    return array_values(array_unique($dirs));
}

/**
 * Refuse, during an AI call, writing, editing, disabling or deleting NibWP's
 * own files, or a folder that holds them: that would switch its guards off.
 */
function nibwp_history_guard_path(string $path): void
{
    if (!nibwp_history_protect_on() && !(function_exists('nibwp_history_current_set') && nibwp_history_current_set() > 0 && !empty($GLOBALS['nibwp_history_calls']))) {
        return;
    }
    $real = realpath($path);
    $p = rtrim(wp_normalize_path($real !== false ? $real : $path), '/');
    // Plus the restore points and the deleted-items bin, which undo relies on.
    $guarded = nibwp_history_own_dirs();
    $guarded[] = wp_normalize_path(WP_CONTENT_DIR . '/nibwp-restore');
    $guarded[] = wp_normalize_path(wp_upload_dir(null, false)['basedir'] . '/nibwp-bin');
    // Windows and macOS file names ignore case.
    $fold = PHP_OS_FAMILY === 'Windows' || PHP_OS_FAMILY === 'Darwin';
    if ($fold) {
        $p = strtolower($p);
    }
    foreach ($guarded as $own) {
        $real_own = realpath($own);
        $own = rtrim(wp_normalize_path($real_own !== false ? $real_own : $own), '/');
        $own = $fold ? strtolower($own) : $own;
        if ($p === $own || str_starts_with($p . '/', $own . '/') || str_starts_with($own . '/', $p . '/')) {
            nibwp_history_block('own_files');
        }
    }
}

/** @return list<string> NibWP's own plugin files, Free and Pro. */
function nibwp_history_own_plugins(): array
{
    $own = [plugin_basename(dirname(__DIR__, 2) . '/nibwp.php'), 'nibwp-pro/nibwp-pro.php'];
    if (defined('NIBWP_PRO_PLUGIN_FILE')) {
        $own[] = plugin_basename((string) NIBWP_PRO_PLUGIN_FILE);
    }

    return array_values(array_unique($own));
}

/** @return list<int> */
function nibwp_history_admin_ids(): array
{
    static $ids = null;
    if ($ids === null) {
        $ids = array_map('intval', get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 500]));
        if (is_multisite()) {
            foreach ((array) get_super_admins() as $login) {
                $u = get_user_by('login', $login);
                if ($u) {
                    $ids[] = (int) $u->ID;
                }
            }
        }
    }

    return $ids;
}

function nibwp_history_is_admin_user(int $user_id): bool
{
    $u = get_userdata($user_id);

    return $u && (in_array('administrator', (array) $u->roles, true) || (is_multisite() && is_super_admin($user_id)));
}

/* -------------------------------------------------------------- options -- */

add_filter('pre_update_option', static function ($value, $option, $old) {
    if (!nibwp_history_protect_on()) {
        return $value;
    }
    $option = (string) $option;
    global $wpdb;
    if ($option === $wpdb->get_blog_prefix() . 'user_roles') {
        if (nibwp_history_in_plugin_setup()) {
            return $value;
        }
        $old_roles = is_array($old) ? $old : [];
        $new_roles = is_array($value) ? $value : [];
        // Plugins add their own capabilities to administrators; only taking power away counts.
        $refuse = false;
        if (isset($old_roles['administrator'])) {
            $new_admin = (array) ($new_roles['administrator']['capabilities'] ?? []);
            $refuse = !isset($new_roles['administrator']);
            foreach ((array) ($old_roles['administrator']['capabilities'] ?? []) as $cap => $on) {
                $refuse = $refuse || (!empty($on) && empty($new_admin[$cap]));
            }
        }
        foreach ($new_roles as $role => $def) {
            if ($role !== 'administrator') {
                $refuse = $refuse || nibwp_history_grants_admin((array) ($old_roles[$role]['capabilities'] ?? []), (array) ($def['capabilities'] ?? []));
            }
        }
        if ($refuse) {
            // WordPress changed its copy in memory before saving: put it back to what is saved.
            if (function_exists('wp_roles')) {
                wp_roles()->for_site();
            }
            nibwp_history_block('roles');
        }
        return $value;
    }
    if ($option === 'active_plugins') {
        // Updating NibWP turns it off for a moment; that is not turning it off.
        if (doing_filter('upgrader_pre_install') || doing_action('upgrader_process_complete')) {
            return $value;
        }
        foreach (nibwp_history_own_plugins() as $own) {
            if (in_array($own, (array) $old, true) && !in_array($own, (array) $value, true)) {
                nibwp_history_block('nibwp_off');
            }
        }
        return $value;
    }
    $what = nibwp_history_protected_option($option);
    if ($what !== '' && maybe_serialize(is_scalar($value) ? (string) $value : $value) !== maybe_serialize(is_scalar($old) ? (string) $old : $old)) {
        nibwp_history_block($what);
    }
    return $value;
}, 0, 3);

// A roles write that came through WordPress was checked above; the database
// guard below lets exactly that one write through.
$nibwp_roles_checked = static function ($option): void {
    global $wpdb;
    $GLOBALS['nibwp_history_roles_ok'] = (string) $option === $wpdb->get_blog_prefix() . 'user_roles';
};
add_action('update_option', $nibwp_roles_checked, PHP_INT_MAX);
add_action('add_option', $nibwp_roles_checked, PHP_INT_MAX);
unset($nibwp_roles_checked);

$nibwp_protect_option_gone = static function ($option): void {
    if (nibwp_history_protect_on()) {
        $what = nibwp_history_protected_option((string) $option);
        if ($what !== '') {
            nibwp_history_block($what);
        }
    }
};
add_action('add_option', $nibwp_protect_option_gone, 0);
add_action('delete_option', $nibwp_protect_option_gone, 0);
unset($nibwp_protect_option_gone);

add_filter('pre_update_site_option_site_admins', static function ($value, $old = null) {
    if (nibwp_history_protect_on() && maybe_serialize($value) !== maybe_serialize($old)) {
        nibwp_history_block('super_admin');
    }
    return $value;
}, 0, 2);

/* ---------------------------------------------------------------- users -- */

/** Whether a meta key is a user's role list on this site. */
function nibwp_history_is_caps_key(string $key): bool
{
    global $wpdb;

    return $key === $wpdb->get_blog_prefix() . 'capabilities';
}

/** Whether this user is being deleted right now (their meta goes with them). */
function nibwp_history_user_going(int $user_id): bool
{
    return $user_id > 0 && in_array($user_id, (array) ($GLOBALS['nibwp_history_users_going'] ?? []), true);
}

/** One user-meta write: role lists and connection keys are guarded. */
function nibwp_history_protect_user_meta(int $user_id, string $key, $value, bool $deleting, bool $delete_all = false): void
{
    if (!nibwp_history_protect_on() || nibwp_history_user_going($user_id)) {
        return;
    }
    if (nibwp_history_is_caps_key($key)) {
        if ($delete_all) {
            nibwp_history_block('demote');
        }
        $was = get_user_meta($user_id, $key, true);
        $was = is_array($was) ? $was : [];
        $now = $deleting ? [] : maybe_unserialize($value);
        $now = is_array($now) ? $now : [];
        if (nibwp_history_grants_admin($was, $now)) {
            nibwp_history_block('promote');
        }
        if (!empty($was['administrator']) && empty($now['administrator'])) {
            nibwp_history_block('demote');
        }
    }
    if ($key === '_application_passwords') {
        if ($delete_all) {
            nibwp_history_block('app_passwords');
        }
        $was = get_user_meta($user_id, $key, true);
        $now = $deleting ? [] : maybe_unserialize($value);
        if (count(is_array($now) ? $now : []) < count(is_array($was) ? $was : [])) {
            nibwp_history_block('app_passwords');
        }
    }
}

add_filter('update_user_metadata', static function ($check, $user_id, $key, $value = null) {
    nibwp_history_protect_user_meta((int) $user_id, (string) $key, $value, false);
    return $check;
}, 0, 4);
add_filter('add_user_metadata', static function ($check, $user_id, $key, $value = null) {
    nibwp_history_protect_user_meta((int) $user_id, (string) $key, $value, false);
    return $check;
}, 0, 4);
add_filter('delete_user_metadata', static function ($check, $user_id, $key, $value = null, $delete_all = false) {
    nibwp_history_protect_user_meta((int) $user_id, (string) $key, null, true, (bool) $delete_all);
    return $check;
}, 0, 5);
// The same rows edited by their row id, which skips the filters above.
add_filter('update_user_metadata_by_mid', static function ($check, $mid, $value = null, $key = false) {
    $row = nibwp_history_protect_on() ? get_metadata_by_mid('user', (int) $mid) : false;
    if ($row) {
        nibwp_history_protect_user_meta((int) $row->user_id, (string) ($key ?: $row->meta_key), $value, false);
    }
    return $check;
}, 0, 4);
add_filter('delete_user_metadata_by_mid', static function ($check, $mid) {
    $row = nibwp_history_protect_on() ? get_metadata_by_mid('user', (int) $mid) : false;
    if ($row) {
        nibwp_history_protect_user_meta((int) $row->user_id, (string) $row->meta_key, null, true);
    }
    return $check;
}, 0, 2);

add_filter('wp_pre_insert_user_data', static function ($data, $update = false, $user_id = null, $userdata = []) {
    if (!nibwp_history_protect_on()) {
        return $data;
    }
    // A new administrator is refused before the user row exists, so nothing is left behind.
    if (!$update) {
        if (is_array($userdata) && ($userdata['role'] ?? '') === 'administrator') {
            nibwp_history_block('promote');
        }
        return $data;
    }
    if (!$user_id || !nibwp_history_is_admin_user((int) $user_id)) {
        return $data;
    }
    $old = get_userdata((int) $user_id);
    if ($old && (((string) ($data['user_pass'] ?? $old->user_pass) !== (string) $old->user_pass)
        || ((string) ($data['user_email'] ?? $old->user_email) !== (string) $old->user_email)
        || ((string) ($data['user_login'] ?? $old->user_login) !== (string) $old->user_login))) {
        nibwp_history_block('admin_login');
    }
    return $data;
}, 0, 4);

add_action('delete_user', static function ($user_id): void {
    if (nibwp_history_protect_on() && nibwp_history_is_admin_user((int) $user_id)) {
        nibwp_history_block('admin_delete');
    }
}, 0);
add_action('wpmu_delete_user', static function ($user_id): void {
    if (nibwp_history_protect_on() && nibwp_history_is_admin_user((int) $user_id)) {
        nibwp_history_block('admin_delete');
    }
}, 0);
// A user that may be deleted takes their meta along; that is not editing it.
$nibwp_user_going = static function ($user_id): void {
    $GLOBALS['nibwp_history_users_going'][] = (int) $user_id;
};
add_action('delete_user', $nibwp_user_going, PHP_INT_MAX);
add_action('wpmu_delete_user', $nibwp_user_going, PHP_INT_MAX);
add_action('deleted_user', static function ($user_id): void {
    $GLOBALS['nibwp_history_users_going'] = array_values(array_diff((array) ($GLOBALS['nibwp_history_users_going'] ?? []), [(int) $user_id]));
}, 0);
unset($nibwp_user_going);

/* -------------------------------------------------------------- plugins -- */

$nibwp_protect_self = static function ($plugin): void {
    if (nibwp_history_protect_on() && in_array((string) $plugin, nibwp_history_own_plugins(), true)) {
        nibwp_history_block('nibwp_off');
    }
};
add_action('deactivate_plugin', $nibwp_protect_self, 0);
add_action('delete_plugin', $nibwp_protect_self, 0);
unset($nibwp_protect_self);

/* ------------------------------------------------------------------ SQL -- */

/**
 * Why a write must be dropped, or null. Covers code that skips WordPress's
 * functions (and wp_set_password, which writes the users table directly).
 *
 * ponytail: string matching on the SQL. Reliable for what wpdb and ordinary
 * code produce; deliberately obfuscated SQL can still get past it, which the
 * wording ("blocked for AI tools", not "impossible") owns up to.
 */
function nibwp_history_sql_blocks(string $query): ?string
{
    global $wpdb;

    if (!function_exists('nibwp_history_raw_write_table')) {
        return null;
    }
    $table = nibwp_history_raw_write_table($query);
    if ($table === null || $table === 'unknown') {
        return null;
    }
    $is_delete = (bool) preg_match('/^\s*delete/i', ltrim($query));

    if ($table === $wpdb->options) {
        // A wildcard delete or update that could reach a protected setting.
        foreach (nibwp_history_sql_like($query, 'option_name') as $re) {
            foreach (array_merge(array_keys((array) apply_filters('nibwp_history_protected_options', NIBWP_HISTORY_PROTECTED_OPTIONS)), ['nibwp_history_x', 'active_plugins', $wpdb->get_blog_prefix() . 'user_roles']) as $name) {
                if (preg_match($re, $name)) {
                    return $name === 'active_plugins' ? 'nibwp_off' : ($name === $wpdb->get_blog_prefix() . 'user_roles' ? 'roles' : (nibwp_history_protected_option($name) ?: 'own'));
                }
            }
        }
        // Which settings the write targets — never what values it writes, which
        // can mention any name (WordPress's own task list names NibWP's tasks).
        foreach (nibwp_history_sql_targets($query, 'option_name') as $name) {
            if ($name === 'active_plugins') {
                $on = array_intersect(nibwp_history_own_plugins(), array_map('strval', (array) get_option('active_plugins', [])));
                foreach ($on as $own) {
                    if ($is_delete || !str_contains(strtolower($query), strtolower($own))) {
                        return 'nibwp_off';
                    }
                }
                continue;
            }
            if ($name === $wpdb->get_blog_prefix() . 'user_roles') {
                if (!empty($GLOBALS['nibwp_history_roles_ok']) && !$is_delete) {
                    $GLOBALS['nibwp_history_roles_ok'] = false;
                    continue;
                }
                return 'roles';
            }
            $what = nibwp_history_protected_option($name);
            if ($what !== '') {
                return $what;
            }
        }
        return null;
    }

    if (isset($wpdb->sitemeta) && $table === $wpdb->sitemeta) {
        return in_array('site_admins', nibwp_history_sql_targets($query, 'meta_key'), true) ? 'super_admin' : null;
    }

    if ($table === $wpdb->users) {
        $ids = array_map('intval', nibwp_history_sql_targets($query, 'ID'));
        foreach (['user_login' => 'login', 'user_email' => 'email', 'user_nicename' => 'slug'] as $col => $by) {
            foreach (nibwp_history_sql_targets($query, $col) as $v) {
                $u = get_user_by($by, (string) $v);
                if ($u) {
                    $ids[] = (int) $u->ID;
                }
            }
        }
        $hit = array_values(array_intersect($ids, nibwp_history_admin_ids()));
        if ($hit === []) {
            return null;
        }
        if ($is_delete) {
            return 'admin_delete';
        }
        $old = get_userdata($hit[0]);
        foreach (['user_pass', 'user_email', 'user_login'] as $col) {
            if ($old && preg_match('/`?' . $col . '`?\s*=\s*\'((?:[^\'\\\\]|\\\\.)*)\'/i', $query, $v) && stripslashes($v[1]) !== (string) $old->$col) {
                return 'admin_login';
            }
        }
        return null;
    }

    if ($table === $wpdb->usermeta) {
        // Rows edited by their row id: look up which key they hold.
        foreach (array_map('intval', nibwp_history_sql_targets($query, 'umeta_id')) as $mid) {
            $row = $wpdb->get_row($wpdb->prepare("SELECT user_id, meta_key FROM {$wpdb->usermeta} WHERE umeta_id = %d", $mid));
            if (!$row || nibwp_history_user_going((int) $row->user_id)) {
                continue;
            }
            if ($row->meta_key === $wpdb->get_blog_prefix() . 'capabilities') {
                $is_admin = nibwp_history_is_admin_user((int) $row->user_id);
                $gives_admin = (bool) preg_match('/administrator|' . implode('|', NIBWP_HISTORY_ADMIN_CAPS) . '/i', $query);
                if ($is_admin && ($is_delete || !$gives_admin)) {
                    return 'demote';
                }
                if (!$is_admin && !$is_delete && $gives_admin) {
                    return 'promote';
                }
            }
            if ($row->meta_key === '_application_passwords' && $is_delete) {
                return 'app_passwords';
            }
        }
    }
    if ($table === $wpdb->usermeta && in_array($wpdb->get_blog_prefix() . 'capabilities', nibwp_history_sql_targets($query, 'meta_key'), true)) {
        $gives_admin = str_contains(strtolower($query), 'administrator');
        foreach (array_map('intval', nibwp_history_sql_targets($query, 'user_id')) as $uid) {
            $is_admin = nibwp_history_is_admin_user($uid);
            if (!$is_admin && $gives_admin && !$is_delete) {
                return 'promote';
            }
            if ($is_admin && ($is_delete || !$gives_admin)) {
                return 'demote';
            }
        }
    }

    return null;
}

/**
 * LIKE patterns a write uses on one column (WHERE only), as regexes.
 *
 * @return list<string>
 */
function nibwp_history_sql_like(string $query, string $col): array
{
    $out = [];
    if (preg_match('/\bwhere\b(?!.*\bwhere\b)(.*)$/is', $query, $w) && preg_match_all('/`?\b' . preg_quote($col, '/') . '\b`?\s+like\s+\'((?:[^\'\\\\]|\\\\.)*)\'/i', $w[1], $m)) {
        foreach ($m[1] as $pat) {
            $re = '';
            $chars = preg_split('//u', (string) $pat, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            for ($i = 0, $n = count($chars); $i < $n; $i++) {
                $c = $chars[$i];
                if ($c === '\\' && $i + 1 < $n) {
                    $nx = $chars[++$i];
                    if ($nx === '\\' && $i + 1 < $n) {
                        $nx = $chars[++$i];
                    }
                    $re .= preg_quote($nx, '/');
                } elseif ($c === '%') {
                    $re .= '.*';
                } elseif ($c === '_') {
                    $re .= '.';
                } else {
                    $re .= preg_quote($c, '/');
                }
            }
            $out[] = '/^' . $re . '$/i';
        }
    }

    return $out;
}

/**
 * The values a write targets in one column: from WHERE `col` = 'x' / IN (…),
 * or, for INSERT/REPLACE, from that column's position in the VALUES rows.
 *
 * ponytail: string parsing of ordinary SQL (what wpdb and hand-written code
 * produce); deliberately obfuscated SQL can still get past it, which the
 * wording ("blocked for AI tools", not "impossible") owns up to.
 *
 * @return list<string>
 */
function nibwp_history_sql_targets(string $query, string $col): array
{
    $out = [];
    $c = preg_quote($col, '/');
    $str = "'((?:[^'\\\\]|\\\\.)*)'|\"((?:[^\"\\\\]|\\\\.)*)\"|(\\d+)";
    // Only the WHERE part: a SET value can contain anything.
    if (preg_match('/\bwhere\b(?!.*\bwhere\b)(.*)$/is', $query, $w)) {
        if (preg_match_all('/`?\b' . $c . '\b`?\s*=\s*(?:' . $str . ')/i', $w[1], $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $out[] = stripslashes((string) ($x[1] !== '' ? $x[1] : ($x[2] ?? '') . ($x[3] ?? '')));
            }
        }
        if (preg_match_all('/`?\b' . $c . '\b`?\s+in\s*\(([^)]*)\)/i', $w[1], $m)) {
            foreach ($m[1] as $list) {
                if (preg_match_all('/' . $str . '/', $list, $v, PREG_SET_ORDER)) {
                    foreach ($v as $x) {
                        $out[] = stripslashes((string) ($x[1] !== '' ? $x[1] : ($x[2] ?? '') . ($x[3] ?? '')));
                    }
                }
            }
        }
    }
    if (preg_match('/^\s*(?:insert|replace)\b[^(]*\(([^)]*)\)\s*values\s*(.*)$/is', $query, $ins)) {
        $cols = array_map(static fn($x) => strtolower(trim($x, " `\t\n\r")), explode(',', $ins[1]));
        $pos = array_search(strtolower($col), $cols, true);
        if ($pos !== false && preg_match_all('/\(\s*((?:' . $str . ')(?:\s*,\s*(?:' . $str . '|null))*)\s*\)/i', $ins[2], $rows)) {
            foreach ($rows[1] as $row) {
                if (preg_match_all('/' . $str . '|null/i', $row, $v, PREG_SET_ORDER) && isset($v[$pos])) {
                    $x = $v[$pos];
                    $out[] = stripslashes((string) (($x[1] ?? '') !== '' ? $x[1] : ($x[2] ?? '') . ($x[3] ?? '')));
                }
            }
        }
    }

    return array_values(array_unique($out));
}

add_filter('query', static function ($query) {
    if (!is_string($query) || !nibwp_history_protect_on()) {
        return $query;
    }
    $why = nibwp_history_sql_blocks($query);
    if ($why === null) {
        return $query;
    }
    nibwp_history_block_note($why);

    return '';
}, 1);
