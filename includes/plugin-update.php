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
