<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * History over REST, for the History screen, the admin bar and Agent View.
 * Admins only (manage_options), with the usual REST nonce.
 */

add_action('rest_api_init', static function (): void {
    $can = static fn(): bool => current_user_can('manage_options');
    $routes = [
        ['/history/sets', 'GET', 'nibwp_history_rest_sets'],
        ['/history/plan', 'POST', 'nibwp_history_rest_plan'],
        ['/history/undo', 'POST', 'nibwp_history_rest_undo'],
        ['/history/diff', 'GET', 'nibwp_history_rest_diff'],
    ];
    foreach ($routes as [$path, $method, $callback]) {
        register_rest_route('nibwp/v1', $path, ['methods' => $method, 'permission_callback' => $can, 'callback' => $callback]);
    }
});

/** @return list<int> */
function nibwp_history_rest_ints($v): array
{
    if (is_string($v)) {
        $v = explode(',', $v);
    }

    return array_values(array_filter(array_map('intval', (array) $v)));
}

/**
 * Change sets for a page (scope=page, post_id) or the whole site, newest first.
 * can_undo: something in it can still go back.
 */
function nibwp_history_rest_sets(WP_REST_Request $request): WP_REST_Response
{
    $post_id = (int) $request->get_param('post_id');
    $page = $request->get_param('scope') !== 'site' && $post_id > 0;
    $limit = max(1, min(50, (int) ($request->get_param('limit') ?: 20)));
    $res = nibwp_history_sets(['has_changes' => true, 'per_page' => $limit] + ($page ? ['post_id' => $post_id] : []));

    return new WP_REST_Response(['sets' => array_map('nibwp_history_rest_set', $res['items']), 'total' => $res['total']]);
}

function nibwp_history_rest_set(array $set): array
{
    $who = function_exists('nibwp_history_connection_info') ? nibwp_history_connection_info($set['session_key'], $set['user_id']) : ['label' => $set['session_key']];

    return [
        'id' => $set['id'],
        'summary' => $set['summary'] !== '' ? $set['summary'] : nibwp_history_ability_label($set['ability']),
        'note' => $set['note'],
        'created_at' => $set['created_at'],
        'at' => gmdate('c', (int) strtotime(get_gmt_from_date($set['created_at']) . ' UTC')),
        'connection' => (string) ($who['label'] ?? ''),
        'change_count' => $set['change_count'],
        'undo_state' => $set['undo_state'],
        'undo_of' => $set['undo_of'],
        'can_undo' => $set['undo_state'] !== 'undone' && $set['change_count'] > 0,
    ];
}

function nibwp_history_rest_plan(WP_REST_Request $request): WP_REST_Response
{
    return new WP_REST_Response(nibwp_history_plan_undo(nibwp_history_rest_ints($request->get_param('ids')), nibwp_history_rest_ints($request->get_param('only'))));
}

/** @return WP_REST_Response|WP_Error */
function nibwp_history_rest_undo(WP_REST_Request $request)
{
    $choices = [];
    foreach ((array) $request->get_param('choices') as $id => $choice) {
        $choices[(int) $id] = $choice === 'restore' ? 'restore' : 'keep';
    }
    $r = nibwp_history_apply_undo(
        nibwp_history_rest_ints($request->get_param('ids')),
        $choices,
        (bool) $request->get_param('confirm'),
        nibwp_history_rest_ints($request->get_param('only'))
    );
    if (is_wp_error($r)) {
        $r->add_data(['status' => 409] + (array) $r->get_error_data());
        return $r;
    }

    return new WP_REST_Response($r);
}

/** @return WP_REST_Response|WP_Error */
function nibwp_history_rest_diff(WP_REST_Request $request)
{
    global $wpdb;

    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}nibwp_changes WHERE id = %d", (int) $request->get_param('change')), ARRAY_A);
    if (!$row) {
        return new WP_Error('history_not_found', __('That change is no longer in History.', 'nibwp'), ['status' => 404]);
    }

    return new WP_REST_Response(['html' => nibwp_history_diff_html(nibwp_history_shape_change($row))]);
}
