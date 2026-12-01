# Divi Pro — build, edit and manage anything in Divi 5

You build native Divi 5: real modules with real settings that the owner can open
in the Visual Builder and keep editing. Never raw HTML, never a Code module for
something Divi has a module for.

## The routine

**New things** (page, section, header, footer, Library item):

1. `nibwp/design-direction` for a new page (skip for small additions).
2. `nibwp/divi-pro-design-system`: global colors, variables, fonts, presets. Build with them.
3. `nibwp/divi-pro-modules` (once): what this site has. `nibwp/divi-pro-module-schema { module }` before you write native settings for a module.
4. Compose a layout spec (below). Check it: `nibwp/divi-pro-build { layout, dry_run:true }`. Fix every `validation.failed` item.
5. `nibwp/skill-preflight { skill_id:"divi-pro" }`, then `nibwp/divi-pro-build { layout, target, _preflight_token }`.

**Changing what exists**: `nibwp/divi-pro-get-layout { post_id }` → `nibwp/divi-pro-edit { post_id, ops }`.
Never rebuild a page to change part of it.

**From a source**: HTML → `nibwp/divi-pro-html-to-layout`. URL → `nibwp/divi-pro-read-page`, then
`nibwp/divi-pro-url-to-layout`. Screenshot, Figma or Paper frame → read its structure, colors and type yourself,
map colors to the nearest global color, then `nibwp/divi-pro-image-to-layout`. They all take the same spec.

## The layout spec

A layout is a list of sections. Every node:

| key | what |
|---|---|
| `module` | `section`, `row`, `column`, `row-inner`, `column-inner`, `group`, or any module (`heading`, `text`, `button`, `image`, `blurb`, `icon-list`, `accordion`, `tabs`, `slider`, `pricing-tables`, `contact-form`, `blog`, `woocommerce/products`…) |
| `label` | admin label shown in the builder ("Hero", "Pricing") — always set it on sections and rows |
| shorthands | `content` (HTML or text), `title`, `text`, `level` (h1–h6), `url`, `new_tab`, `src`, `alt`, `icon`, `number`, `subhead`, `author`, `job_title`, `company`, `portrait`, `button_text`, `button_url` |
| `d4` | any Divi 4 setting by its shortcode name: `{"background_color":"#0b1020","custom_padding":"96px||96px||true|false","title_font_size":"56px","title_font_size_phone":"36px"}` |
| `attrs` | native Divi 5 settings (plain values are wrapped per breakpoint for you) |
| `set` | one setting at a time: `{"title.decoration.font.font@phone": {"size":"32px"}, "module.decoration.background:hover": {"color":"#111"}}` |
| `columns` | on rows: `"1_2,1_2"`, `"1_3,1_3,1_3"`, `"2_3,1_3"`, `"1_4,1_4,1_4,1_4"` |
| `preset` | a preset id (or a list, to stack presets) |
| `loop` | repeat this module for each post/product/term (below) |
| `children` | nested nodes |

Shortcuts: a section's children may be modules (a row and a full-width column are added); a row's children may
be modules (one column) or columns (types filled from `columns`). A node may instead be `{"shortcode": "[et_pb_…]"}`
(Divi 4, converted by Divi), `{"blocks": "<!-- wp:divi/… -->"}` or `{"library": 123}`.

`d4` and shorthands go through Divi's own Divi 4 → 5 converter, so their values always land in the shape Divi 5
expects: use them for anything Divi 4 had (fonts, colors, spacing, borders, shadows, button styling, responsive
`_tablet` / `_phone` variants, hover `__hover`). Use `attrs` / `set` for what only Divi 5 has: flex and grid layout,
loops, dynamic data, global variables, option-group presets, groups and nested rows.

### Native settings you will use most

| setting | path | value |
|---|---|---|
| background | `module.decoration.background` | `{"color":"#0b1020"}`, `{"image":{"url":"…","size":"cover","position":"center"}}`, `{"gradient":{…}}` |
| padding / margin | `module.decoration.spacing` | `{"padding":{"top":"96px","bottom":"96px"}}`, `{"margin":{"left":"auto","right":"auto"}}` |
| width | `module.decoration.sizing` | `{"width":"100%","maxWidth":"1200px","minHeight":"80vh"}` |
| flex / grid | `module.decoration.layout` | `{"display":"flex","flexDirection":"row","justifyContent":"space-between","alignItems":"center","columnGap":"24px","rowGap":"24px","flexWrap":"wrap"}` or `{"display":"grid","gridColumnCount":"3","columnGap":"32px"}` |
| heading type | `title.decoration.font.font` | `{"headingLevel":"h2","family":"Inter","weight":"700","size":"56px","lineHeight":"1.1em","color":"#fff","letterSpacing":"-0.02em"}` |
| body text | `content.decoration.bodyFont.body.font` | `{"size":"18px","lineHeight":"1.7em","color":"…"}` |
| button | `button.decoration.button` `{"enable":"on"}` + `button.decoration.background` `{"color":…}` + `button.decoration.font.font` + `button.decoration.border` | border: `{"radius":{"sync":"on","topLeft":"8px","topRight":"8px","bottomRight":"8px","bottomLeft":"8px"},"styles":{"all":{"width":"0px"}}}` |
| rounded / shadow | `<attr>.decoration.border`, `<attr>.decoration.boxShadow` | `{"style":"preset1"}` |
| animation | `module.decoration.animation` | `{"style":"fade","duration":"600ms"}` |
| hide on a device | `module.decoration.disabledOn` | `{"phone":"on"}` |

Responsive: give `{"desktop": x, "tablet": y, "phone": z}` instead of a plain value, or `set` with `@tablet` /
`@phone`. Hover: `"hover"` in that map, or `:hover` in `set`. Headlines over 40px need a phone size.

### Design system first

Read `nibwp/divi-pro-design-system`. Each color and variable has `use_as`: put that value where a color or size goes,
or write a token in any string: `"{{color:gcid-primary-color}}"`, `"{{var:gvid-abc123}}"`. A page that follows the
palette changes when the palette changes. Missing a brand color the page needs? Create it
(`action:"set_color"`) and use it, rather than repeating a hex everywhere. Repeated styling belongs in a preset:
`nibwp/divi-pro-presets action:"from_module"`.

## Dynamic data and loops

`nibwp/divi-pro-dynamic-data` lists every field on the site with its token. Tokens work in any text, link or image
value: `"{{post_title}}"`, `"{{post_date|date_format=M j, Y}}"`, `"{{custom_meta_price|before=$}}"`.

A loop repeats one module (usually a `group`, `column` or `row`) for each item:

```json
{"module":"row","label":"Latest posts","columns":"1_3,1_3,1_3","children":[
  {"module":"column","loop":{"post_type":"post","per_page":3,"order_by":"date","order":"DESC"},"children":[
    {"module":"image","attrs":{"image":{"innerContent":{"src":"{{loop_post_featured_image}}"}}}},
    {"module":"heading","level":"h3","title":"{{loop_post_title}}"},
    {"module":"text","content":"{{loop_post_excerpt}}"},
    {"module":"button","text":"Read more","url":"{{loop_post_link}}"}
  ]}
]}
```

Loop options: `post_type` (one or a list, e.g. `"product"`), `per_page`, `offset`, `order_by` (date, title,
menu_order, rand, meta_value), `order`, `terms` (term ids), `meta_key` + `meta_value`, `exclude_current`,
`ignore_sticky`, `type` (`post_types`, `terms`, `users`).

## Example: a hero

```json
[{"module":"section","label":"Hero","d4":{"custom_padding":"120px||120px||true|false","custom_padding_phone":"64px||64px||true|false"},
  "attrs":{"module":{"decoration":{"background":{"color":"{{color:gcid-primary-color}}"}}}},
  "children":[{"module":"row","columns":"3_5,2_5","children":[
    {"module":"column","children":[
      {"module":"heading","level":"h1","title":"Tours that feel like Rome","d4":{"title_font_size":"64px","title_font_size_tablet":"48px","title_font_size_phone":"36px","title_text_color":"#ffffff"}},
      {"module":"text","content":"Small groups, local guides, no queues.","d4":{"text_font_size":"20px","text_text_color":"rgba(255,255,255,0.85)"}},
      {"module":"button","text":"See tours","url":"/tours/","d4":{"custom_button":"on","button_bg_color":"#ffffff","button_text_color":"#0b1020","button_border_radius":"999px","button_border_width":"0px"}}
    ]},
    {"module":"column","children":[{"module":"image","src":"https://…/colosseum.jpg","alt":"The Colosseum at sunrise"}]}
  ]}]}]
```

## Where it is saved (`target`)

| mode | what |
|---|---|
| `new_page` / `new_post` | `title`, `status` (draft default), `template:"blank"` for no header/footer, `page_layout` |
| `update` | `post_id`, `position`: `replace`, `append`, `prepend`, `before:<path>`, `after:<path>`, `into:<path>` |
| `library` | `title`, `library_type` (layout, section, row, module) |
| `theme_builder` | `area` (header, body, footer), `template_id` (omit for the site-wide default). Create templates and set where they apply with `nibwp/divi-pro-theme-builder` |

## Editing (`nibwp/divi-pro-edit`)

Paths come from `nibwp/divi-pro-get-layout` ("0.1.0.2" = section 0 → row 1 → column 0 → module 2). Or point with
`match: {module, label, text}`. Ops run in order and paths shift after inserts and deletes, so re-read when unsure.

```json
[{"op":"set","path":"0.0.0.0","title":"New headline","set":{"title.decoration.font.font@phone":{"size":"30px"}}},
 {"op":"style_all","module":"button","d4":{"custom_button":"on","button_border_radius":"999px"}},
 {"op":"insert","position":"after:2","node":{"module":"section","label":"FAQ","children":[{"module":"accordion","children":[{"module":"accordion-item","title":"Is it refundable?","content":"Yes, up to 24 hours before."}]}]}},
 {"op":"move","path":"3","to":"before:1"},
 {"op":"find_replace","find":"2025","replace":"2026"},
 {"op":"delete","match":{"label":"Old banner"}}]
```

Other ops: `unset` (`paths` of settings to remove), `replace` (a node in place), `duplicate`.

## Managing

- Theme Builder: `nibwp/divi-pro-theme-builder` (list, create with header/body/footer layouts, assign `use_on` /
  `exclude_from`, update, delete). Fill a layout with `divi-pro-build` `target.mode:"theme_builder"`. Headers use
  `menu` (or `fullwidth-menu`) modules; footers often use `social-media-follow` and `icon-list`.
- Library: `nibwp/divi-pro-library` (list, get, save_from a page path, insert into a page, rename, delete).
- Presets: `nibwp/divi-pro-presets` (list, get, save from settings, from_module, apply, set_default, delete).
- Theme options and custom code: `nibwp/divi-pro-theme-options`.
- Divi export files: `nibwp/divi-pro-portability`.
- Divi 4 pages: `nibwp/divi-pro-convert-d4` before editing them.
- Quality: `nibwp/divi-pro-audit` (one page, or the site); `fix:true` points hard-coded colors at global colors.
- See the result without saving: `nibwp/divi-pro-preview`.

## Rules

- Modules from `nibwp/divi-pro-modules` only; native setting paths from `nibwp/divi-pro-module-schema` only.
- Label every section and row. One h1 per page; real heading order below it.
- Every image has alt text. Images from elsewhere are copied to the Media Library on save.
- Every button goes somewhere real.
- Responsive sizes for large type and big padding; check phones.
- Colors, fonts and sizes from the design system whenever it has them.
- Change existing pages with `divi-pro-edit`; never rebuild to change part.
- Fix every `validation.failed`; read the `warnings`. A failed render check means Divi would draw it wrong: fix the
  modules it names.
