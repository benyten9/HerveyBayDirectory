<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * History redaction: secrets are sealed, never stored or shown in the clear.
 *
 * History keeps before/after values so a change can be undone, which means it
 * would otherwise keep copies of API keys and passwords the AI touched. Sealed
 * values are encrypted with a key derived from the site's auth salt, shown as
 * hidden everywhere, and unsealed only when undo puts them back.
 *
 * This protects against database dumps, the History screen and the AI history
 * tools. It does not protect against code the AI itself runs on the site: that
 * code can read the salts like any PHP can.
 */

const NIBWP_HISTORY_SEAL_PREFIX = 'nbh1:';

/** Parts of a key name that mark its value as a secret on their own. */
const NIBWP_HISTORY_SECRET_PARTS = [
    'pass', 'password', 'passwd', 'pwd', 'passphrase', 'secret', 'token', 'apikey',
    'auth', 'salt', 'nonce', 'cookie', 'credential', 'credentials', 'privatekey',
];

/** "_key" is a secret only after one of these: api_key yes, meta_key no. */
const NIBWP_HISTORY_KEY_QUALIFIERS = ['api', 'secret', 'private', 'license', 'licence', 'access', 'auth', 'encryption', 'client', 'signing'];

/** Options known to hold secrets under names that do not say so. Filter: nibwp_history_secret_options. */
const NIBWP_HISTORY_SECRET_OPTIONS = ['mailserver_pass', 'jetpack_private_options', 'jetpack_secrets', 'wpmandrill', 'wp_mail_smtp', 'swpsmtp_options', 'easy_wp_smtp', 'fluentmail-settings', 'post_smtp_options', 'postman_options', 'wpforms_stripe', 'auth_key', 'secure_auth_key', 'logged_in_key', 'nonce_key'];

/** Fields whose sibling names the value: {option_name, option_value}, {meta_key, meta_value}. */
const NIBWP_HISTORY_NAME_FIELDS = ['option_name', 'option', 'meta_key', 'name', 'key', 'setting'];
const NIBWP_HISTORY_VALUE_FIELDS = ['option_value', 'meta_value', 'value', 'new_value'];

/** Fields that carry a file's text in the file tools' arguments. */
const NIBWP_HISTORY_FILE_TEXT_FIELDS = ['content', 'old_string', 'new_string', 'search', 'replace'];

function nibwp_history_is_secret_key(string $key): bool
{
    if ($key === '') {
        return false;
    }
    static $known = null;
    if ($known === null) {
        $known = function_exists('apply_filters') ? (array) apply_filters('nibwp_history_secret_options', NIBWP_HISTORY_SECRET_OPTIONS) : NIBWP_HISTORY_SECRET_OPTIONS;
    }
    if (in_array(strtolower($key), $known, true)) {
        return true;
    }
    $snake = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key));
    $parts = preg_split('/[^a-z0-9]+/', $snake, -1, PREG_SPLIT_NO_EMPTY) ?: [];

    foreach ($parts as $i => $part) {
        // tokens, api_keys, passwords: a plural names the same secret.
        $one = strlen($part) > 3 && str_ends_with($part, 's') && !str_ends_with($part, 'ss') ? substr($part, 0, -1) : $part;
        if (in_array($part, NIBWP_HISTORY_SECRET_PARTS, true) || in_array($one, NIBWP_HISTORY_SECRET_PARTS, true)) {
            return true;
        }
        if ($one === 'key' && $i > 0 && in_array($parts[$i - 1], NIBWP_HISTORY_KEY_QUALIFIERS, true)) {
            return true;
        }
    }

    return false;
}

/** Values that are secrets whatever they are called: password hashes, JWTs, well-known API key formats. */
function nibwp_history_looks_secret(string $value): bool
{
    return (bool) preg_match('~^(\$wp)?\$2[aby]\$\d\d\$[./A-Za-z0-9]{50,60}$~', $value)
        || (bool) preg_match('~^\$P\$[./A-Za-z0-9]{20,40}$~', $value)
        || str_starts_with($value, '$argon2')
        || (bool) preg_match('~^eyJ[\w-]+\.[\w-]+\.[\w-]+$~', $value)
        || (bool) preg_match('~^(?:[sr]k_(?:live|test)_[A-Za-z0-9]{8,}|whsec_[A-Za-z0-9]{10,}|gh[pousr]_[A-Za-z0-9]{20,}|github_pat_\w{20,}|xox[abposr]-[\w-]{8,}|AKIA[0-9A-Z]{16}|sk-[\w-]{20,}|AIza[\w-]{35})$~', $value)
        || str_contains($value, 'PRIVATE KEY-----');
}

/** Files whose whole content is a secret: config, env, keys, password files. */
function nibwp_history_is_sensitive_file(string $path): bool
{
    $base = strtolower(basename(str_replace('\\', '/', $path)));

    return in_array($base, ['wp-config.php', '.htpasswd', 'auth.json', '.npmrc', '.pgpass', '.netrc', 'id_rsa', 'id_ed25519'], true)
        || $base === '.env' || str_starts_with($base, '.env.')
        || (bool) preg_match('~\.(pem|key|p12|pfx|jks|keystore)$~', $base);
}

/**
 * Seal every secret inside a value, walking arrays and objects.
 *
 * A secret parent seals everything under it. A value whose name sits in a
 * sibling field ({option_name, option_value}) is judged by that name, and the
 * text of a sensitive file ({path: wp-config.php, content}) is sealed whole.
 *
 * @param mixed $value
 * @return mixed
 */
function nibwp_history_redact($value, string $key = '', bool $inherited = false)
{
    $secret = $inherited || nibwp_history_is_secret_key($key);
    if (is_object($value) && !$value instanceof stdClass) {
        // Typed, readonly and enum objects refuse assignment: keep their data as an array.
        $value = get_object_vars($value);
    }
    if (is_array($value) || is_object($value)) {
        $fields = (array) $value;
        $name_hint = '';
        foreach (NIBWP_HISTORY_NAME_FIELDS as $nf) {
            if (isset($fields[$nf]) && is_string($fields[$nf]) && $fields[$nf] !== '') {
                $name_hint = $fields[$nf];
                break;
            }
        }
        $path = isset($fields['path']) && is_string($fields['path']) ? $fields['path'] : (isset($fields['file']) && is_string($fields['file']) ? $fields['file'] : '');
        $sensitive_file = $path !== '' && nibwp_history_is_sensitive_file($path);

        $out = [];
        foreach ($fields as $k => $v) {
            $k = (string) $k;
            $child_secret = $secret
                || ($name_hint !== '' && in_array($k, NIBWP_HISTORY_VALUE_FIELDS, true) && nibwp_history_is_secret_key($name_hint))
                || ($sensitive_file && in_array($k, NIBWP_HISTORY_FILE_TEXT_FIELDS, true));
            $out[$k] = nibwp_history_redact($v, $k, $child_secret);
        }
        if (is_object($value)) {
            return (object) $out;
        }
        // Keep integer keys integer (a list stays a list).
        return array_combine(array_keys($value), array_values($out));
    }
    if (!is_string($value) && !is_int($value) && !is_float($value)) {
        return $value;
    }
    $str = (string) $value;
    if ($str === '' || nibwp_history_is_sealed($str)) {
        return $value;
    }
    if ($secret || nibwp_history_looks_secret($str)) {
        return nibwp_history_seal($str);
    }

    return $value;
}

/**
 * The same value with every sealed string replaced by "[hidden]", for the
 * History screen and the AI tools.
 *
 * @param mixed $value
 * @return mixed
 */
function nibwp_history_public($value)
{
    if (is_array($value)) {
        return array_map('nibwp_history_public', $value);
    }
    if (is_object($value)) {
        $vars = array_map('nibwp_history_public', get_object_vars($value));

        return $value instanceof stdClass ? (object) $vars : $vars;
    }

    return nibwp_history_is_sealed($value) ? '[hidden]' : $value;
}

/** @param mixed $value */
function nibwp_history_is_sealed($value): bool
{
    return is_string($value) && strlen($value) > strlen(NIBWP_HISTORY_SEAL_PREFIX) && str_starts_with($value, NIBWP_HISTORY_SEAL_PREFIX);
}

function nibwp_history_seal_key(): string
{
    return sodium_crypto_generichash('nibwp-history|' . wp_salt('auth'), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

function nibwp_history_seal(string $plain): string
{
    if ($plain === '') {
        return '';
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

    return NIBWP_HISTORY_SEAL_PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, nibwp_history_seal_key()));
}

function nibwp_history_unseal(string $sealed): string
{
    if (!nibwp_history_is_sealed($sealed)) {
        return '';
    }
    $raw = base64_decode(substr($sealed, strlen(NIBWP_HISTORY_SEAL_PREFIX)), true);
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
        return '';
    }
    $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), nibwp_history_seal_key());

    return $plain === false ? '' : $plain;
}

/**
 * The same value with every sealed string inside it unsealed, for undo.
 *
 * @param mixed $value
 * @return mixed
 */
function nibwp_history_unseal_deep($value)
{
    if (is_array($value)) {
        return array_map('nibwp_history_unseal_deep', $value);
    }
    if ($value instanceof stdClass) {
        return (object) array_map('nibwp_history_unseal_deep', get_object_vars($value));
    }

    return nibwp_history_is_sealed($value) ? nibwp_history_unseal($value) : $value;
}

/**
 * Whether a value holds a sealed string that no longer opens (the site's
 * salts changed). Undo must not put such a value back as an empty string.
 *
 * @param mixed $value
 */
function nibwp_history_has_broken_seal($value): bool
{
    if (is_array($value) || $value instanceof stdClass) {
        foreach ((array) $value as $v) {
            if (nibwp_history_has_broken_seal($v)) {
                return true;
            }
        }
        return false;
    }

    return nibwp_history_is_sealed($value) && nibwp_history_unseal($value) === '';
}
