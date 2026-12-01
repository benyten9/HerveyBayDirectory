<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Divi Pro — core: Divi 5 detection, the bridge to Divi's own REST routes, the
 * live module registry and per-module schemas.
 *
 * Nothing here models Divi from the outside. Module definitions, defaults and
 * parent/child rules come from Divi's ModuleRegistration; layouts, presets,
 * Theme Builder and Library writes go through Divi's own routes, so its
 * permission checks, sanitising and side effects all still apply.
 */

use ET\Builder\Packages\ModuleLibrary\ModuleRegistration;

const NIBWP_DP_BREAKPOINTS = ['desktop', 'widescreen', 'ultraWide', 'tabletWide', 'tablet', 'phoneWide', 'phone'];
const NIBWP_DP_STATES = ['value', 'hover', 'sticky'];

/** Divi 5 is running (theme or Divi Builder plugin). */
function nibwp_dp_ready(): bool
{
    return class_exists(ModuleRegistration::class)
        && version_compare(nibwp_dp_version(), '5.0', '>=');
}

function nibwp_dp_version(): string
{
    if (defined('ET_BUILDER_VERSION')) {
        return (string) ET_BUILDER_VERSION;
    }
    if (defined('ET_BUILDER_PLUGIN_VERSION')) {
        return (string) ET_BUILDER_PLUGIN_VERSION;
    }

    return '';
}

/** One error shape for every Divi Pro ability. */
function nibwp_dp_err(string $code, string $message, array $data = []): WP_Error
{
    return new WP_Error($code, $message, $data + ['status' => 400]);
}

function nibwp_dp_require_divi5(): ?WP_Error
{
    if (nibwp_dp_ready()) {
        return null;
    }

    return nibwp_dp_err(
        'divi5_missing',
        nibwp_dp_version() === ''
            ? 'Divi is not active on this site.'
            : sprintf('This needs Divi 5; the site runs Divi %s. Update Divi, or convert old pages with nibwp/divi-pro-convert-d4 once on Divi 5.', nibwp_dp_version())
    );
}

/**
 * Register one Divi Pro tool. Every tool checks the licence and that Divi 5 is
 * running before it does anything.
 *
 * @param array<string, array> $props input properties
 */
function nibwp_dp_ability(string $slug, string $label, string $description, array $props, array $required, callable $run, array $annotations = []): void
{
    $schema = ['type' => 'object', 'properties' => $props === [] ? (object) [] : $props, 'additionalProperties' => false];
    if ($required !== []) {
        $schema['required'] = $required;
    } else {
        $schema['default'] = [];
    }
    wp_register_ability('nibwp/divi-pro-' . $slug, [
        'label' => $label,
        'description' => $description,
        'category' => 'divi-pro',
        'input_schema' => $schema,
        'execute_callback' => static function ($input = []) use ($run) {
            $gate = nibwp_skill_gate('divi-pro');
            if (is_wp_error($gate)) {
                return $gate;
            }
            $missing = nibwp_dp_require_divi5();
            if ($missing !== null) {
                return $missing;
            }

            return $run(is_array($input) ? $input : []);
        },
        'permission_callback' => 'nibwp_permission_callback',
        'meta' => [
            'show_in_rest' => true,
            'mcp' => ['public' => true, 'type' => 'tool'],
            'annotations' => $annotations + ['readonly' => false, 'destructive' => false, 'idempotent' => false],
        ],
    ]);
}

/* -------------------------------------------------------------- bridge -- */

/**
 * Call one of Divi's own REST routes in-process, as the current user.
 *
 * Divi checks a per-route nonce on top of the usual sign-in; it is minted here
 * the same way Divi's builder mints it for the browser.
 *
 * @return mixed|WP_Error the route's data
 */
function nibwp_dp_rest(string $method, string $route, array $params = [])
{
    $route = '/divi/v1/' . ltrim($route, '/');
    $request = new WP_REST_Request(strtoupper($method), $route);
    foreach ($params as $k => $v) {
        $request->set_param((string) $k, $v);
    }
    $request->set_header('X-ET-Nonce', wp_create_nonce($route . '--' . strtoupper($method)));
    $response = rest_do_request($request);
    $data = $response->get_data();
    if ($response->is_error() || $response->get_status() >= 400) {
        $msg = is_array($data) ? (string) ($data['message'] ?? wp_json_encode($data)) : (string) $data;

        return nibwp_dp_err('divi_route_failed', sprintf('Divi refused %s: %s', $route, $msg), ['divi' => $data, 'status' => $response->get_status()]);
    }

    return $data;
}

/* ------------------------------------------------------------ registry -- */

/**
 * Every Divi 5 module on this install: core metadata plus any third-party
 * module registered with Divi. Keyed by block name ("divi/heading").
 *
 * @return array<string, array<string, mixed>>
 */
function nibwp_dp_modules(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    foreach (ModuleRegistration::get_all_core_modules_metadata() as $meta) {
        if (!empty($meta['name'])) {
            $cache[(string) $meta['name']] = $meta;
        }
    }
    // Third-party Divi 5 modules register as blocks carrying Divi's module attrs.
    foreach (WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type) {
        $attrs = (array) ($type->attributes ?? []);
        if (isset($cache[$name]) || !isset($attrs['module']) || str_starts_with($name, 'core/')) {
            continue;
        }
        $cache[$name] = [
            'name'        => $name,
            'title'       => (string) ($type->title ?: $name),
            'description' => (string) ($type->description ?? ''),
            'category'    => (string) ($type->category ?? 'module'),
            'attributes'  => (array) ($type->attributes ?? []),
            'third_party' => true,
        ];
    }

    return $cache;
}

/** "heading", "divi/heading", "et_pb_heading", "Heading" → "divi/heading". */
function nibwp_dp_module_name(string $name): ?string
{
    $mods = nibwp_dp_modules();
    $name = trim($name);
    if (isset($mods[$name])) {
        return $name;
    }
    if (isset($mods['divi/' . $name])) {
        return 'divi/' . $name;
    }
    $lower = strtolower($name);
    foreach ($mods as $full => $meta) {
        if (strtolower((string) ($meta['d4Shortcode'] ?? '')) === $lower || strtolower((string) ($meta['title'] ?? '')) === $lower) {
            return $full;
        }
    }

    return null;
}

/** Short name for output: "divi/heading" → "heading"; third-party names stay whole. */
function nibwp_dp_short(string $name): string
{
    return str_starts_with($name, 'divi/') ? substr($name, 5) : $name;
}

/** Structural modules are placed by the layout, not dropped into a column. */
function nibwp_dp_structural(string $name): bool
{
    return in_array($name, ['divi/section', 'divi/row', 'divi/row-inner', 'divi/column', 'divi/column-inner', 'divi/placeholder'], true);
}

/**
 * The setting groups a module accepts, as attribute paths with the level the
 * breakpoint values sit at ("wrapper"), what kind of control it is and its
 * label. This is what an agent writes against; nothing outside it renders.
 *
 * @return array<string, array<string, mixed>>
 */
function nibwp_dp_module_paths(string $name): array
{
    $meta = nibwp_dp_modules()[$name] ?? [];
    $out = [];
    foreach ((array) ($meta['attributes'] ?? []) as $attr => $def) {
        $settings = is_array($def) ? (array) ($def['settings'] ?? []) : [];
        if (isset($settings['innerContent'])) {
            $ic = (array) $settings['innerContent'];
            $subs = [];
            foreach ((array) ($ic['groups'] ?? []) as $g) {
                if (!empty($g['item']['subName'])) {
                    $subs[] = (string) $g['item']['subName'];
                }
            }
            $out[$attr . '.innerContent'] = [
                'wrapper' => $attr . '.innerContent',
                'kind' => 'content',
                'label' => (string) ($ic['item']['label'] ?? ($ic['groups']['text']['item']['label'] ?? ucfirst((string) $attr))),
                'fields' => $subs,
                'dynamic' => !empty($ic['item']['features']['dynamicContent']) || $subs !== [],
            ];
        }
        foreach (['decoration', 'advanced', 'meta'] as $section) {
            foreach ((array) ($settings[$section] ?? []) as $key => $item) {
                $component = (string) ($item['item']['component']['name'] ?? ($item['component']['name'] ?? ''));
                $base = $attr . '.' . $section . '.' . $key;
                $wrappers = [$base];
                if ($component === 'divi/font' || ($key === 'font' && $section === 'decoration')) {
                    $wrappers = [$base . '.font'];
                } elseif ($component === 'divi/font-body' || $key === 'bodyFont') {
                    $wrappers = [$base . '.body.font', $base . '.link.font', $base . '.ul.font', $base . '.ol.font', $base . '.quote.font'];
                } elseif ($key === 'headingFont') {
                    $wrappers = array_map(static fn($h) => $base . '.' . $h . '.font', ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']);
                }
                foreach ($wrappers as $w) {
                    $out[$w] = [
                        'wrapper' => $w,
                        'kind' => $section,
                        'component' => $component !== '' ? $component : null,
                        'label' => (string) ($item['item']['label'] ?? ($item['component']['props']['fieldLabel'] ?? ($item['item']['component']['props']['fieldLabel'] ?? ''))),
                    ];
                }
            }
        }
    }
    // Every module takes these, whether or not its settings list them.
    foreach (['module.meta.adminLabel', 'module.decoration.layout', 'module.advanced.htmlAttributes', 'module.decoration.attributes', 'module.decoration.conditions', 'module.decoration.disabledOn'] as $w) {
        $out[$w] ??= ['wrapper' => $w, 'kind' => 'common'];
    }
    if (!nibwp_dp_structural($name) || in_array($name, ['divi/section', 'divi/row', 'divi/column', 'divi/row-inner', 'divi/column-inner'], true)) {
        $out['module.advanced.loop'] ??= ['wrapper' => 'module.advanced.loop', 'kind' => 'loop'];
    }

    return $out;
}

/** The innerContent paths a module renders text from, for render checks and reading. */
function nibwp_dp_content_paths(string $name): array
{
    return array_values(array_map(
        static fn($p) => $p['wrapper'],
        array_filter(nibwp_dp_module_paths($name), static fn($p) => ($p['kind'] ?? '') === 'content')
    ));
}

/* -------------------------------------------------------- design data -- */

/** Global colors, variables, fonts, presets summary and breakpoints, in one read. */
function nibwp_dp_design_system(bool $with_presets = true): array
{
    $gd = '\\ET\\Builder\\Packages\\GlobalData\\GlobalData';
    $gp = '\\ET\\Builder\\Packages\\GlobalData\\GlobalPreset';
    $colors = [];
    foreach ((array) $gd::get_global_colors() as $id => $c) {
        $colors[] = [
            'id' => (string) $id,
            'label' => (string) ($c['label'] ?? ''),
            'color' => (string) ($c['color'] ?? ''),
            'status' => (string) ($c['status'] ?? 'active'),
            'use_as' => nibwp_dp_color_ref((string) $id),
        ];
    }
    $vars = [];
    foreach ((array) $gd::get_global_variables() as $type => $items) {
        foreach ((array) $items as $id => $v) {
            $vars[] = [
                'id' => (string) $id,
                'type' => (string) $type,
                'label' => (string) ($v['label'] ?? ''),
                'value' => $v['value'] ?? '',
                'use_as' => $type === 'colors' ? nibwp_dp_color_ref((string) $id) : nibwp_dp_var_ref((string) $id),
            ];
        }
    }
    $out = [
        'colors' => $colors,
        'variables' => $vars,
        'fonts' => [
            'heading' => (string) (et_get_option('heading_font', '') ?: 'Open Sans'),
            'body' => (string) (et_get_option('body_font', '') ?: 'Open Sans'),
        ],
        'content_width' => (string) et_get_option('content_width', '1080'),
        'accent_color' => (string) et_get_option('accent_color', ''),
        'breakpoints' => nibwp_dp_breakpoints(),
    ];
    if ($with_presets) {
        $out['presets'] = nibwp_dp_presets_summary((array) $gp::get_data());
    }

    return $out;
}

/** Breakpoints switched on for this site (Divi 5 lets owners add more). */
function nibwp_dp_breakpoints(): array
{
    $saved = et_get_option('et_builder_breakpoints', []);
    if (is_array($saved) && $saved !== []) {
        $on = [];
        foreach ($saved as $name => $bp) {
            if (!is_array($bp) || ($bp['enable'] ?? 'on') === 'on') {
                $on[] = (string) $name;
            }
        }
        if ($on !== []) {
            return $on;
        }
    }

    return ['desktop', 'tablet', 'phone'];
}

/** A module setting value that follows a global color. */
function nibwp_dp_color_ref(string $id): string
{
    return '$variable(' . wp_json_encode(['type' => 'color', 'value' => ['name' => $id, 'settings' => (object) []]]) . ')$';
}

/** A module setting value that follows a global variable (number, text, image, link, font). */
function nibwp_dp_var_ref(string $id): string
{
    return '$variable(' . wp_json_encode(['type' => 'content', 'value' => ['name' => $id, 'settings' => (object) []]]) . ')$';
}

/** Dynamic data (post title, a custom field, the loop's current item…). */
function nibwp_dp_dynamic_ref(string $name, array $settings = []): string
{
    return '$variable(' . wp_json_encode(['type' => 'content', 'value' => ['name' => $name, 'settings' => $settings === [] ? (object) [] : $settings]]) . ')$';
}

/** Presets by module and option group, without their full attrs. */
function nibwp_dp_presets_summary(array $data): array
{
    $out = [];
    foreach (['module', 'group'] as $type) {
        foreach ((array) ($data[$type] ?? []) as $owner => $set) {
            foreach ((array) ($set['items'] ?? []) as $id => $item) {
                $out[] = [
                    'id' => (string) $id,
                    'type' => $type,
                    'for' => (string) $owner,
                    'name' => (string) ($item['name'] ?? ''),
                    'default' => (string) ($set['default'] ?? '') === (string) $id,
                    'attr_groups' => array_slice(array_keys(nibwp_dp_flatten((array) ($item['attrs'] ?? []), 3)), 0, 12),
                ];
            }
        }
    }

    return $out;
}

/**
 * Flatten nested attrs to dotted paths, stopping at $depth or at a breakpoint map.
 *
 * @return array<string, mixed>
 */
function nibwp_dp_flatten(array $a, int $depth = 99, string $prefix = ''): array
{
    $out = [];
    foreach ($a as $k => $v) {
        $path = $prefix === '' ? (string) $k : $prefix . '.' . $k;
        if (is_array($v) && $v !== [] && $depth > 1 && !nibwp_dp_is_bp_map($v) && !array_is_list($v)) {
            $out += nibwp_dp_flatten($v, $depth - 1, $path);
        } else {
            $out[$path] = $v;
        }
    }

    return $out;
}

/** Does this array look like {desktop:{value:…}, tablet:…}? */
function nibwp_dp_is_bp_map($v): bool
{
    if (!is_array($v) || $v === [] || array_is_list($v)) {
        return false;
    }
    foreach ($v as $k => $inner) {
        if (!in_array((string) $k, NIBWP_DP_BREAKPOINTS, true) || !is_array($inner)) {
            return false;
        }
    }

    return true;
}

/** Read a dotted path out of nested arrays. */
function nibwp_dp_get(array $a, string $path)
{
    foreach (explode('.', $path) as $seg) {
        if (!is_array($a) || !array_key_exists($seg, $a)) {
            return null;
        }
        $a = $a[$seg];
    }

    return $a;
}

/** Write a dotted path into nested arrays. */
function nibwp_dp_set(array &$a, string $path, $value): void
{
    $ref = &$a;
    foreach (explode('.', $path) as $seg) {
        if (!isset($ref[$seg]) || !is_array($ref[$seg])) {
            $ref[$seg] = [];
        }
        $ref = &$ref[$seg];
    }
    $ref = $value;
}

/** Deep merge: $b wins, lists are replaced rather than appended. */
function nibwp_dp_merge(array $a, array $b): array
{
    foreach ($b as $k => $v) {
        if (is_array($v) && isset($a[$k]) && is_array($a[$k]) && !array_is_list($v) && !array_is_list($a[$k])) {
            $a[$k] = nibwp_dp_merge($a[$k], $v);
        } else {
            $a[$k] = $v;
        }
    }

    return $a;
}
