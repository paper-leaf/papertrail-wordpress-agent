<?php
/**
 * Plugin update endpoint: input validation and slug resolution.
 *
 * Loaded from papertrail-wordpress-agent.php.
 */

defined('ABSPATH') || exit;

/**
 * Whether a value is an acceptable plugin slug (lowercase, 1-200 chars).
 * Non-strings are never valid.
 */
function papertrail_wordpress_agent_is_valid_slug($slug)
{
    return is_string($slug) && preg_match('/^[a-z0-9][a-z0-9._-]{0,199}$/D', $slug) === 1;
}

/**
 * Whether a value is an acceptable min_version string (1-50 chars of
 * letters, digits, dot, plus and hyphen). Non-strings are never valid; callers
 * treat absent/null/'' as "not given" before calling this.
 */
function papertrail_wordpress_agent_is_valid_min_version($version)
{
    return is_string($version) && preg_match('/^[0-9A-Za-z.+-]{1,50}$/D', $version) === 1;
}

/**
 * Resolve a slug to the single installed plugin file it names.
 *
 * @param string $slug      Validated slug.
 * @param array  $installed Shaped like get_plugins(): plugin file => data.
 * @param string $own_file  This plugin's own basename.
 * @return string|WP_Error  The plugin file, or an error.
 */
function papertrail_wordpress_agent_resolve_plugin_file($slug, array $installed, $own_file)
{
    if ($slug === papertrail_wordpress_agent_plugin_slug($own_file)) {
        return new WP_Error(
            'papertrail_self_update_refused',
            __('The agent plugin cannot update itself.', 'papertrail-wordpress-agent'),
            ['status' => 400]
        );
    }

    $matches = [];
    foreach (array_keys($installed) as $file) {
        if (papertrail_wordpress_agent_plugin_slug($file) === $slug) {
            $matches[] = $file;
        }
    }

    if (count($matches) === 0) {
        return new WP_Error(
            'papertrail_plugin_not_found',
            __('No installed plugin matches that slug.', 'papertrail-wordpress-agent'),
            ['status' => 404]
        );
    }

    if (count($matches) > 1) {
        return new WP_Error(
            'papertrail_plugin_ambiguous',
            __('More than one installed plugin matches that slug.', 'papertrail-wordpress-agent'),
            ['status' => 409]
        );
    }

    return $matches[0];
}

/**
 * Decide what an update request should do.
 *
 * @param string $installed Installed version.
 * @param string $available Version offered by the update transient ('' = none).
 * @param string $min       Requested minimum version ('' = none).
 * @return string 'update', 'already_current' or 'no_update_available'.
 */
function papertrail_wordpress_agent_update_decision($installed, $available, $min)
{
    $has_update = $available !== '' && version_compare($available, $installed, '>');

    if ($min !== '' && version_compare($installed, $min, '>=')) {
        return 'already_current';
    }

    if (!$has_update) {
        return $min !== '' ? 'no_update_available' : 'already_current';
    }

    return 'update';
}

/**
 * Build the post-update health-check result. Only transport errors and 5xx
 * responses count as failures; a 4xx still means the site renders.
 *
 * @param bool        $checked     Whether a check was performed.
 * @param int|null    $http_status Response status, if any.
 * @param string|null $error       Transport error message, if any.
 * @return array{checked: bool, ok: bool|null, http_status: int|null, error: string|null}
 */
function papertrail_wordpress_agent_health_result($checked, $http_status, $error)
{
    return [
        'checked' => (bool) $checked,
        'ok' => $checked ? ($error === null && $http_status !== null && $http_status < 500) : null,
        'http_status' => $http_status,
        'error' => $error,
    ];
}

/**
 * Build the success response body for an update request.
 *
 * @param array $facts status, slug, plugin_file, active, previous_version,
 *                     current_version, available_version, min_version ('' =
 *                     not given) and health (from health_result).
 * @return array
 */
function papertrail_wordpress_agent_build_update_result(array $facts)
{
    $min = $facts['min_version'];

    return [
        'status' => $facts['status'],
        'slug' => $facts['slug'],
        'plugin_file' => $facts['plugin_file'],
        'active' => $facts['active'],
        'previous_version' => $facts['previous_version'],
        'current_version' => $facts['current_version'],
        'available_version' => $facts['available_version'],
        'min_version' => $min === '' ? null : $min,
        'min_version_satisfied' => $min === '' ? null : version_compare($facts['current_version'], $min, '>='),
        'health' => $facts['health'],
    ];
}
