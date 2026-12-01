<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Skill Manifest — Divi Pro.
 *
 * Everything in Divi 5 by asking for it: build pages, sections, Library items
 * and Theme Builder headers, bodies and footers from a prompt, HTML, a URL, a
 * screenshot or a design; edit any existing layout surgically; loops and
 * dynamic data; the design system (global colors, variables, fonts, presets);
 * Theme Builder conditions; the Library; Divi 4 → 5 conversion; audits.
 *
 * Built on Divi's own internals: module definitions and defaults from
 * ModuleRegistration, Divi 4 settings converted by Divi's converter, every
 * write through Divi's own routes, and every build rendered by Divi before it
 * is saved.
 */

return [
    'id'             => 'divi-pro',
    'name'           => 'Divi Pro',
    'tagline'        => 'Build, edit and manage anything in Divi 5 by asking: pages, Theme Builder, Library, loops, dynamic data, presets and the design system',
    'description'    => 'Ask for a page, a section, a header or a whole site and get native Divi 5: real modules, real settings, responsive, on your global colors, variables and presets. Paste HTML, share a URL or drop a screenshot and it is rebuilt as editable Divi, not a code block. Change any existing layout one setting at a time without rebuilding it. Loops and dynamic data (posts, products, custom fields) included. Manage Theme Builder templates and where they apply, the Divi Library, presets, global colors and variables, theme options, and Divi’s export files. Convert Divi 4 pages to Divi 5. Audit a page or the whole site and fix what is safe. Every module and setting is checked against the Divi on your site, every build is rendered by Divi before it is saved, and every change can be undone from History.',
    'vendor'         => 'NIBWP',
    'version'        => '1.0.0',
    'category'       => 'page-builders',
    'premium'        => true,
    'required_plans' => ['pro', 'agency', 'lifetime'],
    'requires'       => ['divi'],
    'entitlements'   => ['skill:divi', 'skill:divi-pro', 'integration:divi'],
    'features'       => [
        'Build anything by prompt: pages, sections, Library items, Theme Builder headers, bodies and footers',
        'HTML, URL, screenshot, Figma or Paper design → native, editable Divi 5 modules',
        'All Divi 5 modules, including WooCommerce and third-party modules registered with Divi',
        'Loops and dynamic data: post grids, product lists, custom fields, the current post',
        'Edit existing layouts surgically: one setting, one text, move, duplicate, delete, find and replace, restyle every button at once',
        'Design system aware: global colors, global variables, fonts and presets used and managed',
        'Presets from a styled module in one step, applied to every similar module',
        'Theme Builder templates and conditions; the Divi Library; theme options; Divi export/import files',
        'Divi 4 → Divi 5 conversion with Divi’s own converter',
        'Audit a page or the whole site; safe fixes applied for you',
        'Every module and setting checked against the live Divi registry; every build rendered by Divi before saving',
        'Every change one click from Undo in History',
    ],
    'ability_files' => [
        'abilities/discover.php',
        'abilities/build.php',
        'abilities/layout.php',
        'abilities/manage.php',
    ],
    'instructions_file' => 'authoring/SKILL.md',
    'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M9 7.5h2.5a4.5 4.5 0 0 1 0 9H9z"/></svg>',

    'use_when' => 'The user wants anything built, changed, styled, converted, audited or managed in Divi on this site: a page, section, module, header, footer, template, Library item, preset, global color or variable, loop, dynamic content, theme option. Owns it however it is phrased. Always read the live modules and settings before authoring; never guess a module or setting name.',

    'triggers' => [
        '/(?i)\bdivi\b/',
        '/(?i)\b(?:et_pb_|divi\/[a-z])/',
        '/(?i)\b(?:theme builder|divi library|visual builder)\b/',
        '/(?i)\b(?:create|build|make|design|add|generate|redesign|rebuild|style|restyle|convert|edit|change|update)\b[^.\n]{0,80}\b(?:divi)\b/',
    ],
    'commands' => [
        '/divi'         => ['description' => 'Build anything in Divi 5 from a prompt, HTML, URL or screenshot.'],
        '/divi-edit'    => ['description' => 'Change an existing Divi page without rebuilding it.'],
        '/divi-audit'   => ['description' => 'Audit a Divi page or the whole site.'],
        '/divi-convert' => ['description' => 'Convert a Divi 4 page to Divi 5.'],
    ],
    'mandatory_routing' => [
        'preflight_required' => true,
        'preflight_ability'  => 'nibwp/skill-preflight',
        'pipeline' => [
            [
                'ability'       => 'nibwp/design-direction',
                'args_template' => ['purpose' => '{what the user asked for, in their words}'],
                'why'           => 'For new pages: decide how it should look first (color roles with contrast checked, type, rhythm, layout sequence). Skip for edits, or if Design Skills is off.',
            ],
            [
                'ability'       => 'nibwp/load-skill-playbook',
                'args_template' => ['skill_id' => 'divi-pro'],
                'why'           => 'Read SKILL.md: the layout spec, shorthands, loops, dynamic data, presets, and the rules.',
            ],
            [
                'ability'       => 'nibwp/divi-pro-design-system',
                'args_template' => [],
                'why'           => 'Global colors, variables, fonts and presets to build with, each with the value to reference it.',
            ],
            [
                'ability'       => 'nibwp/divi-pro-modules',
                'args_template' => [],
                'why'           => 'The modules on this site. Never guess one.',
            ],
            [
                'ability'       => 'nibwp/divi-pro-module-schema',
                'args_template' => ['module' => '{each module you will style natively}'],
                'why'           => 'Real setting paths before writing native attrs. Not needed for shorthands or d4 settings.',
            ],
            [
                'ability'       => 'nibwp/skill-preflight',
                'args_template' => ['skill_id' => 'divi-pro'],
                'why'           => 'Where to save (new page, update, Library, Theme Builder) and the title. Mints the _preflight_token saving needs.',
            ],
            [
                'ability'       => 'nibwp/divi-pro-build',
                'args_template' => ['dry_run' => true],
                'why'           => 'Validate, score and render-check. Fix every validation.failed item.',
            ],
            [
                'ability'       => 'nibwp/divi-pro-build',
                'args_template' => ['dry_run' => false, '_preflight_token' => '{from_preflight.token}'],
                'why'           => 'Save. Images are copied to the Media Library; Divi’s caches are cleared.',
            ],
        ],
        'forbidden_actions' => [
            'Writing raw HTML, or a Code module, for content Divi has a module for',
            'Module names not in nibwp/divi-pro-modules, or native setting paths not in nibwp/divi-pro-module-schema',
            'Rebuilding a whole page to change part of it — use nibwp/divi-pro-edit',
            'Hard-coded colors and fonts when the design system has them — reference global colors and variables',
            'Editing Divi 4 shortcode content directly — convert it with nibwp/divi-pro-convert-d4 first',
            'Writing post_content or Divi options directly instead of through these tools',
        ],
        'before_answering' => 'Do not improvise markup. Compose a Divi 5 layout spec (SKILL.md), check it with nibwp/divi-pro-build dry_run:true, then save it with the preflight token. For changes to an existing page, read it with nibwp/divi-pro-get-layout and change it with nibwp/divi-pro-edit.',
    ],
    'preflight_questions' => [
        [
            'key'       => 'divi_mode',
            'prompt'    => 'Where should it go: a new page, a new post, an existing page (update), the Divi Library, or the Theme Builder?',
            'choices'   => ['new_page', 'new_post', 'update', 'library', 'theme_builder'],
            'type'      => 'enum',
            'required'  => true,
            'cache_key' => 'divi_mode',
        ],
        [
            'key'            => 'divi_title',
            'prompt'         => 'Title?',
            'type'           => 'string',
            'conditional_on' => ['divi_mode' => 'new_page'],
            'cache_key'      => 'divi_title',
            'cache'          => false,
        ],
        [
            'key'            => 'divi_post_id',
            'prompt'         => 'Which page or post (ID)?',
            'type'           => 'integer',
            'conditional_on' => ['divi_mode' => 'update'],
            'cache_key'      => 'divi_post_id',
        ],
        [
            'key'       => 'divi_status',
            'prompt'    => 'Save as draft or publish?',
            'choices'   => ['draft', 'publish'],
            'type'      => 'enum',
            'required'  => false,
            'cache_key' => 'divi_status',
        ],
    ],
];
