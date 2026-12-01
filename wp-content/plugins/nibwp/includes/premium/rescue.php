<?php
/**
 * NibWP rescue link (History safety net, Pro).
 *
 * Opened from the link in a rollback email when the site or wp-admin no
 * longer loads. Boots WordPress without plugins (SHORTINIT), checks the
 * single-use token, and on a button press undoes the last risky AI change or
 * pauses all AI. Opening the link alone changes nothing, so mail scanners
 * that follow links cannot use it up.
 */

declare(strict_types=1);

$nibwp_root = __DIR__;
$nibwp_load = '';
for ($i = 0; $i < 8; $i++) {
    $nibwp_root = dirname($nibwp_root);
    if (is_file($nibwp_root . '/wp-load.php')) {
        $nibwp_load = $nibwp_root . '/wp-load.php';
        break;
    }
}
if ($nibwp_load === '') {
    http_response_code(500);
    exit('WordPress could not be found.');
}

define('SHORTINIT', true);
require $nibwp_load;
require __DIR__ . '/history-rescue-core.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

/** @param list<string> $body */
function nibwp_rescue_page(string $title, array $body, int $code = 200): void
{
    http_response_code($code);
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . $h($title) . '</title><style>'
        . 'body{margin:0;background:#f6f7f7;color:#1d2327;font:15px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}'
        . 'main{max-width:560px;margin:48px auto;padding:28px;background:#fff;border:1px solid #dcdcde;border-radius:12px}'
        . 'h1{margin:0 0 12px;font-size:22px}p{margin:0 0 12px}form{display:flex;flex-wrap:wrap;gap:10px;margin-top:20px}'
        . 'button{min-height:40px;padding:0 16px;border:1px solid #c3c4c7;border-radius:8px;background:#fff;font:inherit;font-weight:600;cursor:pointer}'
        . 'button.primary{background:#ff9148;border-color:#ff9148;color:#fff}button:focus-visible{outline:2px solid #2271b1;outline-offset:2px}'
        . '@media(max-width:600px){main{margin:16px;padding:20px}}'
        . '</style></head><body><main><h1>' . $h($title) . '</h1>';
    foreach ($body as $line) {
        echo $line;
    }
    echo '</main></body></html>';
}

$nibwp_token = isset($_REQUEST['t']) ? strtolower((string) preg_replace('/[^a-fA-F0-9]/', '', (string) $_REQUEST['t'])) : '';
$nibwp_rec = nibwp_rescue_check($nibwp_token);
$nibwp_h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

if ($nibwp_rec === null) {
    nibwp_rescue_page('This rescue link no longer works', [
        '<p>It was already used, it expired after seven days, or it was copied wrong.</p>',
        '<p>If the site is down, WordPress also emails the site admin a recovery-mode link when a plugin breaks the site.</p>',
    ], 403);
    exit;
}

$nibwp_do = isset($_POST['do']) ? (string) $_POST['do'] : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($nibwp_do, ['undo', 'pause'], true)) {
    $nibwp_rec = nibwp_rescue_consume($nibwp_token);
    if ($nibwp_rec === null) {
        nibwp_rescue_page('This rescue link no longer works', ['<p>It was used a moment ago.</p>'], 403);
        exit;
    }
    if ($nibwp_do === 'undo') {
        $nibwp_out = nibwp_rescue_undo_set((int) $nibwp_rec['set']);
        nibwp_rescue_pause();
        nibwp_rescue_page('The AI change was undone', [
            '<p>' . ($nibwp_out['plugins'] ? 'The plugins that change touched are back to how they were.' : 'No plugin needed to change.') . '</p>',
            $nibwp_out['theme'] ? '<p>The theme is back to the one you had before.</p>' : '',
            $nibwp_out['folders'] > 0 ? '<p>Plugin and theme files from before the change are back in place.</p>' : '',
            $nibwp_out['skipped'] !== [] ? '<p>Left as they are, because they were updated after that change: ' . $nibwp_h(implode(', ', array_map('basename', $nibwp_out['skipped']))) . '.</p>' : '',
            '<p>AI tools are paused, so nothing else changes while you look. Turn them back on from the NibWP menu or the top bar.</p>',
            '<p><a href="' . $nibwp_h((string) get_option('home')) . '">Open the site</a> · <a href="' . $nibwp_h(rtrim((string) get_option('siteurl'), '/') . '/wp-admin/admin.php?page=nibwp-history') . '">Open History</a></p>',
        ]);
        exit;
    }
    nibwp_rescue_pause();
    nibwp_rescue_page('AI tools are paused', [
        '<p>No AI tool can change this site until you turn them back on from the NibWP menu or the top bar.</p>',
        '<p><a href="' . $nibwp_h(rtrim((string) get_option('siteurl'), '/') . '/wp-admin/admin.php?page=nibwp-history') . '">Open History</a></p>',
    ]);
    exit;
}

nibwp_rescue_page('Rescue your site', [
    '<p>An AI tool made a change that broke ' . $nibwp_h((string) get_option('blogname')) . '. NibWP already tried to roll it back.</p>',
    '<p>If the site still does not load, undo the change here. This works even when plugins keep the site and wp-admin from loading. Undo will:</p>',
    '<ul>' . implode('', array_map(static fn(string $l): string => '<li>' . $nibwp_h($l) . '</li>', nibwp_rescue_plan_lines((int) $nibwp_rec['set']))) . '</ul>',
    '<form method="post"><input type="hidden" name="t" value="' . $nibwp_h($nibwp_token) . '">'
    . '<button class="primary" type="submit" name="do" value="undo">Undo the AI change</button>'
    . '<button type="submit" name="do" value="pause">Only pause AI tools</button></form>',
    '<p style="margin-top:16px;color:#646970;font-size:13px">This link works once and expires seven days after it was sent.</p>',
]);
