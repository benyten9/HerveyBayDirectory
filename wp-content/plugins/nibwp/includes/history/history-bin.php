<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Deleted-items bin: what an AI call deletes can be brought back.
 *
 * No separate store: the bin is History filtered to deletions. While a call
 * runs, a permanent delete of a post that could go to the trash goes to the
 * trash instead (undo = take it out). Anything else deleted is snapshotted by
 * the recorder; for images and other media the files are copied to
 * uploads/nibwp-bin/<set>/ first, since WordPress removes them right after.
 * Bin files leave with the set's details (History settings, 30 days).
 */

add_filter('pre_delete_post', static function ($delete, $post = null, $force = false) {
    if ($delete !== null || !$post instanceof WP_Post || !function_exists('nibwp_history_on') || !nibwp_history_on()) {
        return $delete;
    }
    if (EMPTY_TRASH_DAYS <= 0 || in_array($post->post_status, ['trash', 'auto-draft', 'inherit'], true)) {
        return $delete;
    }
    $type = get_post_type_object($post->post_type);
    if (!$type || !$type->show_ui || in_array($post->post_type, ['attachment', 'nav_menu_item', 'revision', 'customize_changeset'], true)) {
        return $delete;
    }
    // ponytail: the caller gets the trashed post back, as wp_delete_post returns a post on success.
    return wp_trash_post($post->ID) ?: $delete;
}, 10, 3);

function nibwp_history_bin_root(): string
{
    return wp_normalize_path((string) wp_upload_dir(null, false)['basedir']) . '/nibwp-bin/';
}

/**
 * A set's bin folder: "<set>-<16 random hex>", so its address can't be
 * guessed, inside a folder closed to the web (deleted media may have been
 * private, e.g. paid downloads).
 */
function nibwp_history_bin_dir(int $set_id): string
{
    $root = nibwp_history_bin_root();
    if (!is_dir($root)) {
        wp_mkdir_p($root);
    }
    if (!is_file($root . 'index.php')) {
        file_put_contents($root . 'index.php', "<?php\n// Silence is golden.\n");
    }
    if (!is_file($root . '.htaccess')) {
        file_put_contents($root . '.htaccess', "Require all denied\nDeny from all\n");
    }
    foreach (glob($root . $set_id . '-*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (preg_match('~/' . $set_id . '-[a-f0-9]{16}$~', wp_normalize_path((string) $dir))) {
            return wp_normalize_path((string) $dir) . '/';
        }
    }

    return $root . $set_id . '-' . bin2hex(random_bytes(8)) . '/';
}

/**
 * Copy an attachment's files (original, sizes, pre-scaled original) into the bin.
 *
 * @return array<string, string> path relative to uploads => path relative to uploads in the bin
 */
function nibwp_history_bin_keep_files(int $attachment_id, int $set_id): array
{
    $file = (string) get_attached_file($attachment_id, true);
    if ($set_id <= 0 || $file === '' || !is_file($file)) {
        return [];
    }
    $uploads = wp_normalize_path((string) wp_upload_dir(null, false)['basedir']) . '/';
    $dir = trailingslashit(dirname(wp_normalize_path($file)));
    $names = [basename($file)];
    $meta = wp_get_attachment_metadata($attachment_id);
    if (is_array($meta)) {
        foreach ((array) ($meta['sizes'] ?? []) as $size) {
            if (!empty($size['file'])) {
                $names[] = (string) $size['file'];
            }
        }
        if (!empty($meta['original_image'])) {
            $names[] = (string) $meta['original_image'];
        }
    }

    $set_dir = nibwp_history_bin_dir($set_id);
    $kept = [];
    foreach (array_unique($names) as $name) {
        $src = $dir . basename($name);
        if (!is_file($src) || !str_starts_with($src, $uploads)) {
            continue;
        }
        $rel = substr($src, strlen($uploads));
        $dest = $set_dir . $attachment_id . '/' . $rel;
        wp_mkdir_p(dirname($dest));
        if (copy($src, $dest)) {
            $kept[$rel] = substr($dest, strlen($uploads));
        }
    }

    return $kept;
}

/**
 * Bring a deleted post back with its id, meta, terms and (media) files.
 *
 * @return int|WP_Error the post id
 */
function nibwp_history_restore_post_snapshot(array $snapshot)
{
    $post = (array) ($snapshot['post'] ?? []);
    $id = (int) ($post['ID'] ?? 0);
    if ($id <= 0) {
        return new WP_Error('history_bin_empty', __('Nothing was kept to bring back.', 'nibwp'));
    }
    if (get_post($id)) {
        return new WP_Error('history_bin_taken', __('Something else now uses its place.', 'nibwp'));
    }

    $uploads = wp_normalize_path((string) wp_upload_dir(null, false)['basedir']) . '/';
    foreach ((array) ($snapshot['files'] ?? []) as $rel => $bin_rel) {
        $dest = $uploads . ltrim((string) $rel, '/');
        $src = $uploads . ltrim((string) $bin_rel, '/');
        if (is_file($src) && !is_file($dest)) {
            wp_mkdir_p(dirname($dest));
            copy($src, $dest);
        }
    }

    $data = $post;
    unset($data['ID'], $data['filter'], $data['ancestors'], $data['page_template'], $data['post_category'], $data['tags_input']);
    $data['import_id'] = $id;
    $new = wp_insert_post(wp_slash($data), true);
    if (is_wp_error($new)) {
        return $new;
    }
    if ((int) $new !== $id) {
        // Same id or nothing: a copy under another id would break every link to it.
        wp_delete_post((int) $new, true);
        return new WP_Error('history_bin_id', __('It could not get its old address back.', 'nibwp'));
    }

    foreach ((array) ($snapshot['meta'] ?? []) as $key => $values) {
        delete_post_meta($id, (string) $key);
        foreach ((array) $values as $v) {
            add_post_meta($id, (string) $key, wp_slash(maybe_unserialize($v)));
        }
    }
    foreach ((array) ($snapshot['terms'] ?? []) as $tax => $ids) {
        if (taxonomy_exists((string) $tax)) {
            wp_set_object_terms($id, array_map('intval', (array) $ids), (string) $tax);
        }
    }
    clean_post_cache($id);

    return $id;
}

/**
 * Bring a deleted term back with its meta. Terms cannot pick their id, so it
 * may come back under a new one.
 *
 * @return int|WP_Error the term id
 */
function nibwp_history_restore_term_snapshot(array $snapshot)
{
    $term = (array) ($snapshot['term'] ?? []);
    $tax = (string) ($term['taxonomy'] ?? '');
    if ($tax === '' || !taxonomy_exists($tax)) {
        return new WP_Error('history_bin_empty', __('Nothing was kept to bring back.', 'nibwp'));
    }
    $made = wp_insert_term(wp_slash((string) $term['name']), $tax, wp_slash([
        'slug' => (string) ($term['slug'] ?? ''),
        'description' => (string) ($term['description'] ?? ''),
        'parent' => term_exists((int) ($term['parent'] ?? 0), $tax) ? (int) $term['parent'] : 0,
    ]));
    if (is_wp_error($made)) {
        return $made;
    }
    $id = (int) $made['term_id'];
    foreach ((array) ($snapshot['meta'] ?? []) as $key => $values) {
        foreach ((array) $values as $v) {
            add_term_meta($id, (string) $key, wp_slash(maybe_unserialize($v)));
        }
    }

    return $id;
}

/**
 * Remove bin folders of sets older than $cutoff (site-local time) or gone.
 *
 * @param list<int> $only limit to these sets
 */
function nibwp_history_bin_prune(string $cutoff, array $only = []): void
{
    global $wpdb;

    $root = nibwp_history_bin_root();
    if (!is_dir($root)) {
        return;
    }
    foreach (glob($root . '*', GLOB_ONLYDIR) ?: [] as $dir) {
        $set = (int) basename((string) $dir);
        if ($set <= 0 || ($only !== [] && !in_array($set, $only, true))) {
            continue;
        }
        $at = $wpdb->get_var($wpdb->prepare("SELECT created_at FROM {$wpdb->prefix}nibwp_audit_log WHERE id = %d", $set));
        if ($at === null || (string) $at < $cutoff) {
            nibwp_history_rmdir((string) $dir);
        }
    }
}

function nibwp_history_rmdir(string $dir): void
{
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}
