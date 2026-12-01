<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * History store: change sets and the changes inside them.
 *
 * A change set is one AI tool call. It lives in the old audit table (schema 3
 * adds the History columns), so every row the Audit Log ever wrote stays
 * readable. The values a call changed go to {prefix}nibwp_changes, one row per
 * object field: the value before the call's first write and after its last.
 *
 * While a call runs, changes are buffered in memory and written when it ends,
 * so a field written twice is still one row. Nothing is buffered when no set
 * is open, which is what keeps normal site traffic free of any cost.
 */

const NIBWP_AUDIT_LOG_SCHEMA = 5;
const NIBWP_HISTORY_MAX_VALUE = 2097152;
/** Bytes of before/after values one call may hold in memory; past it changes are listed, not kept. */
const NIBWP_HISTORY_SET_BUDGET = 16777216;
const NIBWP_HISTORY_MAX_ROWS = 500;
const NIBWP_HISTORY_SESSION_GAP = 600;

$GLOBALS['nibwp_history_stack'] = $GLOBALS['nibwp_history_stack'] ?? [];
$GLOBALS['nibwp_history_buffer'] = $GLOBALS['nibwp_history_buffer'] ?? [];
$GLOBALS['nibwp_history_flags'] = $GLOBALS['nibwp_history_flags'] ?? [];

/* ------------------------------------------------------------- schema -- */

function nibwp_history_install(): void
{
    global $wpdb;

    $charset = $wpdb->get_charset_collate();
    $sets = $wpdb->prefix . 'nibwp_audit_log';
    $changes = $wpdb->prefix . 'nibwp_changes';

    $sql_sets = "CREATE TABLE $sets (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        tool_name VARCHAR(255) NOT NULL,
        ability VARCHAR(191) DEFAULT NULL,
        arguments LONGTEXT,
        result_status VARCHAR(20) NOT NULL,
        execution_time_ms FLOAT DEFAULT 0,
        user_id BIGINT UNSIGNED DEFAULT NULL,
        client_id VARCHAR(191) DEFAULT NULL,
        ip_address VARCHAR(45) DEFAULT NULL,
        session_key VARCHAR(191) DEFAULT NULL,
        summary TEXT,
        note TEXT,
        undo_of BIGINT UNSIGNED DEFAULT NULL,
        undo_state VARCHAR(20) DEFAULT 'none',
        risk VARCHAR(20) DEFAULT 'low',
        change_count INT DEFAULT 0,
        flags TEXT,
        task_id BIGINT UNSIGNED DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY idx_task (task_id),
        KEY idx_tool_name (tool_name),
        KEY idx_ability (ability),
        KEY idx_session (session_key),
        KEY idx_created_at (created_at)
    ) $charset;";

    $sql_changes = "CREATE TABLE $changes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        set_id BIGINT UNSIGNED NOT NULL,
        object_type VARCHAR(32) NOT NULL,
        object_id VARCHAR(191) NOT NULL,
        field VARCHAR(191) NOT NULL,
        before_value LONGTEXT,
        after_value LONGTEXT,
        after_hash CHAR(32) DEFAULT NULL,
        existed_before TINYINT(1) DEFAULT 1,
        undoable TINYINT(1) DEFAULT 1,
        reason VARCHAR(64) DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY idx_set (set_id),
        KEY idx_object (object_type, object_id),
        KEY idx_created (created_at)
    ) $charset;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql_sets);
    dbDelta($sql_changes);

    update_option('nibwp_audit_log_schema', NIBWP_AUDIT_LOG_SCHEMA, false);
}

/** Upgrade the tables if this copy of the code is newer than they are. */
function nibwp_history_ensure_schema(): void
{
    if ((int) get_option('nibwp_audit_log_schema', 0) < NIBWP_AUDIT_LOG_SCHEMA) {
        nibwp_history_install();
    }
}

// Also checked when a set opens: a site that only gets AI traffic after an
// update never visits wp-admin, and would otherwise record nothing.
add_action('admin_init', 'nibwp_history_ensure_schema');

/* ---------------------------------------------------------- sets: life -- */

/**
 * @param array{tool_name?: string, ability?: string, arguments?: array, user_id?: int, client_id?: string, ip?: string, session_key?: string} $meta
 */
function nibwp_history_open_set(array $meta): int
{
    global $wpdb;

    $GLOBALS['nibwp_history_writing'] = true;
    nibwp_history_ensure_schema();
    $ok = $wpdb->insert(
        $wpdb->prefix . 'nibwp_audit_log',
        [
            'tool_name' => substr((string) ($meta['tool_name'] ?? ''), 0, 255),
            'ability' => substr((string) ($meta['ability'] ?? ''), 0, 191),
            'arguments' => (string) wp_json_encode(nibwp_history_redact((array) ($meta['arguments'] ?? []))),
            'result_status' => 'running',
            'user_id' => !empty($meta['user_id']) ? (int) $meta['user_id'] : null,
            'client_id' => !empty($meta['client_id']) ? substr((string) $meta['client_id'], 0, 191) : null,
            'ip_address' => !empty($meta['ip']) ? substr((string) $meta['ip'], 0, 45) : null,
            'session_key' => substr((string) ($meta['session_key'] ?? ''), 0, 191),
            'undo_of' => !empty($meta['undo_of']) ? (int) $meta['undo_of'] : null,
            'task_id' => !empty($meta['task_id']) ? (int) $meta['task_id'] : null,
            'created_at' => current_time('mysql'),
        ]
    );
    $GLOBALS['nibwp_history_writing'] = false;

    $id = $ok ? (int) $wpdb->insert_id : 0;
    // Pushed even when the insert failed, so the matching close pops the right
    // entry; a 0 on top records nothing.
    $GLOBALS['nibwp_history_stack'][] = $id;
    // Every set this request opened, in order: a call's own set and the step sets after it.
    $GLOBALS['nibwp_history_opened'][] = $id;
    if (!empty($meta['undo_of'])) {
        $GLOBALS['nibwp_history_undo_sets'][$id] = true;
    }

    return $id;
}

function nibwp_history_current_set(): int
{
    $stack = $GLOBALS['nibwp_history_stack'] ?? [];

    return $stack === [] ? 0 : (int) end($stack);
}

function nibwp_history_close_set(int $id, string $status, float $ms): void
{
    global $wpdb;

    $stack = $GLOBALS['nibwp_history_stack'] ?? [];
    $pos = array_search($id, $stack, true);
    if ($pos !== false) {
        array_splice($stack, (int) $pos, 1);
        $GLOBALS['nibwp_history_stack'] = $stack;
    }
    if ($id <= 0) {
        unset($GLOBALS['nibwp_history_buffer'][$id], $GLOBALS['nibwp_history_flags'][$id]);
        return;
    }

    $rows = nibwp_history_flushable($id);
    $flags = nibwp_history_flags($id);
    $now = current_time('mysql');
    $table = $wpdb->prefix . 'nibwp_changes';

    $GLOBALS['nibwp_history_writing'] = true;
    try {
        foreach ($rows as $r) {
            // An option's secret-ness is in its name; anything else's in its field.
            $hint = $r['field'] === 'value' ? $r['id'] : $r['field'];
            [$before, $before_ok] = nibwp_history_store_value($r['before'], $hint);
            [$after, $after_ok] = nibwp_history_store_value($r['after'], $hint);
            $undoable = $r['undoable'] && $before_ok && $after_ok;
            $wpdb->insert($table, [
                'set_id' => $id,
                'object_type' => $r['type'],
                'object_id' => substr($r['id'], 0, 191),
                'field' => substr($r['field'], 0, 191),
                'before_value' => $before,
                'after_value' => $after,
                'after_hash' => nibwp_history_hash(nibwp_history_plain($r['after'])),
                'existed_before' => $r['existed'] ? 1 : 0,
                'undoable' => $undoable ? 1 : 0,
                'reason' => $undoable ? ($r['reason'] === 'side_effect' ? 'side_effect' : null) : ($r['reason'] ?? 'too_large'),
                'created_at' => $now,
            ], ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s']);
            // Formats are explicit: wpdb types any column named object_id as a number.
        }

        $set_row = $wpdb->get_row($wpdb->prepare("SELECT ability FROM {$wpdb->prefix}nibwp_audit_log WHERE id = %d", $id), ARRAY_A);
        $summary = '';
        try {
            // Describing runs other plugins' title filters; a failure there costs the summary, not the record.
            if (function_exists('nibwp_history_describe_set')) {
                // The AI's own changes name the set; other plugins' reactions only add to the count.
                $ordered = $rows;
                usort($ordered, static fn(array $a, array $b): int => (int) ($a['reason'] === 'side_effect') <=> (int) ($b['reason'] === 'side_effect'));
                $summary = nibwp_history_describe_set(['ability' => (string) ($set_row['ability'] ?? '')], array_map(static fn(array $r): array => [
                    'object_type' => $r['type'], 'object_id' => $r['id'], 'field' => $r['field'],
                    'before' => $r['before'], 'after' => $r['after'], 'existed_before' => $r['existed'],
                ], $ordered));
            }
        } catch (Throwable $e) {
            $summary = '';
        }

        $wpdb->update($wpdb->prefix . 'nibwp_audit_log', [
            'result_status' => substr($status, 0, 20),
            'execution_time_ms' => $ms,
            'change_count' => count($rows),
            'summary' => $summary,
            'flags' => $flags === [] ? null : (string) wp_json_encode($flags),
        ], ['id' => $id]);
    } finally {
        $GLOBALS['nibwp_history_writing'] = false;
        unset($GLOBALS['nibwp_history_buffer'][$id], $GLOBALS['nibwp_history_flags'][$id], $GLOBALS['nibwp_history_bytes'][$id]);
    }
    try {
        do_action('nibwp_history_set_closed', $id, $status, $flags);
    } catch (Throwable $e) {
        nibwp_history_log_failure($e);
    }
}

/* ------------------------------------------------------ changes: buffer -- */

/** @param mixed $before */
function nibwp_history_track(string $type, string $id, string $field, $before, bool $existed_before, bool $undoable = true, ?string $reason = null): void
{
    $set = nibwp_history_current_set();
    if ($set <= 0) {
        return;
    }
    $key = $type . "\0" . $id . "\0" . $field;
    if (isset($GLOBALS['nibwp_history_buffer'][$set][$key])) {
        return;
    }
    if ($reason === null && function_exists('nibwp_history_is_reaction') && nibwp_history_is_reaction(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30))) {
        $reason = 'side_effect';
    }
    if (count($GLOBALS['nibwp_history_buffer'][$set] ?? []) >= NIBWP_HISTORY_MAX_ROWS) {
        $GLOBALS['nibwp_history_flags'][$set]['truncated'] = true;
        return;
    }
    $GLOBALS['nibwp_history_buffer'][$set][$key] = [
        'type' => $type,
        'id' => $id,
        'field' => $field,
        'before' => $before,
        'after' => null,
        'has_after' => false,
        'existed' => $existed_before,
        'undoable' => $undoable,
        'reason' => $reason,
        'big' => false,
    ];
    if (!nibwp_history_fits($set, $before)) {
        nibwp_history_drop_values($set, $key);
    }
}

/** @param mixed $after */
function nibwp_history_buffer_after(string $type, string $id, string $field, $after): void
{
    $set = nibwp_history_current_set();
    $key = $type . "\0" . $id . "\0" . $field;
    if ($set <= 0 || !isset($GLOBALS['nibwp_history_buffer'][$set][$key])) {
        return;
    }
    $row = &$GLOBALS['nibwp_history_buffer'][$set][$key];
    $row['has_after'] = true;
    if ($row['big']) {
        return;
    }
    if (!nibwp_history_fits($set, $after)) {
        nibwp_history_drop_values($set, $key);
        return;
    }
    $row['after'] = $after;
}

/**
 * Whether a value may be kept in memory: under the per-value cap and inside
 * the set's byte budget. Counts it against the budget when it fits.
 *
 * ponytail: the budget only grows (an after that replaces an earlier after is
 * counted twice); generous enough that this only matters for runaway calls.
 *
 * @param mixed $value
 */
function nibwp_history_fits(int $set, $value): bool
{
    $size = is_string($value) ? strlen($value) : (is_scalar($value) || $value === null ? 16 : strlen(serialize($value)));
    $used = (int) ($GLOBALS['nibwp_history_bytes'][$set] ?? 0);
    if ($size > NIBWP_HISTORY_MAX_VALUE) {
        return false;
    }
    if ($used + $size > NIBWP_HISTORY_SET_BUDGET) {
        $GLOBALS['nibwp_history_flags'][$set]['truncated'] = true;
        return false;
    }
    $GLOBALS['nibwp_history_bytes'][$set] = $used + $size;

    return true;
}

/** Keep that the thing changed, not what it was: too big to hold. */
function nibwp_history_drop_values(int $set, string $key): void
{
    $row = &$GLOBALS['nibwp_history_buffer'][$set][$key];
    $row['before'] = null;
    $row['after'] = null;
    $row['big'] = true;
    $row['undoable'] = false;
    $row['reason'] = $row['reason'] ?? 'too_large';
}

/** @param mixed $value */
function nibwp_history_flag(string $name, $value): void
{
    $set = nibwp_history_current_set();
    if ($set <= 0) {
        return;
    }
    if (is_string($value)) {
        $list = (array) ($GLOBALS['nibwp_history_flags'][$set][$name] ?? []);
        if (!in_array($value, $list, true)) {
            $list[] = $value;
        }
        $GLOBALS['nibwp_history_flags'][$set][$name] = $list;
        return;
    }
    $GLOBALS['nibwp_history_flags'][$set][$name] = $value;
}

/** @return list<array> */
function nibwp_history_buffered(int $set): array
{
    return array_values($GLOBALS['nibwp_history_buffer'][$set] ?? []);
}

/** Buffered changes that will be written: an after was seen and it differs. */
function nibwp_history_flushable(int $set): array
{
    return array_values(array_filter(
        nibwp_history_buffered($set),
        static fn(array $r): bool => $r['has_after'] && (!empty($r['big']) || serialize(nibwp_history_plain($r['before'])) !== serialize(nibwp_history_plain($r['after'])))
    ));
}

/** @return array<string, mixed> */
function nibwp_history_flags(int $set): array
{
    return (array) ($GLOBALS['nibwp_history_flags'][$set] ?? []);
}

function nibwp_history_test_reset(): void
{
    $GLOBALS['nibwp_history_stack'] = [];
    $GLOBALS['nibwp_history_buffer'] = [];
    $GLOBALS['nibwp_history_flags'] = [];
    $GLOBALS['nibwp_history_bytes'] = [];
}

/**
 * A value as it really is: a whole value sealed at record time (a sensitive
 * file) is unsealed, so comparing and fingerprinting ignore the seal's nonce.
 *
 * @param mixed $value
 * @return mixed
 */
function nibwp_history_plain($value)
{
    return nibwp_history_is_sealed($value) ? nibwp_history_unseal($value) : $value;
}

/**
 * Fingerprint of a value, to tell later whether it is still what the call left.
 * Keyed, so a database dump cannot be used to guess short secrets from it.
 *
 * @param mixed $value
 */
function nibwp_history_hash($value): string
{
    return bin2hex(sodium_crypto_generichash(serialize($value), nibwp_history_seal_key(), 16));
}

/**
 * @param mixed $value
 * @return array{0: ?string, 1: bool} stored form, and whether it was kept whole
 */
function nibwp_history_store_value($value, string $field): array
{
    $stored = serialize(nibwp_history_redact($value, $field));
    if (strlen($stored) > NIBWP_HISTORY_MAX_VALUE) {
        return [null, false];
    }
    // The column is text: bytes that are not UTF-8 would be stripped by wpdb.
    if (!mb_check_encoding($stored, 'UTF-8')) {
        $stored = 'b64:' . base64_encode($stored);
    }

    return [$stored, true];
}

/** @return mixed */
function nibwp_history_load_value(?string $stored)
{
    if ($stored === null || $stored === '') {
        return null;
    }
    if (str_starts_with($stored, 'b64:')) {
        $stored = (string) base64_decode(substr($stored, 4), true);
    }
    $v = @unserialize($stored, ['allowed_classes' => ['stdClass']]);

    return $v === false && $stored !== serialize(false) ? null : $v;
}

/* -------------------------------------------------------------- queries -- */

/**
 * @param array{since?: string, client?: string, ability?: string, status?: string, object_type?: string, has_changes?: bool, page?: int, per_page?: int} $f
 * @return array{items: list<array>, total: int}
 */
function nibwp_history_sets(array $f = []): array
{
    global $wpdb;

    $sets = $wpdb->prefix . 'nibwp_audit_log';
    $where = ['1=1'];
    $vals = [];
    if (!empty($f['since'])) {
        $where[] = 'created_at >= %s';
        $vals[] = (string) $f['since'];
    }
    if (!empty($f['client'])) {
        $where[] = '(session_key = %s OR client_id = %s)';
        $vals[] = (string) $f['client'];
        $vals[] = (string) $f['client'];
    }
    if (!empty($f['ability'])) {
        $where[] = 'ability = %s';
        $vals[] = (string) $f['ability'];
    }
    if (!empty($f['status'])) {
        $where[] = 'result_status = %s';
        $vals[] = (string) $f['status'];
    }
    if (!empty($f['has_changes'])) {
        $where[] = "(change_count > 0 OR flags IS NOT NULL)";
    }
    if (!empty($f['post_id'])) {
        $where[] = "id IN (SELECT set_id FROM {$wpdb->prefix}nibwp_changes WHERE object_type IN ('post', 'post_meta') AND object_id = %s)";
        $vals[] = (string) (int) $f['post_id'];
    }
    if (!empty($f['deleted'])) {
        $where[] = "id IN (SELECT set_id FROM {$wpdb->prefix}nibwp_changes WHERE field = '__snapshot' OR (object_type = 'post' AND field = 'post_status' AND after_value = 's:5:\"trash\";'))";
    }
    if (!empty($f['cant_undo'])) {
        $where[] = "(id IN (SELECT set_id FROM {$wpdb->prefix}nibwp_changes WHERE undoable = 0) OR LOCATE('raw_sql', flags) > 0)";
    }
    if (!empty($f['object_type'])) {
        $where[] = "id IN (SELECT set_id FROM {$wpdb->prefix}nibwp_changes WHERE object_type = %s)";
        $vals[] = (string) $f['object_type'];
    }
    $per = max(1, min(500, (int) ($f['per_page'] ?? 50)));
    $page = max(1, (int) ($f['page'] ?? 1));
    $w = implode(' AND ', $where);

    $count_sql = "SELECT COUNT(*) FROM $sets WHERE $w";
    $list_sql = "SELECT * FROM $sets WHERE $w ORDER BY id DESC LIMIT %d OFFSET %d";
    // phpcs:ignore WordPress.DB.PreparedSQL -- $w holds only placeholders built above
    $total = (int) $wpdb->get_var($vals === [] ? $count_sql : $wpdb->prepare($count_sql, $vals));
    // phpcs:ignore WordPress.DB.PreparedSQL -- as above
    $rows = (array) $wpdb->get_results($wpdb->prepare($list_sql, array_merge($vals, [$per, ($page - 1) * $per])), ARRAY_A);

    return ['items' => array_map('nibwp_history_shape_set', $rows), 'total' => $total];
}

function nibwp_history_shape_set(array $row): array
{
    $args = json_decode((string) ($row['arguments'] ?? ''), true);
    $args = is_array($args) ? $args : [];
    $ability = (string) ($row['ability'] ?? '');
    if ($ability === '' && function_exists('nibwp_history_ability_from_call')) {
        $ability = nibwp_history_ability_from_call((string) ($row['tool_name'] ?? ''), $args)['ability'];
    }
    $flags = json_decode((string) ($row['flags'] ?? ''), true);

    return [
        'id' => (int) $row['id'],
        'tool_name' => (string) ($row['tool_name'] ?? ''),
        'ability' => $ability !== '' ? $ability : (string) ($row['tool_name'] ?? ''),
        'arguments' => nibwp_history_public($args),
        'status' => (string) ($row['result_status'] ?? ''),
        'execution_time_ms' => (float) ($row['execution_time_ms'] ?? 0),
        'user_id' => (int) ($row['user_id'] ?? 0),
        'client_id' => (string) ($row['client_id'] ?? ''),
        'session_key' => nibwp_history_session_key((string) ($row['session_key'] ?? ''), (string) ($row['client_id'] ?? ''), (int) ($row['user_id'] ?? 0)),
        'summary' => (string) ($row['summary'] ?? ''),
        'note' => (string) ($row['note'] ?? ''),
        'undo_of' => (int) ($row['undo_of'] ?? 0),
        'undo_state' => (string) ($row['undo_state'] ?? 'none'),
        'change_count' => (int) ($row['change_count'] ?? 0),
        'flags' => is_array($flags) ? $flags : [],
        'created_at' => (string) ($row['created_at'] ?? ''),
    ];
}

/**
 * The change sets an Agent View task made (not its undos), oldest first.
 *
 * @return list<int>
 */
function nibwp_history_task_sets(int $task_id): array
{
    global $wpdb;

    if ($task_id <= 0) {
        return [];
    }

    return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}nibwp_audit_log WHERE task_id = %d AND (change_count > 0 OR flags IS NOT NULL) AND ability <> 'nibwp/history-undo' ORDER BY id ASC",
        $task_id
    )));
}

/** After an undo: 'undone' when everything that could go back did, else 'partial'. */
function nibwp_history_mark_undone(int $set_id, string $state): void
{
    global $wpdb;

    $GLOBALS['nibwp_history_writing'] = true;
    $wpdb->update($wpdb->prefix . 'nibwp_audit_log', ['undo_state' => $state === 'undone' ? 'undone' : 'partial'], ['id' => $set_id]);
    $GLOBALS['nibwp_history_writing'] = false;
}

/** Which work session a call belongs to: its connection, else its user. */
function nibwp_history_session_key(string $stored, string $client_id, int $user_id): string
{
    if ($stored !== '') {
        return $stored;
    }

    return $client_id !== '' ? $client_id : 'user:' . $user_id;
}

/** One set with its changes, values made safe to show. */
function nibwp_history_set(int $id): ?array
{
    global $wpdb;

    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}nibwp_audit_log WHERE id = %d", $id), ARRAY_A);
    if (!$row) {
        return null;
    }
    $set = nibwp_history_shape_set($row);
    $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}nibwp_changes WHERE set_id = %d ORDER BY id ASC", $id), ARRAY_A);
    $set['changes'] = array_map(static function (array $c): array {
        return [
            'id' => (int) $c['id'],
            'object_type' => (string) $c['object_type'],
            'object_id' => (string) $c['object_id'],
            'field' => (string) $c['field'],
            'before' => nibwp_history_public(nibwp_history_load_value($c['before_value'])),
            'after' => nibwp_history_public(nibwp_history_load_value($c['after_value'])),
            'existed_before' => (bool) $c['existed_before'],
            'undoable' => (bool) $c['undoable'],
            'reason' => (string) ($c['reason'] ?? ''),
        ];
    }, $rows);

    return $set;
}

/**
 * Group sets (newest first) into work sessions: same connection, no more than
 * $gap seconds between neighbours.
 *
 * @param list<array> $sets
 * @return list<array{key: string, client: string, start: string, end: string, sets: list<array>}>
 */
function nibwp_history_group_sessions(array $sets, int $gap = NIBWP_HISTORY_SESSION_GAP): array
{
    $out = [];
    $cur = null;
    $last_ts = null;
    foreach ($sets as $s) {
        $key = (string) ($s['session_key'] ?? '');
        $ts = strtotime((string) ($s['created_at'] ?? '')) ?: 0;
        if ($cur === null || $cur['key'] !== $key || ($last_ts - $ts) > $gap) {
            if ($cur !== null) {
                $out[] = $cur;
            }
            $cur = ['key' => $key, 'client' => $key, 'start' => (string) $s['created_at'], 'end' => (string) $s['created_at'], 'sets' => []];
        }
        $cur['sets'][] = $s;
        $cur['start'] = (string) $s['created_at'];
        $last_ts = $ts;
    }
    if ($cur !== null) {
        $out[] = $cur;
    }

    return $out;
}

/* ------------------------------------------------------------ retention -- */

function nibwp_history_retention_days(string $which): int
{
    $default = $which === 'trail' ? 365 : 30;

    return max(1, (int) get_option('nibwp_history_' . $which . '_days', $default));
}

function nibwp_history_prune(): void
{
    global $wpdb;

    $sets = $wpdb->prefix . 'nibwp_audit_log';
    $changes = $wpdb->prefix . 'nibwp_changes';
    $now = (int) current_time('timestamp');
    $detail_cut = gmdate('Y-m-d H:i:s', $now - nibwp_history_retention_days('detail') * DAY_IN_SECONDS);
    $trail_cut = gmdate('Y-m-d H:i:s', $now - nibwp_history_retention_days('trail') * DAY_IN_SECONDS);

    $GLOBALS['nibwp_history_writing'] = true;
    $wpdb->query($wpdb->prepare("UPDATE $changes SET before_value = NULL, after_value = NULL, undoable = 0, reason = 'expired' WHERE created_at < %s AND before_value IS NOT NULL", $detail_cut));
    $wpdb->query($wpdb->prepare("DELETE FROM $changes WHERE created_at < %s", $trail_cut));
    $wpdb->query($wpdb->prepare("DELETE FROM $sets WHERE created_at < %s", $trail_cut));
    $GLOBALS['nibwp_history_writing'] = false;
    if (function_exists('nibwp_history_bin_prune')) {
        nibwp_history_bin_prune($detail_cut);
    }
    do_action('nibwp_history_pruned', $detail_cut);
}
