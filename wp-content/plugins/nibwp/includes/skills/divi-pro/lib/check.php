<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Divi Pro — validate, score, prove it renders, and audit.
 *
 * The validator checks structure and setting paths against Divi's live module
 * registry; the render check then asks Divi itself to draw the result, because
 * a validator built on our idea of Divi agrees with that idea all the way to a
 * broken page.
 */

/**
 * @return array{passed:bool, failed:array, warnings:array, element_count:int, modules:array<string,int>}
 */
function nibwp_dp_validate(array $roots): array
{
    $mods = nibwp_dp_modules();
    $failed = [];
    $warnings = [];
    $count = 0;
    $used = [];
    $h1 = 0;
    $ids = [];

    $walk = static function (array $blocks, ?string $parent, string $prefix) use (&$walk, $mods, &$failed, &$warnings, &$count, &$used, &$h1, &$ids) {
        foreach ($blocks as $i => $b) {
            $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
            $name = (string) ($b['blockName'] ?? '');
            if ($name === '') {
                $warnings[] = ['path' => $path, 'issue' => 'raw_html', 'fix' => 'Loose HTML outside any module. Put it in a Text or Code module so it can be edited in Divi.'];
                continue;
            }
            $count++;
            $used[$name] = ($used[$name] ?? 0) + 1;
            $meta = $mods[$name] ?? null;
            if ($meta === null) {
                $failed[] = ['path' => $path, 'issue' => 'unknown_module', 'module' => $name, 'fix' => 'Not a module on this site. Use one from nibwp/divi-pro-modules.'];
                continue;
            }
            $attrs = (array) ($b['attrs'] ?? []);
            $short = nibwp_dp_short($name);

            // Where it may sit.
            $ok = match ($name) {
                'divi/section' => $parent === null,
                'divi/row' => $parent === 'divi/section',
                'divi/column' => $parent === 'divi/row',
                'divi/row-inner' => in_array($parent, ['divi/column'], true),
                'divi/column-inner' => $parent === 'divi/row-inner',
                default => true,
            };
            if (!$ok) {
                $failed[] = ['path' => $path, 'issue' => 'wrong_parent', 'module' => $short, 'parent' => $parent === null ? 'page' : nibwp_dp_short($parent), 'fix' => 'Pages hold sections; sections hold rows; rows hold columns; columns hold modules.'];
            }
            if ($parent === null && $name !== 'divi/section') {
                $failed[] = ['path' => $path, 'issue' => 'not_in_section', 'module' => $short, 'fix' => 'Top-level items must be sections. Wrap it in a section (rows and columns are added for you).'];
            }
            if (!nibwp_dp_structural($name) && in_array($parent, ['divi/section', 'divi/row', 'divi/row-inner'], true) && !str_starts_with($name, 'divi/fullwidth-')) {
                $failed[] = ['path' => $path, 'issue' => 'module_outside_column', 'module' => $short, 'fix' => 'Modules go inside a column.'];
            }
            $parentMeta = $parent !== null ? ($mods[$parent] ?? []) : [];
            if ($parentMeta !== [] && !empty($parentMeta['childrenName']) && empty($parentMeta['allowAllElements'])
                && !in_array($name, (array) $parentMeta['childrenName'], true)) {
                $failed[] = ['path' => $path, 'issue' => 'not_allowed_child', 'module' => $short, 'fix' => sprintf('%s only takes %s.', nibwp_dp_short((string) $parent), implode(', ', array_map('nibwp_dp_short', (array) $parentMeta['childrenName'])))];
            }

            // Settings that exist.
            if (empty($meta['third_party'])) {
                $known = array_keys((array) ($meta['attributes'] ?? []));
                foreach (array_keys($attrs) as $top) {
                    if (in_array($top, ['builderVersion', 'modulePreset', 'groupPreset', 'css', 'localAttrsMap', 'themeBuilderArea', 'blockId', 'globalModule'], true)) {
                        continue;
                    }
                    if (!in_array($top, $known, true) && $top !== 'module') {
                        $failed[] = ['path' => $path, 'issue' => 'unknown_attribute', 'module' => $short, 'attribute' => (string) $top, 'fix' => sprintf('%s has no "%s". It has: %s.', $short, $top, implode(', ', $known))];
                    }
                }
            }
            foreach (nibwp_dp_flatten($attrs, 12) as $flat => $_v) {
                if (preg_match('/^(.*?)\.(desktop|widescreen|ultraWide|tabletWide|tablet|phoneWide|phone)\.([a-zA-Z]+)/', $flat, $m) && !in_array($m[3], NIBWP_DP_STATES, true)) {
                    $failed[] = ['path' => $path, 'issue' => 'bad_breakpoint_state', 'module' => $short, 'setting' => $m[1], 'fix' => sprintf('Under a breakpoint the key must be value, hover or sticky, not "%s".', $m[3])];
                    break;
                }
            }

            // Content that has to be there to render.
            $text = nibwp_dp_text($b);
            if (in_array($name, ['divi/heading', 'divi/text', 'divi/button'], true) && $text === '' && !nibwp_dp_has_dynamic($attrs)) {
                $warnings[] = ['path' => $path, 'issue' => 'empty', 'module' => $short, 'fix' => 'Renders nothing visible. Give it text or remove it.'];
            }
            if ($name === 'divi/button') {
                $url = nibwp_dp_get($attrs, 'button.innerContent.desktop.value.linkUrl');
                if ($url === null || $url === '' || $url === '#') {
                    $warnings[] = ['path' => $path, 'issue' => 'button_no_link', 'fix' => 'Set where the button goes.'];
                }
            }
            if ($name === 'divi/image') {
                $src = (string) (nibwp_dp_get($attrs, 'image.innerContent.desktop.value.src') ?? '');
                if ($src === '' && !nibwp_dp_has_dynamic($attrs)) {
                    $failed[] = ['path' => $path, 'issue' => 'image_no_src', 'fix' => 'Images need a src. Sideload it first (sideload:true does it for you).'];
                } elseif ($src !== '' && !nibwp_dp_is_local_url($src) && !str_contains($src, '$variable(')) {
                    $warnings[] = ['path' => $path, 'issue' => 'hotlinked_image', 'src' => $src, 'fix' => 'Hotlinked from another site. Pass sideload:true to copy it into the Media Library.'];
                }
                if (!str_contains(wp_json_encode($attrs), '"name":"alt"') && !nibwp_dp_get($attrs, 'image.innerContent.desktop.value.alt')) {
                    $warnings[] = ['path' => $path, 'issue' => 'missing_alt', 'fix' => 'Add alt text (alt shorthand) for screen readers and search.'];
                }
            }
            if ($name === 'divi/heading') {
                $level = (string) (nibwp_dp_get($attrs, 'title.decoration.font.font.desktop.value.headingLevel') ?? 'h1');
                if ($level === 'h1') {
                    $h1++;
                }
            }
            $bid = (string) ($attrs['blockId'] ?? '');
            if ($bid !== '') {
                if (isset($ids[$bid])) {
                    $failed[] = ['path' => $path, 'issue' => 'duplicate_block_id', 'fix' => 'Two modules share one blockId. Drop blockId; Divi assigns them.'];
                }
                $ids[$bid] = true;
            }
            $walk((array) ($b['innerBlocks'] ?? []), $name, $path);
        }
    };
    $walk($roots, null, '');

    if ($h1 > 1) {
        $warnings[] = ['path' => '', 'issue' => 'multiple_h1', 'count' => $h1, 'fix' => 'One h1 per page; use level:"h2" for the rest.'];
    }
    if ($count === 0) {
        $failed[] = ['path' => '', 'issue' => 'empty_layout', 'fix' => 'The layout has no modules.'];
    }

    return [
        'passed' => $failed === [],
        'failed' => $failed,
        'warnings' => $warnings,
        'element_count' => $count,
        'modules' => array_combine(array_map('nibwp_dp_short', array_keys($used)), array_values($used)),
    ];
}

function nibwp_dp_has_dynamic(array $attrs): bool
{
    return str_contains(wp_json_encode($attrs), '$variable(');
}

function nibwp_dp_is_local_url(string $url): bool
{
    if ($url === '' || str_starts_with($url, '/') && !str_starts_with($url, '//')) {
        return true;
    }
    $host = (string) wp_parse_url($url, PHP_URL_HOST);

    return $host !== '' && $host === (string) wp_parse_url(home_url(), PHP_URL_HOST);
}

/** 0–100 with a grade, from problems found and design-system use. */
function nibwp_dp_score(array $roots, array $validation): array
{
    $json = wp_json_encode($roots);
    $score = 100 - 20 * count($validation['failed']) - 3 * count($validation['warnings']);
    $bonus = [];
    if (preg_match('/"(tablet|phone)":\{"value"/', (string) $json)) {
        $bonus[] = 'responsive';
    } else {
        $score -= 8;
    }
    if (str_contains((string) $json, 'gcid-') || str_contains((string) $json, 'gvid-')) {
        $bonus[] = 'design_system';
    } elseif (preg_match('/"color":"#[0-9a-fA-F]{3,8}"/', (string) $json)) {
        $score -= 5;
    }
    if (str_contains((string) $json, '"modulePreset"')) {
        $bonus[] = 'presets';
    }
    $score = max(0, min(100, $score));

    return [
        'score' => $score,
        'grade' => $score >= 90 ? 'A' : ($score >= 80 ? 'B' : ($score >= 65 ? 'C' : ($score >= 50 ? 'D' : 'F'))),
        'strengths' => $bonus,
    ];
}

/** What has to appear once Divi renders it: the texts, and each core module's wrapper class. */
function nibwp_dp_render_expectations(array $roots): array
{
    $text = [];
    $markup = [];
    $mods = nibwp_dp_modules();
    $walk = static function (array $blocks) use (&$walk, &$text, &$markup, $mods) {
        foreach ($blocks as $b) {
            $name = (string) ($b['blockName'] ?? '');
            $attrs = (array) ($b['attrs'] ?? []);
            $loopOn = ($attrs['module']['advanced']['loop']['desktop']['value']['enable'] ?? '') === 'on';
            $hidden = str_contains(wp_json_encode($attrs['module']['decoration']['disabledOn'] ?? []), '"on"');
            if (!$loopOn && !$hidden && !nibwp_dp_has_dynamic($attrs)) {
                foreach (nibwp_dp_texts($b) as $t) {
                    if (count($text) < 16) {
                        $text[] = mb_substr($t, 0, 40);
                    }
                }
                $class = (string) ($mods[$name]['moduleClassName'] ?? '');
                if ($class !== '' && !nibwp_dp_structural($name) && count($markup) < 12) {
                    $markup[$class] = $class;
                }
            }
            if (!$loopOn) {
                $walk((array) ($b['innerBlocks'] ?? []));
            }
        }
    };
    $walk($roots);
    if ($roots !== []) {
        $markup['et_pb_section'] = 'et_pb_section';
    }

    return ['expect_text' => $text, 'expect_markup' => array_values($markup)];
}

/** Render through Divi; null when there is nothing to check. */
function nibwp_dp_render_check(array $roots): ?array
{
    if (!function_exists('nibwp_render_check')) {
        return null;
    }
    $expect = nibwp_dp_render_expectations($roots);
    if ($expect['expect_text'] === [] && $expect['expect_markup'] === []) {
        return null;
    }

    return nibwp_render_check([
        'builder' => 'divi',
        'content' => nibwp_dp_serialize($roots),
        'meta' => ['_et_pb_use_builder' => 'on'],
    ] + $expect);
}

/* ---------------------------------------------------------------- audit -- */

/**
 * Problems a Divi designer would flag, with the safe ones fixable.
 *
 * @return array{issues: array, fixed: int, roots: array}
 */
function nibwp_dp_audit(array $roots, bool $fix = false): array
{
    $validation = nibwp_dp_validate($roots);
    $issues = array_merge(
        array_map(static fn($f) => $f + ['severity' => 'error'], $validation['failed']),
        array_map(static fn($w) => $w + ['severity' => 'warning'], $validation['warnings'])
    );
    $fixed = 0;

    // Hard-coded colors that already exist as global colors.
    $globals = [];
    foreach (nibwp_dp_design_system(false)['colors'] as $c) {
        if ($c['color'] !== '' && $c['status'] === 'active') {
            $globals[strtolower($c['color'])] = $c['id'];
        }
    }
    $hard = [];
    $swap = static function ($v) use (&$swap, $globals, &$hard, $fix, &$fixed) {
        if (is_array($v)) {
            foreach ($v as $k => $inner) {
                $v[$k] = $swap($inner);
            }

            return $v;
        }
        if (is_string($v) && preg_match('/^#[0-9a-fA-F]{3}(?:[0-9a-fA-F]{3})?$/', $v)) {
            $hex = strtolower($v);
            if (strlen($hex) === 4) {
                $hex = '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
            }
            $hard[$hex] = ($hard[$hex] ?? 0) + 1;
            if ($fix && isset($globals[$hex])) {
                $fixed++;

                return nibwp_dp_color_ref($globals[$hex]);
            }
        }

        return $v;
    };
    $walk = static function (array $blocks) use (&$walk, $swap) {
        foreach ($blocks as $i => $b) {
            if (!empty($b['attrs'])) {
                $blocks[$i]['attrs'] = $swap((array) $b['attrs']);
            }
            if (!empty($b['innerBlocks'])) {
                $blocks[$i]['innerBlocks'] = $walk((array) $b['innerBlocks']);
            }
        }

        return $blocks;
    };
    $roots = $walk($roots);
    foreach ($hard as $hex => $n) {
        $issues[] = isset($globals[$hex]) && !$fix
            ? ['severity' => 'suggestion', 'issue' => 'color_matches_global', 'color' => $hex, 'uses' => $n, 'global' => $globals[$hex], 'fix' => 'Run with fix:true to point these at the global color, so a palette change updates them.']
            : (!isset($globals[$hex]) && $n >= 3 ? ['severity' => 'suggestion', 'issue' => 'repeated_color', 'color' => $hex, 'uses' => $n, 'fix' => 'Used often: make it a global color (nibwp/divi-pro-design-system action:"set_color") and reference it.'] : null);
    }
    $issues = array_values(array_filter($issues));

    // Styling repeated module after module is what presets are for.
    $styles = [];
    $collect = static function (array $blocks) use (&$collect, &$styles) {
        foreach ($blocks as $b) {
            $name = (string) ($b['blockName'] ?? '');
            $deco = [];
            foreach ((array) ($b['attrs'] ?? []) as $attr => $v) {
                if (is_array($v) && isset($v['decoration'])) {
                    $deco[$attr] = $v['decoration'];
                }
            }
            if ($name !== '' && !nibwp_dp_structural($name) && $deco !== [] && empty($b['attrs']['modulePreset'])) {
                $key = $name . md5((string) wp_json_encode($deco));
                $styles[$key] = ['module' => nibwp_dp_short($name), 'n' => ($styles[$key]['n'] ?? 0) + 1];
            }
            $collect((array) ($b['innerBlocks'] ?? []));
        }
    };
    $collect($roots);
    foreach ($styles as $s) {
        if ($s['n'] >= 3) {
            $issues[] = ['severity' => 'suggestion', 'issue' => 'repeated_styling', 'module' => $s['module'], 'uses' => $s['n'], 'fix' => 'Same styling on several modules: save it as a preset (nibwp/divi-pro-presets action:"from_module") and apply it.'];
        }
    }

    return ['issues' => $issues, 'fixed' => $fixed, 'roots' => $roots];
}
