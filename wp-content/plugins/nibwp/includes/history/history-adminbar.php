<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * "AI changes" in the WordPress top bar, for admins, on every screen and on
 * the site itself: how many AI changes arrived since History was last opened,
 * the last few, Undo last, Pause AI and a way into History.
 */

add_action('admin_bar_menu', 'nibwp_history_admin_bar', 82);

add_action('admin_post_nibwp_history_pause', static function (): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to change this.', 'nibwp'), '', ['response' => 403]);
    }
    check_admin_referer('nibwp_history_pause');
    update_option('nibwp_ai_abilities_enabled', !empty($_GET['on']) ? '1' : ''); // phpcs:ignore WordPress.Security.NonceVerification -- checked above
    wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=nibwp-history'));
    exit;
});

foreach (['admin_enqueue_scripts', 'wp_enqueue_scripts'] as $nibwp_hc_hook) {
    add_action($nibwp_hc_hook, static function (): void {
        if (!is_admin_bar_showing() || !current_user_can('manage_options')) {
            return;
        }
        wp_add_inline_style('admin-bar', '#wpadminbar #wp-admin-bar-nibwp-ai-changes>.ab-item{display:flex!important;align-items:center;gap:6px}'
            . '#wpadminbar #wp-admin-bar-nibwp-ai-changes .ab-icon:before{content:"\f321";top:2px}'
            . '#wpadminbar .nibwp-hc__n{display:inline-block;min-width:18px;height:18px;padding:0 5px;border-radius:9px;background:#d63638;color:#fff;font-size:11px;font-weight:600;line-height:18px;text-align:center;box-sizing:border-box}'
            . '#wpadminbar .nibwp-hc__when{margin-inline-start:8px;color:#a7aaad}'
            . '#wpadminbar #wp-admin-bar-nibwp-ai-changes-list .ab-item{max-width:360px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
            . '@media screen and (max-width:782px){#wpadminbar li#wp-admin-bar-nibwp-ai-changes{display:block}#wpadminbar #wp-admin-bar-nibwp-ai-changes>.ab-item{padding:0 9px}#wpadminbar #wp-admin-bar-nibwp-ai-changes .ab-icon:before{font-size:26px;top:4px}#wpadminbar .nibwp-hc__t{display:none}}');
    });
}
unset($nibwp_hc_hook);

/** Remember the newest change set the owner has seen in History. */
function nibwp_history_mark_seen(): void
{
    global $wpdb;

    $max = (int) $wpdb->get_var("SELECT MAX(id) FROM {$wpdb->prefix}nibwp_audit_log WHERE change_count > 0");
    if ($max > (int) get_user_meta(get_current_user_id(), 'nibwp_history_seen', true)) {
        update_user_meta(get_current_user_id(), 'nibwp_history_seen', $max);
    }
}

function nibwp_history_admin_bar(WP_Admin_Bar $bar): void
{
    global $wpdb;

    if (!current_user_can('manage_options') || !function_exists('nibwp_history_sets')) {
        return;
    }
    $recent = (array) $wpdb->get_results("SELECT id, ability, summary, undo_state, created_at FROM {$wpdb->prefix}nibwp_audit_log WHERE change_count > 0 ORDER BY id DESC LIMIT 20", ARRAY_A);
    $seen = (int) get_user_meta(get_current_user_id(), 'nibwp_history_seen', true);
    $new = count(array_filter($recent, static fn(array $r): bool => (int) $r['id'] > $seen));
    $base = admin_url('admin.php?page=nibwp-history');

    $title = '<span class="ab-icon" aria-hidden="true"></span><span class="nibwp-hc__t">' . esc_html__('AI changes', 'nibwp') . '</span>';
    if ($new > 0) {
        $title .= '<span class="nibwp-hc__n">' . esc_html($new >= 20 ? '20+' : (string) $new) . '</span>'
            /* translators: %d: number of new AI changes */
            . '<span class="screen-reader-text">' . esc_html(sprintf(_n('%d new', '%d new', $new, 'nibwp'), $new)) . '</span>';
    }
    $bar->add_node([
        'id' => 'nibwp-ai-changes',
        'title' => $title,
        'href' => $base,
        'meta' => ['title' => __('What AI tools changed on this site', 'nibwp')],
    ]);

    $bar->add_group(['parent' => 'nibwp-ai-changes', 'id' => 'nibwp-ai-changes-list']);
    if ($recent === []) {
        $bar->add_node(['parent' => 'nibwp-ai-changes-list', 'id' => 'nibwp-ai-changes-none', 'title' => esc_html__('No AI changes yet', 'nibwp')]);
    }
    foreach (array_slice($recent, 0, 5) as $r) {
        $summary = (string) $r['summary'] !== '' ? (string) $r['summary'] : nibwp_history_ability_label((string) $r['ability']);
        $when = human_time_diff((int) strtotime((string) $r['created_at']), (int) current_time('timestamp'));
        $bar->add_node([
            'parent' => 'nibwp-ai-changes-list',
            'id' => 'nibwp-ai-change-' . (int) $r['id'],
            'title' => esc_html($summary) . '<span class="nibwp-hc__when">' . esc_html($when) . '</span>',
            'href' => $base . '#set-' . (int) $r['id'],
            'meta' => ['title' => $summary],
        ]);
    }

    $bar->add_group(['parent' => 'nibwp-ai-changes', 'id' => 'nibwp-ai-changes-acts', 'meta' => ['class' => 'ab-sub-secondary']]);
    foreach ($recent as $r) {
        if ($r['undo_state'] !== 'undone') {
            $bar->add_node([
                'parent' => 'nibwp-ai-changes-acts',
                'id' => 'nibwp-ai-changes-undo',
                'title' => esc_html__('Undo last change', 'nibwp'),
                'href' => nibwp_history_undo_url([(int) $r['id']]),
            ]);
            break;
        }
    }
    $on = function_exists('nibwp_is_enabled') ? (bool) nibwp_is_enabled() : (bool) get_option('nibwp_ai_abilities_enabled');
    $bar->add_node([
        'parent' => 'nibwp-ai-changes-acts',
        'id' => 'nibwp-ai-changes-pause',
        'title' => $on ? esc_html__('Pause AI', 'nibwp') : esc_html__('Turn AI back on', 'nibwp'),
        'href' => wp_nonce_url(add_query_arg(['action' => 'nibwp_history_pause', 'on' => $on ? '0' : '1'], admin_url('admin-post.php')), 'nibwp_history_pause'),
        'meta' => ['title' => $on ? __('AI tools stop working on this site until you turn them back on', 'nibwp') : __('Let AI tools work on this site again', 'nibwp')],
    ]);
    $bar->add_node([
        'parent' => 'nibwp-ai-changes-acts',
        'id' => 'nibwp-ai-changes-open',
        'title' => esc_html__('Open History', 'nibwp'),
        'href' => $base,
    ]);
}
