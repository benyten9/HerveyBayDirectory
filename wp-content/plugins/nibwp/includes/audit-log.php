<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Every AI tool call becomes a History change set.
 *
 * The adapter fires `mcp_adapter_pre_tool_call` (args, before) and
 * `mcp_adapter_tool_call_result` (result, after) around every tool call. The
 * first opens a change set, so the recorder (history-recorder.php) knows to
 * keep before/after values while the call runs; the second closes it. Both
 * are pass-through filters and must return their first argument unchanged.
 *
 * Priority 999 on the way in: guardrails (6) and Agent View narration (30)
 * run first, so their own bookkeeping is not recorded as an AI change, and a
 * call any of them refused arrives here as a WP_Error, which opens nothing.
 *
 * Neither filter may ever break the call: History failing costs History, not
 * the AI's work. A call that never gets its result (timeout, fatal) is closed
 * as "interrupted" at shutdown, keeping what it had changed so far.
 */

add_filter('mcp_adapter_pre_tool_call', 'nibwp_history_on_pre_tool_call', 999, 3);
add_filter('mcp_adapter_tool_call_result', 'nibwp_history_on_tool_result', 10, 3);

/**
 * @param mixed $args
 * @param mixed $mcp_tool
 * @return mixed
 */
function nibwp_history_on_pre_tool_call($args, $tool_name = '', $mcp_tool = null)
{
    if (is_wp_error($args) || !function_exists('nibwp_history_open_set')) {
        return $args;
    }
    try {
        $call = nibwp_history_ability_from_call((string) $tool_name, is_array($args) ? $args : [], $mcp_tool);
        $id = nibwp_history_begin((string) $tool_name, $call['ability'], is_array($args) ? $args : []);
        $GLOBALS['nibwp_history_calls'][] = [$id, microtime(true), count((array) ($GLOBALS['wp_current_filter'] ?? []))];
        $GLOBALS['nibwp_history_last_set'] = $id;
        static $shutdown = false;
        if (!$shutdown) {
            $shutdown = true;
            register_shutdown_function('nibwp_history_close_open_sets', 'interrupted');
        }
    } catch (Throwable $e) {
        $GLOBALS['nibwp_history_writing'] = false;
        nibwp_history_log_failure($e);
    }

    return $args;
}

/**
 * @param mixed $result
 * @return mixed
 */
function nibwp_history_on_tool_result($result, $args = [], $tool_name = '')
{
    $calls = $GLOBALS['nibwp_history_calls'] ?? [];
    if ($calls === [] || !function_exists('nibwp_history_close_set')) {
        return $result;
    }
    [$id, $t0, $depth] = array_pop($calls) + [2 => 0];
    $GLOBALS['nibwp_history_calls'] = $calls;
    // A refusal is thrown out of WordPress filters, which then never take
    // themselves off the list of hooks running; take them off here.
    // ponytail: only that list; WP_Hook's own nesting counter stays one up, which is harmless.
    $stack = (array) ($GLOBALS['wp_current_filter'] ?? []);
    if ($depth > 0 && count($stack) > $depth && end($stack) === 'mcp_adapter_tool_call_result') {
        array_splice($GLOBALS['wp_current_filter'], $depth - 1, count($stack) - $depth);
    }
    $blocked = function_exists('nibwp_history_flags') ? array_values(array_unique(array_map('strval', (array) (nibwp_history_flags((int) $id)['blocked'] ?? [])))) : [];
    try {
        nibwp_history_close_set((int) $id, nibwp_history_status_for((int) $id, $result), (microtime(true) - (float) $t0) * 1000);
    } catch (Throwable $e) {
        nibwp_history_log_failure($e);
    } finally {
        $GLOBALS['nibwp_history_writing'] = false;
    }

    // A refusal the AI's code ran into without an error (a write dropped at the
    // database) is still a refusal: the AI must not report it as done.
    if ($blocked !== [] && !(is_array($result) && ($result['success'] ?? null) === false) && !is_wp_error($result)) {
        /* translators: %s: what was refused */
        $msg = sprintf(__('Blocked for AI tools: %s. The site owner can do this in wp-admin.', 'nibwp'), implode('; ', $blocked));
        if (is_array($result) && array_key_exists('success', $result)) {
            // Whatever else the call did still counts: keep it, say it failed.
            $result['success'] = false;
            $result['error'] = $msg;
            return $result;
        }
        return new WP_Error('nibwp_blocked', $msg, ['result' => $result]);
    }

    return $result;
}

/** Close every call still open, innermost first. Runs at shutdown. */
function nibwp_history_close_open_sets(string $status = 'interrupted'): void
{
    $calls = $GLOBALS['nibwp_history_calls'] ?? [];
    $GLOBALS['nibwp_history_calls'] = [];
    $open = array_reverse(array_map('intval', $GLOBALS['nibwp_history_stack'] ?? []));
    foreach ($open as $id) {
        $t0 = 0.0;
        foreach ($calls as [$cid, $ct]) {
            if ((int) $cid === $id) {
                $t0 = (float) $ct;
            }
        }
        try {
            nibwp_history_close_set($id, $status, $t0 > 0 ? (microtime(true) - $t0) * 1000 : 0.0);
        } catch (Throwable $e) {
            nibwp_history_log_failure($e);
        }
    }
    $GLOBALS['nibwp_history_writing'] = false;
}

function nibwp_history_log_failure(Throwable $e): void
{
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log('NibWP History: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
    }
}

/**
 * The ability a call really runs. The proxy tool's target sits in its
 * arguments; any other tool is its own ability.
 *
 * @param mixed $mcp_tool
 * @return array{ability: string, params: array}
 */
function nibwp_history_ability_from_call(string $tool_name, array $args, $mcp_tool = null): array
{
    if (str_contains($tool_name, 'execute-ability')) {
        foreach (['ability_name', 'ability', 'name'] as $key) {
            if (!empty($args[$key]) && is_string($args[$key])) {
                $nested = $args['parameters'] ?? $args['arguments'] ?? [];
                return ['ability' => $args[$key], 'params' => is_array($nested) ? $nested : []];
            }
        }
    }
    if (is_object($mcp_tool) && method_exists($mcp_tool, 'get_observability_context')) {
        $reported = (string) (((array) $mcp_tool->get_observability_context())['ability_name'] ?? '');
        if ($reported !== '' && !str_starts_with($reported, 'mcp-adapter/')) {
            return ['ability' => $reported, 'params' => $args];
        }
    }

    return ['ability' => $tool_name, 'params' => $args];
}

/**
 * Who is calling: the OAuth client, else the application password ("key:<uuid>").
 *
 * @return array{client_id: string, session_key: string}
 */
function nibwp_history_connection(): array
{
    // A call the owner approved runs as the connection that sent it.
    if (!empty($GLOBALS['nibwp_history_as']) && is_array($GLOBALS['nibwp_history_as'])) {
        return ['client_id' => (string) ($GLOBALS['nibwp_history_as']['client_id'] ?? ''), 'session_key' => (string) ($GLOBALS['nibwp_history_as']['session_key'] ?? '')];
    }
    $client = '';
    if (function_exists('nibwp_oauth_current_token')) {
        $token = nibwp_oauth_current_token();
        if (is_array($token) && !empty($token['client_id'])) {
            $client = (string) $token['client_id'];
        }
    }
    if ($client === '' && function_exists('rest_get_authenticated_app_password')) {
        $uuid = (string) rest_get_authenticated_app_password();
        if ($uuid !== '') {
            $client = 'key:' . $uuid;
        }
    }

    return ['client_id' => $client, 'session_key' => nibwp_history_session_key('', $client, get_current_user_id())];
}

/** Open a change set for one call. */
function nibwp_history_begin(string $tool_name, string $ability, array $arguments): int
{
    $who = nibwp_history_connection();
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';

    // The Agent View task running now, if any: a task's Undo finds its entries by it.
    // Only the connection that picked the task up, and only while it holds it.
    $task = (int) get_user_meta(get_current_user_id(), 'nibwp_studio_active', true);
    if ($task > 0 && ((string) get_user_meta(get_current_user_id(), 'nibwp_studio_active_session', true) !== $who['session_key']
        || (string) get_post_meta($task, '_nibwp_studio_state', true) !== 'claimed')) {
        $task = 0;
    }

    return nibwp_history_open_set([
        'tool_name' => $tool_name,
        'ability' => $ability,
        'arguments' => $arguments,
        'user_id' => get_current_user_id(),
        'client_id' => $who['client_id'],
        'ip' => $ip,
        'session_key' => $who['session_key'],
        'task_id' => $task > 0 ? $task : 0,
    ]);
}

/**
 * A call that hit a protected action is "blocked", whatever else it returned.
 *
 * @param mixed $result
 */
function nibwp_history_status_for(int $set_id, $result): string
{
    return function_exists('nibwp_history_flags') && !empty(nibwp_history_flags($set_id)['blocked']) ? 'blocked' : nibwp_history_status_of($result);
}

/** @param mixed $result */
function nibwp_history_status_of($result): string
{
    // The execute-ability proxy reports a failed ability as {success: false}, not as a WP_Error.
    $failed = is_wp_error($result)
        || (is_array($result) && (!empty($result['isError']) || (array_key_exists('success', $result) && $result['success'] === false)));

    return $failed ? 'error' : 'success';
}

/**
 * One step of nibwp/multi-execute gets its own change set inside the batch's
 * session, so each step can be read and undone on its own.
 */
function nibwp_history_begin_step(string $ability, array $params): int
{
    if (!function_exists('nibwp_history_open_set') || nibwp_history_current_set() <= 0) {
        return 0;
    }
    global $wpdb;
    // A step belongs to the batch's connection and user, whoever reads it later.
    $parent = $wpdb->get_row($wpdb->prepare("SELECT session_key, client_id, user_id, ip_address, task_id FROM {$wpdb->prefix}nibwp_audit_log WHERE id = %d", nibwp_history_current_set()), ARRAY_A);
    if (!$parent) {
        return nibwp_history_begin('nibwp/multi-execute', $ability, $params);
    }

    return nibwp_history_open_set([
        'tool_name' => 'nibwp/multi-execute',
        'ability' => $ability,
        'arguments' => $params,
        'user_id' => (int) $parent['user_id'],
        'client_id' => (string) $parent['client_id'],
        'ip' => (string) $parent['ip_address'],
        'session_key' => (string) $parent['session_key'],
        'task_id' => (int) ($parent['task_id'] ?? 0),
    ]);
}

/** @param mixed $result */
function nibwp_history_end_step(int $id, $result, float $t0): void
{
    if ($id > 0 && function_exists('nibwp_history_close_set')) {
        $blocked = (array) (nibwp_history_flags($id)['blocked'] ?? []);
        nibwp_history_close_set($id, nibwp_history_status_for($id, $result), (microtime(true) - $t0) * 1000);
        // The batch's own entry learns of a step's refusal, so the AI is told.
        foreach ($blocked as $label) {
            nibwp_history_flag('blocked', (string) $label);
        }
    }
}

/**
 * The table now belongs to History (schema 3, includes/history/history-store.php).
 * Kept under its old name for activation and the demo-data seeder.
 */
function nibwp_audit_log_create_table(): void
{
    if (function_exists('nibwp_history_install')) {
        nibwp_history_install();
    }
}

/** Kept for any outside caller: records a call that already happened. */
function nibwp_audit_log_record(string $tool_name, array $arguments, string $status, float $execution_time_ms = 0): void
{
    if (!function_exists('nibwp_history_open_set')) {
        return;
    }
    $call = nibwp_history_ability_from_call($tool_name, $arguments);
    $id = nibwp_history_begin($tool_name, $call['ability'], $arguments);
    nibwp_history_close_set($id, $status, $execution_time_ms);
}

/**
 * Query log entries with pagination and optional filters.
 *
 * @return array{entries: list<object>, total: int, pages: int}
 */
function nibwp_audit_log_get_entries(int $page = 1, int $per_page = 50, ?string $tool_filter = null, ?string $status_filter = null): array
{
    global $wpdb;

    $table_name = $wpdb->prefix . 'nibwp_audit_log';
    $where_clauses = [];
    $where_values = [];

    if ($tool_filter !== null && $tool_filter !== '') {
        $where_clauses[] = 'tool_name LIKE %s';
        $where_values[] = '%' . $wpdb->esc_like($tool_filter) . '%';
    }

    if ($status_filter !== null && $status_filter !== '') {
        $where_clauses[] = 'result_status = %s';
        $where_values[] = $status_filter;
    }

    $where_sql = '';
    if ($where_clauses !== []) {
        $where_sql = 'WHERE ' . implode(' AND ', $where_clauses);
    }

    $count_query = "SELECT COUNT(*) FROM $table_name $where_sql";
    if ($where_values !== []) {
        $count_query = $wpdb->prepare($count_query, ...$where_values);
    }
    $total = (int) $wpdb->get_var($count_query);

    $pages = $per_page > 0 ? (int) ceil($total / $per_page) : 1;
    $offset = ($page - 1) * $per_page;

    $query = "SELECT * FROM $table_name $where_sql ORDER BY created_at DESC LIMIT %d OFFSET %d";
    $query_values = array_merge($where_values, [$per_page, $offset]);
    $entries = $wpdb->get_results($wpdb->prepare($query, ...$query_values));

    return [
        'entries' => $entries ?: [],
        'total' => $total,
        'pages' => $pages,
    ];
}

/**
 * Entries recorded since a moment, oldest first.
 *
 * Deliberately not the sibling above. That one pages a table for a human to
 * read, so it sorts newest first; this one feeds a replay, where the only order
 * that means anything is the order things actually happened in.
 *
 * @param string      $since_local A 'Y-m-d H:i:s' timestamp in site-local time,
 *                                 matching how `created_at` is written.
 * @param int         $limit       Hard cap on rows returned.
 * @param string|null $status      'success' or 'error' to filter by outcome.
 * @param string|null $client_id   Restrict to one OAuth client, so a tape can
 *                                 carry what one assistant did and nothing else.
 * @return list<object>
 */
function nibwp_audit_log_entries_since(
    string $since_local,
    int $limit = 200,
    ?string $status = null,
    ?string $client_id = null
): array {
    global $wpdb;

    $table_name = $wpdb->prefix . 'nibwp_audit_log';
    $where = ['created_at >= %s'];
    $values = [$since_local];

    if ($status !== null && $status !== '') {
        $where[] = 'result_status = %s';
        $values[] = $status;
    }

    if ($client_id !== null && $client_id !== '') {
        $where[] = 'client_id = %s';
        $values[] = $client_id;
    }

    $values[] = $limit;
    $sql = "SELECT * FROM $table_name WHERE " . implode(' AND ', $where) . ' ORDER BY created_at ASC, id ASC LIMIT %d';

    $rows = $wpdb->get_results($wpdb->prepare($sql, ...$values));

    return $rows ?: [];
}
