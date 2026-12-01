<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Divi Pro — work on what is already there: read any Divi layout by path, edit
 * it surgically (one setting, one text, one module) without rebuilding, convert
 * Divi 4 pages to Divi 5, and audit pages or the whole site.
 */

require_once __DIR__ . '/../lib/core.php';
require_once __DIR__ . '/../lib/tree.php';
require_once __DIR__ . '/../lib/check.php';
require_once __DIR__ . '/../lib/store.php';

nibwp_dp_ability(
    'get-layout',
    'Divi Pro — read a layout',
    'Read any Divi layout (page, post, Library item, Theme Builder header/body/footer) as a tree: each module with its path, label, text, preset and loop. Paths are what nibwp/divi-pro-edit takes. Pass path to get that one module with all its settings.',
    [
        'post_id' => ['type' => 'integer'],
        'path' => ['type' => 'string', 'description' => 'One module, with full attrs.'],
        'find' => ['type' => 'object', 'description' => '{module?, label?, text?}: list matching paths.'],
        'depth' => ['type' => 'integer', 'default' => 8],
    ],
    ['post_id'],
    static function (array $in): array|WP_Error {
        $loaded = nibwp_dp_load((int) $in['post_id']);
        if (is_wp_error($loaded)) {
            return $loaded;
        }
        $base = [
            'post_id' => (int) $loaded['post']->ID,
            'title' => $loaded['post']->post_title,
            'post_type' => $loaded['post']->post_type,
            'engine' => $loaded['engine'],
        ] + nibwp_dp_urls((int) $loaded['post']->ID);
        if ($loaded['engine'] === 'divi4') {
            return $base + ['note' => 'Divi 4 content. Convert it with nibwp/divi-pro-convert-d4 to read and edit it here.'];
        }
        if (isset($in['path']) && (string) $in['path'] !== '') {
            $b = nibwp_dp_at($loaded['roots'], (string) $in['path']);
            if ($b === null) {
                return nibwp_dp_err('path_not_found', sprintf('Nothing at %s.', (string) $in['path']));
            }

            return $base + [
                'path' => (string) $in['path'],
                'module' => nibwp_dp_short((string) $b['blockName']),
                'attrs' => $b['attrs'],
                'children' => nibwp_dp_outline((array) $b['innerBlocks'], 2),
            ];
        }
        if (!empty($in['find']) && is_array($in['find'])) {
            return $base + ['matches' => nibwp_dp_find($loaded['roots'], $in['find'])];
        }

        return $base + ['tree' => nibwp_dp_outline($loaded['roots'], max(1, (int) ($in['depth'] ?? 8)))];
    },
    ['readonly' => true, 'idempotent' => true]
);

/**
 * Resolve where an op points: an explicit path, or the first module matching.
 */
function nibwp_dp_op_path(array $roots, array $op): string|WP_Error
{
    if (isset($op['path']) && (string) $op['path'] !== '') {
        return (string) $op['path'];
    }
    if (!empty($op['match']) && is_array($op['match'])) {
        $hits = nibwp_dp_find($roots, $op['match']);
        if ($hits === []) {
            return nibwp_dp_err('no_match', 'Nothing matches ' . wp_json_encode($op['match']) . '.');
        }

        return $hits[(int) ($op['nth'] ?? 0)] ?? $hits[0];
    }

    return nibwp_dp_err('path_required', sprintf('Op "%s" needs path or match.', (string) ($op['op'] ?? '')));
}

/** Settings from an op (d4, shorthands, attrs, set, label, preset, loop) merged into one block. */
function nibwp_dp_op_settings(array $block, array $op): array|WP_Error
{
    $name = (string) $block['blockName'];
    $node = ['module' => $name] + array_intersect_key($op, array_flip(['d4', 'content', 'text', 'title', 'level', 'url', 'src', 'alt', 'icon', 'number', 'subhead', 'author', 'job_title', 'company', 'portrait', 'button_text', 'button_url', 'new_tab', 'attrs', 'set', 'label', 'preset', 'group_preset', 'loop', 'columns']));
    $ctx = [];
    $built = nibwp_dp_from_spec([$node], $ctx);
    if (is_wp_error($built)) {
        return $built;
    }
    $fresh = (array) $built[0]['attrs'];
    // Divi's converter adds its own defaults (display:block…); keep what the page already had for those.
    unset($fresh['builderVersion']);
    $block['attrs'] = nibwp_dp_merge((array) $block['attrs'], $fresh);

    return $block;
}

function nibwp_dp_apply_op(array $roots, array $op, int $post_id): array|WP_Error
{
    $kind = (string) ($op['op'] ?? 'set');

    if ($kind === 'find_replace') {
        $find = (string) ($op['find'] ?? '');
        if ($find === '') {
            return nibwp_dp_err('find_required', 'find_replace needs find.');
        }
        $repl = (string) ($op['replace'] ?? '');
        $n = 0;
        $walk = static function (array $blocks) use (&$walk, $find, $repl, &$n) {
            foreach ($blocks as $i => $b) {
                foreach (nibwp_dp_content_paths((string) ($b['blockName'] ?? '')) as $p) {
                    $v = nibwp_dp_get((array) $b['attrs'], $p);
                    if ($v !== null) {
                        $json = (string) wp_json_encode($v);
                        $count = substr_count($json, trim((string) wp_json_encode($find), '"'));
                        if ($count > 0) {
                            $n += $count;
                            nibwp_dp_set($blocks[$i]['attrs'], $p, json_decode(str_replace(trim((string) wp_json_encode($find), '"'), trim((string) wp_json_encode($repl), '"'), $json), true));
                        }
                    }
                }
                if (!empty($b['innerBlocks'])) {
                    $blocks[$i]['innerBlocks'] = $walk((array) $b['innerBlocks']);
                }
            }

            return $blocks;
        };
        $roots = $walk($roots);

        return $n === 0 ? nibwp_dp_err('not_found', sprintf('"%s" is not in this layout’s text.', $find)) : $roots;
    }

    if ($kind === 'style_all') {
        $name = nibwp_dp_module_name((string) ($op['module'] ?? ''));
        if ($name === null) {
            return nibwp_dp_err('unknown_module', 'style_all needs a module name.');
        }
        foreach (array_reverse(nibwp_dp_find($roots, ['module' => $name])) as $p) {
            $roots = nibwp_dp_with_parent($roots, $p, static function (array $s, int $i) use ($op) {
                $b = nibwp_dp_op_settings($s[$i], $op);
                if (!is_wp_error($b)) {
                    $s[$i] = $b;
                }

                return $s;
            });
            if (is_wp_error($roots)) {
                return $roots;
            }
        }

        return $roots;
    }

    if ($kind === 'insert') {
        $ctx = ['post_id' => $post_id];
        $new = nibwp_dp_from_spec((array) ($op['layout'] ?? (isset($op['node']) ? [$op['node']] : [])), $ctx);
        if (is_wp_error($new)) {
            return $new;
        }

        return nibwp_dp_place($roots, $new, (string) ($op['position'] ?? 'append'));
    }

    $path = nibwp_dp_op_path($roots, $op);
    if (is_wp_error($path)) {
        return $path;
    }
    $block = nibwp_dp_at($roots, $path);
    if ($block === null) {
        return nibwp_dp_err('path_not_found', sprintf('Nothing at %s.', $path));
    }

    switch ($kind) {
        case 'set':
            return nibwp_dp_with_parent($roots, $path, static function (array $s, int $i) use ($op) {
                $b = nibwp_dp_op_settings($s[$i], $op);

                return is_wp_error($b) ? $b : array_replace($s, [$i => $b]);
            });
        case 'unset':
            return nibwp_dp_with_parent($roots, $path, static function (array $s, int $i) use ($op) {
                foreach ((array) ($op['paths'] ?? []) as $p) {
                    $segs = explode('.', (string) $p);
                    $last = array_pop($segs);
                    $parent = $segs === [] ? $s[$i]['attrs'] : nibwp_dp_get((array) $s[$i]['attrs'], implode('.', $segs));
                    if (is_array($parent)) {
                        unset($parent[$last]);
                        if ($segs === []) {
                            $s[$i]['attrs'] = $parent;
                        } else {
                            nibwp_dp_set($s[$i]['attrs'], implode('.', $segs), $parent);
                        }
                    }
                }

                return $s;
            });
        case 'delete':
            return nibwp_dp_with_parent($roots, $path, static function (array $s, int $i) {
                array_splice($s, $i, 1);

                return $s;
            });
        case 'duplicate':
            return nibwp_dp_with_parent($roots, $path, static function (array $s, int $i) {
                array_splice($s, $i + 1, 0, [$s[$i]]);

                return $s;
            });
        case 'replace':
            $ctx = ['post_id' => $post_id];
            $new = nibwp_dp_from_spec(isset($op['node']) ? [$op['node']] : (array) ($op['layout'] ?? []), $ctx);
            if (is_wp_error($new)) {
                return $new;
            }

            return nibwp_dp_with_parent($roots, $path, static function (array $s, int $i) use ($new) {
                array_splice($s, $i, 1, $new);

                return $s;
            });
        case 'move':
            $to = (string) ($op['to'] ?? '');
            // Mark, copy to the destination, then drop the marked original, so
            // paths shifting under the move cannot pick the wrong block.
            $marked = nibwp_dp_with_parent($roots, $path, static function (array $s, int $i) {
                $s[$i]['attrs']['__nibwp_move'] = true;

                return $s;
            });
            if (is_wp_error($marked)) {
                return $marked;
            }
            $copy = $block;
            $placed = nibwp_dp_place($marked, [$copy], $to);
            if (is_wp_error($placed)) {
                return $placed;
            }
            $drop = static function (array $blocks) use (&$drop) {
                $out = [];
                foreach ($blocks as $b) {
                    if (!empty($b['attrs']['__nibwp_move'])) {
                        continue;
                    }
                    if (!empty($b['innerBlocks'])) {
                        $b['innerBlocks'] = $drop((array) $b['innerBlocks']);
                        $b['innerContent'] = array_fill(0, count($b['innerBlocks']), null);
                    }
                    $out[] = $b;
                }

                return $out;
            };

            return $drop($placed);
    }

    return nibwp_dp_err('bad_op', sprintf('Unknown op "%s". Use set, unset, insert, replace, move, duplicate, delete, find_replace or style_all.', $kind));
}

nibwp_dp_ability(
    'edit',
    'Divi Pro — edit a layout',
    'Change an existing Divi layout without rebuilding it. Ops run in order: set (settings/text of one module), unset, insert, replace, move, duplicate, delete, find_replace (text everywhere), style_all (same settings on every module of a type). Point at modules by path (nibwp/divi-pro-get-layout) or match {module,label,text}. Validated and render-checked before it saves; History can undo it.',
    [
        'post_id' => ['type' => 'integer'],
        'ops' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'e.g. [{"op":"set","path":"0.0.0.1","text":"New headline","set":{"title.decoration.font.font@phone":{"size":"32px"}}}, {"op":"insert","position":"after:0","node":{"module":"section","children":[…]}}]'],
        'dry_run' => ['type' => 'boolean', 'default' => false],
    ],
    ['post_id', 'ops'],
    static function (array $in): array|WP_Error {
        $loaded = nibwp_dp_load((int) $in['post_id']);
        if (is_wp_error($loaded)) {
            return $loaded;
        }
        if ($loaded['engine'] === 'divi4') {
            return nibwp_dp_err('divi4_content', 'Divi 4 content. Convert it first with nibwp/divi-pro-convert-d4.');
        }
        $roots = $loaded['roots'];
        foreach ((array) $in['ops'] as $n => $op) {
            $roots = nibwp_dp_apply_op($roots, (array) $op, (int) $in['post_id']);
            if (is_wp_error($roots)) {
                return nibwp_dp_err($roots->get_error_code(), sprintf('Op %d: %s', $n, $roots->get_error_message()));
            }
        }
        $validation = nibwp_dp_validate($roots);
        if (!$validation['passed']) {
            return ['success' => false, 'validation' => $validation, 'summary' => 'The edit would break the layout; nothing was saved.'];
        }
        $render = nibwp_dp_render_check($roots);
        if ($render !== null && empty($render['passed'])) {
            return ['success' => false, 'render_check' => $render, 'summary' => 'Divi does not render the result; nothing was saved.'];
        }
        if (!empty($in['dry_run'])) {
            return ['success' => true, 'dry_run' => true, 'validation' => $validation, 'tree' => nibwp_dp_outline($roots, 5)];
        }
        $saved = nibwp_dp_save_post((int) $in['post_id'], $roots);
        if (is_wp_error($saved)) {
            return $saved;
        }

        return ['success' => true, 'ops' => count((array) $in['ops']), 'warnings' => $validation['warnings'], 'tree' => nibwp_dp_outline($roots, 4)] + $saved;
    }
);

nibwp_dp_ability(
    'convert-d4',
    'Divi Pro — convert Divi 4 to Divi 5',
    'Convert a page, post, Library item or Theme Builder layout from Divi 4 shortcodes to native Divi 5 with Divi’s own converter, then validate and render-check it. The Divi 4 version stays in the revisions.',
    [
        'post_id' => ['type' => 'integer'],
        'dry_run' => ['type' => 'boolean', 'default' => false],
    ],
    ['post_id'],
    static function (array $in): array|WP_Error {
        $loaded = nibwp_dp_load((int) $in['post_id']);
        if (is_wp_error($loaded)) {
            return $loaded;
        }
        if ($loaded['engine'] !== 'divi4') {
            return ['success' => true, 'converted' => false, 'engine' => $loaded['engine'], 'summary' => 'Nothing to convert: this is not Divi 4 content.'];
        }
        $roots = nibwp_dp_convert_shortcode((string) $loaded['post']->post_content, (int) $in['post_id']);
        if (is_wp_error($roots)) {
            return $roots;
        }
        $validation = nibwp_dp_validate($roots);
        if (!empty($in['dry_run'])) {
            return ['success' => true, 'dry_run' => true, 'validation' => $validation, 'tree' => nibwp_dp_outline($roots, 4)];
        }
        $saved = nibwp_dp_save_post((int) $in['post_id'], $roots);

        return is_wp_error($saved) ? $saved : ['success' => true, 'converted' => true, 'modules' => $validation['element_count'], 'warnings' => $validation['warnings']] + $saved;
    }
);

nibwp_dp_ability(
    'audit',
    'Divi Pro — audit',
    'Check a Divi page, or every Divi page on the site, for what a Divi designer would flag: broken structure, unknown modules, Divi 4 leftovers, missing alt text, buttons with no link, several h1s, hotlinked images, hard-coded colors that already exist as global colors, styling repeated where a preset belongs. fix:true repairs the safe ones (colors → global colors) on one page.',
    [
        'post_id' => ['type' => 'integer', 'description' => 'One page; omit to audit the site.'],
        'fix' => ['type' => 'boolean', 'default' => false],
        'limit' => ['type' => 'integer', 'default' => 50],
    ],
    [],
    static function (array $in): array|WP_Error {
        if (!empty($in['post_id'])) {
            $loaded = nibwp_dp_load((int) $in['post_id']);
            if (is_wp_error($loaded)) {
                return $loaded;
            }
            if ($loaded['engine'] === 'divi4') {
                return ['post_id' => (int) $in['post_id'], 'issues' => [['severity' => 'error', 'issue' => 'divi4_content', 'fix' => 'Convert with nibwp/divi-pro-convert-d4.']]];
            }
            $audit = nibwp_dp_audit($loaded['roots'], !empty($in['fix']));
            $out = ['post_id' => (int) $in['post_id'], 'issues' => $audit['issues'], 'fixed' => $audit['fixed']];
            if (!empty($in['fix']) && $audit['fixed'] > 0) {
                $saved = nibwp_dp_save_post((int) $in['post_id'], $audit['roots']);
                $out['saved'] = !is_wp_error($saved);
            }

            return $out;
        }
        $ids = get_posts([
            'post_type' => array_merge(array_values(array_diff(get_post_types(['public' => true]), ['attachment'])), ['et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout']),
            'post_status' => ['publish', 'draft', 'private'],
            'posts_per_page' => min(200, max(1, (int) ($in['limit'] ?? 50))),
            'fields' => 'ids',
            'meta_key' => '_et_pb_use_builder',
            'meta_value' => 'on',
        ]);
        $pages = [];
        $totals = ['divi5' => 0, 'divi4' => 0, 'errors' => 0, 'warnings' => 0];
        foreach ($ids as $id) {
            $content = (string) get_post_field('post_content', (int) $id);
            $engine = nibwp_dp_engine_of($content);
            if ($engine === 'divi4') {
                $totals['divi4']++;
                $pages[] = ['post_id' => (int) $id, 'title' => get_the_title((int) $id), 'engine' => 'divi4', 'errors' => 1, 'top' => 'Divi 4 content: convert it'];
                continue;
            }
            if ($engine !== 'divi5') {
                continue;
            }
            $totals['divi5']++;
            $a = nibwp_dp_audit(nibwp_dp_parse($content));
            $err = count(array_filter($a['issues'], static fn($x) => ($x['severity'] ?? '') === 'error'));
            $warn = count($a['issues']) - $err;
            $totals['errors'] += $err;
            $totals['warnings'] += $warn;
            if ($a['issues'] !== []) {
                $pages[] = ['post_id' => (int) $id, 'title' => get_the_title((int) $id), 'engine' => 'divi5', 'errors' => $err, 'suggestions' => $warn, 'top' => (string) ($a['issues'][0]['issue'] ?? '')];
            }
        }
        usort($pages, static fn($a, $b) => ($b['errors'] <=> $a['errors']));

        return ['scanned' => count($ids), 'totals' => $totals, 'pages' => $pages, 'next' => 'Audit one page with post_id for details; fix:true repairs colors.'];
    },
    ['readonly' => false]
);
