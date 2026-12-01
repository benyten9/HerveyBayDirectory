<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Divi Pro — layouts as trees.
 *
 * Divi 5 saves a layout as block markup: `<!-- wp:divi/section {...} -->` with
 * every setting held per breakpoint ({"desktop":{"value":…},"tablet":…}) and the
 * whole page wrapped in one `divi/placeholder`. This file reads that into a
 * tree an agent can address by path ("0.1.0.2" = section 0, row 1, column 0,
 * module 2), and builds it back from a spec.
 *
 * A spec node can say what it wants in any mix of three ways, merged in order:
 *   - `d4` / shorthands (title, text, url, src…): written as a Divi 4 shortcode
 *     and converted by Divi's own converter, so every value lands in the exact
 *     shape Divi 5 expects;
 *   - `attrs`: native Divi 5 attributes, with plain values wrapped per
 *     breakpoint for you;
 *   - `set`: "path@breakpoint:state" => value, for one setting at a time.
 */

/* ------------------------------------------------------------- blocks -- */

function nibwp_dp_block(string $name, array $attrs = [], array $inner = []): array
{
    return [
        'blockName' => $name,
        'attrs' => $attrs,
        'innerBlocks' => $inner,
        'innerHTML' => '',
        'innerContent' => array_fill(0, count($inner), null),
    ];
}

/** Content → root blocks (the sections), placeholder and blank freeform removed. */
function nibwp_dp_parse(string $content): array
{
    $roots = [];
    foreach (parse_blocks($content) as $b) {
        if (($b['blockName'] ?? null) === null) {
            if (trim((string) ($b['innerHTML'] ?? '')) !== '') {
                $roots[] = $b;
            }
            continue;
        }
        if ($b['blockName'] === 'divi/placeholder') {
            foreach ((array) $b['innerBlocks'] as $inner) {
                if (($inner['blockName'] ?? null) !== null) {
                    $roots[] = $inner;
                }
            }
            continue;
        }
        $roots[] = $b;
    }

    return $roots;
}

/** Root blocks → content, inside the placeholder Divi 5 expects. */
function nibwp_dp_serialize(array $roots): string
{
    return serialize_block(nibwp_dp_block('divi/placeholder', [], array_values($roots)));
}

/** Is this Divi 4 shortcode content (or no Divi at all)? */
function nibwp_dp_engine_of(string $content): string
{
    if (str_contains($content, '<!-- wp:divi/')) {
        return 'divi5';
    }
    if (str_contains($content, '[et_pb_')) {
        return 'divi4';
    }

    return trim($content) === '' ? 'empty' : 'other';
}

/* ---------------------------------------------------------------- paths -- */

/** @return array|null the block at a path, or null */
function nibwp_dp_at(array $roots, string $path): ?array
{
    $node = ['innerBlocks' => $roots];
    foreach (explode('.', $path) as $i) {
        if (!ctype_digit($i) || !isset($node['innerBlocks'][(int) $i])) {
            return null;
        }
        $node = $node['innerBlocks'][(int) $i];
    }

    return $node;
}

/**
 * Apply $fn to the children list that holds $path's last index.
 * $fn receives (array $siblings, int $index) and returns the new siblings.
 */
function nibwp_dp_with_parent(array $roots, string $path, callable $fn): array|WP_Error
{
    $segs = explode('.', $path);
    foreach ($segs as $s) {
        if (!ctype_digit($s)) {
            return nibwp_dp_err('bad_path', sprintf('"%s" is not a path. Paths are indexes like "0.1.0.2" from nibwp/divi-pro-get-layout.', $path));
        }
    }
    $walk = static function (array $siblings, array $segs) use (&$walk, $fn, $path) {
        $i = (int) array_shift($segs);
        if ($segs === []) {
            return $fn($siblings, $i);
        }
        if (!isset($siblings[$i])) {
            return nibwp_dp_err('path_not_found', sprintf('Nothing at %s.', $path));
        }
        $kids = $walk((array) $siblings[$i]['innerBlocks'], $segs);
        if (is_wp_error($kids)) {
            return $kids;
        }
        $siblings[$i]['innerBlocks'] = array_values($kids);
        $siblings[$i]['innerContent'] = array_fill(0, count($kids), null);

        return $siblings;
    };

    return $walk($roots, $segs);
}

/**
 * Find blocks by what they are or say.
 *
 * @param array{module?:string,label?:string,text?:string,path_prefix?:string} $q
 * @return array<int, string> matching paths, document order
 */
function nibwp_dp_find(array $roots, array $q): array
{
    $want = !empty($q['module']) ? nibwp_dp_module_name((string) $q['module']) : null;
    $out = [];
    $walk = static function (array $blocks, string $prefix) use (&$walk, &$out, $q, $want) {
        foreach ($blocks as $i => $b) {
            $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
            $ok = true;
            if ($want !== null && ($b['blockName'] ?? '') !== $want) {
                $ok = false;
            }
            if ($ok && !empty($q['label']) && stripos(nibwp_dp_label($b), (string) $q['label']) === false) {
                $ok = false;
            }
            if ($ok && !empty($q['text']) && stripos(nibwp_dp_text($b), (string) $q['text']) === false) {
                $ok = false;
            }
            if ($ok && !empty($q['path_prefix']) && !str_starts_with($path, (string) $q['path_prefix'])) {
                $ok = false;
            }
            if ($ok && ($want !== null || !empty($q['label']) || !empty($q['text']))) {
                $out[] = $path;
            }
            $walk((array) ($b['innerBlocks'] ?? []), $path);
        }
    };
    $walk($roots, '');

    return $out;
}

function nibwp_dp_label(array $b): string
{
    return (string) (nibwp_dp_get((array) ($b['attrs'] ?? []), 'module.meta.adminLabel.desktop.value') ?? '');
}

/** The visible text a block holds (its own, not its children's). */
function nibwp_dp_text(array $b): string
{
    return implode(' ', nibwp_dp_texts($b));
}

/** Each text field of a block on its own, as Divi draws them in separate elements. */
function nibwp_dp_texts(array $b): array
{
    $name = (string) ($b['blockName'] ?? '');
    $attrs = (array) ($b['attrs'] ?? []);
    $bits = [];
    foreach (nibwp_dp_content_paths($name) as $p) {
        $v = nibwp_dp_get($attrs, $p . '.desktop.value');
        $raw = [];
        if (is_string($v)) {
            $raw[] = $v;
        } elseif (is_array($v)) {
            foreach (['text', 'title', 'linkText'] as $k) {
                if (isset($v[$k]) && is_string($v[$k])) {
                    $raw[] = $v[$k];
                }
            }
        }
        foreach ($raw as $r) {
            $t = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags(html_entity_decode($r, ENT_QUOTES))));
            if ($t !== '') {
                $bits[] = $t;
            }
        }
    }

    return $bits;
}

/** A tree an agent can read in one screen: path, module, label, text, presets, loop. */
function nibwp_dp_outline(array $roots, int $max_depth = 8, bool $with_attrs = false): array
{
    $walk = static function (array $blocks, string $prefix, int $depth) use (&$walk, $max_depth, $with_attrs) {
        $out = [];
        foreach ($blocks as $i => $b) {
            $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
            $name = (string) ($b['blockName'] ?? '');
            if ($name === '') {
                $out[] = ['path' => $path, 'module' => 'html', 'text' => mb_substr(trim(wp_strip_all_tags((string) ($b['innerHTML'] ?? ''))), 0, 80)];
                continue;
            }
            $attrs = (array) ($b['attrs'] ?? []);
            $node = ['path' => $path, 'module' => nibwp_dp_short($name)];
            if (($l = nibwp_dp_label($b)) !== '') {
                $node['label'] = $l;
            }
            if (($t = nibwp_dp_text($b)) !== '') {
                $node['text'] = mb_strlen($t) > 90 ? mb_substr($t, 0, 87) . '…' : $t;
            }
            if (!empty($attrs['modulePreset'])) {
                $node['preset'] = $attrs['modulePreset'];
            }
            if (($attrs['module']['advanced']['loop']['desktop']['value']['enable'] ?? '') === 'on') {
                $node['loop'] = true;
            }
            if (str_contains(wp_json_encode($attrs), '$variable(')) {
                $node['uses_variables'] = true;
            }
            if ($name === 'divi/row') {
                $cs = nibwp_dp_get($attrs, 'module.advanced.columnStructure.desktop.value');
                if (is_string($cs)) {
                    $node['columns'] = $cs;
                }
            }
            if ($with_attrs) {
                $node['attrs'] = $attrs;
            }
            $kids = (array) ($b['innerBlocks'] ?? []);
            if ($kids !== []) {
                $node['children'] = $depth < $max_depth ? $walk($kids, $path, $depth + 1) : count($kids) . ' more';
            }
            $out[] = $node;
        }

        return $out;
    };

    return $walk($roots, '', 1);
}

/* ------------------------------------------------------------ the spec -- */

/** Shorthand fields an agent may put on a node, and the Divi 4 setting each one is. */
function nibwp_dp_shorthands(): array
{
    return [
        'title' => 'title', 'level' => 'title_level', 'subhead' => 'subhead',
        'url' => 'url', 'src' => 'src', 'alt' => 'alt', 'number' => 'number',
        'author' => 'author', 'job_title' => 'job_title', 'company' => 'company_name', 'portrait' => 'portrait_url',
        'icon' => 'font_icon', 'address' => 'address', 'email' => 'email',
        'button_text' => 'button_text', 'button_url' => 'button_url',
    ];
}

/** Divi 4 shortcode for one spec node (no children), or null when it says nothing in Divi 4 terms. */
function nibwp_dp_node_shortcode(string $name, array $node): ?string
{
    $meta = nibwp_dp_modules()[$name] ?? [];
    $tag = (string) ($meta['d4Shortcode'] ?? '');
    if ($tag === '') {
        return null;
    }
    $d4 = (array) ($node['d4'] ?? []);
    foreach (nibwp_dp_shorthands() as $short => $d4name) {
        if (isset($node[$short]) && !is_array($node[$short])) {
            $d4[$d4name] = (string) $node[$short];
        }
    }
    // Words that mean the same thing on different modules.
    if (isset($node['text']) && is_string($node['text'])) {
        if ($name === 'divi/button') {
            $d4['button_text'] = $node['text'];
        } elseif (!isset($node['content'])) {
            $node['content'] = $node['text'];
        }
    }
    if ($name === 'divi/button' && isset($d4['url'])) {
        $d4['button_url'] = $d4['url'];
        unset($d4['url']);
    }
    if ($name === 'divi/heading' && isset($node['content']) && !isset($d4['title'])) {
        $d4['title'] = wp_strip_all_tags((string) $node['content']);
        unset($node['content']);
    }
    if (!empty($node['new_tab'])) {
        $d4['url_new_window'] = 'on';
    }
    if ($name === 'divi/blurb' && isset($d4['font_icon'])) {
        $d4['use_icon'] = 'on';
    }
    if ($name === 'divi/blurb' && isset($d4['src']) && !isset($d4['image'])) {
        $d4['image'] = $d4['src'];
        unset($d4['src']);
    }
    $inner = isset($node['content']) && is_string($node['content']) ? (string) $node['content'] : '';
    if ($d4 === [] && $inner === '') {
        return null;
    }
    if ($inner !== '' && in_array($name, ['divi/text', 'divi/blurb', 'divi/cta', 'divi/testimonial', 'divi/toggle', 'divi/accordion-item', 'divi/tab', 'divi/slide', 'divi/fullwidth-header'], true)
        && !preg_match('/^\s*</', $inner)) {
        $inner = wpautop($inner);
    }
    $out = '[' . $tag;
    foreach ($d4 as $k => $v) {
        if (is_array($v) || !preg_match('/^[a-z0-9_]+$/', (string) $k)) {
            continue;
        }
        $out .= ' ' . $k . '="' . str_replace(['"', '[', ']'], ['&quot;', '&#91;', '&#93;'], (string) $v) . '"';
    }

    return $out . ']' . $inner . '[/' . $tag . ']';
}

/**
 * Divi 4 shortcode → Divi 5 root blocks, through Divi's own converter.
 *
 * @return array|WP_Error
 */
function nibwp_dp_convert_shortcode(string $shortcode, int $post_id = 0)
{
    static $memo = [];
    $key = md5($shortcode);
    if (isset($memo[$key])) {
        return $memo[$key];
    }
    $params = ['content' => $shortcode];
    if ($post_id > 0) {
        $params['post_id'] = $post_id;
    }
    $data = nibwp_dp_rest('POST', 'content-conversion', $params);
    if (is_wp_error($data)) {
        return $data;
    }
    $converted = (string) ($data['converted_content'] ?? '');
    if ($converted === '' || !str_contains($converted, '<!-- wp:divi/')) {
        return nibwp_dp_err('conversion_empty', 'Divi converted the shortcode to nothing. Check the shortcode names and that every tag is closed.');
    }

    return $memo[$key] = nibwp_dp_parse($converted);
}

/** First block named $name anywhere in $blocks. */
function nibwp_dp_first(array $blocks, string $name): ?array
{
    foreach ($blocks as $b) {
        if (($b['blockName'] ?? '') === $name) {
            return $b;
        }
        if (!empty($b['innerBlocks']) && ($hit = nibwp_dp_first((array) $b['innerBlocks'], $name)) !== null) {
            return $hit;
        }
    }

    return null;
}

/**
 * Wrap a plain value per breakpoint, or turn {desktop:x, tablet:y, hover:z}
 * into Divi's {desktop:{value:x,hover:z}, tablet:{value:y}}. Already-wrapped
 * values pass through.
 */
function nibwp_dp_wrap($v)
{
    if (nibwp_dp_is_bp_map($v)) {
        $wrapped = true;
        foreach ($v as $inner) {
            if (array_diff(array_keys($inner), NIBWP_DP_STATES) !== []) {
                $wrapped = false;
                break;
            }
        }
        if ($wrapped) {
            return $v;
        }
    }
    if (is_array($v) && !array_is_list($v) && $v !== []) {
        $keys = array_keys($v);
        $known = array_merge(NIBWP_DP_BREAKPOINTS, ['hover', 'sticky']);
        if (array_diff($keys, $known) === [] && (isset($v['desktop']) || isset($v['tablet']) || isset($v['phone']) || isset($v['hover']))) {
            $out = [];
            foreach ($v as $k => $inner) {
                if ($k === 'hover' || $k === 'sticky') {
                    $out['desktop'][$k] = $inner;
                } else {
                    $out[$k]['value'] = $inner;
                }
            }

            return $out;
        }
    }

    return ['desktop' => ['value' => $v]];
}

/**
 * Native attrs from an agent: every value at a known setting path is wrapped
 * per breakpoint; a font given one level too high is moved to where Divi reads it.
 */
function nibwp_dp_normalize_attrs(string $name, array $attrs): array
{
    $paths = nibwp_dp_module_paths($name);
    foreach ($paths as $wrapper => $_info) {
        // Font groups: "title.decoration.font": {size…} → "title.decoration.font.font".
        foreach (['.font' => 1, '.body.font' => 2] as $suffix => $levels) {
            if (str_ends_with($wrapper, $suffix) && nibwp_dp_get($attrs, $wrapper) === null) {
                $base = substr($wrapper, 0, -strlen($suffix));
                $v = nibwp_dp_get($attrs, $base);
                $groupKeys = $levels === 1 ? ['font'] : ['body', 'link', 'ul', 'ol', 'quote'];
                if (is_array($v) && $v !== [] && array_intersect(array_keys($v), $groupKeys) === [] && !nibwp_dp_is_bp_map($v)) {
                    nibwp_dp_set($attrs, $base, $levels === 1 ? ['font' => $v] : ['body' => ['font' => $v]]);
                }
            }
        }
        $v = nibwp_dp_get($attrs, $wrapper);
        if ($v !== null) {
            nibwp_dp_set($attrs, $wrapper, nibwp_dp_wrap($v));
        }
    }

    return $attrs;
}

/**
 * "title.decoration.font.font@phone" => {size:"36px"}, "module.decoration.background@desktop:hover" => {color}.
 * A path past the setting ("…font.font.size") writes that one key.
 */
function nibwp_dp_apply_set(string $name, array $attrs, array $set): array|WP_Error
{
    $wrappers = array_keys(nibwp_dp_module_paths($name));
    usort($wrappers, static fn($a, $b) => strlen($b) <=> strlen($a));
    foreach ($set as $key => $value) {
        $key = (string) $key;
        $bp = 'desktop';
        $state = 'value';
        if (preg_match('/^(.+?)@([A-Za-z]+)(?::([a-z]+))?$/', $key, $m)) {
            $key = $m[1];
            $bp = $m[2];
            $state = $m[3] ?? 'value';
        } elseif (preg_match('/^(.+?):(hover|sticky)$/', $key, $m)) {
            $key = $m[1];
            $state = $m[2];
        }
        if (!in_array($bp, NIBWP_DP_BREAKPOINTS, true) || !in_array($state, NIBWP_DP_STATES, true)) {
            return nibwp_dp_err('bad_breakpoint', sprintf('"%s": breakpoint must be one of %s and state one of value, hover, sticky.', $key, implode(', ', NIBWP_DP_BREAKPOINTS)));
        }
        $hit = null;
        foreach ($wrappers as $w) {
            if ($key === $w || str_starts_with($key, $w . '.')) {
                $hit = $w;
                break;
            }
        }
        if ($hit === null) {
            if (in_array($key, ['modulePreset', 'groupPreset'], true)) {
                $attrs[$key] = $value;
                continue;
            }

            return nibwp_dp_err('unknown_setting', sprintf('%s has no setting at "%s". Read the paths from nibwp/divi-pro-module-schema { module:"%s" }.', nibwp_dp_short($name), $key, nibwp_dp_short($name)));
        }
        $rest = substr($key, strlen($hit));
        $target = $hit . '.' . $bp . '.' . $state . $rest;
        $current = nibwp_dp_get($attrs, $target);
        nibwp_dp_set($attrs, $target, is_array($current) && is_array($value) && !array_is_list($value) ? nibwp_dp_merge($current, $value) : $value);
    }

    return $attrs;
}

/**
 * Write {{dynamic tokens}} as Divi variables inside every string value:
 *   {{post_title}}            dynamic data (any name nibwp/divi-pro-dynamic-data lists)
 *   {{loop_post_title}}       the current loop item
 *   {{color:gcid-…}}          a global color
 *   {{var:gvid-…}}            a global variable
 */
function nibwp_dp_tokens($v)
{
    if (is_array($v)) {
        foreach ($v as $k => $inner) {
            $v[$k] = nibwp_dp_tokens($inner);
        }

        return $v;
    }
    if (!is_string($v) || !str_contains($v, '{{')) {
        return $v;
    }

    return preg_replace_callback('/\{\{\s*(?:(color|var|dynamic):)?([A-Za-z0-9_\-]+)(?:\|([^}]*))?\s*\}\}/', static function ($m) {
        $kind = $m[1] !== '' ? $m[1] : (str_starts_with($m[2], 'gcid-') ? 'color' : (str_starts_with($m[2], 'gvid-') ? 'var' : 'dynamic'));
        if ($kind === 'color') {
            return nibwp_dp_color_ref($m[2]);
        }
        if ($kind === 'var') {
            return nibwp_dp_var_ref($m[2]);
        }
        $settings = [];
        foreach (array_filter(explode('|', (string) ($m[3] ?? ''))) as $pair) {
            [$k, $val] = array_pad(explode('=', $pair, 2), 2, '');
            $settings[trim($k)] = trim($val);
        }

        return nibwp_dp_dynamic_ref($m[2], $settings);
    }, $v);
}

/**
 * Loop settings in plain words → Divi's loop attrs.
 *
 * @param array{post_type?:string|array,type?:string,per_page?:int,offset?:int,order_by?:string,order?:string,exclude_current?:bool,ignore_sticky?:bool,terms?:array,meta_key?:string,meta_value?:string} $loop
 */
function nibwp_dp_loop_attrs(array $loop): array
{
    if (isset($loop['desktop'])) {
        return $loop;
    }
    $types = (array) ($loop['post_type'] ?? ['post']);
    $value = [
        'enable' => 'on',
        'queryType' => (string) ($loop['type'] ?? 'post_types'),
        'subTypes' => array_map(static function ($t) {
            $obj = post_type_exists((string) $t) ? get_post_type_object((string) $t) : null;

            return ['value' => (string) $t, 'label' => $obj ? (string) $obj->labels->name : (string) $t];
        }, $types),
        'postPerPage' => (string) (int) ($loop['per_page'] ?? 6),
        'postOffset' => (string) (int) ($loop['offset'] ?? 0),
        'orderBy' => (string) ($loop['order_by'] ?? 'date'),
        // Divi reads "descending"; anything else, "DESC" included, is ascending.
        'order' => in_array(strtolower((string) ($loop['order'] ?? 'desc')), ['asc', 'ascending'], true) ? 'ascending' : 'descending',
        'excludeCurrentPost' => !empty($loop['exclude_current']) ? 'on' : 'off',
        'ignoreStickyPosts' => !empty($loop['ignore_sticky']) ? 'on' : 'off',
    ];
    if (!empty($loop['terms'])) {
        $value['includePostWithSpecificTerms'] = array_values((array) $loop['terms']);
    }
    if (!empty($loop['meta_key'])) {
        $value['metaQuery'] = [['metaKey' => (string) $loop['meta_key'], 'metaValue' => (string) ($loop['meta_value'] ?? ''), 'compare' => (string) ($loop['compare'] ?? '=')]];
    }
    if (!empty($loop['loop_id'])) {
        $value['loopId'] = (string) $loop['loop_id'];
    }

    return ['desktop' => ['value' => $value]];
}

/**
 * Spec → Divi 5 root blocks.
 *
 * @param array<int, array> $spec
 * @param array{post_id?:int, issues?:array} $ctx issues collects soft problems
 * @return array|WP_Error
 */
function nibwp_dp_from_spec(array $spec, array &$ctx = [], ?string $parent = null)
{
    $out = [];
    foreach ($spec as $i => $node) {
        if (is_string($node)) {
            $node = str_contains($node, '<!-- wp:') ? ['blocks' => $node] : ['shortcode' => $node];
        }
        if (!is_array($node)) {
            return nibwp_dp_err('bad_node', sprintf('Node %d is not an object.', $i));
        }
        // Whole fragments: raw Divi 5 markup, a Divi 4 shortcode, or a Library item.
        if (!empty($node['blocks'])) {
            array_push($out, ...nibwp_dp_parse((string) $node['blocks']));
            continue;
        }
        if (!empty($node['shortcode'])) {
            $conv = nibwp_dp_convert_shortcode((string) $node['shortcode'], (int) ($ctx['post_id'] ?? 0));
            if (is_wp_error($conv)) {
                return $conv;
            }
            $conv = nibwp_dp_unwrap_for($conv, $parent);
            array_push($out, ...$conv);
            continue;
        }
        if (!empty($node['library'])) {
            $item = get_post((int) $node['library']);
            if (!$item || $item->post_type !== 'et_pb_layout') {
                return nibwp_dp_err('library_not_found', sprintf('Library item %d does not exist.', (int) $node['library']));
            }
            $lib = nibwp_dp_engine_of($item->post_content) === 'divi4'
                ? nibwp_dp_convert_shortcode($item->post_content)
                : nibwp_dp_parse($item->post_content);
            if (is_wp_error($lib)) {
                return $lib;
            }
            array_push($out, ...nibwp_dp_unwrap_for($lib, $parent));
            continue;
        }

        $raw = (string) ($node['module'] ?? ($node['type'] ?? ''));
        $name = nibwp_dp_module_name($raw);
        if ($name === null) {
            return nibwp_dp_err('unknown_module', sprintf('No Divi module called "%s" on this site. List them with nibwp/divi-pro-modules.', $raw));
        }

        // 1. Divi 4 terms, converted by Divi.
        $attrs = [];
        $sc = nibwp_dp_node_shortcode($name, $node);
        if ($sc !== null) {
            $conv = nibwp_dp_convert_shortcode($sc, (int) ($ctx['post_id'] ?? 0));
            if (is_wp_error($conv)) {
                return $conv;
            }
            $hit = nibwp_dp_first($conv, $name);
            if ($hit === null) {
                $ctx['issues'][] = sprintf('%s: Divi did not convert the shortcode settings; they were left out.', nibwp_dp_short($name));
            } else {
                // Tokens travel through the shortcode as plain text; make them dynamic content here.
                $attrs = nibwp_dp_tokens((array) $hit['attrs']);
                // Child modules converted along with the parent (accordion items, tabs…).
                if (empty($node['children']) && !empty($hit['innerBlocks']) && !nibwp_dp_structural($name)) {
                    $node['_converted_children'] = $hit['innerBlocks'];
                }
            }
        }
        // 2. Native Divi 5 attributes.
        if (!empty($node['attrs']) && is_array($node['attrs'])) {
            $attrs = nibwp_dp_merge($attrs, nibwp_dp_normalize_attrs($name, nibwp_dp_tokens($node['attrs'])));
        }
        // 3. One setting at a time.
        if (!empty($node['set']) && is_array($node['set'])) {
            $attrs = nibwp_dp_apply_set($name, $attrs, nibwp_dp_tokens($node['set']));
            if (is_wp_error($attrs)) {
                return $attrs;
            }
        }
        if (!empty($node['label'])) {
            nibwp_dp_set($attrs, 'module.meta.adminLabel', ['desktop' => ['value' => (string) $node['label']]]);
        }
        if (!empty($node['preset'])) {
            $attrs['modulePreset'] = is_array($node['preset']) ? array_values($node['preset']) : (string) $node['preset'];
        }
        if (!empty($node['group_preset']) && is_array($node['group_preset'])) {
            $attrs['groupPreset'] = $node['group_preset'];
        }
        if (!empty($node['loop']) && is_array($node['loop'])) {
            nibwp_dp_set($attrs, 'module.advanced.loop', nibwp_dp_loop_attrs($node['loop']));
        }
        if ($name === 'divi/row' || $name === 'divi/row-inner') {
            $cols = (string) ($node['columns'] ?? '');
            if ($cols !== '') {
                nibwp_dp_set($attrs, 'module.advanced.columnStructure', ['desktop' => ['value' => $cols]]);
            }
        }
        $attrs['builderVersion'] = nibwp_dp_version();

        // Children.
        $kids = [];
        if (!empty($node['children']) && is_array($node['children'])) {
            $kids = nibwp_dp_from_spec($node['children'], $ctx, $name);
            if (is_wp_error($kids)) {
                return $kids;
            }
        } elseif (!empty($node['_converted_children'])) {
            $kids = (array) $node['_converted_children'];
        }
        $kids = nibwp_dp_autowrap($name, $kids, $node);
        $out[] = nibwp_dp_block($name, $attrs, $kids);
    }

    return $out;
}

/**
 * Fill in the scaffolding people leave out: a section of modules gets a row and
 * a column; a row's columns get the type the row's structure gives them.
 */
function nibwp_dp_autowrap(string $name, array $kids, array $node): array
{
    $isRow = static fn($b) => in_array($b['blockName'] ?? '', ['divi/row', 'divi/row-inner'], true);
    $isCol = static fn($b) => in_array($b['blockName'] ?? '', ['divi/column', 'divi/column-inner'], true);
    $v = nibwp_dp_version();

    if ($name === 'divi/section' && $kids !== [] && !$isRow($kids[0]) && !str_starts_with((string) ($kids[0]['blockName'] ?? ''), 'divi/fullwidth-')) {
        $col = nibwp_dp_block('divi/column', ['module' => ['advanced' => ['type' => ['desktop' => ['value' => '4_4']]]], 'builderVersion' => $v], $kids);
        $kids = [nibwp_dp_block('divi/row', ['builderVersion' => $v], [$col])];
    }
    if (($name === 'divi/row' || $name === 'divi/row-inner') && $kids !== []) {
        $colName = $name === 'divi/row-inner' ? 'divi/column-inner' : 'divi/column';
        if (!$isCol($kids[0])) {
            $kids = [nibwp_dp_block($colName, ['module' => ['advanced' => ['type' => ['desktop' => ['value' => '4_4']]]], 'builderVersion' => $v], $kids)];
        }
        $structure = (string) ($node['columns'] ?? '');
        $types = $structure !== '' ? explode(',', $structure) : [];
        foreach ($kids as $i => $k) {
            if ($isCol($k) && nibwp_dp_get((array) $k['attrs'], 'module.advanced.type') === null) {
                $type = $types[$i] ?? nibwp_dp_even_column(count($kids));
                nibwp_dp_set($kids[$i]['attrs'], 'module.advanced.type', ['desktop' => ['value' => $type]]);
            }
        }
    }

    return $kids;
}

function nibwp_dp_even_column(int $n): string
{
    return [1 => '4_4', 2 => '1_2', 3 => '1_3', 4 => '1_4', 5 => '1_5', 6 => '1_6'][$n] ?? '1_4';
}

/**
 * A converted fragment comes back wrapped in a section/row/column. Keep only
 * what fits where it is going: rows into a section, modules into a column.
 */
function nibwp_dp_unwrap_for(array $blocks, ?string $parent): array
{
    $want = match (true) {
        $parent === null => 'divi/section',
        $parent === 'divi/section' => 'divi/row',
        in_array($parent, ['divi/row', 'divi/row-inner'], true) => 'divi/column',
        default => null,
    };
    $collect = static function (array $bs) use (&$collect, $want, $parent) {
        $out = [];
        foreach ($bs as $b) {
            $n = (string) ($b['blockName'] ?? '');
            if ($want !== null && $n === $want) {
                $out[] = $b;
            } elseif ($want === null && !nibwp_dp_structural($n) && $n !== '') {
                $out[] = $b;
            } elseif ($n !== '' && !empty($b['innerBlocks'])) {
                array_push($out, ...$collect((array) $b['innerBlocks']));
            }
        }

        return $out;
    };
    if ($parent === null) {
        return $blocks;
    }
    $found = $collect($blocks);

    return $found !== [] ? $found : $blocks;
}
