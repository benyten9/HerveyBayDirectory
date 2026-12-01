<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * NibWP Pro, as the copies without it show it: a banner, locked cards, and one
 * lightbox every locked card opens.
 *
 * Both Free copies (nibwp.com and WordPress.org) carry this file unchanged. The
 * Pro features themselves are not in them; their cards are shown so people can
 * see what Pro adds, and clicking one says what it is and links to nibwp.com.
 * No prices are shown here: those live on nibwp.com. A site with an active Pro
 * licence sees none of it.
 *
 * The Black Friday wording switches itself off after NIBWP_OFFER_DEAL_UNTIL, so
 * a copy that is never updated does not go on announcing an offer that ended.
 */

const NIBWP_OFFER_PRICING_URL = 'https://nibwp.com/pricing/';
const NIBWP_OFFER_DEAL_URL = 'https://nibwp.com/black-friday/';
const NIBWP_OFFER_DEAL_UNTIL = '2026-12-31 23:59:59';

/** Show Pro offers here? Never to a site that has Pro. */
function nibwp_offer_wanted(): bool
{
    return (bool) apply_filters('nibwp_offer_wanted', !(function_exists('nibwp_is_pro') && nibwp_is_pro()));
}

/** Is the Black Friday offer still running? */
function nibwp_offer_deal_on(): bool
{
    return time() <= (int) strtotime(NIBWP_OFFER_DEAL_UNTIL . ' UTC');
}

/** How many Pro skills there are, counted from the skill cards this copy carries. */
function nibwp_offer_skill_count(): int
{
    if (!function_exists('nibwp_skills_discover')) {
        return 15;
    }
    $n = count(array_filter(nibwp_skills_discover(), static fn($s) => !empty($s['premium'])));

    return $n > 0 ? $n : 15;
}

function nibwp_offer_lock_svg(int $size = 14): string
{
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>';
}

/**
 * An "Unlock" button for a Pro feature. Opens the lightbox; without JavaScript
 * it is a plain link to nibwp.com.
 */
function nibwp_offer_link(string $feature, string $label = '', string $class = 'nibwp-unlock-btn'): string
{
    return sprintf(
        '<a class="%1$s" href="%2$s" target="_blank" rel="noopener" data-nibwp-offer="%3$s" title="%4$s">%5$s<span>%6$s</span></a>',
        esc_attr($class),
        esc_url(NIBWP_OFFER_PRICING_URL),
        esc_attr($feature),
        esc_attr__('Pro feature: click to see what you get', 'nibwp'),
        nibwp_offer_lock_svg(),
        esc_html($label !== '' ? $label : __('Unlock', 'nibwp'))
    );
}

function nibwp_offer_badge(): string
{
    return nibwp_offer_deal_on()
        ? '<span class="nw-offer-badge">' . esc_html__('Black Friday: limited-time offer', 'nibwp') . '</span>'
        : '';
}

/** The two buttons: unlock (the plans) and, while it runs, the Black Friday offer. */
function nibwp_offer_buttons(): void
{
    ?>
    <a class="nw-offer-btn is-primary" href="<?php echo esc_url(NIBWP_OFFER_PRICING_URL); ?>" target="_blank" rel="noopener"><?php echo nibwp_offer_lock_svg(); ?> <?php esc_html_e('Unlock NibWP Pro', 'nibwp'); ?></a>
    <?php if (nibwp_offer_deal_on()): ?>
        <a class="nw-offer-btn is-ghost" href="<?php echo esc_url(NIBWP_OFFER_DEAL_URL); ?>" target="_blank" rel="noopener"><?php esc_html_e('See the Black Friday offer', 'nibwp'); ?></a>
    <?php endif; ?>
    <?php
}

/** A banner for the top of a page: what Pro adds, and how to unlock it. */
function nibwp_offer_hero(): void
{
    if (!nibwp_offer_wanted()) {
        return;
    }
    ?>
    <div class="nw-offer-hero" role="region" aria-label="<?php esc_attr_e('NibWP Pro', 'nibwp'); ?>">
        <div class="nw-offer-hero__body">
            <?php echo nibwp_offer_badge(); ?>
            <h3 class="nw-offer-hero__title"><?php esc_html_e('Unlock everything with NibWP Pro', 'nibwp'); ?></h3>
            <p class="nw-offer-hero__text"><?php
                /* translators: %d: number of Pro skills */
                echo esc_html(sprintf(__('100+ integrations, %d Pro skills, Workflows and Agent View in one licence. Your AI builds natively in the tools you already use.', 'nibwp'), nibwp_offer_skill_count()));
            ?></p>
        </div>
        <div class="nw-offer-hero__cta"><?php nibwp_offer_buttons(); ?></div>
    </div>
    <?php
}

/* ------------------------------------------------------ workflows preview -- */

/** Copies without Workflows still show what it is, locked. */
function nibwp_render_workflows_teaser(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    if (function_exists('nibwp_render_admin_header')) {
        nibwp_render_admin_header();
    }
    $examples = [
        [__('Build a page from a design', 'nibwp'), __('A screenshot or Figma frame becomes a page in your builder, on your own classes and tokens.', 'nibwp')],
        [__('Pre-launch checklist', 'nibwp'), __('Broken links, missing alt text, SEO basics and speed, checked before a site goes live.', 'nibwp')],
        [__('SEO audit and fixes', 'nibwp'), __('Empty meta, stray noindex tags and missing schema found and fixed in bulk.', 'nibwp')],
        [__('WooCommerce store setup', 'nibwp'), __('Products, variations, shipping and tax set up the way you always do it.', 'nibwp')],
        [__('Safe changes on a client site', 'nibwp'), __('Draft first, check, then publish, with every step logged and undoable.', 'nibwp')],
        [__('Monthly care report', 'nibwp'), __('The month’s updates and fixes, written up for your client.', 'nibwp')],
    ];
    ?>
    <div class="wrap nibwp-wrap">
        <div class="nibwp-page-header">
            <div>
                <h1><?php esc_html_e('Workflows', 'nibwp'); ?> <span class="nw-offer-pill">PRO</span></h1>
                <p class="nibwp-subtitle"><?php esc_html_e('Save how you work once: your rules, steps and checks. Your AI follows them on every site and ends with a report you can hand to your client.', 'nibwp'); ?></p>
            </div>
        </div>
        <?php nibwp_offer_hero(); ?>
        <div class="nw-offer-wf-grid">
            <?php foreach ($examples as [$title, $text]): ?>
                <div class="nw-offer-wf" data-nibwp-offer="<?php esc_attr_e('Workflows', 'nibwp'); ?>">
                    <span class="nw-offer-wf__lock"><?php echo nibwp_offer_lock_svg(16); ?></span>
                    <h3><?php echo esc_html($title); ?></h3>
                    <p><?php echo esc_html($text); ?></p>
                    <?php echo nibwp_offer_link(__('Workflows', 'nibwp')); ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
}

/* ------------------------------------------------------------ the lightbox -- */

function nibwp_offer_on_nibwp_screen(): bool
{
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';

    return str_starts_with($page, 'nibwp');
}

add_action('admin_head', static function (): void {
    if (nibwp_offer_wanted() && nibwp_offer_on_nibwp_screen()) {
        nibwp_offer_styles();
    }
});

add_action('admin_footer', static function (): void {
    if (nibwp_offer_wanted() && nibwp_offer_on_nibwp_screen()) {
        nibwp_offer_lightbox();
    }
});

function nibwp_offer_lightbox(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $skills = nibwp_offer_skill_count();
    $license = defined('NIBWP_LICENSE_CLIENT_LOADED') ? admin_url('admin.php?page=nibwp-license') : '';
    /* translators: %s: name of the Pro feature, e.g. "Elementor" or "Workflows" */
    $title = __('%s is part of NibWP Pro', 'nibwp');
    ?>
    <div class="nw-offer" id="nw-offer" hidden>
        <div class="nw-offer__backdrop" data-offer-close></div>
        <div class="nw-offer__panel" role="dialog" aria-modal="true" aria-labelledby="nw-offer-title" tabindex="-1">
            <button type="button" class="nw-offer__close" data-offer-close aria-label="<?php esc_attr_e('Close', 'nibwp'); ?>">&times;</button>
            <div class="nw-offer__top">
                <?php echo nibwp_offer_badge(); ?>
                <h2 id="nw-offer-title" data-title="<?php echo esc_attr($title); ?>"><?php echo esc_html(sprintf($title, __('This', 'nibwp'))); ?></h2>
                <p><?php esc_html_e('Unlock it together with everything else in Pro:', 'nibwp'); ?></p>
            </div>
            <ul class="nw-offer__gets">
                <li><?php esc_html_e('100+ integrations, from Elementor and Bricks to WooCommerce and ACF', 'nibwp'); ?></li>
                <li><?php
                    /* translators: %d: number of Pro skills */
                    echo esc_html(sprintf(_n('%d Pro skill that turns a design, a screenshot or a URL into real, editable pages', '%d Pro skills that turn a design, a screenshot or a URL into real, editable pages', $skills, 'nibwp'), $skills));
                ?></li>
                <li><?php esc_html_e('Workflows: your way of working, followed on every site', 'nibwp'); ?></li>
                <li><?php esc_html_e('Agent View, a safety net and approvals for every change your AI makes', 'nibwp'); ?></li>
            </ul>
            <?php if (nibwp_offer_deal_on()): ?>
                <?php // Prices appear here only, while the offer runs; the banners stay price-free. ?>
                <div class="nw-offer__deal">
                    <span class="nw-offer__off"><?php esc_html_e('50% off', 'nibwp'); ?></span>
                    <div class="nw-offer__deal-body">
                        <p class="nw-offer__price"><strong><?php esc_html_e('Lifetime', 'nibwp'); ?></strong> <s>&euro;399</s> <b>&euro;199</b></p>
                        <p class="nw-offer__deal-note"><?php esc_html_e('Pay once. Every integration and skill, including the ones still to come.', 'nibwp'); ?></p>
                    </div>
                </div>
                <p class="nw-offer__fomo"><?php esc_html_e('The Black Friday offer runs for a limited time only.', 'nibwp'); ?></p>
            <?php endif; ?>
            <div class="nw-offer__ctas"><?php nibwp_offer_buttons(); ?></div>
            <?php if ($license !== ''): ?>
                <p class="nw-offer__license"><a href="<?php echo esc_url($license); ?>"><?php esc_html_e('Already have a licence? Activate it', 'nibwp'); ?></a></p>
            <?php endif; ?>
        </div>
    </div>
    <script>
    (function () {
        var box = document.getElementById('nw-offer');
        if (!box) { return; }
        var panel = box.querySelector('.nw-offer__panel');
        var title = document.getElementById('nw-offer-title');
        var opener = null;
        function open(feature, from) {
            opener = from || null;
            title.textContent = title.getAttribute('data-title').replace('%s', feature || <?php echo wp_json_encode(__('This', 'nibwp')); ?>);
            box.hidden = false;
            document.documentElement.classList.add('nw-offer-open');
            panel.focus();
        }
        function close() {
            box.hidden = true;
            document.documentElement.classList.remove('nw-offer-open');
            if (opener && opener.focus) { opener.focus(); }
        }
        document.addEventListener('click', function (e) {
            if (e.target.closest('[data-offer-close]')) { e.preventDefault(); close(); return; }
            var hit = e.target.closest('[data-nibwp-offer]');
            if (!hit || box.contains(hit)) { return; }
            e.preventDefault();
            open(hit.getAttribute('data-nibwp-offer'), hit);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !box.hidden) { close(); }
        });
    })();
    </script>
    <?php
}

function nibwp_offer_styles(): void
{
    ?>
    <style id="nw-offer-css">
        .nw-offer-badge { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 99px; background: #fbbf24; color: #1c1400; font-size: 11px; font-weight: 800; letter-spacing: .03em; text-transform: uppercase; }
        .nw-offer-pill { display: inline-block; margin-inline-start: 8px; padding: 2px 8px; border-radius: 6px; background: linear-gradient(135deg, #f59e0b, #d97706); color: #fff; font-size: 11px; font-weight: 800; letter-spacing: .04em; vertical-align: 4px; }
        .nw-offer-btn { box-sizing: border-box; display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 40px; padding: 0 18px; border-radius: 10px; font-size: 14px; font-weight: 700; text-decoration: none; transition: transform .12s ease, box-shadow .12s ease, background .12s ease; }
        .nw-offer-btn.is-primary { background: #fbbf24; color: #1c1400; box-shadow: 0 6px 18px rgba(251, 191, 36, .35); }
        .nw-offer-btn.is-primary:hover, .nw-offer-btn.is-primary:focus { background: #f59e0b; color: #1c1400; transform: translateY(-1px); }
        .nw-offer-btn.is-ghost { background: transparent; color: inherit; border: 1px solid currentColor; opacity: .9; }
        .nw-offer-btn.is-ghost:hover, .nw-offer-btn.is-ghost:focus { opacity: 1; color: inherit; }
        .nw-offer-hero { display: flex; align-items: center; gap: 24px; margin: 18px 0 22px; padding: 22px 26px; border-radius: 16px; background: linear-gradient(120deg, #1e1b4b 0%, #312e81 55%, #4f46e5 100%); color: #fff; box-shadow: 0 10px 30px rgba(30, 27, 75, .25); }
        .nw-offer-hero__body { flex: 1 1 auto; min-width: 0; }
        .nw-offer-hero__title { margin: 10px 0 6px; color: #fff; font-size: 22px; line-height: 1.25; }
        .nw-offer-hero__text { margin: 0; color: rgba(255, 255, 255, .85); font-size: 14px; max-width: 640px; }
        .nw-offer-hero__cta { flex: 0 0 auto; display: flex; flex-direction: column; gap: 10px; }
        .nw-offer-hero .nw-offer-btn.is-ghost { color: #fff; }
        .nw-offer-wf-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 16px; }
        .nw-offer-wf { position: relative; padding: 20px; border: 1px dashed #c3c4c7; border-radius: 14px; background: #fff; cursor: pointer; transition: border-color .12s ease, box-shadow .12s ease; }
        .nw-offer-wf:hover { border-color: #f59e0b; box-shadow: 0 8px 22px rgba(245, 158, 11, .14); }
        .nw-offer-wf h3 { margin: 0 0 6px; font-size: 15px; padding-inline-end: 28px; }
        .nw-offer-wf p { margin: 0 0 14px; color: #50575e; }
        .nw-offer-wf__lock { position: absolute; top: 18px; inset-inline-end: 18px; color: #d97706; }
        .nibwp-integration-card.is-locked, .nw-skill-card.is-locked.is-premium { cursor: pointer; }
        .nw-offer[hidden] { display: none; }
        .nw-offer { position: fixed; inset: 0; z-index: 100100; display: flex; align-items: center; justify-content: center; padding: 16px; }
        .nw-offer__backdrop { position: absolute; inset: 0; background: rgba(15, 12, 40, .62); }
        .nw-offer__panel { position: relative; width: 100%; max-width: 500px; max-height: calc(100vh - 32px); overflow: auto; border-radius: 18px; background: #fff; box-shadow: 0 24px 60px rgba(15, 12, 40, .45); outline: none; }
        .nw-offer__close { position: absolute; top: 10px; inset-inline-end: 12px; width: 34px; height: 34px; border: 0; border-radius: 50%; background: rgba(255, 255, 255, .16); color: #fff; font-size: 22px; line-height: 1; cursor: pointer; }
        .nw-offer__close:hover, .nw-offer__close:focus { background: rgba(255, 255, 255, .28); }
        .nw-offer__top { padding: 26px 26px 20px; border-radius: 18px 18px 0 0; background: linear-gradient(120deg, #1e1b4b 0%, #312e81 55%, #4f46e5 100%); color: #fff; }
        .nw-offer__top h2 { margin: 12px 0 6px; color: #fff; font-size: 21px; line-height: 1.3; }
        .nw-offer__top p { margin: 0; color: rgba(255, 255, 255, .85); }
        .nw-offer__gets { margin: 18px 26px 0; padding: 0; list-style: none; }
        .nw-offer__gets li { position: relative; margin: 0 0 9px; padding-inline-start: 26px; color: #1d2327; }
        .nw-offer__gets li::before { content: "\2713"; position: absolute; inset-inline-start: 0; top: 0; width: 18px; height: 18px; border-radius: 50%; background: #dcfce7; color: #15803d; font-size: 11px; font-weight: 800; line-height: 18px; text-align: center; }
        .nw-offer__deal { display: flex; align-items: center; gap: 16px; margin: 16px 26px 0; padding: 16px 18px; border-radius: 14px; background: linear-gradient(120deg, #fffbeb, #fef3c7); border: 1px solid #fcd34d; }
        .nw-offer__off { flex: 0 0 auto; display: flex; align-items: center; justify-content: center; width: 74px; height: 74px; border-radius: 50%; background: #dc2626; color: #fff; font-size: 17px; font-weight: 900; line-height: 1.05; text-align: center; transform: rotate(-8deg); box-shadow: 0 8px 18px rgba(220, 38, 38, .35); }
        .nw-offer__deal-body { min-width: 0; }
        .nw-offer__price { margin: 0; color: #1c1400; font-size: 15px; }
        .nw-offer__price s { margin-inline-start: 4px; color: #8c8f94; font-size: 16px; }
        .nw-offer__price b { margin-inline-start: 6px; font-size: 30px; line-height: 1; vertical-align: -3px; }
        .nw-offer__deal-note { margin: 6px 0 0; color: #50575e; font-size: 13px; }
        .nw-offer__fomo { margin: 10px 26px 0; color: #b45309; font-weight: 700; text-align: center; }
        .nw-offer__ctas { display: flex; flex-wrap: wrap; gap: 10px; margin: 18px 26px 22px; }
        .nw-offer__ctas .nw-offer-btn { flex: 1 1 180px; }
        .nw-offer__ctas .nw-offer-btn.is-ghost { color: #1d2327; border-color: #c3c4c7; }
        .nw-offer__license { margin: -8px 26px 20px; text-align: center; font-size: 13px; }
        html.nw-offer-open { overflow: hidden; }
        @media (max-width: 782px) {
            .nw-offer-hero { flex-direction: column; align-items: flex-start; padding: 18px; }
            .nw-offer-hero__cta { flex-direction: row; flex-wrap: wrap; }
        }
        @media (prefers-reduced-motion: reduce) {
            .nw-offer-btn, .nw-offer-wf { transition: none; }
        }
    </style>
    <?php
}
