<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * The History screen: what AI tools changed on this site, in plain words,
 * grouped into work sessions, with what each thing was before.
 *
 * Each change has an Undo; a whole session has Undo all. Undo always goes
 * through a review screen that says what goes back, what changed since (the
 * owner picks), and what can't be undone. Replaces the Audit Log, whose
 * address redirects here.
 */

// admin_menu, not admin_init: WordPress refuses an unknown page before admin_init runs.
add_action('admin_menu', static function (): void {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a redirect, no action taken
    if (isset($_GET['page']) && $_GET['page'] === 'nibwp-audit-log') {
        wp_safe_redirect(admin_url('admin.php?page=nibwp-history'));
        exit;
    }
});

add_action('admin_post_nibwp_history_settings', static function (): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to change these settings.', 'nibwp'), '', ['response' => 403]);
    }
    check_admin_referer('nibwp_history_settings');
    foreach (['detail', 'trail'] as $which) {
        $key = 'nibwp_history_' . $which . '_days';
        if (isset($_POST[$key])) {
            update_option($key, max(1, min(3650, absint($_POST[$key]))), false);
        }
    }
    if (defined('NIBWP_PREMIUM_AVAILABLE')) {
        foreach (['check', 'rollback', 'alerts'] as $which) {
            update_option('nibwp_history_safety_' . $which, empty($_POST['nibwp_history_safety_' . $which]) ? '' : '1', false);
        }
        if (function_exists('nibwp_guard_on')) {
            update_option('nibwp_history_guard', empty($_POST['nibwp_history_guard']) ? '' : '1', true);
        }
        if (function_exists('nibwp_guard_kind_labels')) {
            $kinds = array_map('sanitize_key', (array) wp_unslash($_POST['nibwp_history_approve'] ?? [])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized here
            update_option('nibwp_history_approve', array_values(array_intersect(array_keys(nibwp_guard_kind_labels()), $kinds)), false);
        }
    }
    wp_safe_redirect(add_query_arg(['page' => 'nibwp-history', 'tab' => 'settings', 'saved' => '1'], admin_url('admin.php')));
    exit;
});

add_action('admin_post_nibwp_history_rescue', static function (): void {
    if (!current_user_can('manage_options') || !function_exists('nibwp_rescue_mint')) {
        wp_die(esc_html__('You are not allowed to do this.', 'nibwp'), '', ['response' => 403]);
    }
    check_admin_referer('nibwp_history_rescue');
    $set = absint($_GET['set'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification -- checked above
    set_transient('nibwp_history_rescue_' . get_current_user_id(), nibwp_rescue_mint($set), 10 * MINUTE_IN_SECONDS);
    wp_safe_redirect(admin_url('admin.php?page=nibwp-history&rescue=1#set-' . $set));
    exit;
});

add_action('admin_post_nibwp_history_undo', static function (): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to undo changes.', 'nibwp'), '', ['response' => 403]);
    }
    check_admin_referer('nibwp_history_undo');
    $ints = static fn(string $k): array => array_values(array_filter(array_map('intval', explode(',', isset($_POST[$k]) ? sanitize_text_field(wp_unslash((string) $_POST[$k])) : '')))); // phpcs:ignore WordPress.Security.NonceVerification -- checked above
    $choices = [];
    foreach ((array) ($_POST['choice'] ?? []) as $id => $c) { // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- checked above, values mapped below
        $choices[(int) $id] = $c === 'restore' ? 'restore' : 'keep';
    }
    $r = nibwp_history_apply_undo($ints('ids'), $choices, !empty($_POST['confirm']), $ints('only'));
    $args = ['page' => 'nibwp-history'];
    if (is_wp_error($r)) {
        $args += ['tab' => 'undo', 'ids' => implode(',', $ints('ids')), 'only' => implode(',', $ints('only')), 'undo_error' => $r->get_error_code()];
    } else {
        $args += ['undone' => (int) $r['restored'], 'kept' => (int) $r['kept'], 'failed' => count(array_filter($r['items'], static fn($i) => $i['status'] === 'failed'))];
    }
    wp_safe_redirect(add_query_arg(array_filter($args, static fn($v) => $v !== '' && $v !== 0), admin_url('admin.php')));
    exit;
});

/**
 * Which tool a session came from, for its label and logo.
 *
 * @return array{label: string, client: string}
 */
function nibwp_history_connection_info(string $session_key, int $user_id): array
{
    static $cache = [];
    $ck = $session_key . '|' . $user_id;
    if (isset($cache[$ck])) {
        return $cache[$ck];
    }
    $clients = function_exists('nibwp_connect_clients') ? nibwp_connect_clients() : [];
    $out = ['label' => __('An AI tool', 'nibwp'), 'client' => ''];

    if (str_starts_with($session_key, 'key:')) {
        $uuid = substr($session_key, 4);
        $pw = ($user_id > 0 && class_exists('WP_Application_Passwords')) ? WP_Application_Passwords::get_user_application_password($user_id, $uuid) : null;
        $map = $user_id > 0 ? get_user_meta($user_id, 'nibwp_key_clients', true) : [];
        $name = is_array($pw) && function_exists('nibwp_connect_key_label') ? nibwp_connect_key_label((string) $pw['name']) : '';
        $client = is_array($map) && isset($map[$uuid]) ? (string) $map[$uuid] : ($name !== '' && function_exists('nibwp_connect_guess_client') ? nibwp_connect_guess_client($name) : '');
        $label = $clients[$client]['label'] ?? '';
        $out = [
            'label' => $label !== '' && $client !== 'other' ? (string) $label : ($name !== '' ? $name : __('A disconnected tool', 'nibwp')),
            'client' => $client,
        ];
    } elseif (str_starts_with($session_key, 'user:')) {
        $u = get_userdata((int) substr($session_key, 5));
        /* translators: %s: user's display name */
        $out = ['label' => $u ? sprintf(__('Signed in as %s', 'nibwp'), $u->display_name) : __('A signed-in user', 'nibwp'), 'client' => ''];
    } elseif ($session_key !== '') {
        $c = function_exists('nibwp_oauth_client') ? nibwp_oauth_client($session_key) : null;
        $name = is_array($c) ? (string) ($c['client_name'] ?? $c['name'] ?? '') : '';
        $client = $name !== '' && function_exists('nibwp_connect_guess_client') ? nibwp_connect_guess_client($name) : '';
        $out = ['label' => $name !== '' ? $name : __('An AI tool', 'nibwp'), 'client' => $client];
    }

    return $cache[$ck] = $out;
}

/**
 * Changes of many sets in one query, values safe to show.
 *
 * @param list<int> $ids
 * @return array<int, list<array>>
 */
function nibwp_history_changes_for(array $ids): array
{
    global $wpdb;

    $ids = array_values(array_filter(array_map('intval', $ids)));
    if ($ids === []) {
        return [];
    }
    $in = implode(',', $ids);
    // phpcs:ignore WordPress.DB.PreparedSQL -- integer list built above
    // Only short values come along: they make the sentences. The before/after view loads on open.
    $rows = (array) $wpdb->get_results("SELECT id, set_id, object_type, object_id, field, IF(LENGTH(before_value) > 4096, NULL, before_value) AS before_value, IF(LENGTH(after_value) > 4096, NULL, after_value) AS after_value, existed_before, undoable, reason FROM {$wpdb->prefix}nibwp_changes WHERE set_id IN ($in) ORDER BY id ASC", ARRAY_A);
    $out = [];
    foreach ($rows as $c) {
        $out[(int) $c['set_id']][] = nibwp_history_shape_change($c);
    }

    return $out;
}

/** A stored change row, safe to show. */
function nibwp_history_shape_change(array $c): array
{
    return [
        'id' => (int) $c['id'],
        'set_id' => (int) $c['set_id'],
        'object_type' => (string) $c['object_type'],
        'object_id' => (string) $c['object_id'],
        'field' => (string) $c['field'],
        'before' => nibwp_history_public(nibwp_history_load_value($c['before_value'])),
        'after' => nibwp_history_public(nibwp_history_load_value($c['after_value'])),
        'existed_before' => (bool) $c['existed_before'],
        'undoable' => (bool) $c['undoable'],
        'reason' => (string) ($c['reason'] ?? ''),
        'expired' => ($c['reason'] ?? '') === 'expired',
    ];
}

/** @param mixed $v */
function nibwp_history_value_text($v): string
{
    if ($v === '[hidden]') {
        return __('Hidden', 'nibwp');
    }
    if ($v === null || $v === []) {
        return '';
    }
    if (is_bool($v)) {
        return $v ? __('On', 'nibwp') : __('Off', 'nibwp');
    }
    if (is_array($v) && count($v) === 1 && array_is_list($v) && is_scalar($v[0])) {
        return (string) $v[0];
    }
    if (is_array($v) || is_object($v)) {
        return (string) wp_json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    return (string) $v;
}

/** Before and after, side by side for short values, a line diff for long ones. */
function nibwp_history_diff_html(array $c): string
{
    if (!empty($c['expired'])) {
        return '<p class="nw-hi-muted">' . esc_html__('The details of this change are no longer kept.', 'nibwp') . '</p>';
    }
    if ($c['field'] === '__snapshot') {
        return '<p class="nw-hi-muted">' . esc_html__('A full copy of what was deleted is kept, so it can be brought back.', 'nibwp') . '</p>';
    }
    $before = nibwp_history_value_text($c['before']);
    $after = nibwp_history_value_text($c['after']);
    if ($c['object_type'] === 'post' && $c['field'] === 'post_status') {
        $before = nibwp_history_status_label($before);
        $after = nibwp_history_status_label($after);
    }
    $empty = '<span class="nw-hi-muted">' . esc_html__('Nothing', 'nibwp') . '</span>';

    $long = strlen($before) > 160 || strlen($after) > 160 || str_contains($before . $after, "\n");
    if ($long && function_exists('wp_text_diff')) {
        $diff = wp_text_diff($before, $after, ['show_split_view' => false]);
        if ($diff !== '') {
            return '<div class="nw-hi-textdiff">' . $diff . '</div>';
        }
    }

    return '<dl class="nw-hi-pair">'
        . '<div><dt>' . esc_html__('Before', 'nibwp') . '</dt><dd>' . ($before === '' ? $empty : esc_html($before)) . '</dd></div>'
        . '<div><dt>' . esc_html__('After', 'nibwp') . '</dt><dd>' . ($after === '' ? $empty : esc_html($after)) . '</dd></div>'
        . '</dl>';
}

function nibwp_history_reason_text(string $reason): string
{
    $map = [
        'too_large' => __('Too large to keep a copy of.', 'nibwp'),
        'password' => __('Passwords are never kept, so this can’t be put back.', 'nibwp'),
        'expired' => __('The details have expired.', 'nibwp'),
        'user_deleted' => __('A deleted user can’t be brought back automatically.', 'nibwp'),
        'raw_sql' => __('It was changed straight in the database, so there is no copy to put back.', 'nibwp'),
        'not_supported' => __('This kind of change can’t be put back automatically.', 'nibwp'),
        'sealed_unreadable' => __('This hidden value can no longer be read, because the site’s security keys changed. It is left as it is.', 'nibwp'),
    ];

    return $map[$reason] ?? __('This change can’t be put back automatically.', 'nibwp');
}

function nibwp_history_day_label(string $mysql): string
{
    $day = substr($mysql, 0, 10);
    $today = current_time('Y-m-d');
    if ($day === $today) {
        return __('Today', 'nibwp');
    }
    if ($day === gmdate('Y-m-d', (int) strtotime($today . ' -1 day'))) {
        return __('Yesterday', 'nibwp');
    }

    return date_i18n(get_option('date_format') ?: 'F j, Y', (int) strtotime($mysql));
}

function nibwp_history_time(string $mysql): string
{
    return date_i18n(get_option('time_format') ?: 'H:i', (int) strtotime($mysql));
}

/** @return array<string, int> session key => user id, for the filter */
function nibwp_history_known_connections(): array
{
    global $wpdb;

    $rows = (array) $wpdb->get_results("SELECT session_key, MAX(user_id) AS user_id FROM {$wpdb->prefix}nibwp_audit_log WHERE session_key IS NOT NULL AND session_key <> '' GROUP BY session_key ORDER BY MAX(id) DESC LIMIT 50", ARRAY_A);
    $out = [];
    foreach ($rows as $r) {
        $out[(string) $r['session_key']] = (int) $r['user_id'];
    }

    return $out;
}

function nibwp_render_history_page(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters
    $tab = isset($_GET['tab']) && in_array($_GET['tab'], ['settings', 'undo'], true) ? (string) $_GET['tab'] : 'history';
    $conn = isset($_GET['conn']) ? sanitize_text_field(wp_unslash((string) $_GET['conn'])) : '';
    $period = isset($_GET['period']) ? sanitize_key((string) $_GET['period']) : '7';
    $show = isset($_GET['show']) && in_array($_GET['show'], ['all', 'deleted', 'cant'], true) ? (string) $_GET['show'] : 'changes';
    $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
    $saved = isset($_GET['saved']);
    // phpcs:enable

    $base = admin_url('admin.php?page=nibwp-history');
    ?>
    <?php nibwp_render_admin_header(); ?>
    <div class="wrap nibwp-wrap nw-hi">
        <div class="nibwp-page-header">
            <div>
                <h1><?php esc_html_e('History', 'nibwp'); ?></h1>
                <p class="nibwp-subtitle"><?php esc_html_e('What AI tools changed on this site, and what each thing was before.', 'nibwp'); ?></p>
            </div>
        </div>

        <div class="nw-hi-bar">
            <nav class="nw-hi-tabs" aria-label="<?php esc_attr_e('History views', 'nibwp'); ?>">
                <a class="nw-hi-tab" href="<?php echo esc_url($base); ?>" <?php echo $tab !== 'settings' ? 'aria-current="page"' : ''; ?>><?php esc_html_e('Changes', 'nibwp'); ?></a>
                <a class="nw-hi-tab" href="<?php echo esc_url(add_query_arg('tab', 'settings', $base)); ?>" <?php echo $tab === 'settings' ? 'aria-current="page"' : ''; ?>><?php esc_html_e('Settings', 'nibwp'); ?></a>
            </nav>
            <?php if ($tab === 'history'): ?>
                <?php nibwp_history_render_filters($conn, $period, $show); ?>
            <?php endif; ?>
        </div>

        <?php
        if ($tab === 'settings') {
            nibwp_history_render_settings($saved);
        } elseif ($tab === 'undo') {
            nibwp_history_render_undo($base);
        } else {
            nibwp_history_render_notice();
            if (function_exists('nibwp_guard_render_waiting')) {
                nibwp_guard_render_waiting();
            }
            if (function_exists('nibwp_history_mark_seen')) {
                nibwp_history_mark_seen();
            }
            nibwp_history_render_list($conn, $period, $show, $paged, $base);
        }
        ?>
    </div>
    <script>
    (function () {
        document.querySelectorAll('.nw-hi-filters select').forEach(function (s) {
            s.addEventListener('change', function () { s.form.requestSubmit ? s.form.requestSubmit() : s.form.submit(); });
        });
        var api = <?php echo wp_json_encode(['url' => esc_url_raw(rest_url('nibwp/v1/history/diff')), 'nonce' => wp_create_nonce('wp_rest'), 'fail' => __('Could not load the details. Reload the page to try again.', 'nibwp')]); ?>;
        document.querySelectorAll('.nw-hi-change details').forEach(function (d) {
            d.addEventListener('toggle', function () {
                var box = d.querySelector('.nw-hi-detail[data-change]');
                if (!d.open || !box || box.dataset.loaded) { return; }
                box.dataset.loaded = '1';
                fetch(api.url + '?change=' + box.dataset.change, { headers: { 'X-WP-Nonce': api.nonce }, credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : Promise.reject(); })
                    .then(function (j) { box.innerHTML = j.html; box.removeAttribute('aria-busy'); })
                    .catch(function () { box.textContent = api.fail; box.removeAttribute('aria-busy'); delete box.dataset.loaded; });
            });
        });
        var confirmBox = document.getElementById('nw-hi-confirm');
        var go = document.getElementById('nw-hi-go');
        if (confirmBox && go) {
            var sync = function () { go.disabled = !confirmBox.checked; };
            confirmBox.addEventListener('change', sync);
            sync();
        }
    })();
    </script>
    <?php
}

function nibwp_history_render_filters(string $conn, string $period, string $show): void
{
    $known = nibwp_history_known_connections();
    $periods = [
        '1' => __('Today', 'nibwp'),
        '7' => __('Last 7 days', 'nibwp'),
        '30' => __('Last 30 days', 'nibwp'),
        'all' => __('All time', 'nibwp'),
    ];
    ?>
    <form class="nw-hi-filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
        <input type="hidden" name="page" value="nibwp-history">
        <label class="screen-reader-text" for="nw-hi-conn"><?php esc_html_e('Tool', 'nibwp'); ?></label>
        <select id="nw-hi-conn" name="conn">
            <option value=""><?php esc_html_e('All tools', 'nibwp'); ?></option>
            <?php foreach ($known as $key => $uid): ?>
                <option value="<?php echo esc_attr($key); ?>" <?php selected($conn, $key); ?>><?php echo esc_html(nibwp_history_connection_info($key, $uid)['label']); ?></option>
            <?php endforeach; ?>
        </select>
        <label class="screen-reader-text" for="nw-hi-period"><?php esc_html_e('Period', 'nibwp'); ?></label>
        <select id="nw-hi-period" name="period">
            <?php foreach ($periods as $k => $label): ?>
                <option value="<?php echo esc_attr($k); ?>" <?php selected($period, $k); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <label class="screen-reader-text" for="nw-hi-show"><?php esc_html_e('Show', 'nibwp'); ?></label>
        <select id="nw-hi-show" name="show">
            <option value="changes" <?php selected($show, 'changes'); ?>><?php esc_html_e('Only changes', 'nibwp'); ?></option>
            <option value="all" <?php selected($show, 'all'); ?>><?php esc_html_e('Everything, reads too', 'nibwp'); ?></option>
            <option value="deleted" <?php selected($show, 'deleted'); ?>><?php esc_html_e('Deleted items', 'nibwp'); ?></option>
            <option value="cant" <?php selected($show, 'cant'); ?>><?php esc_html_e('Can’t be undone', 'nibwp'); ?></option>
        </select>
        <noscript><button type="submit" class="button"><?php esc_html_e('Show', 'nibwp'); ?></button></noscript>
    </form>
    <?php
}

function nibwp_history_render_list(string $conn, string $period, string $show, int $paged, string $base): void
{
    $since = '';
    if ($period !== 'all') {
        $days = max(1, (int) $period);
        $since = $days === 1 ? current_time('Y-m-d') . ' 00:00:00' : gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - $days * DAY_IN_SECONDS);
    }
    $per = 50;
    $res = nibwp_history_sets([
        'since' => $since,
        'client' => $conn,
        'has_changes' => $show !== 'all',
        'deleted' => $show === 'deleted',
        'cant_undo' => $show === 'cant',
        'page' => $paged,
        'per_page' => $per,
    ]);
    $sets = $res['items'];

    if ($sets === []) {
        ?>
        <div class="nw-hi-empty">
            <p class="nw-hi-empty__h"><?php esc_html_e('Nothing here yet', 'nibwp'); ?></p>
            <p><?php echo $paged > 1 || $conn !== '' || $show === 'deleted' || $show === 'cant' || ($period !== 'all' && nibwp_history_sets(['per_page' => 1])['total'] > 0)
                ? esc_html__('No changes match these filters. Try a longer period or all tools.', 'nibwp')
                : esc_html__('When an AI tool changes something on this site, it shows up here with what it was before.', 'nibwp'); ?></p>
        </div>
        <?php
        return;
    }

    $changes = nibwp_history_changes_for(array_column($sets, 'id'));
    $sessions = nibwp_history_group_sessions($sets);
    $day = '';

    foreach ($sessions as $session) {
        $first = $session['sets'][0];
        $label = nibwp_history_day_label($session['end']);
        if ($label !== $day) {
            if ($day !== '') {
                echo '</section>';
            }
            $day = $label;
            echo '<section class="nw-hi-day"><h2 class="nw-hi-day__h">' . esc_html($label) . '</h2>';
        }
        $who = nibwp_history_connection_info($session['key'], (int) $first['user_id']);
        $count = array_sum(array_map(static fn(array $s): int => (int) $s['change_count'], $session['sets']));
        $notes = array_values(array_unique(array_filter(array_column($session['sets'], 'note'))));
        $start = nibwp_history_time($session['start']);
        $end = nibwp_history_time($session['end']);
        $undoable_sets = array_column(array_filter($session['sets'], static fn(array $s): bool => nibwp_history_set_can_undo($s, $changes[(int) $s['id']] ?? [])), 'id');
        ?>
        <article class="nw-hi-session">
            <header class="nw-hi-session__head">
                <span class="nw-hi-logo"><?php
                if ($who['client'] !== '' && function_exists('nibwp_connect_logo')) {
                    nibwp_connect_logo($who['client']);
                } else {
                    echo '<span class="nw-hi-logo__none" aria-hidden="true"></span>';
                }
                ?></span>
                <div class="nw-hi-session__who">
                    <strong><?php echo esc_html($who['label']); ?></strong>
                    <span class="nw-hi-meta"><?php
                    $parts = [];
                    if ($count > 0) {
                        /* translators: %d: number of changes */
                        $parts[] = sprintf(_n('%d change', '%d changes', $count, 'nibwp'), $count);
                    }
                    $parts[] = $start === $end ? $start : $start . '–' . $end;
                    echo esc_html(implode(' · ', $parts));
                    ?></span>
                </div>
                <?php if (count($undoable_sets) > 1): ?>
                    <a class="nw-hi-btn" href="<?php echo esc_url(nibwp_history_undo_url($undoable_sets)); ?>"><?php esc_html_e('Undo all', 'nibwp'); ?></a>
                <?php endif; ?>
            </header>
            <?php foreach ($notes as $note): ?>
                <p class="nw-hi-note"><?php echo esc_html($note); ?></p>
            <?php endforeach; ?>
            <ul class="nw-hi-changes">
                <?php foreach (array_reverse($session['sets']) as $set): ?>
                    <?php nibwp_history_render_set($set, $changes[(int) $set['id']] ?? []); ?>
                <?php endforeach; ?>
            </ul>
        </article>
        <?php
    }
    if ($day !== '') {
        echo '</section>';
    }

    $pages = (int) ceil($res['total'] / $per);
    if ($pages > 1) {
        $args = array_filter(['conn' => $conn, 'period' => $period, 'show' => $show === 'changes' ? '' : $show]);
        echo '<nav class="nw-hi-pager" aria-label="' . esc_attr__('More history', 'nibwp') . '">';
        if ($paged > 1) {
            echo '<a class="button" href="' . esc_url(add_query_arg($args + ['paged' => $paged - 1], $base)) . '">' . esc_html__('Newer', 'nibwp') . '</a>';
        }
        if ($paged < $pages) {
            echo '<a class="button" href="' . esc_url(add_query_arg($args + ['paged' => $paged + 1], $base)) . '">' . esc_html__('Older', 'nibwp') . '</a>';
        }
        echo '</nav>';
    }
}

function nibwp_history_render_set(array $set, array $changes): void
{
    $flags = (array) $set['flags'];
    $error = in_array($set['status'], ['error', 'interrupted'], true);
    $blocked = $set['status'] === 'blocked' || !empty($flags['blocked']);

    if ($changes === []) {
        echo '<li class="nw-hi-change is-read"><span>' . esc_html($set['summary'] !== '' ? $set['summary'] : nibwp_history_ability_label($set['ability'])) . '</span>';
        if ($error) {
            echo ' <span class="nw-hi-badge is-error">' . ($set['status'] === 'interrupted' ? esc_html__('Stopped before it finished', 'nibwp') : esc_html__('Stopped with an error', 'nibwp')) . '</span>';
        }
        if ($blocked) {
            echo nibwp_history_blocked_badge(); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
        }
        echo nibwp_history_health_badge($flags); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
        nibwp_history_render_flags($flags, (int) $set['id']);
        echo '</li>';
        return;
    }

    // A post's date and its UTC twin always move together: show the date once.
    $dated = [];
    foreach ($changes as $c) {
        if ($c['object_type'] === 'post' && $c['field'] === 'post_date') {
            $dated[$c['object_id']] = true;
        }
    }
    $changes = array_values(array_filter($changes, static fn(array $c): bool => !($c['object_type'] === 'post' && $c['field'] === 'post_date_gmt' && isset($dated[$c['object_id']]))));

    $can_undo = nibwp_history_set_can_undo($set, $changes);
    foreach ($changes as $i => $c) {
        $restore = $c['field'] === '__snapshot' || ($c['object_type'] === 'post' && $c['field'] === 'post_status' && $c['after'] === 'trash');
        ?>
        <li class="nw-hi-change<?php echo $c['reason'] === 'side_effect' ? ' is-side' : ''; ?>"<?php echo $i === 0 ? ' id="' . esc_attr('set-' . $set['id']) . '"' : ''; ?>>
            <details>
                <summary>
                    <span class="nw-hi-change__text"><?php echo esc_html(nibwp_history_describe_change($c)); ?></span>
                    <?php if ($i === 0) {
                        echo ($blocked ? nibwp_history_blocked_badge() : '') . nibwp_history_health_badge($flags); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
                    } ?>
                    <?php if ($i === 0 && in_array($set['undo_state'], ['undone', 'partial'], true)): ?>
                        <span class="nw-hi-badge is-done"><?php $set['undo_state'] === 'undone' ? esc_html_e('Undone', 'nibwp') : esc_html_e('Partly undone', 'nibwp'); ?></span>
                    <?php endif; ?>
                    <?php if ($c['reason'] === 'side_effect'): ?>
                        <span class="nw-hi-badge" data-tip="<?php esc_attr_e('Another plugin changed this on its own, in reaction to the AI’s change. Undo leaves it as it is.', 'nibwp'); ?>" tabindex="0"><?php esc_html_e('Another plugin', 'nibwp'); ?></span>
                    <?php elseif (!$c['undoable']): ?>
                        <span class="nw-hi-badge" data-tip="<?php echo esc_attr(nibwp_history_reason_text($c['reason'])); ?>" tabindex="0"><?php esc_html_e('Can’t be undone', 'nibwp'); ?></span>
                    <?php endif; ?>
                    <?php if ($error && $i === 0): ?>
                        <span class="nw-hi-badge is-error"><?php $set['status'] === 'interrupted' ? esc_html_e('Stopped before it finished', 'nibwp') : esc_html_e('Stopped with an error', 'nibwp'); ?></span>
                    <?php endif; ?>
                    <span class="nw-hi-more"><?php esc_html_e('Before and after', 'nibwp'); ?></span>
                </summary>
                <div class="nw-hi-detail" data-change="<?php echo (int) $c['id']; ?>" aria-busy="true"><span class="nw-hi-muted"><?php esc_html_e('Loading…', 'nibwp'); ?></span></div>
            </details>
            <?php if ($can_undo && $c['undoable'] && !$c['expired'] && $c['reason'] !== 'side_effect'): ?>
                <a class="nw-hi-btn nw-hi-btn--sm" href="<?php echo esc_url(nibwp_history_undo_url([(int) $set['id']], [(int) $c['id']])); ?>" data-tip="<?php echo esc_attr($restore ? __('Bring this back', 'nibwp') : __('Undo this change', 'nibwp')); ?>"><?php $restore ? esc_html_e('Restore', 'nibwp') : esc_html_e('Undo', 'nibwp'); ?></a>
            <?php endif; ?>
        </li>
        <?php
    }
    if (!empty($flags['raw_sql']) || !empty($flags['truncated']) || !empty($flags['rolled_back']) || !empty($flags['blocked'])) {
        echo '<li class="nw-hi-change is-flag">';
        nibwp_history_render_flags($flags, (int) $set['id']);
        echo '</li>';
    }
}

function nibwp_history_blocked_badge(): string
{
    return ' <span class="nw-hi-badge is-error" data-tip="' . esc_attr__('Some actions are blocked for AI tools, whatever they try. Code you let the AI run could still get around it.', 'nibwp') . '" tabindex="0">' . esc_html__('Blocked', 'nibwp') . '</span>';
}

/** "Site checked" badge from the safety net's check after a risky change (Pro). */
function nibwp_history_health_badge(array $flags): string
{
    $health = (string) ($flags['health'] ?? '');
    if ($health === 'ok' && empty($flags['rolled_back'])) {
        return ' <span class="nw-hi-badge is-done" data-tip="' . esc_attr__('After this change NibWP loaded the home and login pages, and they worked.', 'nibwp') . '" tabindex="0">' . esc_html__('Site checked: fine', 'nibwp') . '</span>';
    }
    if ($health === 'skipped') {
        /* translators: %s: why the check could not run */
        $tip = sprintf(__('The site could not load itself to check, so nothing was checked: %s', 'nibwp'), (string) ($flags['health_detail'] ?? ''));
        return ' <span class="nw-hi-badge" data-tip="' . esc_attr($tip) . '" tabindex="0">' . esc_html__('Site check skipped', 'nibwp') . '</span>';
    }
    if (!empty($flags['rolled_back'])) {
        return ' <span class="nw-hi-badge is-error">' . esc_html__('Rolled back', 'nibwp') . '</span>';
    }

    return '';
}

function nibwp_history_render_flags(array $flags, int $set_id = 0): void
{
    foreach (array_unique(array_map('strval', (array) ($flags['blocked'] ?? []))) as $what) {
        echo '<p class="nw-hi-warn">' . esc_html(sprintf(
            /* translators: %s: what was refused, e.g. "changing the site's admin email" */
            __('Blocked for AI tools: %s. Nothing was changed; you can do this yourself in wp-admin.', 'nibwp'),
            $what
        )) . '</p>';
    }
    if (!empty($flags['rolled_back'])) {
        $detail = (string) ($flags['health_detail'] ?? '');
        $line = trim((string) strtok($detail, "\n"));
        echo '<p class="nw-hi-warn">' . esc_html(sprintf(
            /* translators: %s: the error the site showed */
            __('The site broke after this change (%s), so everything it changed was rolled back.', 'nibwp'),
            $line !== '' ? $line : __('an error', 'nibwp')
        ));
        if (($flags['health_after'] ?? '') === 'failed') {
            echo ' ' . esc_html__('The site still failed its check afterwards.', 'nibwp');
        }
        if ($set_id > 0 && function_exists('nibwp_rescue_mint')) {
            echo ' <a class="nw-hi-btn nw-hi-btn--sm" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=nibwp_history_rescue&set=' . $set_id), 'nibwp_history_rescue')) . '" data-tip="' . esc_attr__('A link that undoes this change even when wp-admin does not load', 'nibwp') . '">' . esc_html__('Get a rescue link', 'nibwp') . '</a>';
        }
        echo '</p>';
    }
    if (!empty($flags['raw_sql'])) {
        $tables = implode(', ', array_map('strval', (array) $flags['raw_sql']));
        echo '<p class="nw-hi-warn">' . esc_html(sprintf(
            /* translators: %s: list of database tables */
            __('Also changed the database directly (%s). That part can’t be undone automatically.', 'nibwp'),
            $tables
        )) . '</p>';
    }
    if (!empty($flags['truncated'])) {
        echo '<p class="nw-hi-warn">' . esc_html(sprintf(
            /* translators: %d: how many changes were kept */
            __('Only the first %d changes of this step were kept.', 'nibwp'),
            NIBWP_HISTORY_MAX_ROWS
        )) . '</p>';
    }
}

/** Whether a set has something Undo could still put back (from what the list knows). */
function nibwp_history_set_can_undo(array $set, array $changes): bool
{
    if ($set['undo_state'] === 'undone' || (int) $set['change_count'] === 0) {
        return false;
    }
    foreach ($changes as $c) {
        if ($c['undoable'] && !$c['expired'] && $c['reason'] !== 'side_effect') {
            return true;
        }
    }

    return false;
}

/** The review screen for undoing these sets (or only these changes). */
function nibwp_history_undo_url(array $set_ids, array $only = []): string
{
    return add_query_arg(array_filter([
        'page' => 'nibwp-history',
        'tab' => 'undo',
        'ids' => implode(',', array_map('intval', $set_ids)),
        'only' => implode(',', array_map('intval', $only)),
    ]), admin_url('admin.php'));
}

/** @param mixed $v */
function nibwp_history_short($v, string $field = ''): string
{
    $t = nibwp_history_value_text($v);
    if ($field === 'post_status') {
        $t = nibwp_history_status_label($t);
    }

    return $t === '' ? __('Nothing', 'nibwp') : (mb_strlen($t) > 220 ? mb_substr($t, 0, 220) . '…' : $t);
}

function nibwp_history_render_notice(): void
{
    $rescue = get_transient('nibwp_history_rescue_' . get_current_user_id());
    if (is_string($rescue) && $rescue !== '') {
        delete_transient('nibwp_history_rescue_' . get_current_user_id());
        echo '<div class="nw-hi-saved" role="status"><p>' . esc_html__('Rescue link, works once within seven days, even if the site or wp-admin stops loading. Keep it somewhere outside this site:', 'nibwp') . '</p>'
            . '<input type="text" class="nw-hi-rescue" readonly value="' . esc_attr($rescue) . '" aria-label="' . esc_attr__('Rescue link', 'nibwp') . '" onclick="this.select()"></div>';
    }
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only
    if (!isset($_GET['undone']) && !isset($_GET['kept']) && !isset($_GET['failed'])) {
        return;
    }
    $undone = absint($_GET['undone'] ?? 0);
    $kept = absint($_GET['kept'] ?? 0);
    $failed = absint($_GET['failed'] ?? 0);
    // phpcs:enable
    $parts = [];
    if ($undone > 0) {
        /* translators: %d: number of changes put back */
        $parts[] = sprintf(_n('Undone: %d change put back.', 'Undone: %d changes put back.', $undone, 'nibwp'), $undone);
    }
    if ($kept > 0) {
        /* translators: %d: number of items left as they are now */
        $parts[] = sprintf(_n('%d left as it is now.', '%d left as they are now.', $kept, 'nibwp'), $kept);
    }
    if ($failed > 0) {
        /* translators: %d: number of items that could not be put back */
        $parts[] = sprintf(_n('%d could not be put back.', '%d could not be put back.', $failed, 'nibwp'), $failed);
    }
    if ($parts === []) {
        $parts[] = __('Nothing needed to change: it was already back.', 'nibwp');
    }
    echo '<div class="nw-hi-saved' . ($failed > 0 ? ' is-warn' : '') . '" role="status">' . esc_html(implode(' ', $parts)) . '</div>';
}

function nibwp_history_render_undo(string $base): void
{
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- the form below carries the nonce
    $ids = array_values(array_filter(array_map('intval', explode(',', isset($_GET['ids']) ? sanitize_text_field(wp_unslash((string) $_GET['ids'])) : ''))));
    $only = array_values(array_filter(array_map('intval', explode(',', isset($_GET['only']) ? sanitize_text_field(wp_unslash((string) $_GET['only'])) : ''))));
    $error = isset($_GET['undo_error']) ? sanitize_key((string) $_GET['undo_error']) : '';
    // phpcs:enable
    $plan = nibwp_history_plan_undo($ids, $only);
    $group = static fn(string $status): array => array_values(array_filter($plan['items'], static fn(array $i): bool => $i['status'] === $status));
    $ready = $group('ready');
    $conflicts = $group('conflict');
    $cant = $group('cant');
    $done = $group('done');
    $bring = array_filter($plan['items'], static fn(array $i): bool => in_array($i['status'], ['ready', 'conflict'], true)
        && ($i['field'] === '__snapshot' || ($i['object_type'] === 'post' && $i['field'] === 'post_status' && $i['after'] === 'trash'))) !== [];
    ?>
    <div class="nw-hi-review">
        <a class="nw-hi-back" href="<?php echo esc_url($base); ?>"><?php esc_html_e('Back to History', 'nibwp'); ?></a>
        <h2 class="nw-hi-review__h"><?php $bring ? esc_html_e('Bring these back?', 'nibwp') : esc_html_e('Undo these changes?', 'nibwp'); ?></h2>
        <?php if ($error === 'history_undo_conflict'): ?>
            <p class="nw-hi-warn"><?php esc_html_e('Choose for each item below whether to keep what is there now or put back what was there before.', 'nibwp'); ?></p>
        <?php elseif ($error === 'history_undo_destructive'): ?>
            <p class="nw-hi-warn"><?php esc_html_e('Tick the box to confirm before undoing.', 'nibwp'); ?></p>
        <?php endif; ?>

        <?php if ($ready === [] && $conflicts === []): ?>
            <div class="nw-hi-empty">
                <p class="nw-hi-empty__h"><?php esc_html_e('Nothing left to undo here', 'nibwp'); ?></p>
                <p><?php esc_html_e('Everything here is already back to how it was, or can’t be put back.', 'nibwp'); ?></p>
            </div>
        <?php else: ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="nibwp_history_undo">
            <input type="hidden" name="ids" value="<?php echo esc_attr(implode(',', $ids)); ?>">
            <input type="hidden" name="only" value="<?php echo esc_attr(implode(',', $only)); ?>">
            <?php wp_nonce_field('nibwp_history_undo'); ?>

            <?php if ($ready !== []): ?>
                <section class="nw-hi-rsec">
                    <h3 class="nw-hi-rsec__h"><?php esc_html_e('Goes back to how it was', 'nibwp'); ?></h3>
                    <ul class="nw-hi-ritems">
                        <?php foreach ($ready as $i): ?>
                            <li class="nw-hi-ritem">
                                <span class="nw-hi-ritem__t"><?php echo esc_html($i['summary']); ?></span>
                                <?php if (!str_starts_with($i['field'], '__')): ?>
                                    <dl class="nw-hi-pair">
                                        <div><dt><?php esc_html_e('Now', 'nibwp'); ?></dt><dd><?php echo esc_html(nibwp_history_short($i['now'], $i['field'])); ?></dd></div>
                                        <div><dt><?php esc_html_e('Goes back to', 'nibwp'); ?></dt><dd><?php echo esc_html(nibwp_history_short($i['before'], $i['field'])); ?></dd></div>
                                    </dl>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <?php if ($conflicts !== []): ?>
                <section class="nw-hi-rsec">
                    <h3 class="nw-hi-rsec__h"><?php esc_html_e('Changed again since', 'nibwp'); ?></h3>
                    <p class="nw-hi-help"><?php esc_html_e('Someone changed these after the AI did. Nothing is overwritten unless you choose to.', 'nibwp'); ?></p>
                    <ul class="nw-hi-ritems">
                        <?php foreach ($conflicts as $i): ?>
                            <li class="nw-hi-ritem is-conflict">
                                <span class="nw-hi-ritem__t"><?php echo esc_html($i['summary']); ?></span>
                                <dl class="nw-hi-three">
                                    <div><dt><?php esc_html_e('Before the AI', 'nibwp'); ?></dt><dd><?php echo esc_html(nibwp_history_short($i['before'], $i['field'])); ?></dd></div>
                                    <div><dt><?php esc_html_e('What the AI made it', 'nibwp'); ?></dt><dd><?php echo esc_html(nibwp_history_short($i['after'], $i['field'])); ?></dd></div>
                                    <div><dt><?php esc_html_e('Now', 'nibwp'); ?></dt><dd><?php echo esc_html(nibwp_history_short($i['now'], $i['field'])); ?></dd></div>
                                </dl>
                                <fieldset class="nw-hi-choice">
                                    <legend class="screen-reader-text"><?php echo esc_html($i['summary']); ?></legend>
                                    <label><input type="radio" name="choice[<?php echo (int) $i['change_id']; ?>]" value="keep" required> <?php esc_html_e('Keep what is there now', 'nibwp'); ?></label>
                                    <label><input type="radio" name="choice[<?php echo (int) $i['change_id']; ?>]" value="restore"> <?php esc_html_e('Put back what was there before the AI', 'nibwp'); ?></label>
                                </fieldset>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <?php if ($cant !== []): ?>
                <section class="nw-hi-rsec">
                    <h3 class="nw-hi-rsec__h"><?php esc_html_e('Can’t be undone', 'nibwp'); ?></h3>
                    <ul class="nw-hi-ritems">
                        <?php foreach ($cant as $i): ?>
                            <li class="nw-hi-ritem is-cant"><span class="nw-hi-ritem__t"><?php echo esc_html($i['summary']); ?></span> <span class="nw-hi-muted"><?php echo esc_html(nibwp_history_reason_text($i['reason'])); ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <?php if ($done !== []): ?>
                <p class="nw-hi-help"><?php echo esc_html(sprintf(
                    /* translators: %d: number of items already back */
                    _n('%d more is already back to how it was.', '%d more are already back to how they were.', count($done), 'nibwp'),
                    count($done)
                )); ?></p>
            <?php endif; ?>

            <?php if ($plan['destructive']): ?>
                <label class="nw-hi-confirm"><input type="checkbox" name="confirm" value="1" id="nw-hi-confirm"> <?php esc_html_e('Yes, delete what the AI created. Posts and pages go to the trash.', 'nibwp'); ?></label>
            <?php endif; ?>

            <div class="nw-hi-actions">
                <button type="submit" class="nibwp-btn-primary" id="nw-hi-go"><?php $bring ? esc_html_e('Bring back', 'nibwp') : esc_html_e('Undo', 'nibwp'); ?></button>
                <a class="nw-hi-btn" href="<?php echo esc_url($base); ?>"><?php esc_html_e('Cancel', 'nibwp'); ?></a>
            </div>
        </form>
        <?php endif; ?>
    </div>
    <?php
}

function nibwp_history_render_settings(bool $saved): void
{
    ?>
    <?php if ($saved): ?>
        <div class="nw-hi-saved" role="status"><?php esc_html_e('Saved.', 'nibwp'); ?></div>
    <?php endif; ?>
    <form class="nw-hi-settings" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="nibwp_history_settings">
        <?php wp_nonce_field('nibwp_history_settings'); ?>
        <div class="nw-hi-field">
            <label for="nw-hi-detail"><?php esc_html_e('Keep before-and-after details for', 'nibwp'); ?></label>
            <div><input type="number" id="nw-hi-detail" name="nibwp_history_detail_days" min="1" max="3650" value="<?php echo esc_attr((string) nibwp_history_retention_days('detail')); ?>"> <?php esc_html_e('days', 'nibwp'); ?></div>
            <p class="nw-hi-help"><?php esc_html_e('What each thing was before and after. Undo needs these, so a change can only be undone while they are kept.', 'nibwp'); ?></p>
        </div>
        <div class="nw-hi-field">
            <label for="nw-hi-trail"><?php esc_html_e('Keep the list of what happened for', 'nibwp'); ?></label>
            <div><input type="number" id="nw-hi-trail" name="nibwp_history_trail_days" min="1" max="3650" value="<?php echo esc_attr((string) nibwp_history_retention_days('trail')); ?>"> <?php esc_html_e('days', 'nibwp'); ?></div>
            <p class="nw-hi-help"><?php esc_html_e('Which tool did what, and when. Kept longer because it takes little space.', 'nibwp'); ?></p>
        </div>
        <p class="nw-hi-help"><?php esc_html_e('Entries can’t be edited or removed by hand. They leave History only when they get older than these limits.', 'nibwp'); ?></p>
        <?php $pro = defined('NIBWP_PREMIUM_AVAILABLE'); ?>
        <fieldset class="nw-hi-safety<?php echo $pro ? '' : ' is-locked'; ?>">
            <legend><?php esc_html_e('Safety net', 'nibwp'); ?></legend>
            <p class="nw-hi-help"><?php esc_html_e('When an AI tool runs code or changes plugins, the theme or PHP files, NibWP keeps a restore point and checks that the site still loads.', 'nibwp'); ?></p>
            <?php
            $rows = [
                'check' => __('Check the site after risky AI changes', 'nibwp'),
                'rollback' => __('Roll the change back when the site breaks', 'nibwp'),
                /* translators: %s: the site admin email address */
                'alerts' => sprintf(__('Email %s when a change is rolled back, an action is blocked, or a call waits for approval', 'nibwp'), (string) get_option('admin_email')),
            ];
            foreach ($rows as $key => $label):
                ?>
                <label class="nw-hi-check"><input type="checkbox" name="nibwp_history_safety_<?php echo esc_attr($key); ?>" value="1" <?php checked($pro && get_option('nibwp_history_safety_' . $key, '1') === '1'); ?> <?php disabled(!$pro); ?>> <?php echo esc_html($label); ?></label>
            <?php endforeach; ?>
            <?php if (!$pro): ?>
                <p class="nw-hi-help"><?php esc_html_e('Part of NibWP Pro.', 'nibwp'); ?> <a href="<?php echo esc_url(defined('NIBWP_FREE_NOTICE_PRO_URL') ? NIBWP_FREE_NOTICE_PRO_URL : 'https://nibwp.com/pricing/'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Get Pro', 'nibwp'); ?></a></p>
            <?php endif; ?>
        </fieldset>
        <fieldset class="nw-hi-safety<?php echo $pro ? '' : ' is-locked'; ?>">
            <legend><?php esc_html_e('Ask me first', 'nibwp'); ?></legend>
            <label class="nw-hi-check"><input type="checkbox" name="nibwp_history_guard" value="1" <?php checked($pro && function_exists('nibwp_guard_on') && nibwp_guard_on()); ?> <?php disabled(!$pro); ?>> <strong><?php esc_html_e('Turn on access levels and approvals', 'nibwp'); ?></strong></label>
            <p class="nw-hi-help"><?php esc_html_e('Off by default. While off, every tool has full access and nothing waits for you.', 'nibwp'); ?></p>
            <p class="nw-hi-help"><?php esc_html_e('AI tools run their changes straight away, and you can undo them here. For the kinds you tick, NibWP holds the call until you approve it on this screen. Held calls expire after a day.', 'nibwp'); ?></p>
            <?php
            $kinds = function_exists('nibwp_guard_kind_labels') ? nibwp_guard_kind_labels() : [
                'code' => __('Run code', 'nibwp'),
                'plugins' => __('Plugins & themes', 'nibwp'),
                'delete' => __('Delete content', 'nibwp'),
                'users' => __('Users', 'nibwp'),
                'settings' => __('Site settings', 'nibwp'),
            ];
            $on = function_exists('nibwp_guard_kinds_on') ? nibwp_guard_kinds_on() : [];
            foreach ($kinds as $key => $label):
                ?>
                <label class="nw-hi-check"><input type="checkbox" name="nibwp_history_approve[]" value="<?php echo esc_attr($key); ?>" <?php checked($pro && in_array($key, $on, true)); ?> <?php disabled(!$pro); ?>> <?php echo esc_html($label); ?></label>
            <?php endforeach; ?>
            <p class="nw-hi-help"><?php esc_html_e('Code you let the AI run could still get around what is blocked for AI tools; Run code approval is how you see it first.', 'nibwp'); ?></p>
            <p class="nw-hi-help"><?php esc_html_e('How much each tool may do (read only, content, or everything) is set per tool on the Connect page.', 'nibwp'); ?> <a href="<?php echo esc_url(admin_url('admin.php?page=nibwp-connect&nibwp_tab=connections')); ?>"><?php esc_html_e('Open Connect', 'nibwp'); ?></a></p>
            <?php if (!$pro): ?>
                <p class="nw-hi-help"><?php esc_html_e('Part of NibWP Pro.', 'nibwp'); ?> <a href="<?php echo esc_url(defined('NIBWP_FREE_NOTICE_PRO_URL') ? NIBWP_FREE_NOTICE_PRO_URL : 'https://nibwp.com/pricing/'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Get Pro', 'nibwp'); ?></a></p>
            <?php endif; ?>
        </fieldset>
        <button type="submit" class="nibwp-btn-primary"><?php esc_html_e('Save', 'nibwp'); ?></button>
    </form>
    <?php
}
