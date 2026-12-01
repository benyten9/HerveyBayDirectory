<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Divi Pro — manage everything around the pages: Theme Builder templates and
 * their conditions, the Divi Library, presets, theme options, and Divi's own
 * export/import format. All writes go through Divi's routes.
 */

require_once __DIR__ . '/../lib/core.php';
require_once __DIR__ . '/../lib/tree.php';
require_once __DIR__ . '/../lib/check.php';
require_once __DIR__ . '/../lib/store.php';

use ET\Builder\Packages\GlobalData\GlobalPreset;

nibwp_dp_ability(
    'theme-builder',
    'Divi Pro — Theme Builder',
    'Manage Divi Theme Builder templates: list them with their header/body/footer and where they apply, create, rename, enable or disable, set where they apply (use_on / exclude_from), delete. To fill a header, body or footer, build it with nibwp/divi-pro-build target {mode:"theme_builder", area, template_id}. Conditions look like "singular:post_type:page:all", "singular:post_type:post:all", "archive:all", "archive:taxonomy:category:all", "singular:post_type:page:id:42", "404", "search".',
    [
        'action' => ['type' => 'string', 'enum' => ['list', 'create', 'update', 'assign', 'delete'], 'default' => 'list'],
        'template_id' => ['type' => 'integer'],
        'title' => ['type' => 'string'],
        'create_header_layout' => ['type' => 'boolean'],
        'create_body_layout' => ['type' => 'boolean'],
        'create_footer_layout' => ['type' => 'boolean'],
        'template' => ['type' => 'object', 'description' => 'update: fields to change, e.g. {"title":"Blog posts","enabled":true}.'],
        'use_on' => ['type' => 'array', 'items' => ['type' => 'string']],
        'exclude_from' => ['type' => 'array', 'items' => ['type' => 'string']],
        'confirm_overwrite' => ['type' => 'boolean', 'default' => false, 'description' => 'assign: take conditions from other templates that already use them.'],
    ],
    [],
    static function (array $in): array|WP_Error {
        $action = (string) ($in['action'] ?? 'list');
        $live = ['live' => true];
        switch ($action) {
            case 'list':
                return nibwp_dp_rest('POST', 'outside-vb/theme-builder/list-templates', $live);
            case 'create':
                return nibwp_dp_rest('POST', 'outside-vb/theme-builder/create-template', $live + array_filter([
                    'title' => (string) ($in['title'] ?? 'New template'),
                    'create_header_layout' => !empty($in['create_header_layout']),
                    'create_body_layout' => !empty($in['create_body_layout']),
                    'create_footer_layout' => !empty($in['create_footer_layout']),
                ], static fn($v) => $v !== false));
            case 'update':
                return nibwp_dp_rest('POST', 'outside-vb/theme-builder/update-template', $live + ['template_id' => (int) ($in['template_id'] ?? 0), 'template' => (array) ($in['template'] ?? [])]);
            case 'assign':
                return nibwp_dp_rest('POST', 'outside-vb/theme-builder/assign-template', $live + [
                    'template_id' => (int) ($in['template_id'] ?? 0),
                    'use_on' => array_values((array) ($in['use_on'] ?? [])),
                    'exclude_from' => array_values((array) ($in['exclude_from'] ?? [])),
                    'confirm_overwrite' => !empty($in['confirm_overwrite']),
                ]);
            case 'delete':
                return nibwp_dp_rest('POST', 'outside-vb/theme-builder/delete-template', $live + ['template_id' => (int) ($in['template_id'] ?? 0)]);
        }

        return nibwp_dp_err('bad_action', 'action is list, create, update, assign or delete.');
    },
    ['destructive' => true]
);

nibwp_dp_ability(
    'library',
    'Divi Pro — Divi Library',
    'The Divi Library: list saved layouts, sections, rows and modules; read one; save a section/row/module from any page into it (save_from); insert a Library item into a page; rename or delete. New Library items from scratch: nibwp/divi-pro-build target {mode:"library"}.',
    [
        'action' => ['type' => 'string', 'enum' => ['list', 'get', 'save_from', 'insert', 'rename', 'delete'], 'default' => 'list'],
        'type' => ['type' => 'string', 'enum' => ['layout', 'section', 'row', 'module'], 'description' => 'list: filter.'],
        'id' => ['type' => 'integer', 'description' => 'Library item.'],
        'title' => ['type' => 'string'],
        'post_id' => ['type' => 'integer', 'description' => 'save_from / insert: the page.'],
        'path' => ['type' => 'string', 'description' => 'save_from: the section/row/module to save.'],
        'position' => ['type' => 'string', 'default' => 'append', 'description' => 'insert: append | prepend | before:<path> | after:<path> | into:<path>.'],
        'search' => ['type' => 'string'],
    ],
    [],
    static function (array $in): array|WP_Error {
        $action = (string) ($in['action'] ?? 'list');
        if ($action === 'list') {
            $q = [
                'post_type' => 'et_pb_layout',
                'post_status' => 'publish',
                'posts_per_page' => 100,
                's' => (string) ($in['search'] ?? ''),
            ];
            if (!empty($in['type'])) {
                $q['tax_query'] = [['taxonomy' => 'layout_type', 'field' => 'slug', 'terms' => (string) $in['type']]];
            }
            $out = [];
            foreach (get_posts($q) as $p) {
                $types = wp_get_post_terms($p->ID, 'layout_type', ['fields' => 'slugs']);
                $out[] = [
                    'id' => $p->ID,
                    'title' => $p->post_title,
                    'type' => is_array($types) ? (string) ($types[0] ?? '') : '',
                    'global' => has_term('global', 'scope', $p),
                    'engine' => nibwp_dp_engine_of((string) $p->post_content),
                ];
            }

            return ['items' => $out, 'count' => count($out)];
        }
        $id = (int) ($in['id'] ?? 0);
        if (in_array($action, ['get', 'rename', 'delete', 'insert'], true)) {
            $item = get_post($id);
            if (!$item || $item->post_type !== 'et_pb_layout') {
                return nibwp_dp_err('library_not_found', sprintf('No Library item %d.', $id));
            }
        }
        if ($action === 'get') {
            return ['id' => $id, 'title' => $item->post_title, 'engine' => nibwp_dp_engine_of((string) $item->post_content), 'tree' => nibwp_dp_outline(nibwp_dp_parse((string) $item->post_content), 6)];
        }
        if ($action === 'rename') {
            $r = wp_update_post(['ID' => $id, 'post_title' => (string) ($in['title'] ?? $item->post_title)], true);

            return is_wp_error($r) ? $r : ['renamed' => true, 'id' => $id];
        }
        if ($action === 'delete') {
            if (!current_user_can('delete_post', $id)) {
                return nibwp_dp_err('forbidden', 'You cannot delete this.', ['status' => 403]);
            }

            return ['trashed' => (bool) wp_trash_post($id), 'id' => $id];
        }
        if ($action === 'insert') {
            $loaded = nibwp_dp_load((int) ($in['post_id'] ?? 0));
            if (is_wp_error($loaded)) {
                return $loaded;
            }
            $ctx = [];
            $new = nibwp_dp_from_spec([['library' => $id]], $ctx);
            if (is_wp_error($new)) {
                return $new;
            }
            $roots = nibwp_dp_place($loaded['roots'], $new, (string) ($in['position'] ?? 'append'));
            if (is_wp_error($roots)) {
                return $roots;
            }

            return nibwp_dp_save_post((int) $in['post_id'], $roots);
        }
        if ($action === 'save_from') {
            $loaded = nibwp_dp_load((int) ($in['post_id'] ?? 0));
            if (is_wp_error($loaded)) {
                return $loaded;
            }
            $b = nibwp_dp_at($loaded['roots'], (string) ($in['path'] ?? ''));
            if ($b === null) {
                return nibwp_dp_err('path_not_found', 'Nothing at that path.');
            }
            $name = (string) $b['blockName'];
            $type = $name === 'divi/section' ? 'section' : ($name === 'divi/row' ? 'row' : 'module');

            return nibwp_dp_write([$b], ['mode' => 'library', 'library_type' => $type, 'title' => (string) ($in['title'] ?? (nibwp_dp_label($b) ?: nibwp_dp_short($name)))]);
        }

        return nibwp_dp_err('bad_action', 'action is list, get, save_from, insert, rename or delete.');
    },
    ['destructive' => true]
);

/**
 * Save the whole preset catalog the way Divi's preset sync route does: Divi
 * prepares the data, refuses any save that would lose presets other than a
 * delete, clears deleted presets out of the Divi 4 copy, then stores it. The
 * route itself is not called because its schema expects the catalog as the
 * builder's browser serialises it.
 */
function nibwp_dp_presets_save(array $catalog, string $action): array|WP_Error
{
    $type = ['delete' => 'DELETE_MODULE_PRESET', 'add' => 'ADD_MODULE_PRESET'][$action] ?? 'UPDATE_MODULE_PRESET';
    $prepared = GlobalPreset::prepare_data($catalog);
    $current = GlobalPreset::get_data();
    $check = GlobalPreset::validate_preset_count($current, $prepared, $type);
    if (is_wp_error($check)) {
        return $check;
    }
    if ($type === 'DELETE_MODULE_PRESET') {
        foreach (GlobalPreset::get_deleted_preset_ids($current, $prepared, 'module') as $gone) {
            GlobalPreset::remove_preset_from_legacy_option($gone['id'], $gone['moduleName']);
        }
    }

    return GlobalPreset::save_data($prepared);
}

function nibwp_dp_preset_item(string $id, string $module, string $name, array $attrs): array
{
    $now = (int) round(microtime(true) * 1000);

    return [
        'id' => $id,
        'name' => $name,
        'moduleName' => $module,
        'version' => nibwp_dp_version(),
        'type' => 'module',
        'attrs' => $attrs,
        'renderAttrs' => $attrs,
        'styleAttrs' => $attrs,
        'created' => $now,
        'updated' => $now,
    ];
}

/** The styling half of a module's attrs: what a preset should carry. */
function nibwp_dp_style_attrs(array $attrs): array
{
    $out = [];
    foreach ($attrs as $attr => $v) {
        if (!is_array($v)) {
            continue;
        }
        foreach (['decoration', 'advanced'] as $sec) {
            if (!empty($v[$sec])) {
                $keep = $v[$sec];
                if ($sec === 'advanced') {
                    unset($keep['loop'], $keep['htmlAttributes'], $keep['link'], $keep['type'], $keep['columnStructure']);
                }
                if ($keep !== []) {
                    $out[$attr][$sec] = $keep;
                }
            }
        }
    }
    unset($out['module']['decoration']['attributes'], $out['module']['decoration']['conditions']);

    return $out;
}

nibwp_dp_ability(
    'presets',
    'Divi Pro — presets',
    'Divi presets, so styling lives in one place: list, read, create or update a module preset from settings, turn a styled module on a page into a preset (from_module, optionally applied to every similar module), apply a preset to modules, set the default, delete.',
    [
        'action' => ['type' => 'string', 'enum' => ['list', 'get', 'save', 'from_module', 'apply', 'set_default', 'delete'], 'default' => 'list'],
        'id' => ['type' => 'string', 'description' => 'Preset id.'],
        'module' => ['type' => 'string', 'description' => 'save: which module it styles.'],
        'name' => ['type' => 'string'],
        'attrs' => ['type' => 'object', 'description' => 'save: the styling, as module attrs (plain values are wrapped per breakpoint).'],
        'post_id' => ['type' => 'integer'],
        'path' => ['type' => 'string', 'description' => 'from_module: the styled module.'],
        'paths' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'apply: modules to apply it to.'],
        'apply_to_similar' => ['type' => 'boolean', 'default' => true, 'description' => 'from_module / apply: also every module of the same type on that page.'],
    ],
    [],
    static function (array $in): array|WP_Error {
        $action = (string) ($in['action'] ?? 'list');
        $catalog = GlobalPreset::get_data();
        if ($action === 'list') {
            return ['presets' => nibwp_dp_presets_summary($catalog)];
        }
        $id = (string) ($in['id'] ?? '');
        $find = static function (array $cat, string $id): ?array {
            foreach (['module', 'group'] as $t) {
                foreach ((array) ($cat[$t] ?? []) as $owner => $set) {
                    if (isset($set['items'][$id])) {
                        return ['type' => $t, 'owner' => (string) $owner, 'item' => $set['items'][$id]];
                    }
                }
            }

            return null;
        };
        if ($action === 'get') {
            $hit = $find($catalog, $id);

            return $hit ?? nibwp_dp_err('preset_not_found', sprintf('No preset %s.', $id));
        }
        if (!current_user_can('edit_theme_options')) {
            return nibwp_dp_err('forbidden', 'Changing presets needs the edit_theme_options capability.', ['status' => 403]);
        }
        if ($action === 'delete' || $action === 'set_default') {
            $hit = $find($catalog, $id);
            if ($hit === null) {
                return nibwp_dp_err('preset_not_found', sprintf('No preset %s.', $id));
            }
            if ($action === 'delete') {
                unset($catalog[$hit['type']][$hit['owner']]['items'][$id]);
                if (($catalog[$hit['type']][$hit['owner']]['default'] ?? '') === $id) {
                    $catalog[$hit['type']][$hit['owner']]['default'] = '';
                }
            } else {
                $catalog[$hit['type']][$hit['owner']]['default'] = $id;
            }
            $res = nibwp_dp_presets_save($catalog, $action === 'delete' ? 'delete' : 'update');

            return is_wp_error($res) ? $res : ['saved' => true, 'action' => $action, 'id' => $id];
        }

        // Presets that come from a page, and applying them.
        $loaded = null;
        if (in_array($action, ['from_module', 'apply'], true)) {
            $loaded = nibwp_dp_load((int) ($in['post_id'] ?? 0));
            if (is_wp_error($loaded)) {
                return $loaded;
            }
        }
        if ($action === 'save' || $action === 'from_module') {
            if ($action === 'from_module') {
                $b = nibwp_dp_at($loaded['roots'], (string) ($in['path'] ?? ''));
                if ($b === null) {
                    return nibwp_dp_err('path_not_found', 'Nothing at that path.');
                }
                $module = (string) $b['blockName'];
                $attrs = nibwp_dp_style_attrs((array) $b['attrs']);
            } else {
                $module = (string) nibwp_dp_module_name((string) ($in['module'] ?? ''));
                if ($module === '') {
                    return nibwp_dp_err('unknown_module', 'save needs module.');
                }
                $attrs = nibwp_dp_normalize_attrs($module, nibwp_dp_tokens((array) ($in['attrs'] ?? [])));
            }
            if ($attrs === []) {
                return nibwp_dp_err('no_styling', 'There is no styling to save.');
            }
            if ($id === '' || $find($catalog, $id) === null) {
                $id = $id !== '' ? $id : wp_generate_uuid4();
            }
            $catalog['module'][$module]['items'][$id] = nibwp_dp_preset_item($id, $module, (string) ($in['name'] ?? (nibwp_dp_short($module) . ' preset')), $attrs);
            $catalog['module'][$module]['default'] ??= '';
            $res = nibwp_dp_presets_save($catalog, 'add');
            if (is_wp_error($res)) {
                return $res;
            }
            if ($action === 'save') {
                return ['saved' => true, 'id' => $id, 'module' => nibwp_dp_short($module), 'use_as' => ['preset' => $id]];
            }
            $in['paths'] = !empty($in['apply_to_similar']) || !isset($in['apply_to_similar']) ? nibwp_dp_find($loaded['roots'], ['module' => $module]) : [(string) $in['path']];
        }

        // apply (also the tail of from_module).
        if ($id === '' || $find(GlobalPreset::get_data(), $id) === null && $action === 'apply') {
            return nibwp_dp_err('preset_not_found', sprintf('No preset %s.', $id));
        }
        $paths = (array) ($in['paths'] ?? []);
        if ($paths === [] && !empty($in['apply_to_similar'])) {
            $hit = $find($catalog, $id);
            $paths = $hit ? nibwp_dp_find($loaded['roots'], ['module' => $hit['owner']]) : [];
        }
        $roots = $loaded['roots'];
        $styleKeys = $action === 'from_module' ? nibwp_dp_style_attrs((array) nibwp_dp_at($roots, (string) $in['path'])['attrs']) : [];
        foreach ($paths as $p) {
            $roots = nibwp_dp_with_parent($roots, (string) $p, static function (array $s, int $i) use ($id, $styleKeys) {
                $s[$i]['attrs']['modulePreset'] = $id;
                // The module's own copy of the styling would override the preset; it moves into the preset.
                foreach ($styleKeys as $attr => $secs) {
                    foreach (array_keys($secs) as $sec) {
                        unset($s[$i]['attrs'][$attr][$sec]);
                    }
                }

                return $s;
            });
            if (is_wp_error($roots)) {
                return $roots;
            }
        }
        $saved = nibwp_dp_save_post((int) $loaded['post']->ID, $roots);

        return is_wp_error($saved) ? $saved : ['saved' => true, 'id' => $id, 'applied_to' => $paths] + $saved;
    }
);

nibwp_dp_ability(
    'theme-options',
    'Divi Pro — theme options',
    'Read or change Divi theme options that shape every page: heading_font, body_font, body_font_size, body_header_size, content_width, gutter_width, accent_color, header_style, vertical_nav, divi_blog_style, color_schemes, static CSS and CSS-in-footer. Also reads the site’s custom code (head/body scripts, custom CSS).',
    [
        'action' => ['type' => 'string', 'enum' => ['get', 'set', 'custom_code'], 'default' => 'get'],
        'keys' => ['type' => 'array', 'items' => ['type' => 'string']],
        'key' => ['type' => 'string'],
        'value' => ['type' => 'string'],
    ],
    [],
    static function (array $in): array|WP_Error {
        $action = (string) ($in['action'] ?? 'get');
        if ($action === 'custom_code') {
            return nibwp_dp_rest('POST', 'outside-vb/custom-code/get');
        }
        if ($action === 'set') {
            return nibwp_dp_rest('POST', 'outside-vb/theme-options/update', ['key' => (string) ($in['key'] ?? ''), 'value' => (string) ($in['value'] ?? '')]);
        }

        return nibwp_dp_rest('POST', 'outside-vb/theme-options/get', empty($in['keys']) ? [] : ['keys' => array_values((array) $in['keys'])]);
    }
);

nibwp_dp_ability(
    'portability',
    'Divi Pro — export and import',
    'Export a page, Library item or Theme Builder layout in Divi’s own JSON format (with its presets, global colors and variables), or import such a JSON into a page. The same files Divi’s Portability dialog reads and writes.',
    [
        'action' => ['type' => 'string', 'enum' => ['export', 'import'], 'default' => 'export'],
        'post_id' => ['type' => 'integer'],
        'json' => ['type' => 'string', 'description' => 'import: the exported JSON.'],
        'replace' => ['type' => 'boolean', 'default' => false, 'description' => 'import: replace the page instead of appending.'],
        'include_presets' => ['type' => 'boolean', 'default' => true],
    ],
    ['post_id'],
    static function (array $in): array|WP_Error {
        $pid = (int) $in['post_id'];
        if (!current_user_can('edit_post', $pid)) {
            return nibwp_dp_err('forbidden', 'You cannot edit this.', ['status' => 403]);
        }
        if (($in['action'] ?? 'export') === 'export') {
            return nibwp_dp_rest('POST', 'outside-vb/export-layout', ['post_id' => $pid]);
        }
        $doc = json_decode((string) ($in['json'] ?? ''), true);
        if (!is_array($doc) || empty($doc['data']) || !is_array($doc['data'])) {
            return nibwp_dp_err('bad_json', 'Pass a Divi export (JSON with "context" and "data").');
        }
        // An export holds one or more layouts keyed by their old post id; they are placed in order.
        $new = [];
        foreach ($doc['data'] as $content) {
            $content = (string) $content;
            $part = nibwp_dp_engine_of($content) === 'divi4' ? nibwp_dp_convert_shortcode($content, $pid) : nibwp_dp_parse($content);
            if (is_wp_error($part)) {
                return $part;
            }
            array_push($new, ...$part);
        }
        $colors = 0;
        if (!empty($doc['global_colors']) && is_array($doc['global_colors']) && current_user_can('edit_theme_options')) {
            $incoming = [];
            foreach ($doc['global_colors'] as $row) {
                if (is_array($row) && isset($row[0], $row[1]) && is_array($row[1])) {
                    $incoming[(string) $row[0]] = $row[1];
                }
            }
            if ($incoming !== []) {
                \ET\Builder\Packages\GlobalData\GlobalData::set_global_colors($incoming);
                $colors = count($incoming);
            }
        }
        $presets = 0;
        if (($in['include_presets'] ?? true) !== false && !empty($doc['presets']) && is_array($doc['presets']) && current_user_can('edit_theme_options')) {
            GlobalPreset::process_presets_for_import($doc['presets']);
            $presets = count((array) ($doc['presets']['module'] ?? [])) + count((array) ($doc['presets']['group'] ?? []));
        }
        $loaded = nibwp_dp_load($pid);
        if (is_wp_error($loaded)) {
            return $loaded;
        }
        $roots = empty($in['replace']) && $loaded['engine'] === 'divi5' ? array_merge($loaded['roots'], $new) : $new;
        $saved = nibwp_dp_save_post($pid, $roots);

        return is_wp_error($saved) ? $saved : ['imported' => true, 'sections' => count($new), 'global_colors' => $colors, 'preset_groups' => $presets] + $saved;
    }
);

wp_register_ability('nibwp/divi-pro-feedback', [
    'label' => 'Divi Pro — feedback',
    'description' => 'Thumb up or down on the last Divi build, with what was wrong. Down reasons are kept per kind of section and shown to future builds.',
    'category' => 'divi-pro',
    'input_schema' => [
        'type' => 'object',
        'properties' => [
            'post_id' => ['type' => 'integer'],
            'section_type' => ['type' => 'string'],
            'rating' => ['enum' => ['up', 'down']],
            'reason' => ['type' => 'string'],
        ],
        'required' => ['rating'],
    ],
    'execute_callback' => static function (array $in) {
        $gate = nibwp_skill_gate('divi-pro');
        if (is_wp_error($gate)) {
            return $gate;
        }
        $key = sanitize_key((string) ($in['section_type'] ?? 'page'));
        $all = (array) get_option('nibwp_divi_pro_feedback', []);
        $row = $all[$key] ?? ['up' => 0, 'down' => 0, 'recent_down_reasons' => []];
        if (($in['rating'] ?? 'up') === 'down') {
            $row['down']++;
            array_unshift($row['recent_down_reasons'], ['ts' => time(), 'reason' => sanitize_text_field((string) ($in['reason'] ?? '')), 'post_id' => (int) ($in['post_id'] ?? 0)]);
            $row['recent_down_reasons'] = array_slice($row['recent_down_reasons'], 0, 10);
        } else {
            $row['up']++;
        }
        $all[$key] = $row;
        update_option('nibwp_divi_pro_feedback', $all, false);

        return ['recorded' => true, 'aggregated' => $row];
    },
    'permission_callback' => 'nibwp_permission_callback',
    'meta' => ['show_in_rest' => true, 'mcp' => ['public' => true, 'type' => 'tool'], 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
]);
