<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * History undo: put back what an AI call changed.
 *
 * Every recorded change has the value before the call and a fingerprint of
 * the value after it. Undo reads what is there now: still the AI's version →
 * put the old one back; already the old one → nothing to do; something else →
 * the owner changed it since, and nothing is overwritten unless they say so.
 *
 * Undo runs inside its own change set, so it is in History too and can itself
 * be undone.
 */

/** Settings a plugin or theme switch writes on its own: the plugin/theme row covers them. */
const NIBWP_HISTORY_COVERED_OPTIONS = ['active_plugins', 'stylesheet', 'template', 'current_theme', 'theme_switched', 'recently_activated'];

/** Meta WordPress writes when trashing; taking a post out of the trash clears it. */
const NIBWP_HISTORY_TRASH_META = ['_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug', '_wp_trash_meta_comments_status'];

/**
 * A scalar the way the database gives it back: 75 and "75" are the same value.
 *
 * @param mixed $v
 * @return mixed
 */
function nibwp_history_norm($v)
{
    if (is_bool($v)) {
        return $v ? '1' : '';
    }
    if ($v === null) {
        return '';
    }

    return is_int($v) || is_float($v) ? (string) $v : $v;
}

/** The change rows of some sets, newest first, as stored. */
function nibwp_history_change_rows(array $set_ids, array $only = []): array
{
    global $wpdb;

    $set_ids = array_values(array_filter(array_map('intval', $set_ids)));
    if ($set_ids === []) {
        return [];
    }
    $sql = "SELECT * FROM {$wpdb->prefix}nibwp_changes WHERE set_id IN (" . implode(',', $set_ids) . ')';
    $only = array_values(array_filter(array_map('intval', $only)));
    if ($only !== []) {
        $sql .= ' AND id IN (' . implode(',', $only) . ')';
    }

    return (array) $wpdb->get_results($sql . ' ORDER BY id DESC', ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL -- integer lists built above
}

/**
 * What a recorded thing is right now, read the way the recorder read it.
 *
 * @return array{exists: bool, value: mixed}
 */
function nibwp_history_current_value(array $c): array
{
    $type = (string) $c['object_type'];
    $id = (string) $c['object_id'];
    $field = (string) $c['field'];

    if ($type === 'post') {
        clean_post_cache((int) $id);
        $p = get_post((int) $id, ARRAY_A);
        if ($field === '__exists') {
            return ['exists' => (bool) $p, 'value' => $p && $p['post_status'] !== 'trash'];
        }
        if ($field === '__snapshot') {
            return ['exists' => (bool) $p, 'value' => $p ? 'exists' : null];
        }
        return ['exists' => (bool) $p, 'value' => $p[$field] ?? null];
    }
    if (str_ends_with($type, '_meta')) {
        $meta_type = substr($type, 0, -5);
        wp_cache_delete((int) $id, $meta_type . '_meta');
        $v = get_metadata_raw($meta_type, (int) $id, $field, false);
        return ['exists' => true, 'value' => is_array($v) ? array_values($v) : []];
    }
    if ($type === 'option') {
        wp_cache_delete($id, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        $exists = nibwp_history_option_exists($id);
        return ['exists' => $exists, 'value' => $exists ? get_option($id) : null];
    }
    if ($type === 'term') {
        clean_term_cache((int) $id);
        $t = get_term((int) $id, '', ARRAY_A);
        $t = is_array($t) ? $t : null;
        if ($field === '__exists') {
            return ['exists' => (bool) $t, 'value' => $t ? $t['taxonomy'] : false];
        }
        if ($field === '__snapshot') {
            return ['exists' => (bool) $t, 'value' => $t ? 'exists' : null];
        }
        return ['exists' => (bool) $t, 'value' => $t[$field] ?? null];
    }
    if ($type === 'user') {
        clean_user_cache((int) $id);
        $u = get_userdata((int) $id);
        if ($field === '__exists') {
            return ['exists' => (bool) $u, 'value' => (bool) $u];
        }
        if ($field === 'roles') {
            return ['exists' => (bool) $u, 'value' => $u ? array_values($u->roles) : []];
        }
        return ['exists' => (bool) $u, 'value' => $u ? $u->$field : null];
    }
    if ($type === 'plugin') {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        return ['exists' => true, 'value' => is_plugin_active($id)];
    }
    if ($type === 'theme') {
        return ['exists' => true, 'value' => get_stylesheet()];
    }
    if ($type === 'file') {
        $path = nibwp_history_file_path($id);
        clearstatcache(true, $path);
        $exists = is_file($path);
        return ['exists' => $exists, 'value' => $exists ? (string) file_get_contents($path) : null];
    }

    return ['exists' => false, 'value' => null];
}

/** Absolute path of a file History keyed relative to the site root. */
function nibwp_history_file_path(string $key): string
{
    $norm = wp_normalize_path($key);
    if (preg_match('~^([a-z]:)?/~i', $norm)) {
        return $norm;
    }

    return wp_normalize_path(ABSPATH) . ltrim($norm, '/');
}

/**
 * Whether what is there now is the given recorded value.
 *
 * @param mixed $now
 */
function nibwp_history_same($now, ?string $stored, ?string $hash = null): bool
{
    if ($hash !== null && $hash !== '' && hash_equals($hash, nibwp_history_hash(nibwp_history_plain($now)))) {
        return true;
    }
    $was = nibwp_history_plain(nibwp_history_unseal_deep(nibwp_history_load_value($stored)));

    return nibwp_history_norm($now) == nibwp_history_norm($was); // phpcs:ignore Universal.Operators.StrictComparisons -- "75" equals 75 on purpose
}

/** Whether undoing this row deletes something the AI created. */
function nibwp_history_row_destructive(array $c): bool
{
    return $c['field'] === '__exists' && !(int) $c['existed_before'];
}

/**
 * What undoing these sets would do, item by item, without doing it.
 *
 * @return array{items: list<array>, ready: int, conflicts: int, cant: int, destructive: bool}
 */
function nibwp_history_plan_undo(array $set_ids, array $only_change_ids = []): array
{
    $rows = nibwp_history_change_rows($set_ids, $only_change_ids);
    $by_set = [];
    $whole = [];
    foreach ($rows as $r) {
        if (in_array($r['object_type'], ['plugin', 'theme'], true)) {
            $by_set[(int) $r['set_id']] = true;
        }
        // A deleted or trashed thing comes back whole: its own meta rows ride along.
        if ($r['field'] === '__snapshot' || ($r['object_type'] === 'post' && $r['field'] === 'post_status')) {
            $whole[(int) $r['set_id'] . '|' . $r['object_type'] . '|' . $r['object_id']] = $r['field'];
        }
    }

    $items = [];
    $count = ['ready' => 0, 'conflict' => 0, 'cant' => 0];
    $destructive = false;
    // When a newer row in this same undo puts a field back first, an older row
    // must find that value there, not what is live now.
    $projected = [];
    foreach ($rows as $r) {
        $key = $r['object_type'] . '|' . $r['object_id'] . '|' . $r['field'];
        $before = nibwp_history_load_value($r['before_value']);
        $after = nibwp_history_load_value($r['after_value']);
        $reason = (string) ($r['reason'] ?? '');
        $now = null;
        $owner = str_ends_with((string) $r['object_type'], '_meta') ? (int) $r['set_id'] . '|' . substr((string) $r['object_type'], 0, -5) . '|' . $r['object_id'] : '';
        if ($reason === 'side_effect' || ($r['object_type'] === 'option' && in_array($r['object_id'], NIBWP_HISTORY_COVERED_OPTIONS, true) && isset($by_set[(int) $r['set_id']]))) {
            $status = 'covered';
        } elseif ($owner !== '' && isset($whole[$owner]) && ($whole[$owner] === '__snapshot' || in_array($r['field'], NIBWP_HISTORY_TRASH_META, true))) {
            $status = 'covered';
        } elseif (!(int) $r['undoable'] || ($r['before_value'] === null && $r['after_value'] === null)) {
            $status = 'cant';
            $reason = $reason !== '' ? $reason : 'expired';
        } elseif (nibwp_history_has_broken_seal($before)) {
            $status = 'cant';
            $reason = 'sealed_unreadable';
        } elseif (($r['object_type'] === 'user' && in_array($r['field'], ['user_login', 'password', '__snapshot'], true))
            || ($r['field'] === '__snapshot' && !function_exists('nibwp_history_restore_' . $r['object_type'] . '_snapshot'))) {
            $status = 'cant';
            $reason = $reason !== '' ? $reason : 'not_supported';
        } else {
            if (array_key_exists($key, $projected)) {
                $now = nibwp_history_plain(nibwp_history_unseal_deep(nibwp_history_load_value($projected[$key])));
            } else {
                $cur = nibwp_history_current_value($r);
                $now = $cur['value'];
            }
            if (nibwp_history_same($now, $r['after_value'], $r['after_hash'])) {
                $status = 'ready';
            } elseif (nibwp_history_same($now, $r['before_value'])) {
                $status = 'done';
            } else {
                $status = 'conflict';
            }
        }
        if (isset($count[$status])) {
            $count[$status]++;
        }
        $is_destructive = in_array($status, ['ready', 'conflict'], true) && nibwp_history_row_destructive($r);
        $destructive = $destructive || $is_destructive;
        if ($status === 'ready' || $status === 'done') {
            $projected[$key] = $r['before_value'];
        }
        $items[] = [
            'change_id' => (int) $r['id'],
            'set_id' => (int) $r['set_id'],
            'object_type' => (string) $r['object_type'],
            'object_id' => (string) $r['object_id'],
            'field' => (string) $r['field'],
            'summary' => function_exists('nibwp_history_describe_change') ? nibwp_history_describe_change([
                'object_type' => $r['object_type'], 'object_id' => $r['object_id'], 'field' => $r['field'],
                'before' => $before, 'after' => $after, 'existed_before' => (bool) $r['existed_before'],
            ]) : '',
            'status' => $status,
            'destructive' => $is_destructive,
            'reason' => $reason,
            'before' => nibwp_history_public($before),
            'after' => nibwp_history_public($after),
            'now' => nibwp_history_public(nibwp_history_redact(
                $r['object_type'] === 'file' && is_string($now) && function_exists('nibwp_history_file_value') ? nibwp_history_file_value(nibwp_history_file_path((string) $r['object_id']), $now) : $now,
                $r['field'] === 'value' ? (string) $r['object_id'] : (string) $r['field']
            )),
        ];
    }

    return ['items' => $items, 'ready' => $count['ready'], 'conflicts' => $count['conflict'], 'cant' => $count['cant'], 'destructive' => $destructive];
}

/**
 * Undo these sets (or only some of their changes).
 *
 * @param array<int, string> $choices change id => 'restore' | 'keep', for items that changed since
 * @return array|WP_Error
 */
function nibwp_history_apply_undo(array $set_ids, array $choices = [], bool $confirm_destructive = false, array $only_change_ids = [])
{
    $plan = nibwp_history_plan_undo($set_ids, $only_change_ids);
    $missing = array_filter($plan['items'], static fn(array $i): bool => $i['status'] === 'conflict' && !in_array($choices[$i['change_id']] ?? '', ['restore', 'keep'], true));
    if ($missing !== []) {
        return new WP_Error('history_undo_conflict', __('Some of these changed after the AI changed them. Choose for each one whether to keep what is there now or put back what was there before.', 'nibwp'), ['plan' => $plan]);
    }
    $destroys = array_filter($plan['items'], static fn(array $i): bool => $i['destructive'] && ($i['status'] === 'ready' || ($choices[$i['change_id']] ?? '') === 'restore'));
    if ($destroys !== [] && !$confirm_destructive) {
        return new WP_Error('history_undo_destructive', __('Undoing this deletes something the AI created. Confirm to go ahead.', 'nibwp'), ['plan' => $plan]);
    }

    $to_apply = array_filter($plan['items'], static fn(array $i): bool => $i['status'] === 'ready' || ($i['status'] === 'conflict' && ($choices[$i['change_id']] ?? '') === 'restore'));
    $result = ['set_id' => 0, 'restored' => 0, 'kept' => 0, 'cant' => 0, 'items' => []];
    $rows = [];
    foreach (nibwp_history_change_rows($set_ids, $only_change_ids) as $r) {
        $rows[(int) $r['id']] = $r;
    }

    $undo_set = 0;
    if ($to_apply !== []) {
        $who = function_exists('nibwp_history_connection') ? nibwp_history_connection() : ['session_key' => 'user:' . get_current_user_id(), 'client_id' => ''];
        $undo_set = nibwp_history_open_set([
            'tool_name' => 'history-undo',
            'ability' => 'nibwp/history-undo',
            'arguments' => ['ids' => array_map('intval', $set_ids), 'only' => array_map('intval', $only_change_ids)],
            'user_id' => get_current_user_id(),
            'client_id' => $who['client_id'],
            'session_key' => $who['session_key'],
            'undo_of' => max(array_map('intval', $set_ids)),
        ]);
    }
    $t0 = microtime(true);
    $failed = false;
    try {
        foreach ($plan['items'] as $k => $i) {
            $id = $i['change_id'];
            if (isset($to_apply[$k])) {
                // One item failing (a protected action, a plugin's error) never stops the rest.
                try {
                    $ok = nibwp_history_restore_row($rows[$id]);
                } catch (Throwable $e) {
                    $ok = new WP_Error('history_undo_item', $e->getMessage());
                }
                if (is_wp_error($ok)) {
                    $failed = true;
                    $result['items'][] = ['change_id' => $id, 'status' => 'failed', 'message' => $ok->get_error_message()];
                    continue;
                }
                $result['restored']++;
                $result['items'][] = ['change_id' => $id, 'status' => 'restored', 'message' => is_string($ok) ? $ok : ''];
            } elseif ($i['status'] === 'conflict') {
                $result['kept']++;
                $result['items'][] = ['change_id' => $id, 'status' => 'kept', 'message' => ''];
            } elseif ($i['status'] === 'cant') {
                $result['cant']++;
                $result['items'][] = ['change_id' => $id, 'status' => 'cant', 'message' => function_exists('nibwp_history_reason_text') ? nibwp_history_reason_text($i['reason']) : $i['reason']];
            } else {
                $result['items'][] = ['change_id' => $id, 'status' => $i['status'], 'message' => ''];
            }
        }
    } finally {
        if ($to_apply !== []) {
            nibwp_history_close_set($undo_set, $failed ? 'error' : 'success', (microtime(true) - $t0) * 1000);
        }
    }

    if ($undo_set > 0) {
        nibwp_history_undo_summary($undo_set, $set_ids);
        $result['set_id'] = $undo_set;
    }
    foreach (array_unique(array_map('intval', $set_ids)) as $sid) {
        $mine = array_filter($result['items'], static fn(array $x): bool => (int) ($rows[$x['change_id']]['set_id'] ?? 0) === $sid);
        $moved = array_filter($mine, static fn(array $x): bool => in_array($x['status'], ['restored', 'kept'], true));
        if ($moved === []) {
            continue;
        }
        // Undone when nothing in the whole set can still go back (kept items count as decided).
        $kept = array_column(array_filter($mine, static fn(array $x): bool => $x['status'] === 'kept'), 'change_id');
        $open = array_filter(nibwp_history_plan_undo([$sid])['items'], static fn(array $i): bool => $i['status'] === 'ready' || ($i['status'] === 'conflict' && !in_array($i['change_id'], $kept, true)) || $i['status'] === 'cant');
        nibwp_history_mark_undone($sid, $open === [] ? 'undone' : 'partial');
    }

    return $result;
}

/** "Undid: Changed the title of About us" on the undo's own set. */
function nibwp_history_undo_summary(int $undo_set, array $set_ids): void
{
    global $wpdb;

    $set_ids = array_values(array_unique(array_map('intval', $set_ids)));
    if (count($set_ids) === 1) {
        $orig = (string) $wpdb->get_var($wpdb->prepare("SELECT summary FROM {$wpdb->prefix}nibwp_audit_log WHERE id = %d", $set_ids[0]));
        /* translators: %s: what the undone change did, e.g. "Changed the title of About us" */
        $summary = $orig !== '' ? sprintf(__('Undid: %s', 'nibwp'), $orig) : __('Undid an AI change', 'nibwp');
    } else {
        /* translators: %d: number of AI calls undone */
        $summary = sprintf(_n('Undid %d AI change', 'Undid %d AI changes', count($set_ids), 'nibwp'), count($set_ids));
    }
    $GLOBALS['nibwp_history_writing'] = true;
    $wpdb->update($wpdb->prefix . 'nibwp_audit_log', ['summary' => $summary], ['id' => $undo_set]);
    $GLOBALS['nibwp_history_writing'] = false;
}

/**
 * Put one recorded thing back to its value before the AI call.
 *
 * @return true|string|WP_Error true, or a note for the owner (e.g. a new id)
 */
function nibwp_history_restore_row(array $c)
{
    $type = (string) $c['object_type'];
    $id = (string) $c['object_id'];
    $field = (string) $c['field'];
    $before = nibwp_history_plain(nibwp_history_unseal_deep(nibwp_history_load_value($c['before_value'])));
    $existed = (bool) (int) $c['existed_before'];

    if ($type === 'post') {
        $pid = (int) $id;
        if ($field === '__exists') {
            $post = get_post($pid);
            if (!$post) {
                return true;
            }
            $trashable = EMPTY_TRASH_DAYS > 0 && $post->post_type !== 'attachment';
            $done = $trashable ? wp_trash_post($pid) : wp_delete_post($pid, true);
            return $done ? true : new WP_Error('history_undo_failed', __('Could not delete it.', 'nibwp'));
        }
        if ($field === '__snapshot') {
            $r = nibwp_history_restore_post_snapshot((array) $before);
            return is_wp_error($r) ? $r : true;
        }
        if ($field === 'post_status' && get_post_status($pid) === 'trash' && $before !== 'trash') {
            wp_untrash_post($pid);
        }
        $r = wp_update_post(wp_slash(['ID' => $pid, $field => $before]), true);
        return is_wp_error($r) ? $r : true;
    }
    if (str_ends_with($type, '_meta')) {
        $meta_type = substr($type, 0, -5);
        delete_metadata($meta_type, (int) $id, $field);
        if ($existed) {
            foreach ((array) $before as $v) {
                add_metadata($meta_type, (int) $id, $field, wp_slash($v));
            }
        }
        return true;
    }
    if ($type === 'option') {
        if ($existed) {
            update_option($id, $before);
        } else {
            delete_option($id);
        }
        return true;
    }
    if ($type === 'term') {
        $term = get_term((int) $id);
        if ($field === '__snapshot') {
            $r = nibwp_history_restore_term_snapshot((array) $before);
            return is_wp_error($r) ? $r : (is_int($r) && $r !== (int) $id ? sprintf(
                /* translators: %d: the new id */
                __('Brought back with the new id %d.', 'nibwp'),
                $r
            ) : true);
        }
        if (!$term instanceof WP_Term) {
            return new WP_Error('history_undo_gone', __('It no longer exists.', 'nibwp'));
        }
        if ($field === '__exists') {
            $r = wp_delete_term($term->term_id, $term->taxonomy);
            return is_wp_error($r) ? $r : true;
        }
        $r = wp_update_term($term->term_id, $term->taxonomy, wp_slash([$field => $before]));
        return is_wp_error($r) ? $r : true;
    }
    if ($type === 'user') {
        $uid = (int) $id;
        if ($field === '__exists') {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            return wp_delete_user($uid) ? true : new WP_Error('history_undo_failed', __('Could not delete it.', 'nibwp'));
        }
        if ($field === 'roles') {
            $u = new WP_User($uid);
            $roles = array_values((array) $before);
            $u->set_role((string) ($roles[0] ?? ''));
            foreach (array_slice($roles, 1) as $role) {
                $u->add_role((string) $role);
            }
            return true;
        }
        $r = wp_update_user(['ID' => $uid, $field => $before]);
        return is_wp_error($r) ? $r : true;
    }
    if ($type === 'plugin') {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        if ($before) {
            $r = activate_plugin($id);
            return is_wp_error($r) ? $r : true;
        }
        deactivate_plugins($id);
        return true;
    }
    if ($type === 'theme') {
        switch_theme((string) $before);
        return true;
    }
    if ($type === 'file') {
        $path = nibwp_history_file_path($id);
        if (!str_starts_with($path, wp_normalize_path(ABSPATH))) {
            return new WP_Error('history_undo_path', __('That file is outside this site.', 'nibwp'));
        }
        nibwp_history_file_before($path);
        $ok = $existed ? file_put_contents($path, (string) $before) !== false : (!is_file($path) || unlink($path));
        nibwp_history_file_after($path);
        return $ok ? true : new WP_Error('history_undo_failed', __('Could not write the file.', 'nibwp'));
    }

    return new WP_Error('history_undo_type', __('This kind of change cannot be undone yet.', 'nibwp'));
}
