<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Guardrails (Pro): an access level per connection, the owner's approval for
 * the kinds of call they choose, and alerts.
 *
 * Both checks run before anything executes, on `mcp_adapter_pre_tool_call`
 * at 7: after the scope check (5) and the site guardrails (6), before History
 * opens a change set (999). A refused or held call never runs, so it changes
 * nothing. Calls are judged by ability name, every step of a batch included.
 *
 * Access: Read (only abilities marked read-only), Content (posts, pages,
 * media, menus, terms, products, builder content) or Full. Unset is Full,
 * which is how every site behaved before.
 *
 * Approval: the call is kept with its exact arguments and the AI is told to
 * wait. Approve runs it server-side as the same user and connection, through
 * the same History recording and safety net; Reject records the refusal.
 * Pending calls expire after a day.
 */

define('NIBWP_APPROVAL_TTL', DAY_IN_SECONDS);
define('NIBWP_APPROVAL_MAX_PENDING', 20);

add_filter('mcp_adapter_pre_tool_call', 'nibwp_guard_on_call', 7, 3);
add_action('nibwp_history_set_closed', 'nibwp_guard_alert_blocked', 10, 3);
add_action('nibwp_history_pruned', 'nibwp_guard_prune');

/* ------------------------------------------------------- classification -- */

/** The words of an ability name, namespace dropped: "nibwp/update-post" → [update, post]. */
function nibwp_guard_words(string $ability): array
{
    $bare = strtolower(str_contains($ability, '/') ? substr($ability, strpos($ability, '/') + 1) : $ability);

    return array_values(array_filter(preg_split('~[-_/ .]+~', $bare) ?: []));
}

/** @param list<string> $words */
function nibwp_guard_has(array $words, array $set): bool
{
    return array_intersect($words, $set) !== [];
}

/** An ability's annotations, [] when it is not registered. */
function nibwp_guard_annotations(string $ability): array
{
    if ($ability === '' || !function_exists('wp_get_ability') || (function_exists('nibwp_has_ability') && !nibwp_has_ability($ability))) {
        return [];
    }
    $a = wp_get_ability($ability);
    $meta = is_object($a) && method_exists($a, 'get_meta') ? (array) $a->get_meta() : [];

    return (array) ($meta['annotations'] ?? []);
}

/**
 * What a connection needs to run this ability: read, content or full.
 * Anything not plainly content counts as full, so a new ability is never
 * let through a Content connection by accident.
 */
function nibwp_guard_level_needed(string $ability): string
{
    if (!empty(nibwp_guard_annotations($ability)['readonly'])) {
        return 'read';
    }
    $w = nibwp_guard_words($ability);
    if (nibwp_guard_has($w, ['php', 'code', 'sql', 'snippet', 'snippets', 'sandbox', 'file', 'files', 'eval', 'shell', 'cli',
        'option', 'options', 'setting', 'settings', 'config', 'user', 'users', 'role', 'roles', 'password', 'capability', 'capabilities',
        'plugin', 'plugins', 'theme', 'themes', 'cron', 'htaccess', 'license', 'database', 'db', 'cache', 'backup', 'import', 'export',
        'mail', 'email', 'webhook', 'webhooks', 'order', 'orders', 'execute', 'multi'])) {
        return 'full';
    }
    if (nibwp_guard_has($w, ['post', 'posts', 'page', 'pages', 'media', 'image', 'images', 'attachment', 'attachments', 'upload',
        'menu', 'menus', 'nav', 'navigation', 'term', 'terms', 'category', 'categories', 'tag', 'tags', 'taxonomy', 'taxonomies',
        'product', 'products', 'variation', 'variations', 'stock', 'price', 'sku', 'inventory', 'comment', 'comments', 'content',
        'block', 'blocks', 'pattern', 'patterns', 'template', 'templates', 'revision', 'revisions', 'seo', 'form', 'forms',
        'component', 'components', 'section', 'sections', 'layout', 'layouts', 'element', 'elements', 'widget', 'widgets',
        'meta', 'alt', 'featured', 'excerpt', 'title', 'slug'])) {
        return 'content';
    }

    return 'full';
}

/**
 * The approval kinds this ability falls under.
 *
 * @return list<string> of code, plugins, delete, users, settings
 */
function nibwp_guard_kinds(string $ability): array
{
    $ann = nibwp_guard_annotations($ability);
    if (!empty($ann['readonly'])) {
        return [];
    }
    $w = nibwp_guard_words($ability);
    $out = [];
    if (nibwp_guard_has($w, ['php', 'code', 'sql', 'snippet', 'snippets', 'sandbox', 'file', 'files', 'eval', 'shell', 'cli'])) {
        $out[] = 'code';
    }
    if (nibwp_guard_has($w, ['plugin', 'plugins', 'theme', 'themes'])) {
        $out[] = 'plugins';
    }
    if (nibwp_guard_has($w, ['delete', 'trash', 'remove', 'destroy', 'purge', 'empty', 'uninstall'])) {
        $out[] = 'delete';
    }
    if (nibwp_guard_has($w, ['user', 'users', 'role', 'roles', 'password', 'capability', 'capabilities'])) {
        $out[] = 'users';
    }
    if (nibwp_guard_has($w, ['option', 'options', 'setting', 'settings', 'config', 'permalink', 'permalinks'])) {
        $out[] = 'settings';
    }

    return $out;
}

/**
 * Every ability a call reaches, each step of a batch on its own.
 *
 * @param mixed $mcp_tool
 * @return list<string>
 */
function nibwp_guard_abilities(string $tool_name, array $args, $mcp_tool = null): array
{
    $names = function_exists('nibwp_oauth_abilities_behind_call') ? nibwp_oauth_abilities_behind_call($tool_name, $mcp_tool, $args) : [$tool_name];
    $call = nibwp_history_ability_from_call($tool_name, $args, $mcp_tool);
    $out = [];
    foreach ($names as $n) {
        if ($n === 'nibwp/multi-execute' && $call['ability'] === 'nibwp/multi-execute') {
            foreach ((array) ($call['params']['steps'] ?? []) as $step) {
                $out[] = (string) (((array) $step)['ability'] ?? '');
            }
            continue;
        }
        $out[] = (string) $n;
    }

    return array_values(array_unique(array_filter($out, static fn(string $s): bool => $s !== '')));
}

/* --------------------------------------------------------- access level -- */

/**
 * The owner's switch for access levels and approvals. Off by default: until
 * it is on, no call is judged and nothing is read per call.
 */
function nibwp_guard_on(): bool
{
    return get_option('nibwp_history_guard', '') === '1';
}

/** @return array<string, string> connection key → read|content|full */
function nibwp_guard_access_map(): array
{
    $map = get_option('nibwp_history_access', []);

    return is_array($map) ? array_filter($map, static fn($v): bool => in_array($v, ['read', 'content'], true)) : [];
}

/** A connection's level. The owner's own browser session is always full. */
function nibwp_guard_access_of(string $client_id): string
{
    return $client_id === '' ? 'full' : (nibwp_guard_access_map()[$client_id] ?? 'full');
}

function nibwp_guard_set_access(string $client_id, string $level): void
{
    $map = nibwp_guard_access_map();
    if (in_array($level, ['read', 'content'], true)) {
        $map[$client_id] = $level;
    } else {
        unset($map[$client_id]);
    }
    update_option('nibwp_history_access', $map, false);
}

function nibwp_guard_level_rank(string $level): int
{
    return ['read' => 0, 'content' => 1, 'full' => 2][$level] ?? 2;
}

function nibwp_guard_level_label(string $level): string
{
    return ['read' => __('Read only', 'nibwp'), 'content' => __('Content', 'nibwp')][$level] ?? __('Full', 'nibwp');
}

/* ----------------------------------------------------------- the check -- */

/**
 * @param mixed $args
 * @param mixed $mcp_tool
 * @return mixed
 */
function nibwp_guard_on_call($args, $tool_name = '', $mcp_tool = null)
{
    if (is_wp_error($args) || !nibwp_guard_on()) {
        return $args;
    }
    try {
        $tool_name = (string) $tool_name;
        $list = is_array($args) ? $args : [];
        $names = nibwp_guard_abilities($tool_name, $list, $mcp_tool);
        if ($names === []) {
            return $args;
        }
        $who = nibwp_history_connection();
        $level = nibwp_guard_access_of($who['client_id']);
        foreach ($names as $n) {
            $need = nibwp_guard_level_needed($n);
            if (nibwp_guard_level_rank($need) > nibwp_guard_level_rank($level)) {
                $what = sprintf(
                    /* translators: 1: an AI tool's ability, 2: the connection's access level */
                    __('%1$s is above this connection’s access (%2$s)', 'nibwp'),
                    $n,
                    nibwp_guard_level_label($level)
                );
                nibwp_guard_record_refusal($tool_name, $list, $mcp_tool, $what);

                return new WP_Error('nibwp_access_level', sprintf(
                    /* translators: 1: the ability, 2: the connection's access level, 3: the level the ability needs */
                    __('Refused: %1$s needs %3$s access, and the site owner gave this connection %2$s access (NibWP → Connect). Nothing ran. Do not retry it or look for another tool that does the same; if the work needs it, say so and let them decide.', 'nibwp'),
                    $n,
                    nibwp_guard_level_label($level),
                    nibwp_guard_level_label($need)
                ), ['status' => 403]);
            }
        }

        // A call the owner approved runs again from here; it is not held twice.
        if (!empty($GLOBALS['nibwp_guard_replay'])) {
            return $args;
        }
        $on = nibwp_guard_kinds_on();
        $kinds = [];
        foreach ($names as $n) {
            $kinds = array_merge($kinds, array_intersect(nibwp_guard_kinds($n), $on));
        }
        $kinds = array_values(array_unique($kinds));
        if ($kinds !== []) {
            return nibwp_guard_hold($tool_name, $list, $mcp_tool, $names, $kinds);
        }
    } catch (Throwable $e) {
        if (function_exists('nibwp_history_log_failure')) {
            nibwp_history_log_failure($e);
        }
    }

    return $args;
}

/** A refusal is part of the trail: a blocked entry in History, and an alert. */
function nibwp_guard_record_refusal(string $tool_name, array $args, $mcp_tool, string $what): void
{
    if (!function_exists('nibwp_history_begin')) {
        return;
    }
    $call = nibwp_history_ability_from_call($tool_name, $args, $mcp_tool);
    $id = nibwp_history_begin($tool_name, $call['ability'], $args);
    nibwp_history_flag('blocked', $what);
    nibwp_history_close_set($id, 'blocked', 0.0);
}

/* ------------------------------------------------------------ approvals -- */

/** @return array<string, string> kind → owner-facing label */
function nibwp_guard_kind_labels(): array
{
    return [
        'code' => __('Run code', 'nibwp'),
        'plugins' => __('Plugins & themes', 'nibwp'),
        'delete' => __('Delete content', 'nibwp'),
        'users' => __('Users', 'nibwp'),
        'settings' => __('Site settings', 'nibwp'),
    ];
}

/** The kinds the owner asked to approve. None by default: run and undo. */
function nibwp_guard_kinds_on(): array
{
    $on = get_option('nibwp_history_approve', []);

    return is_array($on) ? array_values(array_intersect(array_keys(nibwp_guard_kind_labels()), $on)) : [];
}

function nibwp_guard_table(): string
{
    global $wpdb;

    return $wpdb->prefix . 'nibwp_approvals';
}

function nibwp_guard_install(): void
{
    if (get_option('nibwp_approvals_schema') === '1') {
        return;
    }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . nibwp_guard_table() . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        created_at datetime NOT NULL,
        expires_at datetime NOT NULL,
        user_id bigint(20) unsigned NOT NULL DEFAULT 0,
        client_id varchar(191) NOT NULL DEFAULT '',
        session_key varchar(191) NOT NULL DEFAULT '',
        tool_name varchar(255) NOT NULL DEFAULT '',
        ability varchar(191) NOT NULL DEFAULT '',
        steps text NULL,
        kinds varchar(191) NOT NULL DEFAULT '',
        arguments longtext NULL,
        call_hash char(64) NOT NULL DEFAULT '',
        status varchar(20) NOT NULL DEFAULT 'pending',
        decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
        decided_at datetime NULL,
        set_id bigint(20) unsigned NOT NULL DEFAULT 0,
        result longtext NULL,
        PRIMARY KEY  (id),
        KEY status (status, expires_at),
        KEY call_hash (call_hash)
    ) " . $wpdb->get_charset_collate() . ';');
    update_option('nibwp_approvals_schema', '1', true);
}

/** @return array<string, mixed>|null */
function nibwp_guard_approval(int $id): ?array
{
    global $wpdb;
    nibwp_guard_install();
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . nibwp_guard_table() . ' WHERE id = %d', $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL -- table name built above
    if (!is_array($row)) {
        return null;
    }
    if ($row['status'] === 'pending' && strtotime($row['expires_at'] . ' UTC') <= time()) {
        nibwp_guard_finish($id, 'expired', 0, null);
        $row['status'] = 'expired';
    }

    return $row;
}

/** @return list<array<string, mixed>> waiting approvals, oldest first */
function nibwp_guard_pending(): array
{
    global $wpdb;
    nibwp_guard_install();

    return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . nibwp_guard_table() . " WHERE status = 'pending' AND expires_at > %s ORDER BY id ASC LIMIT 50", gmdate('Y-m-d H:i:s')), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL -- table name built above
}

/**
 * Keep the call and tell the AI to wait. The same call sent again waits on
 * the same approval.
 *
 * @param mixed $mcp_tool
 * @return WP_Error
 */
function nibwp_guard_hold(string $tool_name, array $args, $mcp_tool, array $names, array $kinds)
{
    global $wpdb;
    nibwp_guard_install();
    $who = nibwp_history_connection();
    $uid = get_current_user_id();
    $now = gmdate('Y-m-d H:i:s');
    $hash = hash('sha256', (string) wp_json_encode([$uid, $who['session_key'], $tool_name, $args]));
    $table = nibwp_guard_table();

    $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE call_hash = %s AND status = 'pending' AND expires_at > %s ORDER BY id DESC LIMIT 1", $hash, $now)); // phpcs:ignore WordPress.DB.PreparedSQL -- table name built above
    if ($id <= 0) {
        $waiting = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE user_id = %d AND status = 'pending' AND expires_at > %s", $uid, $now)); // phpcs:ignore WordPress.DB.PreparedSQL -- table name built above
        if ($waiting >= NIBWP_APPROVAL_MAX_PENDING) {
            return new WP_Error('nibwp_approval_full', __('Refused: too many calls are already waiting for the site owner’s approval. Nothing ran. Wait until they decide, and check with nibwp/history-approval.', 'nibwp'), ['status' => 429]);
        }
        $call = nibwp_history_ability_from_call($tool_name, $args, $mcp_tool);
        $wpdb->insert($table, [
            'created_at' => $now,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + NIBWP_APPROVAL_TTL),
            'user_id' => $uid,
            'client_id' => substr($who['client_id'], 0, 191),
            'session_key' => substr($who['session_key'], 0, 191),
            'tool_name' => substr($tool_name, 0, 255),
            'ability' => substr($call['ability'], 0, 191),
            'steps' => (string) wp_json_encode($names),
            'kinds' => implode(',', $kinds),
            'arguments' => (string) wp_json_encode($args),
            'call_hash' => $hash,
            'status' => 'pending',
        ], ['%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']);
        $id = (int) $wpdb->insert_id;
        if ($id > 0) {
            nibwp_guard_alert_waiting($id);
        }
    }

    $labels = nibwp_guard_kind_labels();
    $what = implode(', ', array_map(static fn(string $k): string => (string) $labels[$k], $kinds));

    return new WP_Error('nibwp_approval_waiting', sprintf(
        /* translators: 1: approval id, 2: kinds of action, e.g. "Run code, Users" */
        __('Waiting for the site owner’s approval (approval id %1$d, %2$s). Nothing has run yet. Tell them it is waiting in NibWP → History, then call nibwp/history-approval with id %1$d to get the result once they decide. Do not send this call again: a repeat waits on the same approval.', 'nibwp'),
        $id,
        $what
    ), ['status' => 202, 'approval_id' => $id]);
}

/** Close an approval: its status, the change set it made, its result. Secrets leave the stored arguments. */
function nibwp_guard_finish(int $id, string $status, int $set_id, $result): void
{
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare('SELECT arguments FROM ' . nibwp_guard_table() . ' WHERE id = %d', $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL -- table name built above
    $args = is_array($row) ? json_decode((string) $row['arguments'], true) : null;
    $data = [
        'status' => $status,
        'arguments' => (string) wp_json_encode(function_exists('nibwp_history_redact') && is_array($args) ? nibwp_history_redact($args) : $args),
    ];
    if ($set_id > 0) {
        $data['set_id'] = $set_id;
    }
    if ($result !== null) {
        $json = (string) wp_json_encode(is_wp_error($result) ? ['error' => $result->get_error_code(), 'message' => $result->get_error_message()] : $result);
        $data['result'] = strlen($json) > 60000 ? (string) wp_json_encode(['truncated' => true, 'start' => substr($json, 0, 60000)]) : $json;
    }
    $wpdb->update(nibwp_guard_table(), $data, ['id' => $id]);
}

/**
 * Run an approved call: as the user and connection that sent it, through the
 * same checks, History recording and safety net as any call.
 *
 * @return array{status: string, set_id: int}|WP_Error
 */
function nibwp_guard_approve(int $id)
{
    global $wpdb;
    $row = nibwp_guard_approval($id);
    if ($row === null) {
        return new WP_Error('nibwp_approval_missing', __('That approval no longer exists.', 'nibwp'));
    }
    if ($row['status'] !== 'pending') {
        return new WP_Error('nibwp_approval_decided', __('That call was already decided, or it expired.', 'nibwp'));
    }
    // One click runs it once, however many tabs are open.
    $claimed = $wpdb->query($wpdb->prepare('UPDATE ' . nibwp_guard_table() . " SET status = 'running', decided_by = %d, decided_at = %s WHERE id = %d AND status = 'pending'", get_current_user_id(), gmdate('Y-m-d H:i:s'), $id)); // phpcs:ignore WordPress.DB.PreparedSQL -- table name built above
    if ($claimed !== 1) {
        return new WP_Error('nibwp_approval_decided', __('That call was already decided, or it expired.', 'nibwp'));
    }

    $args = json_decode((string) $row['arguments'], true);
    $args = is_array($args) ? $args : [];
    $tool = (string) $row['tool_name'];
    $owner = get_current_user_id();
    $last = (int) ($GLOBALS['nibwp_history_last_set'] ?? 0);
    $was_as = $GLOBALS['nibwp_history_as'] ?? null;
    $GLOBALS['nibwp_guard_replay'] = $id;
    $GLOBALS['nibwp_history_as'] = ['client_id' => (string) $row['client_id'], 'session_key' => (string) $row['session_key']];
    wp_set_current_user((int) $row['user_id']);
    $pre = null;
    try {
        $pre = apply_filters('mcp_adapter_pre_tool_call', $args, $tool, null);
        if (is_wp_error($pre)) {
            $result = $pre;
            $pre = null;
        } else {
            $result = nibwp_guard_execute($tool, is_array($pre) ? $pre : [], (string) $row['ability']);
            $result = apply_filters('mcp_adapter_tool_call_result', $result, $pre, $tool);
        }
    } catch (Throwable $e) {
        $result = new WP_Error('nibwp_approval_failed', $e->getMessage());
        if ($pre !== null) {
            $result = apply_filters('mcp_adapter_tool_call_result', $result, $pre, $tool);
        }
    } finally {
        wp_set_current_user($owner);
        unset($GLOBALS['nibwp_guard_replay']);
        if ($was_as === null) {
            unset($GLOBALS['nibwp_history_as']);
        } else {
            $GLOBALS['nibwp_history_as'] = $was_as;
        }
    }
    $set = (int) ($GLOBALS['nibwp_history_last_set'] ?? 0);
    $set = $set !== $last ? $set : 0;
    $status = function_exists('nibwp_history_status_of') && nibwp_history_status_of($result) === 'error' ? 'failed' : 'done';
    nibwp_guard_finish($id, $status, $set, $result);

    return ['status' => $status, 'set_id' => $set];
}

/**
 * Run one ability the way the adapter does.
 *
 * @return mixed
 */
function nibwp_guard_execute(string $tool, array $args, string $ability = '')
{
    $call = nibwp_history_ability_from_call($tool, $args);
    // The proxy names its target in the arguments; any other tool was resolved when the call came in.
    $name = str_contains($tool, 'execute-ability') || $ability === '' ? $call['ability'] : $ability;
    if (!function_exists('wp_get_ability') || (function_exists('nibwp_has_ability') && !nibwp_has_ability($name))) {
        return new WP_Error('nibwp_approval_gone', __('The tool this call used is no longer on the site.', 'nibwp'));
    }
    $ability = wp_get_ability($name);
    if (!is_object($ability)) {
        return new WP_Error('nibwp_approval_gone', __('The tool this call used is no longer on the site.', 'nibwp'));
    }
    $params = $call['params'];
    if (class_exists('\WP\MCP\Domain\Utils\AbilityArgumentNormalizer')) {
        $params = \WP\MCP\Domain\Utils\AbilityArgumentNormalizer::normalize($ability, $params);
    }

    return $ability->execute($params);
}

function nibwp_guard_reject(int $id): bool
{
    global $wpdb;
    nibwp_guard_install();
    $n = $wpdb->query($wpdb->prepare('UPDATE ' . nibwp_guard_table() . " SET status = 'rejected', decided_by = %d, decided_at = %s WHERE id = %d AND status = 'pending'", get_current_user_id(), gmdate('Y-m-d H:i:s'), $id)); // phpcs:ignore WordPress.DB.PreparedSQL -- table name built above
    if ($n === 1) {
        nibwp_guard_finish($id, 'rejected', 0, null);
        return true;
    }

    return false;
}

/** Old decisions leave with History's trail; expired ones lose their arguments. */
function nibwp_guard_prune(): void
{
    global $wpdb;
    if (get_option('nibwp_approvals_schema') !== '1') {
        return;
    }
    $table = nibwp_guard_table();
    $now = gmdate('Y-m-d H:i:s');
    foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT id FROM $table WHERE status = 'pending' AND expires_at <= %s LIMIT 200", $now)) as $id) { // phpcs:ignore WordPress.DB.PreparedSQL -- table name built above
        nibwp_guard_finish((int) $id, 'expired', 0, null);
    }
    $days = function_exists('nibwp_history_retention_days') ? nibwp_history_retention_days('trail') : 365;
    $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE created_at < %s AND status <> 'pending'", gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS))); // phpcs:ignore WordPress.DB.PreparedSQL -- table name built above
}

/** What the AI gets from nibwp/history-approval. */
function nibwp_guard_approval_public(array $row): array
{
    $out = [
        'id' => (int) $row['id'],
        'status' => (string) $row['status'],
        'ability' => (string) $row['ability'],
        'steps' => (array) json_decode((string) $row['steps'], true),
        'kinds' => array_values(array_filter(explode(',', (string) $row['kinds']))),
        'created' => get_date_from_gmt((string) $row['created_at']),
        'expires' => get_date_from_gmt((string) $row['expires_at']),
    ];
    $msg = [
        'pending' => 'Still waiting for the site owner. Check again later; do not send the call again.',
        'running' => 'The owner approved it and it is running now.',
        'done' => 'Approved and run. The result is below; its changes are in History like any other call.',
        'failed' => 'Approved and run, but it failed. The result is below.',
        'rejected' => 'The owner rejected it. It did not run. Do not try it another way; ask them what they want instead.',
        'expired' => 'Nobody decided within a day, so it expired without running. Ask the owner before sending it again.',
    ];
    $out['message'] = $msg[$out['status']] ?? '';
    if ((int) $row['set_id'] > 0) {
        $out['history_set'] = (int) $row['set_id'];
    }
    if ($row['result'] !== null && $row['result'] !== '') {
        $out['result'] = json_decode((string) $row['result'], true);
    }

    return $out;
}

/* --------------------------------------------------------------- alerts -- */

function nibwp_guard_alerts_on(): bool
{
    return get_option('nibwp_history_safety_alerts', '1') === '1';
}

/** One email for a call waiting on the owner. */
function nibwp_guard_alert_waiting(int $id): void
{
    if (!nibwp_guard_alerts_on() || get_transient('nibwp_guard_alert_waiting')) {
        return;
    }
    // ponytail: one email per 5 minutes; History lists every waiting call.
    set_transient('nibwp_guard_alert_waiting', 1, 5 * MINUTE_IN_SECONDS);
    $row = nibwp_guard_approval($id);
    if ($row === null) {
        return;
    }
    $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
    $who = function_exists('nibwp_history_connection_info') ? nibwp_history_connection_info((string) $row['session_key'], (int) $row['user_id'])['label'] : __('An AI tool', 'nibwp');
    $labels = nibwp_guard_kind_labels();
    $kinds = implode(', ', array_map(static fn(string $k): string => (string) ($labels[$k] ?? $k), array_filter(explode(',', (string) $row['kinds']))));
    $lines = [
        /* translators: 1: AI tool name, 2: site name */
        sprintf(__('%1$s wants to do something on %2$s that you asked to approve first.', 'nibwp'), $who, $site),
        '',
        /* translators: %s: kinds of action, e.g. "Run code" */
        sprintf(__('What kind: %s', 'nibwp'), $kinds),
        /* translators: %s: the AI tool's ability name */
        sprintf(__('Tool: %s', 'nibwp'), (string) $row['ability']),
        __('Nothing runs until you approve it. It expires in a day.', 'nibwp'),
        '',
        __('Approve or reject it in History:', 'nibwp') . ' ' . admin_url('admin.php?page=nibwp-history#approvals'),
    ];
    /* translators: %s: site name */
    wp_mail((string) get_option('admin_email'), sprintf(__('[%s] An AI tool is waiting for your approval', 'nibwp'), $site), implode("\n", $lines));
}

/** An email when a call hit something blocked for AI tools. */
function nibwp_guard_alert_blocked(int $set_id, string $status, array $flags): void
{
    $blocked = array_values(array_unique(array_map('strval', (array) ($flags['blocked'] ?? []))));
    if ($blocked === [] || !nibwp_guard_alerts_on() || get_transient('nibwp_guard_alert_blocked')) {
        return;
    }
    try {
        // ponytail: one email per 10 minutes; a stuck AI retrying must not flood the inbox.
        set_transient('nibwp_guard_alert_blocked', 1, 10 * MINUTE_IN_SECONDS);
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $lines = [
            /* translators: %s: site name */
            sprintf(__('An AI tool tried something on %s that is blocked for AI tools, and NibWP refused it.', 'nibwp'), $site),
            '',
        ];
        foreach ($blocked as $what) {
            $lines[] = '- ' . $what;
        }
        $lines[] = '';
        $lines[] = __('If you did not expect this, look at what else it did:', 'nibwp') . ' ' . admin_url('admin.php?page=nibwp-history#set-' . $set_id);
        if (function_exists('nibwp_rescue_mint')) {
            $lines[] = __('Rescue link (undoes it and pauses AI tools, even if wp-admin does not load):', 'nibwp') . ' ' . nibwp_rescue_mint($set_id);
        }
        /* translators: %s: site name */
        wp_mail((string) get_option('admin_email'), sprintf(__('[%s] An AI tool was blocked', 'nibwp'), $site), implode("\n", $lines));
    } catch (Throwable $e) {
        if (function_exists('nibwp_history_log_failure')) {
            nibwp_history_log_failure($e);
        }
    }
}

/* ------------------------------------------------------- owner actions -- */

add_action('admin_post_nibwp_history_approval', static function (): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do this.', 'nibwp'), '', ['response' => 403]);
    }
    check_admin_referer('nibwp_history_approval');
    $id = absint($_POST['id'] ?? 0);
    $decision = isset($_POST['decision']) && $_POST['decision'] === 'approve' ? 'approve' : 'reject';
    if ($decision === 'approve') {
        $r = nibwp_guard_approve($id);
        $result = is_wp_error($r) ? 'gone' : $r['status'];
    } else {
        $result = nibwp_guard_reject($id) ? 'rejected' : 'gone';
    }
    wp_safe_redirect(add_query_arg(['page' => 'nibwp-history', 'approval' => $result], admin_url('admin.php')) . '#approvals');
    exit;
});

add_action('admin_post_nibwp_history_access', static function (): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do this.', 'nibwp'), '', ['response' => 403]);
    }
    check_admin_referer('nibwp_history_access');
    $conn = isset($_POST['conn']) ? sanitize_text_field(wp_unslash((string) $_POST['conn'])) : '';
    $level = isset($_POST['level']) ? sanitize_key((string) $_POST['level']) : 'full';
    if ($conn !== '') {
        nibwp_guard_set_access($conn, $level);
    }
    wp_safe_redirect(admin_url('admin.php?page=nibwp-connect&nibwp_tab=connections&nibwp_result=access_saved'));
    exit;
});

/** The "Waiting for you" card on the History screen. */
function nibwp_guard_render_waiting(): void
{
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
    $done = isset($_GET['approval']) ? sanitize_key((string) $_GET['approval']) : '';
    $notes = [
        'done' => __('Approved. It ran, and its changes are listed below.', 'nibwp'),
        'failed' => __('Approved, but it stopped with an error. The AI tool can read what happened.', 'nibwp'),
        'rejected' => __('Rejected. It did not run, and the AI tool is told so.', 'nibwp'),
        'gone' => __('That call was already decided, or it expired.', 'nibwp'),
    ];
    if (isset($notes[$done])) {
        echo '<div class="nw-hi-saved' . ($done === 'failed' || $done === 'gone' ? ' is-warn' : '') . '" role="status">' . esc_html($notes[$done]) . '</div>';
    }
    $rows = nibwp_guard_pending();
    if ($rows === []) {
        return;
    }
    $labels = nibwp_guard_kind_labels();
    ?>
    <section class="nw-hi-wait" id="approvals" aria-labelledby="nw-hi-wait-h">
        <h2 class="nw-hi-day__h" id="nw-hi-wait-h"><?php esc_html_e('Waiting for you', 'nibwp'); ?></h2>
        <?php foreach ($rows as $row):
            $who = nibwp_history_connection_info((string) $row['session_key'], (int) $row['user_id']);
            $kinds = implode(', ', array_map(static fn(string $k): string => (string) ($labels[$k] ?? $k), array_filter(explode(',', (string) $row['kinds']))));
            $args = json_decode((string) $row['arguments'], true);
            $call = nibwp_history_ability_from_call((string) $row['tool_name'], is_array($args) ? $args : []);
            $params = (array) $call['params'];
            $code = isset($params['code']) && is_string($params['code']) ? $params['code'] : '';
            $shown = function_exists('nibwp_history_redact') ? nibwp_history_redact($params) : $params;
            ?>
            <article class="nw-hi-session nw-hi-wait__item">
                <header class="nw-hi-session__head">
                    <span class="nw-hi-logo"><?php
                    if ($who['client'] !== '' && function_exists('nibwp_connect_logo')) {
                        nibwp_connect_logo($who['client']);
                    } else {
                        echo '<span class="nw-hi-logo__none" aria-hidden="true"></span>';
                    }
                    ?></span>
                    <div class="nw-hi-session__who">
                        <strong><?php echo esc_html(sprintf(
                            /* translators: 1: AI tool name, 2: kinds of action */
                            __('%1$s wants to: %2$s', 'nibwp'),
                            $who['label'],
                            $kinds
                        )); ?></strong>
                        <span class="nw-hi-meta"><?php echo esc_html(sprintf(
                            /* translators: 1: ability label, 2: time it expires */
                            __('%1$s · expires %2$s', 'nibwp'),
                            function_exists('nibwp_history_ability_label') ? nibwp_history_ability_label($call['ability']) : $call['ability'],
                            nibwp_history_time(get_date_from_gmt((string) $row['expires_at']))
                        )); ?></span>
                    </div>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="nw-hi-wait__act">
                        <input type="hidden" name="action" value="nibwp_history_approval">
                        <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                        <?php wp_nonce_field('nibwp_history_approval'); ?>
                        <button type="submit" name="decision" value="reject" class="nw-hi-btn"><?php esc_html_e('Reject', 'nibwp'); ?></button>
                        <button type="submit" name="decision" value="approve" class="nibwp-btn-primary"><?php esc_html_e('Approve', 'nibwp'); ?></button>
                    </form>
                </header>
                <details class="nw-hi-wait__detail"<?php echo $code !== '' ? ' open' : ''; ?>>
                    <summary><?php $code !== '' ? esc_html_e('View code', 'nibwp') : esc_html_e('View what it sends', 'nibwp'); ?></summary>
                    <pre class="nw-hi-code"><?php echo esc_html($code !== '' ? $code : (string) wp_json_encode($shown, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></pre>
                    <?php if ($code !== '' && count($params) > 1): ?>
                        <pre class="nw-hi-code"><?php echo esc_html((string) wp_json_encode(array_diff_key((array) $shown, ['code' => 1]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></pre>
                    <?php endif; ?>
                </details>
            </article>
        <?php endforeach; ?>
    </section>
    <?php
}

/* -------------------------------------------------------------- ability -- */

add_action('wp_abilities_api_init', static function (): void {
    if (!function_exists('wp_register_ability') || (function_exists('nibwp_is_pro') && !nibwp_is_pro())) {
        return;
    }
    wp_register_ability('nibwp/history-approval', [
        'label' => __('Check Approval', 'nibwp'),
        'description' => 'Status of a call that is waiting for the site owner\'s approval (the id comes from the "waiting for approval" refusal). pending: still waiting, check later and do not resend the call. done or failed: the owner approved it and it ran; result holds what it returned. rejected or expired: it did not run.',
        'category' => 'nibwp',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'description' => 'The approval id.'],
            ],
            'required' => ['id'],
            'additionalProperties' => false,
        ],
        'execute_callback' => 'nibwp_guard_ability_approval',
        'permission_callback' => 'nibwp_permission_callback',
        'meta' => [
            'show_in_rest' => true,
            'mcp' => ['public' => true],
            'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
        ],
    ]);
});

/** @return array|WP_Error */
function nibwp_guard_ability_approval(array $input = [])
{
    $row = nibwp_guard_approval((int) ($input['id'] ?? 0));
    // Only the user who sent it, or an admin, can read it.
    if ($row === null || ((int) $row['user_id'] !== get_current_user_id() && !current_user_can('manage_options'))) {
        return new WP_Error('nibwp_approval_missing', 'No approval with that id.');
    }

    return nibwp_guard_approval_public($row);
}
