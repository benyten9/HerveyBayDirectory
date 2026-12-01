<?php

declare(strict_types=1);

/**
 * Abilities: the AI reads History, and leaves a line about what it did.
 *
 * History is the site's memory of what AI tools changed. Reading it lets an
 * assistant pick up where the last session left off ("what did we change on
 * the homepage last week?") without the owner retelling it. The note is the
 * one thing an assistant writes here: a plain sentence the owner sees next to
 * the changes it explains.
 */

if (!defined('ABSPATH')) {
    exit();
}

wp_register_ability('nibwp/history-list', [
    'label' => __('List History', 'nibwp'),
    'description' => 'What AI tools changed on this site, newest first, grouped into work sessions: each change set with a plain summary, how many things it changed, its note and any warnings (raw database writes that cannot be undone). Use it to see what was done before you start, or to find a change to look at with nibwp/history-get.',
    'category' => 'nibwp',
    'input_schema' => [
        'type' => 'object',
        'properties' => [
            'since' => ['type' => 'string', 'description' => 'How far back: "45m", "2h", "7d", or a "Y-m-d H:i:s" site-local time. Defaults to the last 24 hours.', 'default' => '24h'],
            'client' => ['type' => 'string', 'description' => 'Only this connection (a session_key from an earlier result).'],
            'ability' => ['type' => 'string', 'description' => 'Only calls to this ability, e.g. "nibwp/update-post".'],
            'object_type' => ['type' => 'string', 'description' => 'Only sets that changed this kind of thing.', 'enum' => ['post', 'post_meta', 'option', 'term', 'term_meta', 'user', 'user_meta', 'plugin', 'theme', 'file']],
            'changes_only' => ['type' => 'boolean', 'description' => 'Leave out calls that only read. Default true.', 'default' => true],
            'deleted_only' => ['type' => 'boolean', 'description' => 'Only sets that deleted something (the bin).', 'default' => false],
            'cant_undo_only' => ['type' => 'boolean', 'description' => 'Only sets with something that cannot be undone.', 'default' => false],
            'limit' => ['type' => 'integer', 'description' => 'Maximum change sets.', 'default' => 50, 'minimum' => 1, 'maximum' => 200],
        ],
        'additionalProperties' => false,
    ],
    'execute_callback' => 'nibwp_history_ability_list',
    'permission_callback' => 'nibwp_permission_callback',
    'meta' => [
        'show_in_rest' => true,
        'mcp' => ['public' => true],
        'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
    ],
]);

wp_register_ability('nibwp/history-get', [
    'label' => __('Get History Entry', 'nibwp'),
    'description' => 'One change set from History: which ability ran, with what arguments, and for every thing it changed the value before and after, a plain summary, and whether it can be undone. Secrets come back as "[hidden]".',
    'category' => 'nibwp',
    'input_schema' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'integer', 'description' => 'Change set id from nibwp/history-list.'],
        ],
        'required' => ['id'],
        'additionalProperties' => false,
    ],
    'execute_callback' => 'nibwp_history_ability_get',
    'permission_callback' => 'nibwp_permission_callback',
    'meta' => [
        'show_in_rest' => true,
        'mcp' => ['public' => true],
        'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
    ],
]);

wp_register_ability('nibwp/history-note', [
    'label' => __('Add History Note', 'nibwp'),
    'description' => 'Attach one short sentence to your recent changes in the owner\'s History, saying what you did and why ("Shortened the hero text as you asked"). Call it once after a task that changed the site. Without ids it notes your own change sets from the last 30 minutes that have no note yet.',
    'category' => 'nibwp',
    'input_schema' => [
        'type' => 'object',
        'properties' => [
            'note' => ['type' => 'string', 'description' => 'One plain sentence, at most 280 characters.', 'maxLength' => 280],
            'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Specific change sets of yours from the last 24 hours.'],
        ],
        'required' => ['note'],
        'additionalProperties' => false,
    ],
    'execute_callback' => 'nibwp_history_ability_note',
    'permission_callback' => 'nibwp_permission_callback',
    'meta' => [
        'show_in_rest' => true,
        'mcp' => ['public' => true],
        'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true],
    ],
]);

wp_register_ability('nibwp/history-undo', [
    'label' => __('Undo History Change', 'nibwp'),
    'description' => 'Put back what one or more History change sets changed, newest first. Undo is recorded as its own change set, so it can be undone too. Use dry_run first to see each item: "ready" goes back, "done" is already back, "cant" cannot be undone, "conflict" means it changed after the AI changed it. A real run refuses when there is any conflict (the owner resolves those in History) and refuses to delete something the AI created unless confirm is true.',
    'category' => 'nibwp',
    'input_schema' => [
        'type' => 'object',
        'properties' => [
            'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Change set ids from nibwp/history-list.', 'minItems' => 1],
            'only' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Only these change ids (from nibwp/history-get) inside those sets.'],
            'dry_run' => ['type' => 'boolean', 'description' => 'Only say what would happen.', 'default' => false],
            'confirm' => ['type' => 'boolean', 'description' => 'Allow undo that deletes something the AI created. Ask the owner first.', 'default' => false],
        ],
        'required' => ['ids'],
        'additionalProperties' => false,
    ],
    'execute_callback' => 'nibwp_history_ability_undo',
    'permission_callback' => 'nibwp_permission_callback',
    'meta' => [
        'show_in_rest' => true,
        'mcp' => ['public' => true],
        'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false],
    ],
]);

/** @return array|WP_Error */
function nibwp_history_ability_undo(array $input = [])
{
    $ids = array_values(array_filter(array_map('intval', (array) ($input['ids'] ?? []))));
    $only = array_values(array_filter(array_map('intval', (array) ($input['only'] ?? []))));
    if ($ids === []) {
        return new WP_Error('history_undo_ids', 'Give the change set ids to undo (from nibwp/history-list).');
    }
    $plan = nibwp_history_plan_undo($ids, $only);
    if (!empty($input['dry_run'])) {
        return ['dry_run' => true, 'plan' => $plan];
    }
    if ($plan['conflicts'] > 0) {
        return ['refused' => 'conflicts', 'message' => 'Some of these changed after the AI changed them. Nothing was undone. Ask the owner to undo them in History, where they choose item by item.', 'plan' => $plan];
    }
    $r = nibwp_history_apply_undo($ids, [], !empty($input['confirm']), $only);
    if (is_wp_error($r) && $r->get_error_code() === 'history_undo_destructive') {
        return ['refused' => 'confirm', 'message' => 'This undo deletes something the AI created. Ask the owner, then call again with confirm: true.', 'plan' => $plan];
    }

    return $r;
}

/** @return array|WP_Error */
function nibwp_history_ability_list(array $input = [])
{
    $since = nibwp_audit_log_resolve_since((string) ($input['since'] ?? '24h'));
    if (is_wp_error($since)) {
        return $since;
    }
    $limit = max(1, min(200, (int) ($input['limit'] ?? 50)));
    $res = nibwp_history_sets([
        'since' => $since,
        'client' => (string) ($input['client'] ?? ''),
        'ability' => (string) ($input['ability'] ?? ''),
        'object_type' => (string) ($input['object_type'] ?? ''),
        'has_changes' => ($input['changes_only'] ?? true) !== false,
        'deleted' => !empty($input['deleted_only']),
        'cant_undo' => !empty($input['cant_undo_only']),
        'per_page' => $limit,
    ]);

    $sessions = [];
    foreach (nibwp_history_group_sessions($res['items']) as $s) {
        $first = $s['sets'][0];
        $who = function_exists('nibwp_history_connection_info') ? nibwp_history_connection_info($s['key'], (int) $first['user_id']) : ['label' => $s['key']];
        $sessions[] = [
            'connection' => $who['label'],
            'session_key' => $s['key'],
            'start' => $s['start'],
            'end' => $s['end'],
            'sets' => array_map(static fn(array $set): array => [
                'id' => $set['id'],
                'ability' => $set['ability'],
                'summary' => $set['summary'] !== '' ? $set['summary'] : nibwp_history_ability_label($set['ability']),
                'note' => $set['note'],
                'status' => $set['status'],
                'change_count' => $set['change_count'],
                'flags' => $set['flags'],
                'undo_state' => $set['undo_state'],
                'undo_of' => $set['undo_of'],
                'created_at' => $set['created_at'],
            ], $s['sets']),
        ];
    }

    return ['sessions' => $sessions, 'since' => $since, 'truncated' => $res['total'] > $limit];
}

/** @return array|WP_Error */
function nibwp_history_ability_get(array $input = [])
{
    $set = nibwp_history_set((int) ($input['id'] ?? 0));
    if ($set === null) {
        return new WP_Error('history_not_found', 'No change set with that id. List them with nibwp/history-list.');
    }
    foreach ($set['changes'] as &$c) {
        $c['summary'] = nibwp_history_describe_change($c);
    }
    unset($c);

    return $set;
}

/** @return array|WP_Error */
function nibwp_history_ability_note(array $input = [])
{
    global $wpdb;

    $note = trim(sanitize_text_field((string) ($input['note'] ?? '')));
    if ($note === '') {
        return new WP_Error('history_note_empty', 'Write one short sentence.');
    }
    if (mb_strlen($note) > 280) {
        return new WP_Error('history_note_long', 'Keep the note under 280 characters: one plain sentence.');
    }
    $key = nibwp_history_connection()['session_key'];
    $table = $wpdb->prefix . 'nibwp_audit_log';
    $self = nibwp_history_current_set();
    $now = (int) current_time('timestamp');

    if (!empty($input['ids']) && is_array($input['ids'])) {
        $ids = array_values(array_filter(array_map('intval', $input['ids'])));
        if ($ids === []) {
            return ['updated' => 0];
        }
        $in = implode(',', $ids);
        // phpcs:ignore WordPress.DB.PreparedSQL -- integer list built above
        $sql = "UPDATE $table SET note = %s WHERE id IN ($in) AND session_key = %s AND created_at >= %s AND id <> %d";
        $GLOBALS['nibwp_history_writing'] = true;
        $n = $wpdb->query($wpdb->prepare($sql, $note, $key, gmdate('Y-m-d H:i:s', $now - DAY_IN_SECONDS), $self));
        $GLOBALS['nibwp_history_writing'] = false;

        return ['updated' => (int) $n];
    }

    $GLOBALS['nibwp_history_writing'] = true;
    $n = $wpdb->query($wpdb->prepare(
        "UPDATE $table SET note = %s WHERE session_key = %s AND created_at >= %s AND (note IS NULL OR note = '') AND (change_count > 0 OR flags IS NOT NULL) AND id <> %d",
        $note,
        $key,
        gmdate('Y-m-d H:i:s', $now - 30 * MINUTE_IN_SECONDS),
        $self
    ));
    $GLOBALS['nibwp_history_writing'] = false;

    return ['updated' => (int) $n];
}
