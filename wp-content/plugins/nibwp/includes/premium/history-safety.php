<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * History safety net (Pro): restore points, a health check after risky AI
 * calls, automatic rollback and a rescue link that works on a broken site.
 *
 * Risky = running code, installing/updating/activating/deleting plugins or
 * themes, switching theme, writing PHP. Those can take a site down in a way
 * History's per-field undo alone can't reach (a plugin's files replaced by an
 * update), so a restore point is kept: the plugin/theme settings when the
 * call starts, and a plugin or theme folder just before an upgrade or delete
 * touches it.
 */

require_once __DIR__ . '/history-rescue-core.php';

const NIBWP_HISTORY_RISKY_ABILITIES = ['nibwp/execute-php', 'nibwp/wp-activate-plugin', 'nibwp/wp-deactivate-plugin', 'nibwp/wp-install-plugin', 'nibwp/wp-update-plugin', 'nibwp/wp-delete-plugin', 'nibwp/wp-activate-theme', 'nibwp/wp-install-theme', 'nibwp/wp-update-theme', 'nibwp/wp-delete-theme'];
const NIBWP_HISTORY_FILE_ABILITIES = ['nibwp/write-file', 'nibwp/edit-file', 'nibwp/delete-file', 'nibwp/disable-file', 'nibwp/enable-file'];

/** Whether a call can take the site down, from its ability and arguments. */
function nibwp_history_is_risky_call(string $ability, array $params): bool
{
    if (in_array($ability, NIBWP_HISTORY_RISKY_ABILITIES, true)) {
        return true;
    }
    if (in_array($ability, NIBWP_HISTORY_FILE_ABILITIES, true)) {
        $path = strtolower((string) ($params['path'] ?? $params['file'] ?? ''));
        return str_ends_with($path, '.php') || basename($path) === '.htaccess' || str_ends_with($path, '.php.disabled');
    }

    return false;
}

function nibwp_history_restore_root(): string
{
    return wp_normalize_path(WP_CONTENT_DIR) . '/nibwp-restore/';
}

/** Make a folder closed to the web (Apache) and unlistable (any server). */
function nibwp_history_close_dir(string $dir): void
{
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    if (!is_file($dir . 'index.php')) {
        file_put_contents($dir . 'index.php', "<?php\n// Silence is golden.\n");
    }
    if (!is_file($dir . '.htaccess')) {
        file_put_contents($dir . '.htaccess', "Require all denied\nDeny from all\n");
    }
}

/**
 * The restore folder of a set: "<set>-<16 random hex>", so its address can't
 * be guessed on servers that ignore .htaccess.
 */
function nibwp_history_restore_dir(int $set_id): string
{
    $root = nibwp_history_restore_root();
    nibwp_history_close_dir($root);
    $dir = nibwp_rescue_find_dir($root, $set_id);
    if ($dir === null) {
        $dir = $root . $set_id . '-' . bin2hex(random_bytes(8)) . '/';
    }
    nibwp_history_close_dir($dir);

    return $dir;
}

/** The set a restore point belongs to: the AI call's own set, not a batch step's. */
function nibwp_history_restore_owner(): int
{
    $calls = (array) ($GLOBALS['nibwp_history_safety_calls'] ?? []);
    if ($calls !== []) {
        $last = end($calls);
        return (int) ($last['set'] ?? 0);
    }

    return function_exists('nibwp_history_current_set') ? nibwp_history_current_set() : 0;
}

/** Keep the plugin and theme settings as they are at the start of a risky call. */
function nibwp_history_restore_begin(int $set_id): void
{
    if ($set_id <= 0) {
        return;
    }
    $dir = nibwp_history_restore_dir($set_id);
    if (is_file($dir . 'options.json')) {
        return;
    }
    $opts = [
        'active_plugins' => (array) get_option('active_plugins', []),
        'template' => (string) get_option('template'),
        'stylesheet' => (string) get_option('stylesheet'),
        'at' => time(),
    ];
    file_put_contents($dir . 'options.json', (string) wp_json_encode($opts));
}

/**
 * The folders a restore point holds, as "plugins/<slug>" / "themes/<slug>":
 * only what NibWP copied there itself, never anything else found in it.
 *
 * @return list<string>
 */
function nibwp_history_restore_kept(string $dir): array
{
    $kept = json_decode((string) @file_get_contents($dir . 'kept.json'), true);

    return array_values(array_filter(array_map('strval', is_array($kept) ? $kept : []), static fn($k) => (bool) preg_match('~^(plugins|themes)/[^/\\\\]+$~', $k) && !str_contains($k, '..')));
}

/** Copy a plugin or theme folder into the call's restore point, once, all-or-nothing. */
function nibwp_history_restore_keep(string $kind, string $slug): void
{
    $set = nibwp_history_restore_owner();
    $slug = sanitize_file_name($slug);
    if ($set <= 0 || $slug === '' || $slug === '.' || !in_array($kind, ['plugins', 'themes'], true)) {
        return;
    }
    $src = $kind === 'plugins' ? WP_PLUGIN_DIR . '/' . $slug : get_theme_root($slug) . '/' . $slug;
    if (!is_dir($src)) {
        return;
    }
    nibwp_history_restore_begin($set);
    $dest = nibwp_history_restore_dir($set) . $kind . '/' . $slug;
    if (is_dir($dest)) {
        return;
    }
    wp_mkdir_p(dirname($dest));
    if (nibwp_rescue_copy_safe($src, $dest)) {
        $dir = nibwp_history_restore_dir($set);
        $kept = nibwp_history_restore_kept($dir);
        $kept[] = $kind . '/' . $slug;
        file_put_contents($dir . 'kept.json', (string) wp_json_encode(array_values(array_unique($kept))));
    }
}

add_filter('upgrader_pre_install', static function ($ok, $extra = []) {
    if (function_exists('nibwp_history_on') && nibwp_history_on() && is_array($extra)) {
        if (!empty($extra['plugin'])) {
            nibwp_history_restore_keep('plugins', dirname((string) $extra['plugin']));
        }
        if (!empty($extra['theme'])) {
            nibwp_history_restore_keep('themes', (string) $extra['theme']);
        }
    }
    return $ok;
}, 1, 2);
add_action('delete_plugin', static function ($plugin_file): void {
    if (function_exists('nibwp_history_on') && nibwp_history_on()) {
        nibwp_history_restore_keep('plugins', dirname((string) $plugin_file));
    }
});
add_action('delete_theme', static function ($stylesheet): void {
    if (function_exists('nibwp_history_on') && nibwp_history_on()) {
        nibwp_history_restore_keep('themes', (string) $stylesheet);
    }
});

/**
 * Write down what the call changed, right after it, so a rescue days later
 * reverts only that: plugins it turned on/off, its theme switch, and the
 * state of each folder it replaced (a folder that changes again after this
 * is never downgraded).
 *
 * @param list<int> $ids the call's set and its step sets
 */
function nibwp_history_restore_record(int $set_id, array $ids): void
{
    $dir = nibwp_rescue_find_dir(nibwp_history_restore_root(), $set_id);
    if ($dir === null) {
        return;
    }
    $before = json_decode((string) @file_get_contents($dir . 'options.json'), true);
    $before = is_array($before) ? $before : [];
    $was = array_map('strval', (array) ($before['active_plugins'] ?? []));
    $now = array_map('strval', (array) get_option('active_plugins', []));
    $folders = [];
    $bases = ['plugins' => WP_PLUGIN_DIR, 'themes' => get_theme_root()];
    foreach (nibwp_history_restore_kept($dir) as $kept) {
        [$kind, $slug] = explode('/', $kept, 2);
        if (is_dir($dir . $kept)) {
            $folders[$kept] = nibwp_rescue_fingerprint(wp_normalize_path($bases[$kind]) . '/' . $slug);
        }
    }
    file_put_contents($dir . 'changed.json', (string) wp_json_encode([
        'at' => (int) ($before['at'] ?? time()),
        'plugins_on' => array_values(array_diff($now, $was)),
        'plugins_off' => array_values(array_diff($was, $now)),
        'stylesheet_before' => (string) ($before['stylesheet'] ?? ''),
        'template_before' => (string) ($before['template'] ?? ''),
        'stylesheet_after' => (string) get_option('stylesheet'),
        'theme_root' => wp_normalize_path(get_theme_root()),
        'folders' => $folders,
    ]));
    file_put_contents($dir . 'sets.json', (string) wp_json_encode(array_values(array_map('intval', $ids))));
}

/**
 * Put a restore point back right after a failed check (same request, so the
 * whole settings snapshot is still the right one): folders all-or-nothing,
 * then the plugin and theme settings.
 *
 * @return array{files: int, options: bool}
 */
function nibwp_history_restore_apply(int $set_id): array
{
    $dir = nibwp_rescue_find_dir(nibwp_history_restore_root(), $set_id);
    $out = ['files' => 0, 'options' => false];
    if ($dir === null) {
        return $out;
    }
    $bases = ['plugins' => WP_PLUGIN_DIR, 'themes' => get_theme_root()];
    foreach (nibwp_history_restore_kept($dir) as $kept) {
        [$kind, $slug] = explode('/', $kept, 2);
        if (is_dir($dir . $kept) && nibwp_rescue_copy_safe($dir . $kept, wp_normalize_path($bases[$kind]) . '/' . $slug)) {
            $out['files']++;
        }
    }
    $opts = json_decode((string) @file_get_contents($dir . 'options.json'), true);
    if (is_array($opts)) {
        update_option('active_plugins', array_values((array) ($opts['active_plugins'] ?? [])));
        foreach (['template', 'stylesheet'] as $k) {
            if (!empty($opts[$k]) && get_option($k) !== $opts[$k]) {
                update_option($k, (string) $opts[$k]);
            }
        }
        $out['options'] = true;
    }

    return $out;
}

/* ------------------------------------------------- health check, rollback -- */

add_filter('mcp_adapter_pre_tool_call', 'nibwp_history_safety_on_call', 1000, 3);
add_filter('mcp_adapter_tool_call_result', 'nibwp_history_safety_on_result', 20, 3);
add_action('nibwp_history_pruned', 'nibwp_history_restore_prune');

/**
 * Right after History opened the call's set (priority 999): note whether the
 * call is risky and, if so, keep the plugin and theme settings it starts with.
 *
 * @param mixed $args
 * @param mixed $mcp_tool
 * @return mixed
 */
function nibwp_history_safety_on_call($args, $tool_name = '', $mcp_tool = null)
{
    if (is_wp_error($args) || !function_exists('nibwp_history_current_set') || nibwp_history_current_set() <= 0) {
        return $args;
    }
    try {
        $set = nibwp_history_current_set();
        $call = nibwp_history_ability_from_call((string) $tool_name, is_array($args) ? $args : [], $mcp_tool);
        $risky = nibwp_history_is_risky_call($call['ability'], (array) $call['params']);
        if (!$risky && $call['ability'] === 'nibwp/multi-execute') {
            foreach ((array) ($call['params']['steps'] ?? []) as $step) {
                $step = (array) $step;
                if (nibwp_history_is_risky_call((string) ($step['ability'] ?? ''), (array) ($step['params'] ?? $step['parameters'] ?? []))) {
                    $risky = true;
                    break;
                }
            }
        }
        $baseline = '';
        if ($risky) {
            nibwp_history_restore_begin($set);
            if (get_option('nibwp_history_safety_check', '1') === '1') {
                $baseline = nibwp_history_health_baseline();
            }
        }
        $opened = (array) ($GLOBALS['nibwp_history_opened'] ?? []);
        $GLOBALS['nibwp_history_safety_calls'][] = ['set' => $set, 'risky' => $risky, 'from' => max(0, count($opened) - 1), 'baseline' => $baseline];
    } catch (Throwable $e) {
        if (function_exists('nibwp_history_log_failure')) {
            nibwp_history_log_failure($e);
        }
    }

    return $args;
}

/**
 * After History closed the call (priority 10): check the site, and roll the
 * whole call back if it broke. Never breaks the call itself.
 *
 * @param mixed $result
 * @return mixed
 */
function nibwp_history_safety_on_result($result, $args = [], $tool_name = '')
{
    $calls = (array) ($GLOBALS['nibwp_history_safety_calls'] ?? []);
    if ($calls === []) {
        return $result;
    }
    $c = array_pop($calls);
    $GLOBALS['nibwp_history_safety_calls'] = $calls;
    try {
        return nibwp_history_safety_after($c, $result);
    } catch (Throwable $e) {
        if (function_exists('nibwp_history_log_failure')) {
            nibwp_history_log_failure($e);
        }
        return $result;
    }
}

/**
 * @param array{set: int, risky: bool, from: int} $c
 * @param mixed $result
 * @return mixed
 */
function nibwp_history_safety_after(array $c, $result)
{
    if (get_option('nibwp_history_safety_check', '1') !== '1') {
        return $result;
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', array_slice((array) ($GLOBALS['nibwp_history_opened'] ?? []), (int) $c['from'])))));
    if (!in_array((int) $c['set'], $ids, true)) {
        array_unshift($ids, (int) $c['set']);
    }
    if (!$c['risky'] && !nibwp_history_sets_touch_risky($ids)) {
        // Any call may have fixed a failing site: the next risky one checks afresh.
        if ((get_transient('nibwp_history_health_last')['status'] ?? '') === 'failed') {
            delete_transient('nibwp_history_health_last');
        }
        return $result;
    }
    nibwp_history_restore_record((int) $c['set'], $ids);

    $health = nibwp_history_health_check();
    if ($health['status'] === 'failed' && ($c['baseline'] ?? '') === 'failed') {
        // The site was failing before this call: not this call's doing, and
        // rolling it back would stop the AI from diagnosing or fixing it.
        nibwp_history_safety_flag((int) $c['set'], ['health' => 'already_failing', 'health_detail' => $health['detail']]);
        return $result;
    }
    nibwp_history_safety_flag((int) $c['set'], ['health' => $health['status'], 'health_detail' => $health['detail']]);
    if ($health['status'] === 'ok') {
        set_transient('nibwp_history_health_last', ['status' => 'ok', 'at' => time()], 10 * MINUTE_IN_SECONDS);
    }
    if ($health['status'] === 'failed') {
        set_transient('nibwp_history_health_last', ['status' => 'failed', 'at' => time()], 10 * MINUTE_IN_SECONDS);
    }
    if ($health['status'] !== 'failed' || get_option('nibwp_history_safety_rollback', '1') !== '1') {
        return $result;
    }

    // Roll back the whole call: what History recorded, then the restore point.
    $choices = [];
    foreach (nibwp_history_plan_undo($ids)['items'] as $item) {
        if ($item['status'] === 'conflict') {
            $choices[$item['change_id']] = 'restore';
        }
    }
    nibwp_history_apply_undo($ids, $choices, true);
    nibwp_history_restore_apply((int) $c['set']);
    $after = nibwp_history_health_check();
    // Remember how the site is now: if the rollback did not fix it, the AI's
    // next attempt to repair it must not be blamed for it.
    set_transient('nibwp_history_health_last', ['status' => $after['status'] === 'failed' ? 'failed' : 'ok', 'at' => time()], 10 * MINUTE_IN_SECONDS);
    $first = nibwp_history_first_line($health['detail']);
    nibwp_history_safety_flag((int) $c['set'], ['rolled_back' => true, 'health_after' => $after['status']]);
    nibwp_history_safety_alert((int) $c['set'], $first, $after['status']);

    $msg = sprintf('Rolled back — the site showed a critical error: %s. Everything this call changed was undone.', $first);
    if ($after['status'] === 'failed') {
        $msg .= ' The site still fails its check after the rollback; the owner has been emailed a rescue link.';
    }

    return is_array($result) && array_key_exists('success', $result) ? ['success' => false, 'error' => $msg] : new WP_Error('nibwp_rolled_back', $msg);
}

/** Whether these sets changed plugins, the theme, or PHP/.htaccess files, or ran risky abilities. */
function nibwp_history_sets_touch_risky(array $ids): bool
{
    global $wpdb;

    $ids = array_values(array_filter(array_map('intval', $ids)));
    if ($ids === []) {
        return false;
    }
    $in = implode(',', $ids);
    $abilities = "'" . implode("','", array_map('esc_sql', NIBWP_HISTORY_RISKY_ABILITIES)) . "'";
    // phpcs:ignore WordPress.DB.PreparedSQL -- integer list and constant names built above
    $hit = $wpdb->get_var("SELECT 1 FROM {$wpdb->prefix}nibwp_changes WHERE set_id IN ($in) AND (object_type IN ('plugin', 'theme') OR (object_type = 'file' AND (object_id LIKE '%.php' OR object_id LIKE '%.htaccess'))) LIMIT 1")
        // phpcs:ignore WordPress.DB.PreparedSQL -- as above
        ?: $wpdb->get_var("SELECT 1 FROM {$wpdb->prefix}nibwp_audit_log WHERE id IN ($in) AND ability IN ($abilities) LIMIT 1");

    return (bool) $hit;
}

/**
 * The site's health before a risky call, from a check in the last ten
 * minutes or a fresh one: ok | failed | skipped.
 */
function nibwp_history_health_baseline(): string
{
    $last = get_transient('nibwp_history_health_last');
    if (is_array($last) && isset($last['status'])) {
        return (string) $last['status'];
    }
    $now = nibwp_history_health_check();
    set_transient('nibwp_history_health_last', ['status' => $now['status'], 'at' => time()], 10 * MINUTE_IN_SECONDS);

    return $now['status'];
}

/**
 * Load the home page and the login page the way a visitor would.
 *
 * @return array{status: string, detail: string} ok | failed | skipped (the check could not tell)
 */
function nibwp_history_health_check(): array
{
    $pre = apply_filters('pre_nibwp_history_health_check', null);
    if (is_array($pre)) {
        return ['status' => (string) ($pre['status'] ?? 'skipped'), 'detail' => (string) ($pre['detail'] ?? '')];
    }
    foreach ([add_query_arg('nibwp_health', (string) time(), home_url('/')), wp_login_url()] as $url) {
        $r = wp_remote_get($url, [
            'timeout' => 15,
            'redirection' => 3,
            'sslverify' => false,
            'cookies' => [],
            'headers' => ['Cache-Control' => 'no-cache'],
            'user-agent' => 'NibWP site check',
        ]);
        if (is_wp_error($r)) {
            return ['status' => 'skipped', 'detail' => $r->get_error_message()];
        }
        $verdict = nibwp_history_classify_response((int) wp_remote_retrieve_response_code($r), (string) wp_remote_retrieve_body($r));
        if ($verdict['status'] !== 'ok') {
            return $verdict;
        }
    }

    return ['status' => 'ok', 'detail' => ''];
}

/**
 * What one answer says about the site. Broken = a PHP fatal printed on the
 * page, or a 500. Not broken, just unknown: firewall and rate-limit answers,
 * maintenance and gateway errors (502/503/504) without a fatal on the page.
 * Words like "Fatal error" in ordinary content are not a fatal.
 *
 * @return array{status: string, detail: string}
 */
function nibwp_history_classify_response(int $code, string $body): array
{
    $fatal = nibwp_history_fatal_line($body);
    if ($fatal !== '') {
        return ['status' => 'failed', 'detail' => $fatal];
    }
    // Refused, rate-limited or briefly down: WordPress shows those on the same
    // page as its critical error, so they come first.
    if (in_array($code, [401, 403, 429, 502, 503, 504], true)) {
        return ['status' => 'skipped', 'detail' => sprintf('The site answered %d to the check, so it could not tell whether the site works.', $code)];
    }
    // WordPress's own critical-error page, also when it comes after the page
    // started (code 200) and in any language: its markup, not its words.
    if (str_contains($body, 'id="error-page"') && str_contains($body, 'wp-die-message')) {
        return ['status' => 'failed', 'detail' => 'There has been a critical error on this website.'];
    }
    if ($code >= 500) {
        return ['status' => 'failed', 'detail' => str_contains($body, 'There has been a critical error on this website') ? 'There has been a critical error on this website.' : sprintf('The site answered with error %d.', $code)];
    }

    return ['status' => 'ok', 'detail' => ''];
}

/** The PHP fatal printed on a page (PHP's own HTML form only), or ''. */
function nibwp_history_fatal_line(string $html): string
{
    if (preg_match('~<b>(Fatal|Parse) error</b>:\s*(.+?)(?:<br|\n|$)~i', $html, $m)) {
        return 'PHP ' . $m[1] . ' error: ' . trim(wp_strip_all_tags($m[2]));
    }

    return '';
}

function nibwp_history_first_line(string $text): string
{
    $line = trim((string) strtok(trim($text), "\n"));

    return mb_strlen($line) > 240 ? mb_substr($line, 0, 240) . '…' : $line;
}

/** Merge keys into a set's flags. */
function nibwp_history_safety_flag(int $set_id, array $add): void
{
    global $wpdb;

    $table = $wpdb->prefix . 'nibwp_audit_log';
    $flags = json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT flags FROM $table WHERE id = %d", $set_id)), true);
    $flags = array_merge(is_array($flags) ? $flags : [], $add);
    $GLOBALS['nibwp_history_writing'] = true;
    $wpdb->update($table, ['flags' => (string) wp_json_encode($flags)], ['id' => $set_id]);
    $GLOBALS['nibwp_history_writing'] = false;
}

/** Email the site admin that a change was rolled back, with the rescue link. */
function nibwp_history_safety_alert(int $set_id, string $first_line, string $after): void
{
    if (get_option('nibwp_history_safety_alerts', '1') !== '1') {
        return;
    }
    $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
    $summary = function_exists('nibwp_history_set') ? (string) (nibwp_history_set($set_id)['summary'] ?? '') : '';
    $lines = [
        /* translators: %s: site name */
        sprintf(__('An AI tool made a change on %s that broke the site, so NibWP rolled it back.', 'nibwp'), $site),
        '',
    ];
    if ($summary !== '') {
        /* translators: %s: what the AI changed */
        $lines[] = sprintf(__('What it changed: %s', 'nibwp'), $summary);
    }
    /* translators: %s: the error the site showed */
    $lines[] = sprintf(__('What the site showed: %s', 'nibwp'), $first_line);
    $lines[] = $after === 'failed' ? __('The site still fails its check after the rollback. Use the rescue link below.', 'nibwp') : __('The site works again.', 'nibwp');
    $lines[] = '';
    $lines[] = __('See it in History:', 'nibwp') . ' ' . admin_url('admin.php?page=nibwp-history#set-' . $set_id);
    if ($after === 'failed' && function_exists('nibwp_rescue_mint')) {
        $lines[] = __('Rescue link (works even if wp-admin does not load):', 'nibwp') . ' ' . nibwp_rescue_mint($set_id);
        $lines[] = __('If your host blocks that link, use the recovery-mode email WordPress sends when a plugin breaks the site.', 'nibwp');
    }
    /* translators: %s: site name */
    wp_mail((string) get_option('admin_email'), sprintf(__('[%s] An AI change was rolled back', 'nibwp'), $site), implode("\n", $lines));
}

/** Restore points leave a day after a healthy check, or with the set's details. */
function nibwp_history_restore_prune(string $detail_cut = ''): void
{
    global $wpdb;

    $root = nibwp_history_restore_root();
    if (!is_dir($root)) {
        return;
    }
    $day_ago = gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - DAY_IN_SECONDS);
    foreach (glob($root . '*', GLOB_ONLYDIR) ?: [] as $dir) {
        $set = (int) basename((string) $dir);
        if ($set <= 0) {
            continue;
        }
        $row = $wpdb->get_row($wpdb->prepare("SELECT created_at, flags FROM {$wpdb->prefix}nibwp_audit_log WHERE id = %d", $set), ARRAY_A);
        $flags = $row ? json_decode((string) $row['flags'], true) : null;
        $healthy_old = $row && is_array($flags) && ($flags['health'] ?? '') === 'ok' && (string) $row['created_at'] < $day_ago;
        $expired = $row && $detail_cut !== '' && (string) $row['created_at'] < $detail_cut;
        if (!$row || $healthy_old || $expired) {
            nibwp_history_rmdir((string) $dir);
        }
    }
}

/** A single-use rescue link for a set, valid seven days (only its hash is stored). */
function nibwp_rescue_mint(int $set_id): string
{
    return plugins_url('rescue.php', __FILE__) . '?t=' . nibwp_rescue_new_token($set_id);
}
