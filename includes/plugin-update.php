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

if (! defined('PAPERTRAIL_WP_AGENT_DEFAULT_ALLOWED_IPS')) {
    define('PAPERTRAIL_WP_AGENT_DEFAULT_ALLOWED_IPS', ['68.183.199.241']);
}

/**
 * Work out the caller's IP address.
 *
 * By default only REMOTE_ADDR is trusted. A forwarded-for style header is used
 * only when the site owner names it explicitly ($header_key), and then only
 * its last entry (the one appended by the trusted proxy). A missing header
 * never falls back to REMOTE_ADDR.
 *
 * @param array  $server     A $_SERVER-shaped array.
 * @param string $header_key '' for REMOTE_ADDR, else the $_SERVER key to read.
 * @return string A valid IP address, or '' if none can be determined.
 */
function papertrail_wordpress_agent_client_ip(array $server, $header_key)
{
    $key = $header_key === '' ? 'REMOTE_ADDR' : $header_key;

    if (! isset($server[$key]) || ! is_string($server[$key])) {
        return '';
    }

    $value = $server[$key];

    if ($header_key !== '') {
        $parts = explode(',', $value);
        $value = end($parts);
    }

    $value = trim($value);

    return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : '';
}

/**
 * Resolve the list of IPs allowed to call the update endpoint.
 *
 * @param array|string|null $override null for the default, else an array or
 *                                    comma-separated string. An empty result
 *                                    means nobody is allowed.
 * @return string[]
 */
function papertrail_wordpress_agent_allowed_ips($override)
{
    if ($override === null) {
        return PAPERTRAIL_WP_AGENT_DEFAULT_ALLOWED_IPS;
    }

    if (is_string($override)) {
        $override = explode(',', $override);
    } elseif (! is_array($override)) {
        return [];
    }

    $ips = [];
    foreach ($override as $entry) {
        if (! is_string($entry)) {
            continue;
        }
        $entry = trim($entry);
        if ($entry !== '') {
            $ips[] = $entry;
        }
    }

    return $ips;
}

/**
 * Whether $ip matches any allowed IP, comparing packed binary forms so that
 * equivalent IPv6 spellings match. Empty or invalid input never matches.
 *
 * @param string   $ip
 * @param string[] $allowed
 * @return bool
 */
function papertrail_wordpress_agent_ip_allowed($ip, array $allowed)
{
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    $packed = inet_pton($ip);
    if ($packed === false) {
        return false;
    }

    foreach ($allowed as $candidate) {
        if (! is_string($candidate) || filter_var($candidate, FILTER_VALIDATE_IP) === false) {
            continue;
        }
        if (inet_pton($candidate) === $packed) {
            return true;
        }
    }

    return false;
}

/**
 * Permission callback for the update route: token first, then caller IP.
 *
 * @param WP_REST_Request $request
 * @return true|WP_Error
 */
function papertrail_wordpress_agent_check_update_permission(WP_REST_Request $request)
{
    $token_result = papertrail_wordpress_agent_check_token($request);
    if ($token_result !== true) {
        return $token_result;
    }

    $ip = papertrail_wordpress_agent_client_ip(
        $_SERVER,
        defined('PAPERTRAIL_WP_AGENT_CLIENT_IP_HEADER') ? (string) PAPERTRAIL_WP_AGENT_CLIENT_IP_HEADER : ''
    );
    $allowed = papertrail_wordpress_agent_allowed_ips(
        defined('PAPERTRAIL_WP_AGENT_ALLOWED_IPS') ? PAPERTRAIL_WP_AGENT_ALLOWED_IPS : null
    );

    if (! papertrail_wordpress_agent_ip_allowed($ip, $allowed)) {
        return new WP_Error(
            'papertrail_ip_not_allowed',
            __('Forbidden', 'papertrail-wordpress-agent'),
            ['status' => 403, 'client_ip' => $ip]
        );
    }

    return true;
}
