<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * The Connect page: what is connected first, then three steps to add a tool.
 *
 * People come here for two jobs. Once, to connect their first tool. Every time
 * after, to see what is connected, add the same tool on another computer, or
 * switch off a key nobody uses. The old page was a five-step accordion for the
 * first job with the second folded into a "Manage" box at the bottom, so a
 * return visit could not tell whether picking another tool would add a
 * connection or replace the one that already worked.
 *
 * So the page opens on the connections, and adding one is a separate wizard:
 * pick the tool, choose how it signs in, paste and check. Every key is named
 * after its tool and remembered against it, which is what makes the list
 * readable, and the last step watches for the tool's first request so nobody
 * has to guess whether it worked.
 */

/**
 * The tools the page can set up.
 *
 * `oauth`: the tool speaks remote MCP, so it can sign in and never holds a key.
 * `local`: it runs on this machine, which decides whether a site on a private
 * hostname is reachable at all. `group`, `desc` and `hue` dress the picker.
 *
 * @return array<string, array{label: string, oauth: bool, local: bool, group: string, desc: string, hue: int}>
 */
function nibwp_connect_clients(): array
{
    static $out = null;
    if ($out !== null) {
        return $out;
    }

    $oauth_capable = function_exists('nibwp_oauth_remote_client_labels')
        ? nibwp_oauth_remote_client_labels()
        : [];

    // Browser assistants run in a vendor's cloud; everything else runs here.
    $cloud = ['claude-ai' => true, 'chatgpt' => true];

    $clients = [
        'claude-code'    => ['Claude Code', 'terminal', __('Anthropic’s coding agent, in your terminal', 'nibwp'), 22],
        'codex'          => ['Codex', 'terminal', __('OpenAI’s coding agent', 'nibwp'), 160],
        'gemini-cli'     => ['Gemini CLI', 'terminal', __('Google’s agent, in your terminal', 'nibwp'), 215],
        'opencode'       => ['OpenCode', 'terminal', __('Open-source agent for the terminal', 'nibwp'), 290],
        'claude-desktop' => ['Claude Desktop', 'app', __('Claude’s app for Mac and Windows', 'nibwp'), 22],
        'claude-ai'      => ['Claude.ai', 'app', __('Claude in your browser, synced to the app', 'nibwp'), 22],
        'chatgpt'        => ['ChatGPT', 'app', __('Added as a connector, in developer mode', 'nibwp'), 160],
        'cursor'         => ['Cursor', 'editor', __('AI code editor', 'nibwp'), 240],
        'vscode'         => ['VS Code', 'editor', __('Agent mode, with the model you choose', 'nibwp'), 205],
        'windsurf'       => ['Windsurf', 'editor', __('AI code editor with its own agent', 'nibwp'), 175],
        'antigravity'    => ['Antigravity', 'editor', __('Google’s agent-first editor', 'nibwp'), 228],
        'zed'            => ['Zed', 'editor', __('Fast editor with a built-in agent', 'nibwp'), 265],
        'github-copilot' => ['GitHub Copilot', 'addon', __('Copilot agent mode, inside VS Code', 'nibwp'), 255],
        'cline'          => ['Cline', 'addon', __('Open-source agent extension for VS Code', 'nibwp'), 140],
        'roo-code'       => ['Roo Code', 'addon', __('VS Code agent with custom modes', 'nibwp'), 340],
        'kilo-code'      => ['Kilo Code', 'addon', __('Agent extension for VS Code and JetBrains', 'nibwp'), 48],
        'amazon-q'       => ['Amazon Q', 'addon', __('AWS assistant for your editor', 'nibwp'), 30],
        'other'          => [__('Another tool', 'nibwp'), 'other', __('Any tool that can add an MCP server', 'nibwp'), 220],
    ];

    $out = [];
    foreach ($clients as $key => [$label, $group, $desc, $hue]) {
        $out[$key] = [
            'label' => $label,
            'oauth' => isset($oauth_capable[$key]),
            'local' => !isset($cloud[$key]),
            'group' => $group,
            'desc'  => $desc,
            'hue'   => $hue,
        ];
    }

    return $out;
}

/**
 * Which route a given client should be shown.
 *
 * Returns 'oauth' or 'password'. A client that speaks remote MCP signs in —
 * unless it runs in a vendor's cloud and this site is on an address that cloud
 * cannot reach, in which case sign-in is a dead end and the page must not offer
 * it as though it were a choice.
 */
function nibwp_connect_route_for(string $client): string
{
    $clients = nibwp_connect_clients();
    $info = $clients[$client] ?? null;
    if ($info === null || !$info['oauth']) {
        return 'password';
    }

    $available = function_exists('nibwp_oauth_availability') ? nibwp_oauth_availability() : ['ok' => false];
    if (empty($available['ok'])) {
        return 'password';
    }

    $reachable = function_exists('nibwp_oauth_host_is_cloud_reachable')
        ? nibwp_oauth_host_is_cloud_reachable()
        : true;

    if (!$info['local'] && !$reachable) {
        return 'password';
    }

    return 'oauth';
}

/**
 * Why a client cannot sign in here, or '' when it can.
 *
 * Where sign-in genuinely cannot work — a cloud assistant against a private
 * hostname, OAuth unavailable, or a host that will not serve discovery — the
 * option is disabled with the reason rather than offered and then failing in
 * the customer's AI client with a message from their vendor rather than us.
 */
function nibwp_connect_oauth_blocker(string $client): string
{
    if ($client === '' || nibwp_connect_route_for($client) === 'oauth') {
        return '';
    }

    $info = nibwp_connect_clients()[$client] ?? null;
    if ($info === null) {
        return __('This tool has no remote MCP support, so it cannot sign in.', 'nibwp');
    }

    $available = function_exists('nibwp_oauth_availability') ? nibwp_oauth_availability() : ['ok' => true];
    if (empty($available['ok'])) {
        return (string) ($available['message'] ?? '') !== ''
            ? (string) $available['message']
            : __('Sign-in is not available on this site yet.', 'nibwp');
    }

    if (function_exists('nibwp_oauth_discovery_probe')) {
        $served = nibwp_oauth_discovery_probe();
        if (empty($served['ok'])) {
            return (string) $served['message'];
        }
    }
    if (!$info['oauth']) {
        return sprintf(
            /* translators: %s: the AI client's name */
            __('%s cannot sign in — it has no remote MCP support.', 'nibwp'),
            $info['label']
        );
    }

    return __('This site is on a local address, which an assistant running in the cloud cannot reach.', 'nibwp');
}

/**
 * Why a client cannot use a key here, or '' when it can.
 *
 * A key is pasted into a config file on the machine running the tool. Browser
 * assistants have no such file — they connect from their vendor's servers.
 */
function nibwp_connect_key_blocker(string $client): string
{
    $info = nibwp_connect_clients()[$client] ?? null;
    if ($info !== null && !$info['local']) {
        return sprintf(
            /* translators: %s: the AI client's name */
            __('%s connects from its own servers, so it signs in instead of using a key.', 'nibwp'),
            $info['label']
        );
    }

    $status = nibwp_app_passwords_status();

    return $status['available'] ? '' : (string) $status['message'];
}

/**
 * The key a request just created, so the last step can watch for its first use.
 */
function nibwp_connect_new_key_uuid(?string $set = null): string
{
    static $uuid = '';
    if ($set !== null) {
        $uuid = $set;
    }

    return $uuid;
}

/**
 * Remember which tool a new key was made for.
 *
 * Kept in user meta against the key's uuid, because WordPress stores nothing
 * on an application password but its name. Entries for keys that no longer
 * exist are dropped on the way, so the map never outgrows the key list.
 */
function nibwp_connect_remember_key(string $uuid, string $client): void
{
    nibwp_connect_new_key_uuid($uuid);
    if (!isset(nibwp_connect_clients()[$client])) {
        return;
    }

    $user_id = get_current_user_id();
    $map = get_user_meta($user_id, 'nibwp_key_clients', true);
    $map = is_array($map) ? $map : [];
    $map[$uuid] = $client;

    $live = array_flip(array_column(nibwp_get_mcp_passwords(), 'uuid'));
    update_user_meta($user_id, 'nibwp_key_clients', array_intersect_key($map, $live));
}

/**
 * A key's name without the prefix that marks it as ours.
 */
function nibwp_connect_key_label(string $name): string
{
    return str_starts_with($name, 'NIBWP: ') ? trim(substr($name, 7)) : $name;
}

/**
 * Best guess at the tool behind a name, for keys made before tools were
 * remembered and for sign-in connections, which carry only a client name.
 * The longest match wins, so "Claude Code" is not read as "VS Code".
 */
function nibwp_connect_guess_client(string $name): string
{
    $hay = strtolower($name);
    $best = '';
    $len = 0;
    foreach (nibwp_connect_clients() as $key => $info) {
        if ($key === 'other') {
            continue;
        }
        foreach ([strtolower($info['label']), $key] as $needle) {
            if (strlen($needle) > $len && str_contains($hay, $needle)) {
                $best = $key;
                $len = strlen($needle);
            }
        }
    }

    return $best;
}

/**
 * The current user's NibWP keys, newest first, each with its tool.
 *
 * @return list<array{uuid: string, name: string, client: string, created: int, last_used: int}>
 */
function nibwp_connect_keys(): array
{
    $map = get_user_meta(get_current_user_id(), 'nibwp_key_clients', true);
    $map = is_array($map) ? $map : [];

    $keys = [];
    foreach (nibwp_get_mcp_passwords() as $pw) {
        $uuid = (string) ($pw['uuid'] ?? '');
        $name = nibwp_connect_key_label((string) ($pw['name'] ?? ''));
        $keys[] = [
            'uuid' => $uuid,
            'name' => $name,
            'client' => (string) ($map[$uuid] ?? nibwp_connect_guess_client($name)),
            'created' => (int) ($pw['created'] ?? 0),
            'last_used' => (int) ($pw['last_used'] ?? 0),
        ];
    }
    usort($keys, static fn(array $a, array $b): int => $b['created'] <=> $a['created']);

    return $keys;
}

/**
 * A key nobody has used for 30 days. One that was never used counts from the
 * day it was made, so a key created this morning is not flagged as stale.
 *
 * @param array{created: int, last_used: int} $key
 */
function nibwp_connect_is_unused(array $key, ?int $now = null): bool
{
    $now = $now ?? time();
    $ref = $key['last_used'] > 0 ? $key['last_used'] : $key['created'];

    return $ref < $now - 30 * DAY_IN_SECONDS;
}

/**
 * 'live', 'idle', 'waiting' or 'off' — the dot beside a connection.
 *
 * WordPress records a key's use at most once a day, so "live" means used this
 * week rather than this minute; the label beside it says exactly when. A key
 * never used for a week is not still waiting for anything, so it reads "off".
 */
function nibwp_connect_status(int $last_used, int $created = 0, ?int $now = null): string
{
    $week = ($now ?? time()) - 7 * DAY_IN_SECONDS;
    if ($last_used <= 0) {
        return $created >= $week ? 'waiting' : 'off';
    }

    return $last_used >= $week ? 'live' : 'idle';
}

function nibwp_connect_ago(int $ts): string
{
    return $ts > 0
        ? sprintf(
            /* translators: %s: human time difference */
            __('%s ago', 'nibwp'),
            human_time_diff($ts)
        )
        : __('Not yet', 'nibwp');
}

/**
 * Every live connection: keys and sign-ins, most recently used first.
 *
 * @return list<array{id: string, method: string, client: string, name: string, created: int, last_used: int}>
 */
function nibwp_connect_connections(): array
{
    $rows = [];
    foreach (nibwp_connect_keys() as $key) {
        $rows[] = [
            'id' => $key['uuid'],
            'conn' => 'key:' . $key['uuid'],
            'method' => 'key',
            'client' => $key['client'],
            'name' => $key['name'],
            'created' => $key['created'],
            'last_used' => $key['last_used'],
        ];
    }

    $signins = function_exists('nibwp_oauth_user_connections') ? nibwp_oauth_user_connections() : [];
    foreach ($signins as $conn) {
        $rows[] = [
            'id' => (string) $conn['id'],
            'conn' => (string) ($conn['client_id'] ?? ''),
            'method' => 'oauth',
            'client' => nibwp_connect_guess_client((string) $conn['name']),
            'name' => (string) $conn['name'],
            'created' => (int) $conn['created'],
            'last_used' => (int) $conn['last_used'],
        ];
    }

    usort($rows, static fn(array $a, array $b): int => [$b['last_used'], $b['created']] <=> [$a['last_used'], $a['created']]);

    return $rows;
}

/**
 * Has the tool being set up made its first request yet?
 *
 * A new key is watched by its uuid. A pasted key is not known by uuid, so any
 * of ours used since the wizard opened counts. Sign-in counts once a token is
 * approved or used after that moment.
 *
 * @return array{connected: bool, name?: string}
 */
function nibwp_connect_check(string $method, string $uuid, int $since): array
{
    if ($method === 'oauth') {
        $signins = function_exists('nibwp_oauth_user_connections') ? nibwp_oauth_user_connections() : [];
        foreach ($signins as $conn) {
            if (max((int) $conn['created'], (int) $conn['last_used']) >= $since) {
                return ['connected' => true, 'name' => (string) $conn['name']];
            }
        }

        return ['connected' => false];
    }

    foreach (nibwp_get_mcp_passwords() as $pw) {
        $used = (int) ($pw['last_used'] ?? 0);
        $hit = $uuid !== '' ? ($pw['uuid'] ?? '') === $uuid && $used > 0 : $used >= $since;
        if ($hit) {
            return ['connected' => true, 'name' => nibwp_connect_key_label((string) $pw['name'])];
        }
    }

    return ['connected' => false];
}

add_action('wp_ajax_nibwp_connect_check', static function (): void {
    check_ajax_referer('nibwp_connect_check');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }

    $method = isset($_POST['method']) && $_POST['method'] === 'oauth' ? 'oauth' : 'key';
    $uuid = isset($_POST['uuid']) ? sanitize_text_field(wp_unslash((string) $_POST['uuid'])) : '';
    $since = isset($_POST['since']) ? absint($_POST['since']) : time();

    wp_send_json_success(nibwp_connect_check($method, $uuid, $since));
});


/**
 * Switch off every key unused for 30 days.
 *
 * The set is worked out again here rather than taken from the form, so a
 * crafted request can only ever remove keys that really are stale.
 */
add_action('admin_post_nibwp_connect_revoke_unused', static function (): void {
    if (!current_user_can('manage_options')) {
        wp_die('', '', ['response' => 403]);
    }
    check_admin_referer('nibwp_connect_revoke_unused');

    $count = 0;
    foreach (nibwp_connect_keys() as $key) {
        if (nibwp_connect_is_unused($key)
            && WP_Application_Passwords::delete_application_password(get_current_user_id(), $key['uuid']) === true) {
            $count++;
        }
    }

    wp_safe_redirect(admin_url('admin.php?page=nibwp-connect&nibwp_tab=connections&nibwp_result=revoked_unused&n=' . $count));
    exit();
});

/**
 * The tools offered first. Most people use one of these, so they get one
 * click; the rest sit in a searchable list below.
 *
 * @return list<string>
 */
function nibwp_connect_popular(): array
{
    return ['claude-code', 'claude-desktop', 'cursor', 'vscode', 'codex'];
}

/**
 * A tool's own logo, so nobody has to read a name to find their tool.
 *
 * The files are bundled SVGs drawn in currentColor where the mark is single
 * colour, so they follow the dark theme.
 */
function nibwp_connect_logo(string $client): void
{
    static $cache = [];
    if (!isset($cache[$client])) {
        $path = dirname(__DIR__) . '/assets/images/tools/' . sanitize_key($client) . '.svg';
        $svg = is_readable($path) ? (string) file_get_contents($path) : '';
        $cache[$client] = (string) preg_replace('#<title>.*?</title>#s', '', $svg);
    }

    if ($cache[$client] === '') {
        printf('<span class="nw-cx-logo is-none" aria-hidden="true">%s</span>', $client === 'other' ? '+' : '?');
        return;
    }

    echo '<span class="nw-cx-logo" aria-hidden="true">' . $cache[$client] . '</span>'; // phpcs:ignore -- bundled file, no input.
}

function nibwp_connect_dot(string $status): void
{
    printf('<span class="nw-cx-dot is-%s" aria-hidden="true"></span>', esc_attr($status));
}

/**
 * The Disconnect button: an icon with a short tooltip, the same on every row.
 */
function nibwp_connect_disconnect_button(string $name = ''): void
{
    $label = __('Disconnect', 'nibwp');
    printf(
        '<button type="submit"%s class="nw-cx-icon is-danger" data-tip="%s" aria-label="%s">%s</button>',
        $name !== '' ? ' name="' . esc_attr($name) . '"' : '',
        esc_attr($label),
        esc_attr($label),
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m19 5 3-3"/><path d="m2 22 3-3"/><path d="M6.3 20.3a2.4 2.4 0 0 0 3.4 0L12 18l-6-6-2.3 2.3a2.4 2.4 0 0 0 0 3.4Z"/><path d="M7.5 13.5 10 11"/><path d="M10.5 16.5 13 14"/><path d="m12 6 6 6 2.3-2.3a2.4 2.4 0 0 0 0-3.4l-2.6-2.6a2.4 2.4 0 0 0-3.4 0Z"/></svg>' // phpcs:ignore -- literal markup.
    );
}

/**
 * The form that switches one key off. Posts to the page itself, where
 * nibwp_handle_revoke_password() picks it up on admin_init.
 */
function nibwp_connect_revoke_form(string $uuid): void
{
    ?>
    <form method="post" class="nw-cx-inline"
          onsubmit="return confirm(<?php echo esc_attr((string) wp_json_encode(__('Disconnect this tool? The key it uses stops working at once.', 'nibwp'))); ?>);">
        <input type="hidden" name="nibwp_revoke_uuid" value="<?php echo esc_attr($uuid); ?>">
        <input type="hidden" name="nibwp_tab" value="connections">
        <input type="hidden" name="_wpnonce" value="<?php echo esc_attr((string) wp_create_nonce('nibwp_revoke_password_' . $uuid)); ?>">
        <?php nibwp_connect_disconnect_button('nibwp_revoke_password'); ?>
    </form>
    <?php
}

/**
 * Everything connected, as one compact list: keys and sign-ins together.
 *
 * Also rendered alone when the MCP dependency is missing, because existing
 * keys must stay revocable even when nothing can connect.
 *
 * @param list<array{id: string, method: string, client: string, name: string, created: int, last_used: int}> $connections
 */
function nibwp_connect_render_list(array $connections): void
{
    $clients = nibwp_connect_clients();
    $unused = 0;
    foreach ($connections as $conn) {
        if ($conn['method'] === 'key' && nibwp_connect_is_unused($conn)) {
            $unused++;
        }
    }
    $date = nibwp_get_datetime_format('M j, Y');
    $status_text = [
        'live' => __('Connected', 'nibwp'),
        'idle' => __('Idle', 'nibwp'),
        'waiting' => __('Waiting for first use', 'nibwp'),
        'off' => __('Never used', 'nibwp'),
    ];
    ?>
    <div class="nw-cx-keys-head">
        <p class="nw-cx-lead"><?php esc_html_e('Every tool that can reach this site. Disconnect one and it stops at once; the others keep working.', 'nibwp'); ?></p>
        <?php if ($unused > 0): ?>
            <div class="nw-cx-chips" role="group" aria-label="<?php esc_attr_e('Filter connections', 'nibwp'); ?>">
                <button type="button" class="nw-cx-chip" data-cx-filter="all" aria-pressed="true"><?php
                    /* translators: %d: number of connections */
                    echo esc_html(sprintf(__('All %d', 'nibwp'), count($connections)));
                ?></button>
                <button type="button" class="nw-cx-chip" data-cx-filter="unused" aria-pressed="false"><?php
                    /* translators: %d: number of keys */
                    echo esc_html(sprintf(__('Not used in 30 days · %d', 'nibwp'), $unused));
                ?></button>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($unused > 0): ?>
        <div class="nw-cx-bulk" data-cx-bulk hidden>
            <span><?php echo esc_html(sprintf(
                /* translators: %d: number of keys */
                _n('%d key has not signed in for 30 days or more.', '%d keys have not signed in for 30 days or more.', $unused, 'nibwp'),
                $unused
            )); ?></span>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                  onsubmit="return confirm(<?php echo esc_attr((string) wp_json_encode(__('Disconnect these? Any tool still using one of these keys loses access.', 'nibwp'))); ?>);">
                <?php wp_nonce_field('nibwp_connect_revoke_unused'); ?>
                <input type="hidden" name="action" value="nibwp_connect_revoke_unused">
                <button type="submit" class="nw-cx-btn-danger"><?php echo esc_html(sprintf(
                    /* translators: %d: number of keys */
                    _n('Disconnect this key', 'Disconnect these %d keys', $unused, 'nibwp'),
                    $unused
                )); ?></button>
            </form>
        </div>
    <?php endif; ?>

    <?php if ($connections === []): ?>
        <p class="nw-cx-empty"><?php esc_html_e('Nothing is connected yet. Tools you connect show up here.', 'nibwp'); ?></p>
        <?php return; ?>
    <?php endif; ?>

    <div class="nw-cx-tablewrap">
        <table class="nw-cx-table">
            <thead>
                <tr>
                    <th scope="col"><?php esc_html_e('Tool', 'nibwp'); ?></th>
                    <th scope="col"><?php esc_html_e('Signs in with', 'nibwp'); ?></th>
                    <th scope="col"><?php esc_html_e('Last used', 'nibwp'); ?></th>
                    <th scope="col"><?php esc_html_e('Added', 'nibwp'); ?></th>
                    <th scope="col"><?php esc_html_e('Access', 'nibwp'); ?></th>
                    <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'nibwp'); ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($connections as $conn): ?>
                    <?php
                    $tool = $clients[$conn['client']]['label'] ?? '';
                    $is_key = $conn['method'] === 'key';
                    $stale = $is_key && nibwp_connect_is_unused($conn);
                    $status = nibwp_connect_status($conn['last_used'], $conn['created']);
                    ?>
                    <tr data-cx-unused="<?php echo $stale ? '1' : '0'; ?>">
                        <td>
                            <span class="nw-cx-who">
                                <?php nibwp_connect_logo($conn['client'] !== '' ? $conn['client'] : 'unknown'); ?>
                                <span class="nw-cx-who__text">
                                    <strong><?php echo esc_html($tool !== '' ? $tool : $conn['name']); ?></strong>
                                    <?php if ($tool !== '' && $conn['name'] !== $tool): ?>
                                        <span><?php echo esc_html($conn['name']); ?></span>
                                    <?php endif; ?>
                                </span>
                            </span>
                        </td>
                        <td class="is-muted"><?php echo esc_html($is_key ? __('A key', 'nibwp') : __('WordPress sign-in', 'nibwp')); ?></td>
                        <td>
                            <span class="nw-cx-when">
                                <?php nibwp_connect_dot($stale ? 'off' : $status); ?>
                                <span><?php echo esc_html($conn['last_used'] > 0 ? nibwp_connect_ago($conn['last_used']) : $status_text[$status]); ?></span>
                            </span>
                        </td>
                        <td class="is-muted"><?php echo esc_html($conn['created'] > 0 ? (string) wp_date($date, $conn['created']) : '—'); ?></td>
                        <td><?php nibwp_connect_access_cell((string) ($conn['conn'] ?? '')); ?></td>
                        <td class="nw-cx-table__act">
                            <?php if ($is_key): ?>
                                <?php nibwp_connect_revoke_form($conn['id']); ?>
                            <?php else: ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="nw-cx-inline"
                                      onsubmit="return confirm(<?php echo esc_attr((string) wp_json_encode(__('Disconnect this tool? It loses access at once and has to sign in again.', 'nibwp'))); ?>);">
                                    <?php wp_nonce_field('nibwp_oauth_revoke_' . $conn['id']); ?>
                                    <input type="hidden" name="action" value="nibwp_oauth_revoke">
                                    <input type="hidden" name="token_id" value="<?php echo esc_attr($conn['id']); ?>">
                                    <?php nibwp_connect_disconnect_button(); ?>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

/**
 * How much one connection may do: Read only, Content or Full (Pro). Saves on
 * change; without Pro it shows Full, locked.
 */
function nibwp_connect_access_cell(string $conn): void
{
    $pro = function_exists('nibwp_guard_access_of');
    $on = $pro && nibwp_guard_on();
    $level = $on && $conn !== '' ? nibwp_guard_access_of($conn) : 'full';
    $levels = [
        'read' => __('Read only', 'nibwp'),
        'content' => __('Content', 'nibwp'),
        'full' => __('Full', 'nibwp'),
    ];
    $tip = !$pro
        ? __('Choosing what each tool may do is part of NibWP Pro.', 'nibwp')
        : ($on
            ? __('Read only: looks, changes nothing. Content: posts, pages, media, menus, products. Full: everything, code and settings too.', 'nibwp')
            : __('Turn on access levels in History → Settings first.', 'nibwp'));
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="nw-cx-inline nw-cx-access">
        <input type="hidden" name="action" value="nibwp_history_access">
        <input type="hidden" name="conn" value="<?php echo esc_attr($conn); ?>">
        <?php wp_nonce_field('nibwp_history_access'); ?>
        <select name="level" data-tip="<?php echo esc_attr($tip); ?>" aria-label="<?php esc_attr_e('Access', 'nibwp'); ?>" <?php disabled(!$on || $conn === ''); ?> onchange="this.form.submit()">
            <?php foreach ($levels as $key => $label): ?>
                <option value="<?php echo esc_attr($key); ?>" <?php selected($level, $key); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="button"><?php esc_html_e('Save', 'nibwp'); ?></button></noscript>
    </form>
    <?php
}

/**
 * One tool in the picker.
 *
 * @param array{label: string, desc: string} $info
 */
function nibwp_connect_render_tool(string $key, array $info, bool $connected, string $class): void
{
    ?>
    <button type="button" class="<?php echo esc_attr($class); ?>" data-cx-pick="<?php echo esc_attr($key); ?>"
            data-cx-terms="<?php echo esc_attr(strtolower($info['label'] . ' ' . $key . ' ' . $info['desc'])); ?>">
        <?php nibwp_connect_logo($key); ?>
        <span class="nw-cx-tool__text">
            <span class="nw-cx-tool__name"><?php echo esc_html($info['label']); ?></span>
            <span class="nw-cx-tool__desc"><?php echo esc_html($info['desc']); ?></span>
        </span>
        <?php if ($connected): ?>
            <span class="nw-cx-tool__on"><?php esc_html_e('Connected', 'nibwp'); ?></span>
        <?php endif; ?>
    </button>
    <?php
}

/**
 * Why application passwords are off here, and where to turn them back on.
 * Shown under the key option when WordPress will not issue one.
 */
function nibwp_connect_render_app_password_help(): void
{
    $status = nibwp_app_passwords_status();
    if ($status['available']) {
        return;
    }
    ?>
    <details class="nw-cx-help">
        <summary><?php esc_html_e('Why can I not create a key?', 'nibwp'); ?></summary>
        <?php if ($status['reason'] === 'unsupported'): ?>
            <?php if (nibwp_likely_local_http()): ?>
                <p><?php esc_html_e('This site is on a local hostname over HTTP. Add this line to your wp-config.php (above the "/* That\'s all" comment), then reload:', 'nibwp'); ?></p>
                <pre>define('WP_ENVIRONMENT_TYPE', 'local');</pre>
            <?php endif; ?>
            <p><?php esc_html_e('WordPress only issues keys over HTTPS, because anyone able to read the traffic could otherwise capture one. Serve this site over HTTPS, or mark a local copy as local with the line above.', 'nibwp'); ?></p>
        <?php else: ?>
            <p><?php esc_html_e('This site supports keys, but something is switching them off on purpose — almost always a security plugin, or code that filters the feature to "disabled".', 'nibwp'); ?></p>
            <ul>
                <li><?php esc_html_e('Wordfence → Login Security → Settings → uncheck "Disable WordPress application passwords".', 'nibwp'); ?></li>
                <li><?php esc_html_e('Solid Security (iThemes) → WordPress Tweaks → allow Application Passwords.', 'nibwp'); ?></li>
                <li><?php esc_html_e('All-In-One WP Security → find the Application Passwords toggle and turn it on.', 'nibwp'); ?></li>
                <li><?php esc_html_e('Custom code / must-use plugin: remove any wp_is_application_passwords_available filter or the WP_APPLICATION_PASSWORDS constant set to false.', 'nibwp'); ?></li>
            </ul>
        <?php endif; ?>
    </details>
    <?php
}


/**
 * The three steps: pick the tool, choose how it signs in, paste and check.
 *
 * @param list<string> $connected Tools that already have a connection.
 */
function nibwp_connect_render_wizard(array $connected, ?WP_Error $error, string $secret): void
{
    $clients = nibwp_connect_clients();
    $popular = nibwp_connect_popular();
    ?>
    <div class="nw-cx-wizard">
        <div class="nw-cx-wizard__top">
            <ol class="nw-cx-stepper" aria-label="<?php esc_attr_e('Steps', 'nibwp'); ?>">
                <?php foreach ([1 => __('Pick your tool', 'nibwp'), 2 => __('Sign in', 'nibwp'), 3 => __('Paste and check', 'nibwp')] as $n => $label): ?>
                    <li class="nw-cx-stepper__item" data-cx-dot="<?php echo (int) $n; ?>">
                        <span class="nw-cx-stepper__n" aria-hidden="true"><span><?php echo (int) $n; ?></span><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span>
                        <span data-cx-label data-default="<?php echo esc_attr($label); ?>"><?php echo esc_html($label); ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
            <button type="button" class="nw-cx-back" data-cx-back hidden>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                <span data-cx-back-label><?php esc_html_e('Back', 'nibwp'); ?></span>
            </button>
        </div>

        <section class="nw-cx-step" data-cx-step="1" aria-labelledby="nw-cx-h1">
            <div>
                <h2 id="nw-cx-h1" tabindex="-1"><?php esc_html_e('Which AI tool are you connecting?', 'nibwp'); ?></h2>
                <p class="nw-cx-lead"><?php esc_html_e('The next steps change to fit the tool you pick. Picking a tool that is already connected adds a second connection; the first one keeps working.', 'nibwp'); ?></p>
            </div>

            <div class="nw-cx-popular" data-cx-group>
                <?php foreach ($popular as $key): ?>
                    <?php nibwp_connect_render_tool($key, $clients[$key], in_array($key, $connected, true), 'nw-cx-pop'); ?>
                <?php endforeach; ?>
            </div>

            <div class="nw-cx-more">
                <label class="nw-cx-search">
                    <span><?php esc_html_e('Something else?', 'nibwp'); ?></span>
                    <input type="search" class="nw-cx-input" data-cx-q autocomplete="off"
                           placeholder="<?php echo esc_attr(sprintf(
                               /* translators: %d: number of AI tools */
                               __('Search all %d tools…', 'nibwp'),
                               count($clients) - 1
                           )); ?>">
                </label>
                <div class="nw-cx-list" data-cx-group>
                    <?php foreach ($clients as $key => $info): ?>
                        <?php if (in_array($key, $popular, true) || $key === 'other') { continue; } ?>
                        <?php nibwp_connect_render_tool($key, $info, in_array($key, $connected, true), 'nw-cx-row'); ?>
                    <?php endforeach; ?>
                    <?php nibwp_connect_render_tool('other', $clients['other'], false, 'nw-cx-row is-other'); ?>
                </div>
                <p class="nw-cx-empty" data-cx-none hidden><?php esc_html_e('No tool matches that. "Another tool" works with anything that can add an MCP server.', 'nibwp'); ?></p>
                <p class="nw-cx-disclaimer"><?php esc_html_e('NibWP is not affiliated with, endorsed or sponsored by any of these tools. Their names and logos belong to their owners and are shown only to help you find yours.', 'nibwp'); ?></p>
            </div>
        </section>

        <section class="nw-cx-step" data-cx-step="2" aria-labelledby="nw-cx-h2" hidden>
            <h2 id="nw-cx-h2" tabindex="-1" data-cx-title-signin></h2>
            <p class="nw-cx-lead"><?php esc_html_e('Each connection gets its own access, so you can disconnect one later without touching the others.', 'nibwp'); ?></p>

            <div class="nw-cx-methods" role="radiogroup" aria-labelledby="nw-cx-h2">
                <button type="button" role="radio" aria-checked="false" class="nw-cx-method" data-cx-method="key">
                    <span class="nw-cx-method__top">
                        <span class="nw-cx-method__title"><?php esc_html_e('Create a key', 'nibwp'); ?></span>
                        <span class="nw-cx-pill"><?php esc_html_e('Recommended', 'nibwp'); ?></span>
                        <span class="nw-cx-toggle" aria-hidden="true"></span>
                    </span>
                    <span class="nw-cx-method__note"><?php esc_html_e('A key made just for this connection, already filled into the setup on the next step. Works with every tool on every host.', 'nibwp'); ?></span>
                    <span class="nw-cx-method__why" data-cx-why hidden></span>
                </button>
                <button type="button" role="radio" aria-checked="false" class="nw-cx-method" data-cx-method="oauth">
                    <span class="nw-cx-method__top">
                        <span class="nw-cx-method__title"><?php esc_html_e('Sign in with WordPress', 'nibwp'); ?></span>
                        <span class="nw-cx-toggle" aria-hidden="true"></span>
                    </span>
                    <span class="nw-cx-method__note"><?php esc_html_e('The tool opens this site in your browser and you approve it once. Nothing to copy, and no key that could leak.', 'nibwp'); ?></span>
                    <span class="nw-cx-method__why" data-cx-why hidden></span>
                </button>
            </div>
            <?php nibwp_connect_render_app_password_help(); ?>

            <?php if ($error !== null): ?>
                <div class="nw-cx-error" role="alert"><?php echo esc_html($error->get_error_message()); ?></div>
            <?php endif; ?>

            <form method="post" class="nw-cx-keyform" data-cx-keyform>
                <?php wp_nonce_field('nibwp_create_password'); ?>
                <input type="hidden" name="nibwp_create_password" value="1">
                <input type="hidden" name="nibwp_connect_client" value="" data-cx-client-field>
                <label class="nw-cx-field">
                    <span><?php esc_html_e('Name for this key', 'nibwp'); ?></span>
                    <input type="text" class="nw-cx-input" name="nibwp_password_name" maxlength="70" data-cx-keyname>
                </label>
                <p class="nw-cx-hint"><?php esc_html_e('Shows in your connections so you can tell keys apart. Connecting the same tool on a second computer? Add the computer to the name.', 'nibwp'); ?></p>
            </form>

            <details class="nw-cx-have" data-cx-have<?php echo $error !== null && isset($_POST['nibwp_use_existing_password']) ? ' open' : ''; ?>>
                <summary><?php esc_html_e('I already have a key for this site', 'nibwp'); ?></summary>
                <form method="post" class="nw-cx-have__form">
                    <?php wp_nonce_field('nibwp_use_existing_password'); ?>
                    <input type="hidden" name="nibwp_connect_client" value="" data-cx-client-field>
                    <label class="nw-cx-field">
                        <span><?php esc_html_e('Paste the key', 'nibwp'); ?></span>
                        <input type="text" class="nw-cx-input is-mono" name="nibwp_existing_password" placeholder="xxxx xxxx xxxx xxxx xxxx xxxx" autocomplete="off">
                    </label>
                    <button type="submit" name="nibwp_use_existing_password" class="nibwp-btn-ghost"><?php esc_html_e('Use this key', 'nibwp'); ?></button>
                    <p class="nw-cx-hint"><?php esc_html_e('It only fills in the setup on the next step and is never stored on this site.', 'nibwp'); ?></p>
                </form>
            </details>

            <div class="nw-cx-actions">
                <button type="button" class="nibwp-btn-primary nw-cx-go" data-cx-continue><?php esc_html_e('Continue', 'nibwp'); ?></button>
            </div>
        </section>

        <section class="nw-cx-step" data-cx-step="3" aria-labelledby="nw-cx-h3" hidden>
            <h2 id="nw-cx-h3" tabindex="-1" data-cx-title-paste></h2>
            <p class="nw-cx-lead" data-cx-lead></p>

            <div class="nw-cx-paste">
                <div class="nw-cx-paste__main">
                    <div class="nw-oc-warn" data-cx-warn hidden><strong><?php esc_html_e('Not available for this site', 'nibwp'); ?></strong><span data-cx-warn-text></span></div>
                    <div class="nw-cx-oneclick" data-cx-action hidden></div>

                    <div class="nw-cx-code" data-cx-code-wrap>
                        <div class="nw-cx-code__head">
                            <span class="nw-cx-code__hint" data-cx-hint></span>
                            <button type="button" class="nw-cx-copy" data-cx-copy="code"><?php esc_html_e('Copy', 'nibwp'); ?></button>
                        </div>
                        <pre data-cx-code></pre>
                    </div>
                    <div class="nw-cx-code" data-cx-extra-wrap hidden>
                        <div class="nw-cx-code__head">
                            <span class="nw-cx-code__hint"><?php esc_html_e('Or by hand', 'nibwp'); ?></span>
                            <button type="button" class="nw-cx-copy" data-cx-copy="extra"><?php esc_html_e('Copy', 'nibwp'); ?></button>
                        </div>
                        <pre data-cx-extra></pre>
                    </div>
                    <ul class="nw-cx-paths" data-cx-paths hidden></ul>

                    <div class="nw-cx-prompt">
                        <span><strong><?php esc_html_e('Rather not edit files?', 'nibwp'); ?></strong> <span data-cx-prompt-text></span></span>
                        <button type="button" class="nibwp-btn-ghost" data-cx-copy="prompt"><?php esc_html_e('Copy prompt', 'nibwp'); ?></button>
                    </div>

                    <?php if ($secret !== ''): ?>
                        <div class="nw-cx-secret" data-cx-secret>
                            <span><?php esc_html_e('Your new key', 'nibwp'); ?></span>
                            <code><?php echo esc_html($secret); ?></code>
                            <button type="button" class="nw-cx-copy" data-cx-copy="secret"><?php esc_html_e('Copy key', 'nibwp'); ?></button>
                            <p class="nw-cx-hint"><?php esc_html_e('It is already in the setup above. This is the only time it is shown, and it works like a password, so keep it to yourself.', 'nibwp'); ?></p>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="nw-cx-live" role="status" aria-live="polite" data-cx-live>
                    <div class="nw-cx-live__waiting">
                        <div class="nw-cx-live__head">
                            <svg class="nw-cx-spin" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-9-9"/></svg>
                            <strong data-cx-wait-title></strong>
                        </div>
                        <p data-cx-wait-text></p>
                        <details class="nw-cx-help">
                            <summary><?php esc_html_e('Not connecting?', 'nibwp'); ?></summary>
                            <ul>
                                <li><?php esc_html_e('Restart the tool fully after pasting the setup.', 'nibwp'); ?></li>
                                <li><?php esc_html_e('Open the MCP address in your browser. A short error message there means the site is reachable.', 'nibwp'); ?></li>
                                <li><?php
                                    printf(
                                        /* translators: %s: link to the Status page */
                                        esc_html__('A security plugin or firewall can block it. %s shows what it finds.', 'nibwp'),
                                        '<a href="' . esc_url(admin_url('admin.php?page=nibwp-status')) . '">' . esc_html__('Status', 'nibwp') . '</a>'
                                    );
                                ?></li>
                            </ul>
                        </details>
                    </div>
                    <div class="nw-cx-live__done">
                        <div class="nw-cx-live__head">
                            <span class="nw-cx-live__tick" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span>
                            <strong data-cx-done-title></strong>
                        </div>
                        <p><?php esc_html_e('It now shows under Your connections, where you can disconnect it at any time.', 'nibwp'); ?></p>
                        <div class="nw-cx-actions">
                            <a class="nibwp-btn-primary nw-cx-go" href="<?php echo esc_url(admin_url('admin.php?page=nibwp-connect&nibwp_tab=connections')); ?>"><?php esc_html_e('Done', 'nibwp'); ?></a>
                            <button type="button" class="nibwp-btn-ghost nw-cx-go" data-cx-restart><?php esc_html_e('Connect another tool', 'nibwp'); ?></button>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
    <?php
}

/**
 * The whole page body below the header.
 */
function nibwp_render_connect_flow(
    string $rest_url,
    string $username,
    string $display_password,
    $new_password,
    $existing_password,
    $create_error,
    $existing_error
): void {
    $enabled = function_exists('nibwp_is_enabled') ? (bool) nibwp_is_enabled() : true;
    $clients = nibwp_connect_clients();

    if (!$enabled) {
        nibwp_connect_render_first_visit();
        return;
    }

    $name = nibwp_get_mcp_server_name_default();
    $has_key = $new_password !== null || $existing_password !== null;
    $error = $create_error ?? $existing_error;

    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- both forms were nonce-checked by their handlers.
    $client = isset($_POST['nibwp_connect_client']) ? sanitize_key(wp_unslash((string) $_POST['nibwp_connect_client'])) : '';
    if (!isset($clients[$client])) {
        $client = 'other';
    }

    $start = ['step' => 1, 'client' => '', 'method' => ''];
    if ($has_key) {
        $start = ['step' => 3, 'client' => $client, 'method' => 'key'];
    } elseif ($error !== null) {
        $start = ['step' => 2, 'client' => $client, 'method' => 'key'];
    }

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view state.
    $tab = isset($_GET['nibwp_tab']) ? sanitize_key(wp_unslash((string) $_GET['nibwp_tab'])) : '';
    if (in_array($_GET['nibwp_result'] ?? '', ['revoked', 'disconnected', 'revoked_unused'], true)) {
        $tab = 'connections';
    }
    if (isset($_GET['nibwp_client_added']) || isset($_GET['nibwp_client_error']) || isset($_GET['nibwp_client_deleted'])) {
        $tab = 'advanced';
    }
    // phpcs:enable
    if ($has_key || $error !== null || !in_array($tab, ['connect', 'connections', 'advanced'], true)) {
        $tab = 'connect';
    }

    $key_setup = null;
    if ($has_key) {
        $configs = nibwp_build_configs($rest_url, $username, $display_password, $name);
        $cfg = $configs[$client] ?? null;
        if ($cfg === null) {
            $cfg = $configs['claude-desktop'];
            $cfg['hint'] = __('Add this to the tool’s MCP settings, in its list of servers.', 'nibwp');
            $cfg['paths'] = [];
        }
        $key_setup = [
            'cfg' => $cfg,
            'prompt' => nibwp_build_paste_to_agent_paragraph($rest_url, $username, $display_password, $name),
            'mcpb' => $client === 'claude-desktop' ? nibwp_build_mcpb_data_uri($rest_url, $username, $display_password) : '',
            'mcpbName' => 'nibwp-' . sanitize_file_name((string) wp_parse_url(home_url(), PHP_URL_HOST)) . '.mcpb',
        ];
    }

    $connections = nibwp_connect_connections();
    $connected = array_values(array_unique(array_filter(array_column($connections, 'client'))));

    $client_data = [];
    foreach ($clients as $key => $info) {
        $client_data[$key] = [
            'label' => $info['label'],
            'keyWhy' => nibwp_connect_key_blocker($key),
            'oauthWhy' => nibwp_connect_oauth_blocker($key),
        ];
    }

    $data = [
        'start' => $start,
        'tab' => $tab,
        'clients' => $client_data,
        'oauth' => nibwp_oauth_remote_configs($rest_url, $name),
        'keySetup' => $key_setup,
        'url' => $rest_url,
        'name' => $name,
        'check' => [
            'url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('nibwp_connect_check'),
            'since' => time(),
            'uuid' => $new_password !== null ? nibwp_connect_new_key_uuid() : '',
        ],
        't' => [
            'back2' => __('Pick another tool', 'nibwp'),
            'back3' => __('Back', 'nibwp'),
            'methodKey' => __('Create a key', 'nibwp'),
            'methodPasted' => __('Your key', 'nibwp'),
            'methodOauth' => __('Sign in with WordPress', 'nibwp'),
            /* translators: %s: the AI tool's name */
            'titleSignin' => __('How should %s sign in to this site?', 'nibwp'),
            /* translators: %s: the AI tool's name */
            'titlePaste' => __('Add this site to %s', 'nibwp'),
            /* translators: %s: the AI tool's name */
            'leadKey' => __('Your key is already in the setup below. Paste it into %s, then restart it.', 'nibwp'),
            /* translators: %s: the AI tool's name */
            'leadOauth' => __('Add the site to %s, then approve it once when your browser opens.', 'nibwp'),
            /* translators: %s: the AI tool's name */
            'promptText' => __('Paste one prompt into %s and it sets itself up.', 'nibwp'),
            'promptKeyWarn' => __('The prompt contains your key, so paste it only into your own tool.', 'nibwp'),
            /* translators: 1: MCP server name, 2: MCP server address */
            'promptOauth' => __('Add a remote MCP server to this AI tool. Name: %1$s. Address: %2$s. It signs in with OAuth: when you connect, a browser window opens on the WordPress site so I can approve it. After adding it, reload the MCP servers and list this server\'s tools to check that it works.', 'nibwp'),
            /* translators: %s: the AI tool's name */
            'waitTitle' => __('Waiting for %s…', 'nibwp'),
            /* translators: %s: the AI tool's name */
            'waitKey' => __('Paste the setup, restart %s and ask it anything about this site. It shows here the moment it connects.', 'nibwp'),
            /* translators: %s: the AI tool's name */
            'waitOauth' => __('Add the site, restart %s and approve it in your browser. It shows here the moment it connects.', 'nibwp'),
            /* translators: %s: the AI tool's name */
            'doneTitle' => __('%s is connected', 'nibwp'),
            'copied' => __('Copied', 'nibwp'),
            'mcpb' => __('Download the Claude Desktop installer', 'nibwp'),
            'mcpbNote' => __('Open the file with Claude Desktop and it installs with your key inside. Or paste the config below by hand.', 'nibwp'),
        ],
    ];

    $icons = [
        'connect' => '<path d="M12 5v14M5 12h14"/>',
        'connections' => '<path d="M9 7h11M9 12h11M9 17h11"/><circle cx="4.5" cy="7" r="1"/><circle cx="4.5" cy="12" r="1"/><circle cx="4.5" cy="17" r="1"/>',
        'advanced' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
    ];
    $tabs = [
        'connect' => [__('Connect a tool', 'nibwp'), null],
        'connections' => [__('Your connections', 'nibwp'), count($connections)],
        'advanced' => [__('Advanced', 'nibwp'), null],
    ];
    ?>
    <div class="nw-cx" id="nw-cx">
        <div class="nw-cx-bar">
            <div class="nw-cx-bar__switch">
                <?php nibwp_render_enable_toggle(); ?>
                <span class="nw-cx-bar__state">
                    <strong><?php esc_html_e('AI abilities are on', 'nibwp'); ?></strong>
                    <span><?php esc_html_e('AI tools can reach this site', 'nibwp'); ?></span>
                </span>
            </div>
            <div class="nw-cx-bar__addr">
                <label for="nw-cx-url"><?php esc_html_e('MCP address', 'nibwp'); ?></label>
                <div class="nw-status-copyrow">
                    <input type="text" readonly id="nw-cx-url" class="nw-status-copyrow__input" value="<?php echo esc_attr($rest_url); ?>">
                    <?php nibwp_status_copy_button('nw-cx-url', __('Copy', 'nibwp')); ?>
                </div>
            </div>
        </div>

        <div class="nw-cx-tabrow">
        <div class="nw-cx-tabs" role="tablist" aria-label="<?php esc_attr_e('Connect sections', 'nibwp'); ?>">
            <?php foreach ($tabs as $id => [$label, $count]): ?>
                <button type="button" role="tab" class="nw-cx-tab" id="nw-cx-tab-<?php echo esc_attr($id); ?>"
                        aria-controls="nw-cx-panel-<?php echo esc_attr($id); ?>"
                        aria-selected="<?php echo $tab === $id ? 'true' : 'false'; ?>"
                        tabindex="<?php echo $tab === $id ? '0' : '-1'; ?>"
                        data-cx-tab="<?php echo esc_attr($id); ?>">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?php echo $icons[$id]; // phpcs:ignore -- literal markup. ?></svg>
                    <span><?php echo esc_html($label); ?></span>
                    <?php if ($count !== null): ?><span class="nw-cx-count"><?php echo (int) $count; ?></span><?php endif; ?>
                </button>
            <?php endforeach; ?>
        </div>
            <div class="nw-cx-head-actions">
                <button type="button" class="nw-hiw__open" data-nw-hiw-open>
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span><?php esc_html_e('How it works', 'nibwp'); ?></span>
                </button>
                <button type="button" class="nibwp-btn-primary nw-cx-head-cta" data-cx-open>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                    <span><?php esc_html_e('Connect a tool', 'nibwp'); ?></span>
                </button>
            </div>
        </div>

        <div role="tabpanel" class="nw-cx-panel" id="nw-cx-panel-connect" aria-labelledby="nw-cx-tab-connect" data-cx-panel="connect"<?php echo $tab === 'connect' ? '' : ' hidden'; ?>>
            <?php nibwp_connect_render_wizard($connected, $error, $new_password ?? ''); ?>
        </div>

        <div role="tabpanel" class="nw-cx-panel" id="nw-cx-panel-connections" aria-labelledby="nw-cx-tab-connections" data-cx-panel="connections"<?php echo $tab === 'connections' ? '' : ' hidden'; ?>>
            <?php nibwp_connect_render_list($connections); ?>
        </div>

        <div role="tabpanel" class="nw-cx-panel" id="nw-cx-panel-advanced" aria-labelledby="nw-cx-tab-advanced" data-cx-panel="advanced"<?php echo $tab === 'advanced' ? '' : ' hidden'; ?>>
            <section class="nw-cx-adv">
                <h2><?php esc_html_e('Set up by hand', 'nibwp'); ?></h2>
                <p class="nw-cx-lead"><?php esc_html_e('The config for every tool, for when you would rather edit files yourself. Put one of your keys where it says YOUR-APP-PASSWORD.', 'nibwp'); ?></p>
                <?php nibwp_render_config_section($rest_url, $username, 'YOUR-APP-PASSWORD'); ?>
            </section>
            <section class="nw-cx-adv">
                <h2><?php esc_html_e('Client IDs for sign-in', 'nibwp'); ?></h2>
                <?php nibwp_oauth_render_manual_clients(); ?>
            </section>
        </div>
    </div>

    <script type="application/json" id="nw-cx-data"><?php echo wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES); ?></script>
    <?php nibwp_connect_print_script(); ?>
    <?php
}

/**
 * Before AI abilities are on: the one switch, and what comes after it.
 */
function nibwp_connect_render_first_visit(): void
{
    $steps = [
        [__('Pick your tool', 'nibwp'), __('Claude Code, Cursor, Claude Desktop, VS Code and more.', 'nibwp')],
        [__('Sign in', 'nibwp'), __('Create a key for it, or approve it once in your browser.', 'nibwp')],
        [__('Paste and check', 'nibwp'), __('Paste one setup and see it connect right here.', 'nibwp')],
    ];
    ?>
    <div class="nw-cx nw-cx-first" id="nw-cx">
        <div class="nw-cx-switchcard">
            <div class="nw-cx-switchcard__text">
                <strong><?php esc_html_e('First, turn on AI abilities', 'nibwp'); ?></strong>
                <span><?php esc_html_e('One switch for the whole site. It opens the address AI tools talk to, and you can turn it off again any time.', 'nibwp'); ?></span>
            </div>
            <?php nibwp_render_enable_toggle(); ?>
        </div>

        <ol class="nw-cx-preview">
            <?php foreach ($steps as $i => [$title, $text]): ?>
                <li>
                    <span class="nw-cx-preview__n" aria-hidden="true"><?php echo (int) $i + 1; ?></span>
                    <strong><?php echo esc_html($title); ?></strong>
                    <span><?php echo esc_html($text); ?></span>
                </li>
            <?php endforeach; ?>
        </ol>

        <p class="nw-cx-control"><strong><?php esc_html_e('You stay in control.', 'nibwp'); ?></strong> <?php esc_html_e('Set your AI tool to ask before it changes anything, and you can disconnect any tool here at any time. AI tools can run code on this site, so keep a recent backup.', 'nibwp'); ?></p>
    </div>
    <?php
}


function nibwp_connect_print_script(): void
{
    ?>
    <script>
    (function () {
        var root = document.getElementById('nw-cx');
        var dataEl = document.getElementById('nw-cx-data');
        if (!root || !dataEl) { return; }

        var D = JSON.parse(dataEl.textContent);
        var T = D.t;
        var state = { client: D.start.client, method: D.start.method, step: D.start.step, pasted: D.start.step === 3 && !D.check.uuid };
        var timer = null;
        var polls = 0;
        var texts = { code: '', extra: '', prompt: '', secret: '' };

        function one(sel, ctx) { return (ctx || root).querySelector(sel); }
        function all(sel, ctx) { return Array.prototype.slice.call((ctx || root).querySelectorAll(sel)); }
        function fill(tpl, name) { return tpl.split('%s').join(name); }
        function tool() { return D.clients[state.client] || D.clients.other; }

        function step(n, scroll) {
            state.step = n;
            all('[data-cx-step]').forEach(function (s) { s.hidden = s.getAttribute('data-cx-step') !== String(n); });
            all('[data-cx-dot]').forEach(function (li) {
                var i = +li.getAttribute('data-cx-dot');
                li.classList.toggle('is-done', i < n);
                li.classList.toggle('is-current', i === n);
                if (i === n) { li.setAttribute('aria-current', 'step'); } else { li.removeAttribute('aria-current'); }
                var label = one('[data-cx-label]', li);
                var text = label.getAttribute('data-default');
                if (i === 1 && n > 1) { text = tool().label; }
                if (i === 2 && n > 2) { text = state.method === 'oauth' ? T.methodOauth : (state.pasted ? T.methodPasted : T.methodKey); }
                label.textContent = text;
            });
            var back = one('[data-cx-back]');
            back.hidden = n === 1;
            if (n > 1) { one('[data-cx-back-label]').textContent = T['back' + n]; }
            if (n === 2) { prepMethods(); }
            if (n === 3) { renderSetup(); } else { stopPoll(); }
            if (scroll) {
                root.scrollIntoView({ block: 'start' });
                var h = one('#nw-cx-h' + n);
                if (h) { h.focus({ preventScroll: true }); }
            }
        }

        function prepMethods() {
            var c = tool();
            var why = { key: c.keyWhy, oauth: c.oauthWhy };
            if (!state.method || why[state.method]) { state.method = !why.key ? 'key' : (!why.oauth ? 'oauth' : ''); }
            one('[data-cx-title-signin]').textContent = fill(T.titleSignin, c.label);
            all('[data-cx-method]').forEach(function (b) {
                var m = b.getAttribute('data-cx-method');
                var on = state.method === m;
                b.disabled = !!why[m];
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-checked', on ? 'true' : 'false');
                b.tabIndex = on || (!state.method && !why[m]) ? 0 : -1;
                var w = one('[data-cx-why]', b);
                w.textContent = why[m] || '';
                w.hidden = !why[m];
            });
            var name = one('[data-cx-keyname]');
            one('[data-cx-keyform]').hidden = state.method !== 'key';
            one('[data-cx-have]').hidden = state.method !== 'key';
            if (!name.dataset.touched) { name.value = c.label; }
            all('[data-cx-client-field]').forEach(function (f) { f.value = state.client; });
            one('[data-cx-continue]').disabled = !state.method;
        }

        function renderSetup() {
            var c = tool();
            var key = state.method === 'key';
            var cfg = key ? (D.keySetup && D.keySetup.cfg) : (D.oauth[state.client] || D.oauth.other);
            if (!cfg) { step(2); return; }

            one('[data-cx-title-paste]').textContent = fill(T.titlePaste, c.label);
            one('[data-cx-lead]').textContent = fill(key ? T.leadKey : T.leadOauth, c.label);

            one('[data-cx-warn]').hidden = !cfg.unreachable;
            one('[data-cx-warn-text]').textContent = cfg.unreachable ? cfg.hint : '';
            one('[data-cx-code-wrap]').hidden = !!cfg.unreachable;

            var action = one('[data-cx-action]');
            action.textContent = '';
            var link = null;
            if (key && D.keySetup.mcpb) {
                link = document.createElement('a');
                link.href = D.keySetup.mcpb;
                link.setAttribute('download', D.keySetup.mcpbName);
                link.textContent = T.mcpb;
            } else if (!key && cfg.action && !cfg.unreachable) {
                link = document.createElement('a');
                link.href = cfg.action.url;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.textContent = cfg.action.label;
            }
            if (link) {
                link.className = 'nibwp-btn-primary';
                action.appendChild(link);
                if (key && D.keySetup.mcpb) {
                    var p = document.createElement('p');
                    p.className = 'nw-cx-hint';
                    p.textContent = T.mcpbNote;
                    action.appendChild(p);
                }
            }
            action.hidden = !link;

            one('[data-cx-code]').textContent = cfg.code;
            one('[data-cx-hint]').innerHTML = cfg.unreachable ? '' : cfg.hint;
            texts.code = cfg.code;

            one('[data-cx-extra-wrap]').hidden = !cfg.extra;
            one('[data-cx-extra]').textContent = cfg.extra || '';
            texts.extra = cfg.extra || '';

            var paths = one('[data-cx-paths]');
            paths.textContent = '';
            Object.keys(cfg.paths || {}).forEach(function (label) {
                var li = document.createElement('li');
                var s = document.createElement('span');
                var code = document.createElement('code');
                s.textContent = label;
                code.textContent = cfg.paths[label];
                li.appendChild(s);
                li.appendChild(code);
                paths.appendChild(li);
            });
            paths.hidden = !paths.children.length;

            texts.prompt = key ? D.keySetup.prompt : T.promptOauth.replace('%1$s', D.name).replace('%2$s', D.url);
            one('[data-cx-prompt-text]').textContent = fill(T.promptText, c.label) + (key ? ' ' + T.promptKeyWarn : '');
            var secret = one('[data-cx-secret] code');
            texts.secret = secret ? secret.textContent : '';

            one('[data-cx-wait-title]').textContent = fill(T.waitTitle, c.label);
            one('[data-cx-wait-text]').textContent = fill(key ? T.waitKey : T.waitOauth, c.label);
            one('[data-cx-done-title]').textContent = fill(T.doneTitle, c.label);
            startPoll();
        }

        function setLive(done) { one('[data-cx-live]').classList.toggle('is-done', done); }

        function stopPoll() {
            if (timer) { clearTimeout(timer); timer = null; }
        }

        function startPoll() {
            stopPoll();
            polls = 0;
            setLive(false);
            tick();
        }

        function tick() {
            var panel = one('[data-cx-panel="connect"]');
            if (state.step !== 3 || panel.hidden || polls++ > 400 || !window.fetch) { return; }
            var fd = new FormData();
            fd.append('action', 'nibwp_connect_check');
            fd.append('_ajax_nonce', D.check.nonce);
            fd.append('method', state.method);
            fd.append('since', D.check.since);
            fd.append('uuid', state.method === 'key' ? D.check.uuid : '');
            fetch(D.check.url, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.success && res.data && res.data.connected) { setLive(true); return; }
                    timer = setTimeout(tick, 3000);
                })
                .catch(function () { timer = setTimeout(tick, 6000); });
        }

        function selectTab(name) {
            all('[data-cx-tab]').forEach(function (t) {
                var on = t.getAttribute('data-cx-tab') === name;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
            });
            all('[data-cx-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-cx-panel') !== name; });
            if (name === 'connect' && state.step === 3) { startPoll(); } else { stopPoll(); }
        }

        function filterRows(which) {
            all('[data-cx-filter]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-cx-filter') === which ? 'true' : 'false'); });
            all('tr[data-cx-unused]').forEach(function (tr) { tr.hidden = which === 'unused' && tr.getAttribute('data-cx-unused') !== '1'; });
            var bulk = one('[data-cx-bulk]');
            if (bulk) { bulk.hidden = which !== 'unused'; }
        }

        function flash(btn, label) {
            var orig = label.textContent;
            btn.classList.add('is-copied');
            label.textContent = T.copied;
            setTimeout(function () { label.textContent = orig; btn.classList.remove('is-copied'); }, 1600);
        }

        function copy(text, btn, label) {
            if (!text || !window.nibwpCopyText || btn.classList.contains('is-copied')) { return; }
            window.nibwpCopyText(text).then(function () { flash(btn, label || btn); });
        }

        function restart() {
            state.client = '';
            state.method = '';
            state.pasted = false;
            var q = one('[data-cx-q]');
            if (q) { q.value = ''; search(''); }
            selectTab('connect');
            step(1, true);
        }

        function search(term) {
            term = term.trim().toLowerCase();
            var any = false;
            all('[data-cx-group]').forEach(function (g) {
                var shown = 0;
                all('[data-cx-pick]', g).forEach(function (b) {
                    var hit = !term || b.getAttribute('data-cx-terms').indexOf(term) !== -1;
                    b.hidden = !hit;
                    if (hit) { shown++; }
                });
                g.hidden = !shown;
                if (shown) { any = true; }
            });
            one('[data-cx-none]').hidden = any;
        }

        // The header button sits outside the page body, so it is heard on the document.
        document.addEventListener('click', function (e) {
            if (e.target.closest('[data-cx-open]')) { restart(); }
        });

        root.addEventListener('click', function (e) {
            var t = e.target;
            var el;

            if ((el = t.closest('[data-cx-tab]'))) { selectTab(el.getAttribute('data-cx-tab')); return; }
            if ((el = t.closest('[data-cx-filter]'))) { filterRows(el.getAttribute('data-cx-filter')); return; }
            if (t.closest('[data-cx-restart]')) { restart(); return; }

            if ((el = t.closest('[data-cx-pick]'))) {
                state.client = el.getAttribute('data-cx-pick');
                state.method = '';
                step(2, true);
                return;
            }

            if ((el = t.closest('[data-cx-method]'))) {
                if (el.disabled) { return; }
                state.method = el.getAttribute('data-cx-method');
                prepMethods();
                return;
            }

            if (t.closest('[data-cx-continue]')) {
                if (state.method === 'key') { one('[data-cx-keyform]').submit(); }
                else if (state.method === 'oauth') { step(3, true); }
                return;
            }

            if (t.closest('[data-cx-back]')) { step(Math.max(1, state.step - 1), true); return; }

            if ((el = t.closest('[data-cx-copy]'))) { copy(texts[el.getAttribute('data-cx-copy')], el); return; }

            // The Status page's copy button, used for the address and client IDs.
            if ((el = t.closest('.nw-status-copy'))) {
                var field = document.getElementById(el.getAttribute('data-target'));
                var label = el.querySelector('.nw-status-copy__label');
                if (field && label) { copy(field.value !== undefined ? field.value : field.textContent, el, label); }
            }
        });

        root.addEventListener('keydown', function (e) {
            var group = e.target.closest('[role="tablist"], [role="radiogroup"]');
            if (!group || ['ArrowRight', 'ArrowLeft', 'ArrowDown', 'ArrowUp'].indexOf(e.key) === -1) { return; }
            var items = all('[role="tab"], [role="radio"]', group).filter(function (b) { return !b.disabled; });
            var at = items.indexOf(e.target);
            if (at === -1) { return; }
            e.preventDefault();
            var rtl = getComputedStyle(group).direction === 'rtl';
            var fwd = e.key === 'ArrowDown' || e.key === (rtl ? 'ArrowLeft' : 'ArrowRight');
            var next = items[(at + (fwd ? 1 : -1) + items.length) % items.length];
            next.focus();
            next.click();
        });

        var q = one('[data-cx-q]');
        if (q) { q.addEventListener('input', function () { search(q.value); }); }
        var keyname = one('[data-cx-keyname]');
        if (keyname) { keyname.addEventListener('input', function () { keyname.dataset.touched = '1'; }); }

        step(D.start.step, false);
    })();
    </script>
    <?php
}
