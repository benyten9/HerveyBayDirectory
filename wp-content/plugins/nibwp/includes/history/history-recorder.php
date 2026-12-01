<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * History recorder: keeps before/after values of what an AI call changes.
 *
 * Listens at WordPress's own save points (posts, meta, options, terms, users,
 * plugins, themes), so every ability is covered without per-ability code,
 * including code run through execute-php when it uses WordPress functions.
 * Writes that skip WordPress (raw SQL) are spotted and flagged, never undone.
 *
 * Every callback returns at once when no change set is open: normal site
 * traffic pays one function call per hook and nothing else.
 */

const NIBWP_HISTORY_POST_FIELDS = [
    'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_parent',
    'menu_order', 'post_author', 'post_date', 'post_date_gmt', 'post_password', 'comment_status',
    'ping_status', 'post_type', 'post_mime_type',
];

const NIBWP_HISTORY_SKIP_META = ['_edit_lock', '_edit_last', '_encloseme', '_pingme', 'session_tokens', 'wc_last_active'];

/** NibWP's own bookkeeping (Agent View, visual bus): never recorded as AI changes. */
const NIBWP_HISTORY_OWN_PREFIXES = ['nibwp_studio_', '_nibwp_studio', 'nibwp_visual_', '_nibwp_visual'];

/** NibWP files whose direct SQL is bookkeeping, not site content. Relative to the plugin folder. */
const NIBWP_HISTORY_BOOKKEEPING_FILES = [
    'includes/studio/', 'includes/visual/', 'includes/history/', 'includes/abilities/history.php',
    'includes/jobs-', 'includes/danger-zone.php', 'includes/demo-data.php', 'includes/oauth', 'vendor/',
];

function nibwp_history_on(): bool
{
    return empty($GLOBALS['nibwp_history_writing']) && function_exists('nibwp_history_current_set') && nibwp_history_current_set() > 0;
}

/** Options WordPress and NibWP churn on their own, never worth recording. */
function nibwp_history_skip_option(string $name): bool
{
    static $exact = ['cron', 'rewrite_rules', 'recently_edited', 'can_compress_scripts', 'nibwp_audit_log_schema', 'auto_updater.lock', 'core_updater.lock'];
    $skip = in_array($name, $exact, true)
        || str_starts_with($name, '_transient_')
        || str_starts_with($name, '_site_transient_')
        || str_starts_with($name, 'nibwp_history_')
        || str_starts_with($name, 'nibwp_audit_')
        || str_ends_with($name, '_lock')
        || str_starts_with($name, 'action_scheduler_lock_')
        || nibwp_history_is_own_key($name);

    return (bool) apply_filters('nibwp_history_skip_option', $skip, $name);
}

function nibwp_history_is_own_key(string $name): bool
{
    foreach (NIBWP_HISTORY_OWN_PREFIXES as $prefix) {
        if (str_starts_with($name, $prefix)) {
            return true;
        }
    }

    return false;
}

/** Meta keys never worth recording. Filter: nibwp_history_skip_meta. */
function nibwp_history_skip_meta(string $key): bool
{
    $skip = in_array($key, NIBWP_HISTORY_SKIP_META, true) || nibwp_history_is_own_key($key);

    return (bool) apply_filters('nibwp_history_skip_meta', $skip, $key);
}

function nibwp_history_skip_post_type(string $type): bool
{
    return $type === 'revision' || (defined('NIBWP_STUDIO_CPT') && $type === NIBWP_STUDIO_CPT);
}

/** Whether an option row exists, ignoring registered defaults (get_option reports those). */
function nibwp_history_option_exists(string $name): bool
{
    global $wpdb;

    return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name));
}

/* ---------------------------------------------------------------- posts -- */

add_action('pre_post_update', static function ($post_id, $data = []): void {
    if (!nibwp_history_on()) {
        return;
    }
    $old = get_post((int) $post_id, ARRAY_A);
    if (!$old || nibwp_history_skip_post_type((string) $old['post_type'])) {
        return;
    }
    // An unscheduled draft's date floats: WordPress sets it to "now" on every
    // save. That is not a change anyone made, and no undo could keep it.
    $floating = in_array($old['post_status'], ['draft', 'pending', 'auto-draft'], true) && $old['post_date_gmt'] === '0000-00-00 00:00:00'
        && (string) (((array) $data)['post_date_gmt'] ?? '0000-00-00 00:00:00') === '0000-00-00 00:00:00';
    foreach (NIBWP_HISTORY_POST_FIELDS as $f) {
        if ($floating && ($f === 'post_date' || $f === 'post_date_gmt')) {
            continue;
        }
        if (array_key_exists($f, (array) $data) && (string) $old[$f] !== (string) $data[$f]) {
            nibwp_history_track('post', (string) $post_id, $f, $old[$f], true);
        }
    }
}, 10, 2);

$nibwp_history_post_after = static function ($post_id, $after = null): void {
    if (!nibwp_history_on() || !$after instanceof WP_Post) {
        return;
    }
    foreach (NIBWP_HISTORY_POST_FIELDS as $f) {
        nibwp_history_buffer_after('post', (string) $post_id, $f, $after->$f);
    }
};
add_action('post_updated', $nibwp_history_post_after, 10, 2);
add_action('attachment_updated', $nibwp_history_post_after, 10, 2);

$nibwp_history_post_created = static function ($post_id): void {
    if (!nibwp_history_on() || nibwp_history_skip_post_type((string) get_post_type((int) $post_id))) {
        return;
    }
    nibwp_history_track('post', (string) $post_id, '__exists', false, false);
    nibwp_history_buffer_after('post', (string) $post_id, '__exists', true);
};
add_action('wp_insert_post', static function ($post_id, $post = null, $update = false) use ($nibwp_history_post_created): void {
    if (!$update) {
        $nibwp_history_post_created($post_id);
    }
}, 10, 3);
add_action('add_attachment', $nibwp_history_post_created);

$nibwp_history_post_deleting = static function ($post_id): void {
    if (!nibwp_history_on()) {
        return;
    }
    $post = get_post((int) $post_id, ARRAY_A);
    if (!$post || nibwp_history_skip_post_type((string) $post['post_type'])) {
        return;
    }
    $terms = [];
    foreach (get_object_taxonomies($post['post_type']) as $tax) {
        $ids = wp_get_object_terms((int) $post_id, $tax, ['fields' => 'ids']);
        if (!is_wp_error($ids) && $ids !== []) {
            $terms[$tax] = array_map('intval', $ids);
        }
    }
    $snapshot = ['post' => $post, 'meta' => (array) get_post_meta((int) $post_id), 'terms' => $terms];
    if ($post['post_type'] === 'attachment' && function_exists('nibwp_history_bin_keep_files')) {
        // The files are removed right after this hook: keep copies in the bin first.
        $snapshot['files'] = nibwp_history_bin_keep_files((int) $post_id, nibwp_history_current_set());
    }
    nibwp_history_track('post', (string) $post_id, '__snapshot', $snapshot, true);
    nibwp_history_buffer_after('post', (string) $post_id, '__snapshot', null);
};
add_action('before_delete_post', $nibwp_history_post_deleting);
add_action('delete_attachment', $nibwp_history_post_deleting);

/* ----------------------------------------------------------------- meta -- */

foreach (['post', 'term', 'user', 'comment'] as $nibwp_history_meta_type) {
    $before = static function ($check, $object_id, $meta_key) use ($nibwp_history_meta_type) {
        if (nibwp_history_on() && (int) $object_id > 0 && !nibwp_history_skip_meta((string) $meta_key)) {
            $type = $nibwp_history_meta_type;
            $old = get_metadata_raw($type, (int) $object_id, (string) $meta_key, false);
            nibwp_history_track($type . '_meta', (string) $object_id, (string) $meta_key, is_array($old) ? array_values($old) : [], metadata_exists($type, (int) $object_id, (string) $meta_key));
        }
        return $check;
    };
    add_filter("update_{$nibwp_history_meta_type}_metadata", $before, 1, 3);
    add_filter("add_{$nibwp_history_meta_type}_metadata", $before, 1, 3);
    add_filter("delete_{$nibwp_history_meta_type}_metadata", $before, 1, 3);

    $after = static function ($meta_id, $object_id, $meta_key) use ($nibwp_history_meta_type): void {
        if (!nibwp_history_on()) {
            return;
        }
        $type = $nibwp_history_meta_type;
        wp_cache_delete((int) $object_id, $type . '_meta');
        $now = get_metadata_raw($type, (int) $object_id, (string) $meta_key, false);
        nibwp_history_buffer_after($type . '_meta', (string) $object_id, (string) $meta_key, is_array($now) ? array_values($now) : []);
    };
    add_action("updated_{$nibwp_history_meta_type}_meta", $after, 10, 3);
    add_action("added_{$nibwp_history_meta_type}_meta", $after, 10, 3);
    add_action("deleted_{$nibwp_history_meta_type}_meta", $after, 10, 3);
}
unset($nibwp_history_meta_type, $before, $after);

/* -------------------------------------------------------------- options -- */

add_filter('pre_update_option', static function ($value, $option, $old_value) {
    if (nibwp_history_on() && !nibwp_history_skip_option((string) $option)) {
        if (nibwp_history_option_exists((string) $option)) {
            nibwp_history_track('option', (string) $option, 'value', $old_value, true);
        }
    }
    return $value;
}, 1, 3);
add_action('updated_option', static function ($option, $old = null, $value = null): void {
    if (nibwp_history_on()) {
        nibwp_history_buffer_after('option', (string) $option, 'value', $value);
    }
}, 10, 3);
add_action('add_option', static function ($option): void {
    if (nibwp_history_on() && !nibwp_history_skip_option((string) $option)) {
        nibwp_history_track('option', (string) $option, 'value', null, false);
    }
}, 10, 1);
add_action('added_option', static function ($option, $value = null): void {
    if (nibwp_history_on()) {
        nibwp_history_buffer_after('option', (string) $option, 'value', $value);
    }
}, 10, 2);
add_action('delete_option', static function ($option): void {
    if (nibwp_history_on() && !nibwp_history_skip_option((string) $option)) {
        nibwp_history_track('option', (string) $option, 'value', get_option((string) $option), true);
    }
}, 10, 1);
add_action('deleted_option', static function ($option): void {
    if (nibwp_history_on()) {
        nibwp_history_buffer_after('option', (string) $option, 'value', null);
    }
}, 10, 1);

/* ---------------------------------------------------------------- terms -- */

const NIBWP_HISTORY_TERM_FIELDS = ['name', 'slug', 'description', 'parent'];

add_action('edit_terms', static function ($term_id, $taxonomy = ''): void {
    if (!nibwp_history_on()) {
        return;
    }
    $old = get_term((int) $term_id, (string) $taxonomy, ARRAY_A);
    if (is_array($old)) {
        foreach (NIBWP_HISTORY_TERM_FIELDS as $f) {
            nibwp_history_track('term', (string) $term_id, $f, $old[$f] ?? null, true);
        }
    }
}, 10, 2);
add_action('edited_term', static function ($term_id, $tt_id = 0, $taxonomy = ''): void {
    if (!nibwp_history_on()) {
        return;
    }
    $now = get_term((int) $term_id, (string) $taxonomy, ARRAY_A);
    if (is_array($now)) {
        foreach (NIBWP_HISTORY_TERM_FIELDS as $f) {
            nibwp_history_buffer_after('term', (string) $term_id, $f, $now[$f] ?? null);
        }
    }
}, 10, 3);
add_action('created_term', static function ($term_id, $tt_id = 0, $taxonomy = ''): void {
    if (nibwp_history_on()) {
        nibwp_history_track('term', (string) $term_id, '__exists', false, false);
        nibwp_history_buffer_after('term', (string) $term_id, '__exists', (string) $taxonomy);
    }
}, 10, 3);
add_action('pre_delete_term', static function ($term_id, $taxonomy = ''): void {
    if (!nibwp_history_on()) {
        return;
    }
    $term = get_term((int) $term_id, (string) $taxonomy, ARRAY_A);
    if (is_array($term)) {
        nibwp_history_track('term', (string) $term_id, '__snapshot', ['term' => $term, 'meta' => (array) get_term_meta((int) $term_id)], true);
        nibwp_history_buffer_after('term', (string) $term_id, '__snapshot', null);
    }
}, 10, 2);

/* ---------------------------------------------------------------- users -- */

const NIBWP_HISTORY_USER_FIELDS = ['user_email', 'display_name', 'user_url', 'user_nicename', 'user_login'];

add_action('profile_update', static function ($user_id, $old_user = null): void {
    if (!nibwp_history_on() || !$old_user instanceof WP_User) {
        return;
    }
    $new = get_userdata((int) $user_id);
    if (!$new) {
        return;
    }
    foreach (NIBWP_HISTORY_USER_FIELDS as $f) {
        if ((string) $old_user->$f !== (string) $new->$f) {
            nibwp_history_track('user', (string) $user_id, $f, $old_user->$f, true);
            nibwp_history_buffer_after('user', (string) $user_id, $f, $new->$f);
        }
    }
    // Passwords are never kept, not even sealed: only the fact it changed.
    if ((string) $old_user->user_pass !== (string) $new->user_pass) {
        nibwp_history_track('user', (string) $user_id, 'password', 'old password', true, false, 'password');
        nibwp_history_buffer_after('user', (string) $user_id, 'password', 'new password');
    }
}, 10, 2);
add_action('set_user_role', static function ($user_id, $role = '', $old_roles = []): void {
    if (nibwp_history_on()) {
        nibwp_history_track('user', (string) $user_id, 'roles', array_values((array) $old_roles), true);
        nibwp_history_buffer_after('user', (string) $user_id, 'roles', [(string) $role]);
    }
}, 10, 3);
add_action('user_register', static function ($user_id): void {
    if (nibwp_history_on()) {
        nibwp_history_track('user', (string) $user_id, '__exists', false, false);
        nibwp_history_buffer_after('user', (string) $user_id, '__exists', true);
    }
}, 10, 1);
add_action('delete_user', static function ($user_id): void {
    if (!nibwp_history_on()) {
        return;
    }
    $u = get_userdata((int) $user_id);
    if ($u) {
        $data = (array) $u->data;
        unset($data['user_pass'], $data['user_activation_key']);
        nibwp_history_track('user', (string) $user_id, '__snapshot', ['user' => $data, 'roles' => array_values($u->roles)], true, false, 'user_deleted');
        nibwp_history_buffer_after('user', (string) $user_id, '__snapshot', null);
    }
}, 10, 1);

/* ------------------------------------------------------- plugins, theme -- */

add_action('activated_plugin', static function ($plugin): void {
    if (nibwp_history_on()) {
        nibwp_history_track('plugin', (string) $plugin, 'active', false, true);
        nibwp_history_buffer_after('plugin', (string) $plugin, 'active', true);
    }
}, 10, 1);
add_action('deactivated_plugin', static function ($plugin): void {
    if (nibwp_history_on()) {
        nibwp_history_track('plugin', (string) $plugin, 'active', true, true);
        nibwp_history_buffer_after('plugin', (string) $plugin, 'active', false);
    }
}, 10, 1);
add_action('switch_theme', static function ($new_name, $new_theme = null, $old_theme = null): void {
    if (nibwp_history_on() && $old_theme instanceof WP_Theme && $new_theme instanceof WP_Theme) {
        nibwp_history_track('theme', 'site', 'stylesheet', $old_theme->get_stylesheet(), true);
        nibwp_history_buffer_after('theme', 'site', 'stylesheet', $new_theme->get_stylesheet());
    }
}, 10, 3);

/* ------------------------------------------------------------------ SQL -- */

/**
 * Writes that went to the database without WordPress's functions.
 *
 * Decided from the call stack, see nibwp_history_sql_caller(). Only "raw"
 * writes are flagged; WordPress API writes are already recorded by the hooks.
 */
function nibwp_history_raw_write_table(string $query): ?string
{
    // Leading comments ("/* x */ UPDATE", "-- x\nDELETE") must not hide a write.
    $query = (string) preg_replace('~^(?:\s*(?:/\*.*?\*/|--[^\n]*(?:\n|$)|#[^\n]*(?:\n|$)))*~s', '', $query);
    if (!preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE|CREATE)\b/i', $query)) {
        return null;
    }
    if (!preg_match('/^\s*(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE(?:\s+INTO)?|UPDATE(?:\s+IGNORE)?|DELETE(?:\s+\w+)?\s+FROM|ALTER\s+TABLE|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|TRUNCATE(?:\s+TABLE)?|CREATE\s+(?:TEMPORARY\s+)?TABLE(?:\s+IF\s+NOT\s+EXISTS)?)\s+`?([\w$]+)`?/i', $query, $m)) {
        return 'unknown';
    }

    return (string) $m[1];
}

/**
 * Who sent a write: "wp" (a WordPress API, recorded by the hooks), "raw"
 * (SQL from code the AI ran or a NibWP tool's own SQL: flagged, can't be
 * undone) or "ignore" (NibWP bookkeeping, or another plugin reacting to a
 * WordPress event, which follows from a change that is recorded).
 *
 * ponytail: stack heuristics. A plugin helper called through a WordPress
 * function without a hook in between is blamed on WordPress ("wp") and missed.
 *
 * @param list<array{file?: string}> $frames innermost first, as debug_backtrace gives them
 */
function nibwp_history_sql_caller(array $frames): string
{
    $inc = wp_normalize_path(ABSPATH . WPINC) . '/';
    $dropin = wp_normalize_path(WP_CONTENT_DIR) . '/db.php';
    $kind = 'nibwp_history_frame_kind';

    $in_other = false;
    foreach ($frames as $frame) {
        $file = wp_normalize_path((string) ($frame['file'] ?? ''));
        if ($file === '') {
            continue;
        }
        $hook = $file === $inc . 'class-wp-hook.php' || $file === $inc . 'plugin.php';
        if (!$in_other) {
            // wpdb, a db.php drop-in and the hook machinery are the road, not the caller.
            if ($hook || $file === $inc . 'class-wpdb.php' || $file === $dropin || str_contains($file, '/includes/history/history-')) {
                continue;
            }
            $k = $kind($file);
            if ($k === 'eval' || $k === 'own') {
                return 'raw';
            }
            if ($k === 'wp' || $k === 'book') {
                return $k === 'wp' ? 'wp' : 'ignore';
            }
            $in_other = true;
            continue;
        }
        // Inside another plugin: did the AI's code call it, or did WordPress?
        if ($hook) {
            return 'ignore';
        }
        $k = $kind($file);
        if ($k === 'eval' || $k === 'own') {
            return 'raw';
        }
        if ($k === 'wp' || $k === 'book') {
            return 'ignore';
        }
    }

    return 'ignore';
}

/** Whose file a stack frame is in: "eval", "wp" (core), "book" (NibWP bookkeeping), "own" (NibWP) or "other". */
function nibwp_history_frame_kind(string $file): string
{
    static $own = null, $wp = null;
    if ($own === null) {
        $own = wp_normalize_path(dirname(__DIR__, 2)) . '/';
        $wp = [wp_normalize_path(ABSPATH . WPINC) . '/', wp_normalize_path(ABSPATH . 'wp-admin') . '/'];
    }
    if (str_contains($file, "eval()'d code")) {
        return 'eval';
    }
    foreach ($wp as $dir) {
        if (str_starts_with($file, $dir)) {
            return 'wp';
        }
    }
    if (str_starts_with($file, $own)) {
        $rel = substr($file, strlen($own));
        foreach (NIBWP_HISTORY_BOOKKEEPING_FILES as $b) {
            if (str_starts_with($rel, $b)) {
                return 'book';
            }
        }
        return 'own';
    }

    return 'other';
}

/**
 * Whether a write comes from another plugin (or the theme) reacting to a
 * WordPress event, rather than from the AI's own call: the first caller that
 * is not WordPress is someone else's code, and a hook sits between it and the
 * AI's code. Those are side effects; undo leaves them alone.
 *
 * @param list<array{file?: string}> $frames innermost first
 */
function nibwp_history_is_reaction(array $frames): bool
{
    $inc = wp_normalize_path(ABSPATH . WPINC) . '/';
    $other = false;
    foreach ($frames as $frame) {
        $file = wp_normalize_path((string) ($frame['file'] ?? ''));
        if ($file === '' || str_contains($file, '/includes/history/history-')) {
            continue;
        }
        $hook = $file === $inc . 'class-wp-hook.php' || $file === $inc . 'plugin.php';
        if ($other && $hook) {
            return true;
        }
        $k = nibwp_history_frame_kind($file);
        if ($k === 'eval' || $k === 'own' || $k === 'book') {
            return false;
        }
        if ($k === 'other') {
            $other = true;
        }
    }

    return false;
}

add_filter('query', static function ($query) {
    if (!nibwp_history_on() || !is_string($query)) {
        return $query;
    }
    $table = nibwp_history_raw_write_table($query);
    if ($table === null || nibwp_history_sql_caller(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40)) !== 'raw') {
        return $query;
    }
    global $wpdb;
    $short = str_starts_with($table, $wpdb->prefix) ? substr($table, strlen($wpdb->prefix)) : $table;
    nibwp_history_flag('raw_sql', $short);

    return $query;
});

/* ---------------------------------------------------------------- files -- */

/** Site-relative name for a file, as History shows it. */
function nibwp_history_file_key(string $path): string
{
    $abs = wp_normalize_path($path);
    $root = wp_normalize_path(ABSPATH);

    return str_starts_with($abs, $root) ? substr($abs, strlen($root)) : $abs;
}

/** Call before a file tool writes or deletes: keeps what was there. */
function nibwp_history_file_before(string $path): void
{
    if (function_exists('nibwp_history_guard_path')) {
        nibwp_history_guard_path($path);
    }
    if (!nibwp_history_on()) {
        return;
    }
    $exists = is_file($path);
    $size = $exists ? (int) filesize($path) : 0;
    if ($exists && $size > NIBWP_HISTORY_MAX_VALUE) {
        nibwp_history_track('file', nibwp_history_file_key($path), 'content', null, true, false, 'too_large');
        return;
    }
    $content = $exists ? (string) file_get_contents($path) : null;
    nibwp_history_track('file', nibwp_history_file_key($path), 'content', nibwp_history_file_value($path, $content), $exists);
}

/**
 * The value History keeps for a file's content: sensitive files (wp-config,
 * .env, keys) sealed whole, so their secrets never sit readable in History.
 */
function nibwp_history_file_value(string $path, ?string $content): ?string
{
    return $content !== null && $content !== '' && nibwp_history_is_sensitive_file($path) ? nibwp_history_seal($content) : $content;
}

/** Call after the write or delete: keeps what is there now. */
function nibwp_history_file_after(string $path): void
{
    if (!nibwp_history_on()) {
        return;
    }
    clearstatcache(true, $path);
    $now = is_file($path) && filesize($path) <= NIBWP_HISTORY_MAX_VALUE ? (string) file_get_contents($path) : null;
    nibwp_history_buffer_after('file', nibwp_history_file_key($path), 'content', is_file($path) && $now === null ? '[too large]' : nibwp_history_file_value($path, $now));
}
