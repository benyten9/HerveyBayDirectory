<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Divi Pro — build anything in Divi 5 from a prompt, HTML, a URL, a screenshot
 * or a design, and save it as a page, a post, a Library item or a Theme Builder
 * header/body/footer.
 *
 * The agent composes the layout (SKILL.md); this is the guardrail and writer:
 * spec → Divi 5 blocks (shorthands converted by Divi) → validate against the
 * live registry → score → render through Divi → save through Divi's routes.
 */

require_once __DIR__ . '/../lib/core.php';
require_once __DIR__ . '/../lib/tree.php';
require_once __DIR__ . '/../lib/check.php';
require_once __DIR__ . '/../lib/store.php';

function nibwp_dp_build_props(): array
{
    return [
        'layout' => [
            'type' => 'array',
            'items' => ['type' => ['object', 'string']],
            'description' => 'The layout: a list of sections. Node: {module, label?, d4?, content?, title?, text?, url?, src?, alt?, level?, icon?, attrs?, set?, preset?, loop?, columns? (rows), children?}. A node may instead be {shortcode:"[et_pb_…]"}, {blocks:"<!-- wp:divi/… -->"} or {library: id}. See SKILL.md.',
        ],
        'shortcode' => ['type' => 'string', 'description' => 'A whole layout as Divi 4 shortcodes; Divi converts it to Divi 5.'],
        'blocks' => ['type' => 'string', 'description' => 'A whole layout as Divi 5 block markup.'],
        'target' => [
            'type' => 'object',
            'description' => 'Where to save. mode: new_page | new_post | update | library | theme_builder.',
            'properties' => [
                'mode' => ['type' => 'string', 'enum' => ['new_page', 'new_post', 'update', 'library', 'theme_builder']],
                'post_id' => ['type' => 'integer'],
                'title' => ['type' => 'string'],
                'status' => ['type' => 'string', 'enum' => ['draft', 'publish', 'pending', 'private']],
                'post_type' => ['type' => 'string'],
                'position' => ['type' => 'string', 'description' => 'update: replace | append | prepend | before:<path> | after:<path> | into:<path>.'],
                'template' => ['type' => 'string', 'description' => 'new_page: "blank" for Divi’s blank page template (no header/footer).'],
                'page_layout' => ['type' => 'string', 'description' => 'et_full_width_page (default), et_no_sidebar, et_right_sidebar, et_left_sidebar.'],
                'library_type' => ['type' => 'string', 'enum' => ['layout', 'section', 'row', 'module']],
                'category' => ['type' => 'string', 'description' => 'library: new category name.'],
                'area' => ['type' => 'string', 'enum' => ['header', 'body', 'footer']],
                'template_id' => ['type' => 'integer', 'description' => 'theme_builder: template; omit for the site-wide default.'],
            ],
        ],
        'sideload' => ['type' => 'boolean', 'default' => true, 'description' => 'Copy hotlinked images into the Media Library.'],
        'source' => ['type' => 'object', 'description' => 'What it was made from, for the record: {html?, url?, image?, prompt?}.'],
        'dry_run' => ['type' => 'boolean', 'default' => false, 'description' => 'Validate, score and render-check only.'],
        '_preflight_token' => ['type' => 'string', 'description' => 'From nibwp/skill-preflight { skill_id:"divi-pro" }. Needed to save.'],
    ];
}

function nibwp_dp_build(array $in): array|WP_Error
{
    $ctx = ['post_id' => (int) ($in['target']['post_id'] ?? 0), 'issues' => []];
    if (!empty($in['blocks'])) {
        $roots = nibwp_dp_parse((string) $in['blocks']);
    } elseif (!empty($in['shortcode'])) {
        $roots = nibwp_dp_convert_shortcode((string) $in['shortcode'], $ctx['post_id']);
    } elseif (!empty($in['layout']) && is_array($in['layout'])) {
        $roots = nibwp_dp_from_spec($in['layout'], $ctx);
    } else {
        return nibwp_dp_err('empty_layout', 'Pass layout (a list of sections), shortcode or blocks.');
    }
    if (is_wp_error($roots)) {
        return $roots;
    }
    $target = (array) ($in['target'] ?? []);
    $dry = !empty($in['dry_run']);

    // Saving needs the preflight answers; a dry run does not, so the agent can
    // iterate on a layout before asking anyone anything.
    $token = (string) ($in['_preflight_token'] ?? '');
    $payload = null;
    if (!$dry) {
        if (!function_exists('nibwp_skill_preflight_consume_token')) {
            require_once __DIR__ . '/../../../abilities/skill-preflight.php';
        }
        $payload = nibwp_skill_preflight_consume_token($token, 'divi-pro', $in);
        if (is_wp_error($payload)) {
            return [
                'success' => false,
                'requires_user_input' => true,
                'next_action' => 'call_preflight',
                'question' => 'Run nibwp/skill-preflight { skill_id:"divi-pro" } first, then pass its token as _preflight_token.',
                'summary' => 'Preflight gate: ' . $payload->get_error_message(),
            ];
        }
        $answers = (array) ($payload['answers'] ?? []);
        foreach (['divi_mode' => 'mode', 'divi_title' => 'title', 'divi_post_id' => 'post_id', 'divi_status' => 'status'] as $from => $to) {
            if (empty($target[$to]) && !empty($answers[$from])) {
                $target[$to] = $to === 'post_id' ? (int) $answers[$from] : (string) $answers[$from];
            }
        }
    }

    $sideloaded = [];
    if (!$dry && ($in['sideload'] ?? true) !== false) {
        $sl = nibwp_dp_sideload($roots);
        $roots = $sl['roots'];
        $sideloaded = ['copied' => $sl['sideloaded'], 'failed' => $sl['failed']];
    }

    $validation = nibwp_dp_validate($roots);
    $score = nibwp_dp_score($roots, $validation);
    if ($ctx['issues'] !== []) {
        foreach ($ctx['issues'] as $msg) {
            $validation['warnings'][] = ['issue' => 'conversion', 'fix' => $msg];
        }
    }
    if (!$validation['passed']) {
        if ($token !== '' && function_exists('nibwp_skill_preflight_bump_attempts')) {
            nibwp_skill_preflight_bump_attempts($token);
        }

        return [
            'success' => false,
            'validation' => $validation,
            'score' => $score,
            'outline' => nibwp_dp_outline($roots, 4),
            'summary' => sprintf('%d problem(s) to fix before this can be saved.', count($validation['failed'])),
        ];
    }

    $render = nibwp_dp_render_check($roots);
    if ($render !== null && empty($render['passed'])) {
        return [
            'success' => false,
            'error' => 'render_check_failed',
            'validation' => $validation,
            'render_check' => $render,
            'outline' => nibwp_dp_outline($roots, 4),
            'summary' => function_exists('nibwp_render_check_summary') ? nibwp_render_check_summary($render) : 'Divi did not render all of it.',
            'next_steps' => ['Valid but not drawn: check the settings of the modules named in render_check.failed against nibwp/divi-pro-module-schema.'],
        ];
    }

    if ($dry) {
        return [
            'success' => true,
            'dry_run' => true,
            'validation' => $validation,
            'score' => $score,
            'render_check' => $render,
            'outline' => nibwp_dp_outline($roots, 5),
            'summary' => sprintf('Ready: %d modules, score %d (%s)%s. Send again without dry_run to save.', $validation['element_count'], $score['score'], $score['grade'], $render !== null ? ', Divi renders it' : ''),
        ];
    }

    $result = nibwp_dp_write($roots, $target);
    if (is_wp_error($result)) {
        if ($token !== '' && function_exists('nibwp_skill_preflight_bump_attempts')) {
            nibwp_skill_preflight_bump_attempts($token);
        }

        return $result;
    }
    if ($token !== '' && function_exists('nibwp_skill_preflight_clear_token')) {
        nibwp_skill_preflight_clear_token($token);
    }

    return [
        'success' => true,
        'result' => $result,
        'validation' => ['warnings' => $validation['warnings'], 'modules' => $validation['modules']],
        'score' => $score,
        'images' => $sideloaded,
        'summary' => sprintf('Saved %d Divi 5 modules (%s, score %s). Open edit_url to fine-tune in the Visual Builder.', $validation['element_count'], (string) ($result['mode'] ?? ''), $score['grade']),
        'next_steps' => array_values(array_filter([
            $validation['warnings'] !== [] ? sprintf('%d suggestion(s) in validation.warnings.', count($validation['warnings'])) : '',
            'Change parts later with nibwp/divi-pro-edit (by path), without rebuilding.',
            'nibwp/divi-pro-feedback { rating } helps the next build.',
        ])),
    ];
}

$nibwp_dp_how = 'Compose the layout agent-side (SKILL.md), check it with dry_run:true, then save with the preflight token. Shorthands and "d4" settings are converted by Divi itself, "attrs"/"set" take native Divi 5 settings (loops, dynamic data, variables, presets). Images are copied to the Media Library.';

nibwp_dp_ability('build', 'Divi Pro — build in Divi 5', 'Create anything in Divi 5 from a prompt: pages, sections, Library items, Theme Builder headers, bodies and footers. ' . $nibwp_dp_how, nibwp_dp_build_props(), [], 'nibwp_dp_build');
nibwp_dp_ability('html-to-layout', 'Divi Pro — HTML to Divi 5', 'Rebuild pasted HTML as native Divi 5 modules (not a code module). Map each part to the module that edits it best. ' . $nibwp_dp_how, nibwp_dp_build_props(), [], 'nibwp_dp_build');
nibwp_dp_ability('url-to-layout', 'Divi Pro — web page to Divi 5', 'Recreate a live web page in native Divi 5. Read the page (nibwp/divi-pro-read-page), then compose the layout. ' . $nibwp_dp_how, nibwp_dp_build_props(), [], 'nibwp_dp_build');
nibwp_dp_ability('image-to-layout', 'Divi Pro — screenshot or design to Divi 5', 'Rebuild a screenshot, mockup or Figma/Paper frame in native Divi 5: read its structure, colors and type, map colors to global colors, then compose the layout. ' . $nibwp_dp_how, nibwp_dp_build_props(), [], 'nibwp_dp_build');
unset($nibwp_dp_how);

nibwp_dp_ability(
    'read-page',
    'Divi Pro — read a web page',
    'Fetch a public web page as clean text, headings, links and images, ready to rebuild in Divi. Uses Divi’s own safe reader (no private addresses, size and rate limits).',
    [
        'url' => ['type' => 'string'],
        'max_chars' => ['type' => 'integer', 'default' => 12000],
    ],
    ['url'],
    static function (array $in): array|WP_Error {
        return nibwp_dp_rest('POST', 'outside-vb/read-web-page', ['url' => (string) $in['url'], 'maxChars' => min(20000, max(1000, (int) ($in['max_chars'] ?? 12000)))]);
    },
    ['readonly' => true, 'idempotent' => true]
);

nibwp_dp_ability(
    'preview',
    'Divi Pro — render a layout',
    'Render a layout, or a saved page, through Divi and return the HTML, so you can check what visitors will get without saving anything.',
    [
        'post_id' => ['type' => 'integer'],
        'layout' => ['type' => 'array', 'items' => ['type' => ['object', 'string']]],
        'shortcode' => ['type' => 'string'],
        'blocks' => ['type' => 'string'],
        'max_chars' => ['type' => 'integer', 'default' => 20000],
    ],
    [],
    static function (array $in): array|WP_Error {
        if (!empty($in['post_id'])) {
            $loaded = nibwp_dp_load((int) $in['post_id']);
            if (is_wp_error($loaded)) {
                return $loaded;
            }
            $roots = $loaded['roots'];
        } elseif (!empty($in['blocks'])) {
            $roots = nibwp_dp_parse((string) $in['blocks']);
        } elseif (!empty($in['shortcode'])) {
            $roots = nibwp_dp_convert_shortcode((string) $in['shortcode']);
        } else {
            $ctx = [];
            $roots = nibwp_dp_from_spec((array) ($in['layout'] ?? []), $ctx);
        }
        if (is_wp_error($roots)) {
            return $roots;
        }
        // Through the_content, as a visitor gets it: Divi resolves dynamic data and loops there.
        global $post;
        $was = $post;
        $post = get_post(!empty($in['post_id']) ? (int) $in['post_id'] : ((int) get_option('page_on_front') ?: 0));
        if ($post) {
            setup_postdata($post);
        }
        $html = (string) apply_filters('the_content', nibwp_dp_serialize($roots));
        $post = $was;
        if ($was) {
            setup_postdata($was);
        }
        $max = max(1000, (int) ($in['max_chars'] ?? 20000));

        return [
            'bytes' => strlen($html),
            'html' => strlen($html) > $max ? substr($html, 0, $max) . '…' : $html,
            'text' => mb_substr(trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($html))), 0, 2000),
        ];
    },
    ['readonly' => true, 'idempotent' => true]
);
