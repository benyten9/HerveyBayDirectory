<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Divi Pro — what this site's Divi can do: modules, their settings, the design
 * system (global colors, variables, fonts, presets) and dynamic data.
 */

require_once __DIR__ . '/../lib/core.php';
require_once __DIR__ . '/../lib/tree.php';

use ET\Builder\Packages\ModuleLibrary\ModuleRegistration;
use ET\Builder\Packages\GlobalData\GlobalData;

nibwp_dp_ability(
    'modules',
    'Divi Pro — list modules',
    'Every Divi 5 module on this site (core, WooCommerce and third-party), with what each is for and which child modules it takes. Read this before building; never guess a module name.',
    [
        'search' => ['type' => 'string', 'description' => 'Words to match in the name, title, description or keywords.'],
        'category' => ['type' => 'string', 'description' => 'module, structure, child-module, fullwidth or woocommerce.'],
    ],
    [],
    static function (array $in): array {
        $q = strtolower(trim((string) ($in['search'] ?? '')));
        $cat = strtolower((string) ($in['category'] ?? ''));
        $out = [];
        foreach (nibwp_dp_modules() as $name => $m) {
            if ($name === 'divi/placeholder') {
                continue;
            }
            $kind = nibwp_dp_structural($name) ? 'structure'
                : (str_starts_with($name, 'divi/woocommerce/') ? 'woocommerce'
                : (str_starts_with($name, 'divi/fullwidth-') ? 'fullwidth'
                : (ModuleRegistration::is_child_module($name) ? 'child-module' : 'module')));
            if ($cat !== '' && $kind !== $cat) {
                continue;
            }
            $hay = strtolower($name . ' ' . ($m['title'] ?? '') . ' ' . ($m['description'] ?? '') . ' ' . implode(' ', (array) ($m['keywords'] ?? [])));
            if ($q !== '' && !str_contains($hay, $q)) {
                continue;
            }
            $row = [
                'module' => nibwp_dp_short($name),
                'title' => (string) ($m['title'] ?? ''),
                'kind' => $kind,
                'about' => mb_substr((string) ($m['description'] ?? ''), 0, 140),
            ];
            if (!empty($m['childrenName'])) {
                $row['children'] = array_map('nibwp_dp_short', (array) $m['childrenName']);
            }
            if (!empty($m['d4Shortcode'])) {
                $row['d4'] = (string) $m['d4Shortcode'];
            }
            if (!empty($m['third_party'])) {
                $row['third_party'] = true;
            }
            $out[] = $row;
        }

        return ['divi_version' => nibwp_dp_version(), 'count' => count($out), 'modules' => $out];
    },
    ['readonly' => true, 'idempotent' => true]
);

nibwp_dp_ability(
    'module-schema',
    'Divi Pro — module settings',
    'The settings one Divi 5 module accepts: each setting path (where per-breakpoint values go), its kind and label; its content fields; its defaults; and its Divi 4 shortcode name with the Divi 4 → 5 setting map, so a module can be described in Divi 4 terms and converted by Divi.',
    [
        'module' => ['type' => 'string', 'description' => 'heading, divi/heading or et_pb_heading.'],
        'kind' => ['type' => 'string', 'description' => 'Only paths of one kind: content, decoration, advanced, meta, loop.'],
    ],
    ['module'],
    static function (array $in): array|WP_Error {
        $name = nibwp_dp_module_name((string) $in['module']);
        if ($name === null) {
            return nibwp_dp_err('unknown_module', sprintf('No module "%s". See nibwp/divi-pro-modules.', (string) $in['module']));
        }
        $meta = nibwp_dp_modules()[$name];
        $paths = nibwp_dp_module_paths($name);
        if (!empty($in['kind'])) {
            $paths = array_filter($paths, static fn($p) => ($p['kind'] ?? '') === (string) $in['kind']);
        }
        $outline = ModuleRegistration::get_module_conversion_outline($name);

        return [
            'module' => nibwp_dp_short($name),
            'name' => $name,
            'title' => (string) ($meta['title'] ?? ''),
            'about' => (string) ($meta['description'] ?? ''),
            'children' => array_map('nibwp_dp_short', (array) ($meta['childrenName'] ?? [])),
            'd4_shortcode' => (string) ($meta['d4Shortcode'] ?? ''),
            'paths' => array_values($paths),
            'defaults' => empty($meta['third_party']) ? ModuleRegistration::get_default_attrs($name) : [],
            'd4_to_d5' => is_array($outline) ? $outline : null,
            'how_to_write' => [
                'Plain values are wrapped per breakpoint for you: "attrs": {"title": {"decoration": {"font": {"font": {"size": "48px"}}}}}.',
                'Responsive: {"desktop": "48px", "tablet": "36px", "phone": "28px", "hover": …}.',
                'One setting: "set": {"title.decoration.font.font@phone": {"size": "28px"}, "module.decoration.background:hover": {"color": "#000"}}.',
                'Or in Divi 4 terms: "d4": {"title_font_size": "48px", "title_font_size_phone": "28px"}; Divi converts it.',
            ],
        ];
    },
    ['readonly' => true, 'idempotent' => true]
);

nibwp_dp_ability(
    'design-system',
    'Divi Pro — design system',
    'Read or change the Divi design system: global colors, global variables (numbers, text, images, links, colors, fonts, gradients), heading and body fonts, presets, breakpoints. Every color and variable comes with the exact value to reference it from a module (use_as), so a page follows the palette.',
    [
        'action' => ['type' => 'string', 'enum' => ['get', 'set_color', 'set_variable', 'delete_variable', 'set_fonts'], 'default' => 'get'],
        'id' => ['type' => 'string', 'description' => 'gcid-… / gvid-… to change; omit to create.'],
        'label' => ['type' => 'string'],
        'color' => ['type' => 'string', 'description' => 'set_color: hex, rgb(a) or hsl(a).'],
        'type' => ['type' => 'string', 'enum' => ['numbers', 'strings', 'images', 'links', 'colors', 'fonts', 'gradients'], 'description' => 'set_variable: which kind of variable.'],
        'value' => ['description' => 'set_variable: the value (e.g. "clamp(1rem, 2vw, 1.5rem)" for numbers, a URL for images).'],
        'heading' => ['type' => 'string', 'description' => 'set_fonts: heading font family.'],
        'body' => ['type' => 'string', 'description' => 'set_fonts: body font family.'],
        'presets' => ['type' => 'boolean', 'default' => true, 'description' => 'get: include presets.'],
    ],
    [],
    static function (array $in): array|WP_Error {
        $action = (string) ($in['action'] ?? 'get');
        if ($action === 'get') {
            return nibwp_dp_design_system(($in['presets'] ?? true) !== false);
        }
        if (!current_user_can('edit_theme_options')) {
            return nibwp_dp_err('forbidden', 'Changing the design system needs the edit_theme_options capability.', ['status' => 403]);
        }
        if ($action === 'set_color') {
            $color = trim((string) ($in['color'] ?? ''));
            if ($color === '') {
                return nibwp_dp_err('color_required', 'Pass color.');
            }
            $id = (string) ($in['id'] ?? '');
            if ($id === '') {
                $id = 'gcid-' . strtolower(wp_generate_password(10, false, false));
            }
            $all = GlobalData::get_global_colors();
            $item = (array) ($all[$id] ?? []);
            $item['color'] = $color;
            $item['label'] = (string) ($in['label'] ?? ($item['label'] ?? $id));
            $item['status'] = 'active';
            $item['lastUpdated'] = gmdate('Y-m-d\TH:i:s.000\Z');
            $res = nibwp_dp_rest('POST', 'global-data/global-colors', ['global_colors' => [$id => $item]]);

            return is_wp_error($res) ? $res : ['saved' => true, 'id' => $id, 'color' => $color, 'use_as' => nibwp_dp_color_ref($id)];
        }
        if ($action === 'set_fonts') {
            $heading = (string) ($in['heading'] ?? et_get_option('heading_font', 'Open Sans'));
            $body = (string) ($in['body'] ?? et_get_option('body_font', 'Open Sans'));
            $res = nibwp_dp_rest('POST', 'global-data/global-fonts', ['heading_font' => $heading, 'body_font' => $body]);

            return is_wp_error($res) ? $res : ['saved' => true, 'heading' => $heading, 'body' => $body];
        }
        // Variables are saved as one set; send it back with the change and the
        // set it was based on, which is how Divi spots a concurrent edit.
        $before = GlobalData::get_global_variables();
        $after = $before;
        $type = (string) ($in['type'] ?? '');
        $id = (string) ($in['id'] ?? '');
        if ($action === 'delete_variable') {
            $found = false;
            foreach ($after as $t => $items) {
                if (isset($items[$id])) {
                    unset($after[$t][$id]);
                    $found = true;
                }
            }
            if (!$found) {
                return nibwp_dp_err('not_found', sprintf('No variable %s.', $id));
            }
        } else {
            if ($type === '' || !array_key_exists('value', $in)) {
                return nibwp_dp_err('type_value_required', 'Pass type and value.');
            }
            if ($id === '') {
                $id = 'gvid-' . strtolower(wp_generate_password(10, false, false));
            }
            $item = (array) ($after[$type][$id] ?? []);
            $after[$type][$id] = [
                'id' => $id,
                'label' => (string) ($in['label'] ?? ($item['label'] ?? $id)),
                'value' => $in['value'],
                'status' => 'active',
                'order' => (int) ($item['order'] ?? (count((array) ($after[$type] ?? [])) + 1)),
            ] + $item;
        }
        $res = nibwp_dp_rest('POST', 'global-data/global-variables', ['global_variables' => $after, 'global_variables_backup' => $before]);
        if (is_wp_error($res)) {
            return $res;
        }

        return ['saved' => true, 'id' => $id, 'action' => $action] + ($action === 'delete_variable' ? [] : ['use_as' => $type === 'colors' ? nibwp_dp_color_ref($id) : nibwp_dp_var_ref($id)]);
    },
);

nibwp_dp_ability(
    'dynamic-data',
    'Divi Pro — dynamic data and loops',
    'What a module can show dynamically on this site: post and site fields, custom fields (ACF, Meta Box and others Divi reads), loop item fields, plus the loop query types. Returns each field with the token to write it: "{{post_title}}", "{{loop_post_title}}", "{{custom_meta_price|before=$}}".',
    [
        'post_id' => ['type' => 'integer', 'description' => 'The page being built (its own fields are listed); defaults to the front page.'],
    ],
    [],
    static function (array $in): array|WP_Error {
        $pid = (int) ($in['post_id'] ?? 0) ?: (int) get_option('page_on_front') ?: 0;
        $opts = nibwp_dp_rest('GET', 'dynamic-content/options', ['postId' => (string) $pid]);
        $fields = [];
        if (!is_wp_error($opts)) {
            $list = (array) ($opts['data'] ?? ($opts['options'] ?? $opts));
            foreach ($list as $name => $o) {
                if (!is_array($o)) {
                    continue;
                }
                $fields[] = [
                    'name' => (string) $name,
                    'label' => (string) ($o['label'] ?? $name),
                    'group' => (string) ($o['group'] ?? ''),
                    'type' => (string) ($o['type'] ?? 'text'),
                    'token' => '{{' . $name . '}}',
                    'settings' => array_keys((array) ($o['fields'] ?? [])),
                ];
            }
        }
        $types = nibwp_dp_rest('GET', 'loop/query-types');

        return [
            'fields' => $fields,
            'fields_error' => is_wp_error($opts) ? $opts->get_error_message() : null,
            'loop_query_types' => is_wp_error($types) ? null : $types,
            'post_types' => array_values(get_post_types(['public' => true])),
            'how' => [
                'Any text or link value may hold tokens: "{{post_title}}", "{{post_date|date_format=M j}}". They are written as Divi dynamic content.',
                'Loops: add "loop": {"post_type": "post", "per_page": 6, "order_by": "date"} to the module that repeats (a group, column or row), then use "{{loop_post_title}}", "{{loop_post_featured_image}}", "{{loop_post_link}}" inside it.',
                'Global colors and variables: "{{color:gcid-…}}", "{{var:gvid-…}}" (ids from nibwp/divi-pro-design-system).',
            ],
        ];
    },
    ['readonly' => true, 'idempotent' => true]
);
