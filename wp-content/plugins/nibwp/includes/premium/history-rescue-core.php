<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Rescue actions for History's safety net (Pro).
 *
 * Used by rescue.php, which boots WordPress with SHORTINIT so no plugin runs:
 * the page has to work when a plugin the AI turned on is what broke the site.
 * So everything here uses only options, $wpdb and plain file functions.
 */

const NIBWP_RESCUE_TTL = 7 * 86400;
const NIBWP_RESCUE_KEEP = 20;

/** @return array<string, array{set: int, exp: int}> sha256(token) => record */
function nibwp_rescue_tokens(): array
{
    $all = get_option('nibwp_rescue_tokens', []);

    return is_array($all) ? $all : [];
}

/** Store a new token for a set; returns the token (only its hash is kept). */
function nibwp_rescue_new_token(int $set_id): string
{
    $token = bin2hex(random_bytes(32));
    $now = time();
    $all = array_filter(nibwp_rescue_tokens(), static fn($r): bool => is_array($r) && (int) ($r['exp'] ?? 0) > $now);
    $all[hash('sha256', $token)] = ['set' => $set_id, 'exp' => $now + NIBWP_RESCUE_TTL];
    uasort($all, static fn($a, $b): int => (int) $b['exp'] <=> (int) $a['exp']);
    update_option('nibwp_rescue_tokens', array_slice($all, 0, NIBWP_RESCUE_KEEP, true), false);

    return $token;
}

/** @return array{set: int, exp: int}|null */
function nibwp_rescue_check(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $hash = hash('sha256', $token);
    foreach (nibwp_rescue_tokens() as $h => $rec) {
        if (hash_equals((string) $h, $hash)) {
            return is_array($rec) && (int) ($rec['exp'] ?? 0) > time() ? ['set' => (int) $rec['set'], 'exp' => (int) $rec['exp']] : null;
        }
    }

    return null;
}

/** Check and use up a token. @return array{set: int, exp: int}|null */
function nibwp_rescue_consume(string $token): ?array
{
    $rec = nibwp_rescue_check($token);
    if ($rec === null) {
        return null;
    }
    $all = nibwp_rescue_tokens();
    unset($all[hash('sha256', $token)]);
    update_option('nibwp_rescue_tokens', $all, false);

    return $rec;
}

/** Stop every AI tool on the site. */
function nibwp_rescue_pause(): void
{
    update_option('nibwp_ai_abilities_enabled', '');
    // The owner stepped in: the next check starts fresh.
    if (function_exists('delete_transient')) {
        delete_transient('nibwp_history_health_last');
    } else {
        delete_option('_transient_nibwp_history_health_last');
        delete_option('_transient_timeout_nibwp_history_health_last');
    }
}

/** The restore folder of a set, or null. Names are "<set>-<16 hex>" so they can't be guessed. */
function nibwp_rescue_find_dir(string $root, int $set_id): ?string
{
    if ($set_id <= 0 || !is_dir($root)) {
        return null;
    }
    foreach (glob(rtrim($root, '/') . '/' . $set_id . '-*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (preg_match('~/' . $set_id . '-[a-f0-9]{16}$~', str_replace('\\', '/', (string) $dir))) {
            return str_replace('\\', '/', (string) $dir) . '/';
        }
    }

    return null;
}

/** Files under a folder by relative path and size: enough to tell whether it changed since. */
function nibwp_rescue_fingerprint(string $dir): string
{
    if (!is_dir($dir)) {
        return '';
    }
    $base = strlen(rtrim(str_replace('\\', '/', $dir), '/')) + 1;
    $parts = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $parts[] = substr(str_replace('\\', '/', $f->getPathname()), $base) . ':' . $f->getSize();
    }
    sort($parts);

    return md5(implode('|', $parts));
}

/**
 * Copy a folder all-or-nothing: into "<dest>.nibwp-part" first, swapped in
 * only when every file made it. A failed copy leaves the target untouched.
 */
function nibwp_rescue_copy_safe(string $src, string $dest): bool
{
    $src = rtrim(str_replace('\\', '/', $src), '/');
    $dest = rtrim(str_replace('\\', '/', $dest), '/');
    if ($src === '' || $dest === '' || !is_dir($src)) {
        return false;
    }
    $part = $dest . '.nibwp-part';
    nibwp_rescue_rmdir($part);
    $want = 0;
    $got = 0;
    try {
        mkdir($part, 0755, true);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $item) {
            $to = $part . '/' . substr(str_replace('\\', '/', $item->getPathname()), strlen($src) + 1);
            if ($item->isDir()) {
                if (!is_dir($to)) {
                    mkdir($to, 0755, true);
                }
                continue;
            }
            $want++;
            if (@copy($item->getPathname(), $to)) {
                $got++;
            }
        }
    } catch (Throwable $e) {
        $got = -1;
    }
    if ($got !== $want) {
        nibwp_rescue_rmdir($part);
        return false;
    }
    $old = $dest . '.nibwp-old';
    nibwp_rescue_rmdir($old);
    if (is_dir($dest) && !@rename($dest, $old)) {
        nibwp_rescue_rmdir($part);
        return false;
    }
    if (!@rename($part, $dest)) {
        if (is_dir($old)) {
            @rename($old, $dest);
        }
        nibwp_rescue_rmdir($part);
        return false;
    }
    nibwp_rescue_rmdir($old);

    return true;
}

/**
 * Undo what makes a site white-screen after a risky AI change, and only what
 * that change did: plugins it turned on go off, plugins it turned off come
 * back, its theme switch is reversed, and plugin/theme folders it replaced
 * get their old copy back — unless the folder changed again since (an update
 * by the owner), which is never downgraded.
 *
 * @return array{plugins: bool, theme: bool, folders: int, skipped: list<string>}
 */
function nibwp_rescue_undo_set(int $set_id): array
{
    global $wpdb;

    $out = ['plugins' => false, 'theme' => false, 'folders' => 0, 'skipped' => []];
    $content = rtrim(str_replace('\\', '/', WP_CONTENT_DIR), '/');
    $dir = nibwp_rescue_find_dir($content . '/nibwp-restore/', $set_id);
    $changed = $dir !== null && is_file($dir . 'changed.json') ? json_decode((string) file_get_contents($dir . 'changed.json'), true) : null;
    $plugins_dir = rtrim(str_replace('\\', '/', defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : $content . '/plugins'), '/');

    $plugins_on = [];
    $plugins_off = [];
    $theme = null;
    if (is_array($changed)) {
        $plugins_on = array_map('strval', (array) ($changed['plugins_on'] ?? []));
        $plugins_off = array_map('strval', (array) ($changed['plugins_off'] ?? []));
        if (!empty($changed['stylesheet_before']) && ($changed['stylesheet_before'] ?? '') !== ($changed['stylesheet_after'] ?? '')) {
            $theme = [(string) $changed['stylesheet_before'], (string) ($changed['template_before'] ?? $changed['stylesheet_before']), (string) $changed['stylesheet_after']];
        }
    } else {
        // No record (the call died before it ended): read the History rows of the set and its steps.
        $ids = [$set_id];
        if ($dir !== null && is_file($dir . 'sets.json')) {
            $ids = array_merge($ids, (array) json_decode((string) file_get_contents($dir . 'sets.json'), true));
        }
        $in = implode(',', array_unique(array_filter(array_map('intval', $ids))));
        $rows = (array) $wpdb->get_results("SELECT object_type, object_id, field, before_value, after_value FROM {$wpdb->prefix}nibwp_changes WHERE set_id IN ($in) AND object_type IN ('plugin', 'theme') ORDER BY id ASC", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL -- integer list built above
        foreach ($rows as $r) {
            $after = @unserialize((string) $r['after_value'], ['allowed_classes' => false]);
            $before = @unserialize((string) $r['before_value'], ['allowed_classes' => false]);
            if ($r['object_type'] === 'plugin' && $r['field'] === 'active') {
                if ($after === true) {
                    $plugins_on[] = (string) $r['object_id'];
                } elseif ($after === false) {
                    $plugins_off[] = (string) $r['object_id'];
                }
            }
            if ($r['object_type'] === 'theme' && $r['field'] === 'stylesheet' && is_string($before) && is_string($after) && $theme === null) {
                // ponytail: a child theme's parent is not recorded; template falls back to the stylesheet.
                $theme = [$before, $before, $after];
            }
        }
    }

    $active = array_map('strval', (array) get_option('active_plugins', []));
    $new = array_values(array_diff($active, $plugins_on));
    foreach ($plugins_off as $p) {
        if (!in_array($p, $new, true) && is_file($plugins_dir . '/' . $p)) {
            $new[] = $p;
        }
    }
    if ($new !== $active) {
        update_option('active_plugins', $new);
        $out['plugins'] = true;
    }
    if ($theme !== null && get_option('stylesheet') === $theme[2]) {
        update_option('stylesheet', $theme[0]);
        update_option('template', $theme[1]);
        $out['theme'] = true;
    }

    $themes_dir = is_array($changed) && !empty($changed['theme_root']) ? rtrim((string) $changed['theme_root'], '/') : $content . '/themes';
    foreach ((array) (is_array($changed) ? ($changed['folders'] ?? []) : []) as $rel => $after_fp) {
        $parts = explode('/', (string) $rel, 2);
        $kind = $parts[0];
        $slug = $parts[1] ?? '';
        if (!in_array($kind, ['plugins', 'themes'], true) || $slug === '' || $slug !== basename($slug) || $slug === '.' || $slug === '..') {
            continue;
        }
        $kept = $dir . $kind . '/' . $slug;
        $target = ($kind === 'plugins' ? $plugins_dir : $themes_dir) . '/' . $slug;
        if (!is_dir($kept)) {
            continue;
        }
        if (nibwp_rescue_fingerprint($target) !== (string) $after_fp) {
            $out['skipped'][] = $kind . '/' . $slug;
            continue;
        }
        if (nibwp_rescue_copy_safe($kept, $target)) {
            $out['folders']++;
        }
    }

    return $out;
}

/**
 * What the rescue page will do for a set, in plain words, for the owner to
 * read before pressing the button.
 *
 * @return list<string>
 */
function nibwp_rescue_plan_lines(int $set_id): array
{
    $content = rtrim(str_replace('\\', '/', WP_CONTENT_DIR), '/');
    $dir = nibwp_rescue_find_dir($content . '/nibwp-restore/', $set_id);
    $changed = $dir !== null && is_file($dir . 'changed.json') ? json_decode((string) file_get_contents($dir . 'changed.json'), true) : null;
    if (!is_array($changed)) {
        return ['Turn off the plugins that change turned on.'];
    }
    $name = static fn(string $p): string => dirname($p) === '.' ? $p : dirname($p);
    $lines = [];
    if (!empty($changed['at'])) {
        $lines[] = 'The change was made on ' . gmdate('j M Y, H:i', (int) $changed['at']) . ' (UTC).';
    }
    if (!empty($changed['plugins_on'])) {
        $lines[] = 'Turn off: ' . implode(', ', array_map($name, (array) $changed['plugins_on'])) . '.';
    }
    if (!empty($changed['plugins_off'])) {
        $lines[] = 'Turn back on: ' . implode(', ', array_map($name, (array) $changed['plugins_off'])) . '.';
    }
    if (!empty($changed['stylesheet_before']) && ($changed['stylesheet_before'] ?? '') !== ($changed['stylesheet_after'] ?? '')) {
        $lines[] = 'Switch the theme back to ' . (string) $changed['stylesheet_before'] . '.';
    }
    if (!empty($changed['folders'])) {
        $lines[] = 'Put back the earlier files of: ' . implode(', ', array_map(static fn($r) => basename((string) $r), array_keys((array) $changed['folders']))) . ' (skipped for anything updated since).';
    }

    return $lines !== [] ? $lines : ['Nothing to put back: that change did not touch plugins or the theme.'];
}

function nibwp_rescue_rmdir(string $dir): void
{
    if ($dir === '' || !is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}
