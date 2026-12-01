<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * History in plain words: one sentence per change, one per call.
 *
 * Owners read "Changed the title of Home", never field names or ids. Every
 * sentence is built from what History stored, plus a lookup of the current
 * name where the thing still exists.
 */

/** A change, said the way an owner would say it. */
function nibwp_history_describe_change(array $c): string
{
    $type = (string) ($c['object_type'] ?? '');
    $id = (string) ($c['object_id'] ?? '');
    $field = (string) ($c['field'] ?? '');
    $before = $c['before'] ?? null;
    $after = $c['after'] ?? null;

    switch ($type) {
        case 'post':
            return nibwp_history_describe_post($id, $field, $before, $after);

        case 'post_meta':
            /* translators: %s: page or post title */
            return sprintf(__('Changed a setting of %s', 'nibwp'), nibwp_history_post_name($id));

        case 'term_meta':
            /* translators: %s: category or tag name */
            return sprintf(__('Changed a setting of %s', 'nibwp'), nibwp_history_term_name($id));

        case 'user_meta':
            /* translators: %s: user's display name */
            return sprintf(__('Changed a setting of %s', 'nibwp'), nibwp_history_user_name($id));

        case 'comment_meta':
            return __('Changed a setting of a comment', 'nibwp');

        case 'option':
            /* translators: %s: name of the site setting, e.g. "Site title" */
            return sprintf(__('Changed a site setting (%s)', 'nibwp'), nibwp_history_option_label($id));

        case 'term':
            return nibwp_history_describe_term($id, $field, $before, $after);

        case 'user':
            return nibwp_history_describe_user($id, $field, $after);

        case 'plugin':
            return !empty($after)
                /* translators: %s: plugin name */
                ? sprintf(__('Turned on the plugin %s', 'nibwp'), nibwp_history_plugin_name($id))
                /* translators: %s: plugin name */
                : sprintf(__('Turned off the plugin %s', 'nibwp'), nibwp_history_plugin_name($id));

        case 'theme':
            /* translators: %s: theme name */
            return sprintf(__('Switched the theme to %s', 'nibwp'), nibwp_history_theme_name((string) $after));

        case 'file':
            if (empty($c['existed_before'])) {
                /* translators: %s: file path */
                return sprintf(__('Created the file %s', 'nibwp'), $id);
            }
            /* translators: %s: file path */
            return $after === null ? sprintf(__('Deleted the file %s', 'nibwp'), $id) : sprintf(__('Changed the file %s', 'nibwp'), $id);
    }

    return __('Changed something on the site', 'nibwp');
}

/** @param mixed $before @param mixed $after */
function nibwp_history_describe_post(string $id, string $field, $before, $after): string
{
    if ($field === '__snapshot') {
        $post = is_array($before) ? (array) ($before['post'] ?? []) : [];
        $title = (string) ($post['post_title'] ?? '');
        /* translators: 1: kind of content, e.g. "page", 2: its title */
        return sprintf(__('Deleted the %1$s %2$s', 'nibwp'), nibwp_history_post_type_label((string) ($post['post_type'] ?? 'post')), $title !== '' ? $title : '#' . $id);
    }
    $name = nibwp_history_post_name($id);
    switch ($field) {
        case '__exists':
            /* translators: 1: kind of content, e.g. "page", 2: its title */
            return sprintf(__('Created the %1$s %2$s', 'nibwp'), nibwp_history_post_type_label((string) get_post_type((int) $id)), $name);
        case 'post_title':
            /* translators: %s: page or post title */
            return sprintf(__('Changed the title of %s', 'nibwp'), $name);
        case 'post_content':
        case 'post_excerpt':
            /* translators: %s: page or post title */
            return sprintf(__('Changed the text of %s', 'nibwp'), $name);
        case 'post_name':
            /* translators: %s: page or post title */
            return sprintf(__('Changed the web address of %s', 'nibwp'), $name);
        case 'post_date':
        case 'post_date_gmt':
            /* translators: %s: page or post title */
            return sprintf(__('Changed the date of %s', 'nibwp'), $name);
        case 'post_status':
            if ($after === 'trash') {
                /* translators: %s: page or post title */
                return sprintf(__('Moved %s to the trash', 'nibwp'), $name);
            }
            if ($before === 'trash') {
                /* translators: %s: page or post title */
                return sprintf(__('Took %s out of the trash', 'nibwp'), $name);
            }
            /* translators: 1: page or post title, 2: old status, e.g. "Draft", 3: new status, e.g. "Published" */
            return sprintf(__('Changed %1$s from %2$s to %3$s', 'nibwp'), $name, nibwp_history_status_label((string) $before), nibwp_history_status_label((string) $after));
    }

    /* translators: %s: page or post title */
    return sprintf(__('Changed the details of %s', 'nibwp'), $name);
}

/** @param mixed $before @param mixed $after */
function nibwp_history_describe_term(string $id, string $field, $before, $after): string
{
    if ($field === '__snapshot') {
        $term = is_array($before) ? (array) ($before['term'] ?? []) : [];
        /* translators: 1: kind of group, e.g. "category", 2: its name */
        return sprintf(__('Deleted the %1$s %2$s', 'nibwp'), nibwp_history_taxonomy_label((string) ($term['taxonomy'] ?? 'category')), (string) ($term['name'] ?? '#' . $id));
    }
    $term = get_term((int) $id);
    $tax = is_object($term) ? (string) $term->taxonomy : (is_string($after) ? $after : 'category');
    $label = nibwp_history_taxonomy_label($tax);
    $name = nibwp_history_term_name($id);
    if ($field === '__exists') {
        /* translators: 1: kind of group, e.g. "category", 2: its name */
        return sprintf(__('Created the %1$s %2$s', 'nibwp'), $label, $name);
    }

    /* translators: 1: kind of group, e.g. "category", 2: its name */
    return sprintf(__('Changed the %1$s %2$s', 'nibwp'), $label, $name);
}

/** @param mixed $after */
function nibwp_history_describe_user(string $id, string $field, $after): string
{
    $name = nibwp_history_user_name($id);
    switch ($field) {
        case '__exists':
            /* translators: %s: user's display name */
            return sprintf(__('Added the user %s', 'nibwp'), $name);
        case '__snapshot':
            /* translators: %s: user ID */
            return sprintf(__('Removed the user %s', 'nibwp'), '#' . $id);
        case 'roles':
            /* translators: 1: user's display name, 2: role name */
            return sprintf(__('Changed the role of %1$s to %2$s', 'nibwp'), $name, implode(', ', (array) $after));
        case 'password':
            /* translators: %s: user's display name */
            return sprintf(__('Changed the password of %s', 'nibwp'), $name);
    }

    /* translators: %s: user's display name */
    return sprintf(__('Changed the profile of %s', 'nibwp'), $name);
}

/** A call, said in one line. */
function nibwp_history_describe_set(array $set, array $changes): string
{
    if ($changes === []) {
        return nibwp_history_ability_label((string) ($set['ability'] ?? ''));
    }
    // Turning a plugin or theme on says more than the list of active plugins it rewrote.
    $lead = reset($changes);
    foreach ($changes as $c) {
        if (in_array($c['object_type'] ?? '', ['plugin', 'theme'], true)) {
            $lead = $c;
            break;
        }
    }
    $first = nibwp_history_describe_change($lead);
    $more = count($changes) - 1;
    if ($more === 0) {
        return $first;
    }

    /* translators: 1: first change, e.g. "Changed the title of Home", 2: how many more */
    return sprintf(_n('%1$s and %2$d more change', '%1$s and %2$d more changes', $more, 'nibwp'), $first, $more);
}

function nibwp_history_ability_label(string $ability): string
{
    if ($ability !== '' && function_exists('wp_has_ability') && wp_has_ability($ability)) {
        $a = wp_get_ability($ability);
        if (is_object($a) && method_exists($a, 'get_label') && (string) $a->get_label() !== '') {
            return (string) $a->get_label();
        }
    }
    $slug = str_contains($ability, '/') ? substr($ability, (int) strrpos($ability, '/') + 1) : $ability;
    $text = trim(str_replace(['-', '_'], ' ', $slug));

    return $text === '' ? __('Did something', 'nibwp') : ucfirst($text);
}

/* -------------------------------------------------------------- names -- */

function nibwp_history_post_name(string $id): string
{
    $title = (string) get_the_title((int) $id);

    return $title !== '' ? $title : '#' . $id;
}

function nibwp_history_post_type_label(string $type): string
{
    $obj = $type !== '' ? get_post_type_object($type) : null;
    $label = is_object($obj) ? (string) $obj->labels->singular_name : $type;

    return function_exists('mb_strtolower') ? mb_strtolower($label) : strtolower($label);
}

function nibwp_history_status_label(string $status): string
{
    $obj = $status !== '' ? get_post_status_object($status) : null;

    return is_object($obj) ? (string) $obj->label : $status;
}

function nibwp_history_term_name(string $id): string
{
    $term = get_term((int) $id);

    return is_object($term) && !is_wp_error($term) ? (string) $term->name : '#' . $id;
}

function nibwp_history_taxonomy_label(string $tax): string
{
    $obj = get_taxonomy($tax);
    $label = is_object($obj) ? (string) $obj->labels->singular_name : $tax;

    return function_exists('mb_strtolower') ? mb_strtolower($label) : strtolower($label);
}

function nibwp_history_user_name(string $id): string
{
    $u = get_userdata((int) $id);

    return $u ? (string) $u->display_name : '#' . $id;
}

function nibwp_history_plugin_name(string $file): string
{
    if (!function_exists('get_plugins') && is_file(ABSPATH . 'wp-admin/includes/plugin.php')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $all = function_exists('get_plugins') ? (array) get_plugins() : [];

    return !empty($all[$file]['Name']) ? (string) $all[$file]['Name'] : (str_contains($file, '/') ? dirname($file) : basename($file, '.php'));
}

function nibwp_history_theme_name(string $stylesheet): string
{
    $theme = wp_get_theme($stylesheet);

    return $theme->exists() ? (string) $theme->get('Name') : $stylesheet;
}

function nibwp_history_option_label(string $name): string
{
    $known = [
        'blogname' => __('Site title', 'nibwp'),
        'blogdescription' => __('Tagline', 'nibwp'),
        'page_on_front' => __('Homepage', 'nibwp'),
        'show_on_front' => __('Homepage display', 'nibwp'),
        'permalink_structure' => __('Permalinks', 'nibwp'),
        'timezone_string' => __('Timezone', 'nibwp'),
        'date_format' => __('Date format', 'nibwp'),
        'admin_email' => __('Admin email', 'nibwp'),
        'active_plugins' => __('Active plugins', 'nibwp'),
        'stylesheet' => __('Theme', 'nibwp'),
        'template' => __('Theme', 'nibwp'),
    ];

    return $known[$name] ?? ucfirst(trim(str_replace(['_', '-'], ' ', $name)));
}
