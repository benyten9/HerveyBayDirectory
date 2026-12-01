<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Divi Pro — load and save layouts wherever Divi keeps them: pages and posts,
 * the Divi Library, and Theme Builder headers, bodies and footers.
 *
 * Saving goes through Divi's own routes (posts/set-layout, divi-library,
 * theme-builder/upsert-layout), so the builder flag, revisions and Divi's own
 * checks happen exactly as when someone saves in the Visual Builder. History
 * records the post changes, so every save is one Undo away.
 */

/** @return array{post: WP_Post, roots: array, engine: string}|WP_Error */
function nibwp_dp_load(int $post_id)
{
    $post = get_post($post_id);
    if (!$post) {
        return nibwp_dp_err('post_not_found', sprintf('No post %d.', $post_id), ['status' => 404]);
    }
    if (!current_user_can('edit_post', $post_id)) {
        return nibwp_dp_err('forbidden', 'You cannot edit this.', ['status' => 403]);
    }
    $engine = nibwp_dp_engine_of((string) $post->post_content);

    return [
        'post' => $post,
        'roots' => $engine === 'divi5' ? nibwp_dp_parse((string) $post->post_content) : [],
        'engine' => $engine,
    ];
}

/**
 * Copy hotlinked images into the Media Library and point the layout at them.
 *
 * @return array{roots: array, sideloaded: array, failed: array}
 */
function nibwp_dp_sideload(array $roots, int $limit = 25): array
{
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $done = [];
    $failed = [];
    $swap = static function ($v, string $key) use (&$swap, &$done, &$failed, $limit) {
        if (is_array($v)) {
            foreach ($v as $k => $inner) {
                $v[$k] = $swap($inner, (string) $k);
            }

            return $v;
        }
        if (!is_string($v) || !in_array($key, ['src', 'url', 'image', 'logo', 'portrait'], true)
            || !preg_match('#^https?://#i', $v) || nibwp_dp_is_local_url($v)
            || !preg_match('/\.(jpe?g|png|gif|webp|avif|svg)(\?|$)/i', $v)) {
            return $v;
        }
        if (isset($done[$v])) {
            return $done[$v]['url'];
        }
        if (count($done) >= $limit) {
            return $v;
        }
        $id = media_sideload_image($v, 0, null, 'id');
        if (is_wp_error($id)) {
            $failed[] = ['src' => $v, 'error' => $id->get_error_message()];

            return $v;
        }
        $local = (string) wp_get_attachment_url((int) $id);
        $done[$v] = ['id' => (int) $id, 'url' => $local];

        return $local;
    };
    $walk = static function (array $blocks) use (&$walk, $swap) {
        foreach ($blocks as $i => $b) {
            if (!empty($b['attrs'])) {
                $blocks[$i]['attrs'] = $swap((array) $b['attrs'], '');
            }
            if (!empty($b['innerBlocks'])) {
                $blocks[$i]['innerBlocks'] = $walk((array) $b['innerBlocks']);
            }
        }

        return $blocks;
    };
    $roots = $walk($roots);

    return [
        'roots' => $roots,
        'sideloaded' => array_map(static fn($from, $to) => ['from' => $from] + $to, array_keys($done), array_values($done)),
        'failed' => $failed,
    ];
}

/** Drop Divi's cached CSS for a post so the next view rebuilds it. */
function nibwp_dp_flush(int $post_id): void
{
    if (class_exists('ET_Core_PageResource')) {
        ET_Core_PageResource::remove_static_resources($post_id, 'all');
    }
    clean_post_cache($post_id);
}

/** Where to open it in Divi, and where to see it. */
function nibwp_dp_urls(int $post_id): array
{
    $view = (string) get_permalink($post_id);

    return [
        'edit_url' => $view !== '' ? add_query_arg('et_fb', '1', $view) : '',
        'view_url' => get_post_status($post_id) === 'publish' ? $view : (string) get_preview_post_link($post_id),
        'admin_url' => (string) get_edit_post_link($post_id, 'raw'),
    ];
}

/** Save a whole layout into an existing post through Divi's own route. */
function nibwp_dp_save_post(int $post_id, array $roots): array|WP_Error
{
    $res = nibwp_dp_rest('POST', 'outside-vb/posts/set-layout', [
        'post_id' => $post_id,
        'layout_content' => nibwp_dp_serialize($roots),
    ]);
    if (is_wp_error($res)) {
        return $res;
    }
    nibwp_dp_flush($post_id);

    return ['post_id' => $post_id] + nibwp_dp_urls($post_id);
}

/**
 * Put new blocks into an existing layout.
 *
 * $position: replace | append | prepend | before:<path> | after:<path> | into:<path>
 */
function nibwp_dp_place(array $existing, array $new, string $position): array|WP_Error
{
    if ($position === '' || $position === 'replace') {
        return $new;
    }
    if ($position === 'append') {
        return array_merge($existing, $new);
    }
    if ($position === 'prepend') {
        return array_merge($new, $existing);
    }
    if (!preg_match('/^(before|after|into):([0-9.]+)$/', $position, $m)) {
        return nibwp_dp_err('bad_position', 'position is replace, append, prepend, before:<path>, after:<path> or into:<path>.');
    }
    [$_, $how, $path] = $m;
    if (nibwp_dp_at($existing, $path) === null) {
        return nibwp_dp_err('path_not_found', sprintf('Nothing at %s. Read paths with nibwp/divi-pro-get-layout.', $path));
    }
    if ($how === 'into') {
        $target = nibwp_dp_at($existing, $path);
        $parent = (string) ($target['blockName'] ?? '');
        $fit = nibwp_dp_unwrap_for($new, $parent);

        return nibwp_dp_with_parent($existing, $path, static function (array $sibs, int $i) use ($fit) {
            $kids = array_merge((array) $sibs[$i]['innerBlocks'], $fit);
            $sibs[$i]['innerBlocks'] = $kids;
            $sibs[$i]['innerContent'] = array_fill(0, count($kids), null);

            return $sibs;
        });
    }
    $segs = explode('.', $path);
    $parentPath = implode('.', array_slice($segs, 0, -1));
    $parent = $parentPath === '' ? null : (string) (nibwp_dp_at($existing, $parentPath)['blockName'] ?? '');
    $fit = nibwp_dp_unwrap_for($new, $parent);

    return nibwp_dp_with_parent($existing, $path, static function (array $sibs, int $i) use ($fit, $how) {
        array_splice($sibs, $how === 'before' ? $i : $i + 1, 0, $fit);

        return $sibs;
    });
}

/**
 * Save new blocks to a target.
 *
 * @param array{mode?:string, post_id?:int, title?:string, status?:string, position?:string, post_type?:string,
 *              template?:string, page_layout?:string, library_type?:string, area?:string, template_id?:int} $target
 */
function nibwp_dp_write(array $new, array $target): array|WP_Error
{
    $mode = (string) ($target['mode'] ?? 'new_page');

    if ($mode === 'new_page' || $mode === 'new_post') {
        $type = (string) ($target['post_type'] ?? ($mode === 'new_post' ? 'post' : 'page'));
        if (!post_type_exists($type) || !current_user_can(get_post_type_object($type)->cap->create_posts)) {
            return nibwp_dp_err('forbidden', sprintf('You cannot create %s.', $type), ['status' => 403]);
        }
        $status = in_array((string) ($target['status'] ?? 'draft'), ['draft', 'publish', 'pending', 'private'], true) ? (string) ($target['status'] ?? 'draft') : 'draft';
        $id = wp_insert_post([
            'post_title' => (string) ($target['title'] ?? 'New Divi page'),
            'post_type' => $type,
            'post_status' => $status,
            'post_content' => '',
        ], true);
        if (is_wp_error($id)) {
            return $id;
        }
        update_post_meta($id, '_et_pb_page_layout', (string) ($target['page_layout'] ?? 'et_full_width_page'));
        if (($target['template'] ?? '') === 'blank' && $type === 'page') {
            update_post_meta($id, '_wp_page_template', 'page-template-blank.php');
        }
        $saved = nibwp_dp_save_post((int) $id, $new);
        if (is_wp_error($saved)) {
            wp_delete_post((int) $id, true);

            return $saved;
        }

        return ['mode' => $mode, 'post_type' => $type, 'status' => $status] + $saved;
    }

    if ($mode === 'update') {
        $loaded = nibwp_dp_load((int) ($target['post_id'] ?? 0));
        if (is_wp_error($loaded)) {
            return $loaded;
        }
        if ($loaded['engine'] === 'divi4') {
            return nibwp_dp_err('divi4_content', 'This page is still in Divi 4 format. Convert it first with nibwp/divi-pro-convert-d4, then edit it.');
        }
        $position = (string) ($target['position'] ?? 'replace');
        if ($loaded['engine'] === 'other' && $position !== 'replace') {
            return nibwp_dp_err('not_divi', 'This post is not built with Divi. Use position:"replace" to rebuild it in Divi (the current content stays in its revisions).');
        }
        $roots = nibwp_dp_place($loaded['roots'], $new, $position);
        if (is_wp_error($roots)) {
            return $roots;
        }
        $saved = nibwp_dp_save_post((int) $loaded['post']->ID, $roots);

        return is_wp_error($saved) ? $saved : ['mode' => 'update', 'position' => $position] + $saved;
    }

    if ($mode === 'library') {
        $type = (string) ($target['library_type'] ?? (count($new) > 1 ? 'layout' : 'section'));
        $content = nibwp_dp_serialize($type === 'section' || $type === 'layout' ? $new : nibwp_dp_unwrap_for($new, $type === 'row' ? 'divi/section' : 'divi/column'));
        $res = nibwp_dp_rest('POST', 'divi-library/create-item', [
            'layout_name' => (string) ($target['title'] ?? 'NibWP layout'),
            'layout_type' => $type,
            'layout_content' => $content,
            'layout_new_cat' => (string) ($target['category'] ?? ''),
        ]);
        if (is_wp_error($res)) {
            return $res;
        }
        $id = (int) ($res['layoutData']['post_id'] ?? ($res['id'] ?? ($res['post_id'] ?? 0)));

        return ['mode' => 'library', 'library_type' => $type, 'library_id' => $id, 'divi' => $id > 0 ? null : $res];
    }

    if ($mode === 'theme_builder') {
        $area = (string) ($target['area'] ?? 'header');
        $tid = (int) ($target['template_id'] ?? 0);
        if ($area === 'header' || $area === 'footer') {
            $params = ['layout_type' => $area, 'layout_content' => nibwp_dp_serialize($new), 'live' => true];
            if ($tid > 0) {
                $params['template_id'] = $tid;
            } else {
                $params['use_default_website_template'] = true;
            }
            $res = nibwp_dp_rest('POST', 'outside-vb/theme-builder/upsert-layout', $params);

            return is_wp_error($res) ? $res : ['mode' => 'theme_builder', 'area' => $area, 'divi' => $res];
        }
        // Body: write into the template's body layout.
        $body = nibwp_dp_tb_layout_id($tid, 'body');
        if (is_wp_error($body)) {
            return $body;
        }
        $saved = nibwp_dp_save_post($body, $new);

        return is_wp_error($saved) ? $saved : ['mode' => 'theme_builder', 'area' => 'body', 'layout_id' => $body] + $saved;
    }

    return nibwp_dp_err('bad_mode', 'mode is new_page, new_post, update, library or theme_builder.');
}

/** The layout post a Theme Builder template uses for header, body or footer. */
function nibwp_dp_tb_layout_id(int $template_id, string $area): int|WP_Error
{
    if ($template_id <= 0) {
        return nibwp_dp_err('template_required', 'Pass template_id (from nibwp/divi-pro-theme-builder action:"list") to write a body layout.');
    }
    $list = nibwp_dp_rest('POST', 'outside-vb/theme-builder/list-templates', ['live' => true]);
    if (is_wp_error($list)) {
        return $list;
    }
    $id = 0;
    foreach ((array) ($list['templates'] ?? []) as $t) {
        if ((int) ($t['id'] ?? 0) === $template_id) {
            $id = (int) ($t['layouts'][$area]['id'] ?? 0);
        }
    }
    if ($id <= 0 || !get_post($id)) {
        return nibwp_dp_err('no_layout', sprintf('Template %d has no custom %s yet. Create the template with create_%s_layout:true (nibwp/divi-pro-theme-builder action:"create").', $template_id, $area, $area));
    }

    return $id;
}
