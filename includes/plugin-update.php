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
 * Pack an IP address for comparison. An IPv4-mapped IPv6 address
 * (::ffff:a.b.c.d) packs to the same 4 bytes as a.b.c.d.
 *
 * @param mixed $ip
 * @return string|false Packed address, or false if not a valid IP.
 */
function papertrail_wordpress_agent_pack_ip($ip)
{
    if (! is_string($ip) || $ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    $packed = inet_pton($ip);
    if ($packed === false) {
        return false;
    }

    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        return substr($packed, 12);
    }

    return $packed;
}

/**
 * Whether $ip matches any allowed IP, comparing packed binary forms so that
 * equivalent IPv6 spellings match, and IPv4-mapped IPv6 addresses match their
 * IPv4 form. Empty or invalid input never matches.
 *
 * @param string   $ip
 * @param string[] $allowed
 * @return bool
 */
function papertrail_wordpress_agent_ip_allowed($ip, array $allowed)
{
    $packed = papertrail_wordpress_agent_pack_ip($ip);
    if ($packed === false) {
        return false;
    }

    foreach ($allowed as $candidate) {
        $candidate_packed = papertrail_wordpress_agent_pack_ip($candidate);
        if ($candidate_packed !== false && $candidate_packed === $packed) {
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
        papertrail_wordpress_agent_audit_ip_rejection($request, $ip);

        return new WP_Error(
            'papertrail_ip_not_allowed',
            __('Forbidden', 'papertrail-wordpress-agent'),
            ['status' => 403, 'client_ip' => $ip]
        );
    }

    return true;
}

/**
 * Audit an IP rejection, once per request object. WordPress runs a route's
 * permission callback twice per request (in dispatch and again in
 * rest_send_allow_header), so without this every rejection is logged twice.
 * Holding the last request keeps its identity from being reused.
 *
 * @param WP_REST_Request $request
 * @param string          $ip The caller IP the site saw ('' if none).
 */
function papertrail_wordpress_agent_audit_ip_rejection(WP_REST_Request $request, $ip)
{
    static $last_request = null;

    if ($last_request === $request) {
        return;
    }
    $last_request = $request;

    $slug = $request->get_param('slug');

    papertrail_wordpress_agent_record_update_attempt(papertrail_wordpress_agent_audit_entry(
        papertrail_wordpress_agent_is_valid_slug($slug) ? $slug : '',
        'papertrail_ip_not_allowed',
        null,
        null,
        null,
        'Rejected caller IP: ' . ($ip === '' ? '(none)' : $ip)
    ));
}

// --- Lock -------------------------------------------------------------------

if (! defined('PAPERTRAIL_WP_AGENT_UPDATE_LOCK_NAME')) {
    define('PAPERTRAIL_WP_AGENT_UPDATE_LOCK_NAME', 'papertrail_wordpress_agent_update');
}

// The option core's WP_Upgrader::create_lock() writes for the name above
// ("<name>.lock"). Kept so uninstall can delete a leftover lock.
if (! defined('PAPERTRAIL_WP_AGENT_UPDATE_LOCK_OPTION')) {
    define('PAPERTRAIL_WP_AGENT_UPDATE_LOCK_OPTION', 'papertrail_wordpress_agent_update.lock');
}

if (! defined('PAPERTRAIL_WP_AGENT_UPDATE_LOG_OPTION')) {
    define('PAPERTRAIL_WP_AGENT_UPDATE_LOG_OPTION', 'papertrail_wordpress_agent_update_log');
}

/**
 * Run $fn while holding the update lock; the lock is released on every path,
 * including exceptions.
 *
 * Uses core's WP_Upgrader::create_lock() (INSERT IGNORE, so it is atomic, and
 * a lock older than 600 s is treated as stale and re-taken). Callers must load
 * wp-admin/includes/class-wp-upgrader.php first. The lock stores a timestamp,
 * not the slug; $slug is kept for the call contract.
 *
 * @param string   $slug
 * @param callable $fn
 * @return mixed $fn()'s result, or a 409 WP_Error if the lock is held.
 */
function papertrail_wordpress_agent_with_update_lock(string $slug, callable $fn)
{
    if (! WP_Upgrader::create_lock(PAPERTRAIL_WP_AGENT_UPDATE_LOCK_NAME, 600)) {
        return new WP_Error(
            'papertrail_update_in_progress',
            __('Another plugin update is in progress.', 'papertrail-wordpress-agent'),
            ['status' => 409]
        );
    }

    try {
        return $fn();
    } finally {
        WP_Upgrader::release_lock(PAPERTRAIL_WP_AGENT_UPDATE_LOCK_NAME);
    }
}

// --- Audit log ----------------------------------------------------------------

/**
 * Put $entry first in $log and keep at most $max entries.
 */
function papertrail_wordpress_agent_append_audit_entry(array $log, array $entry, int $max = 50): array
{
    array_unshift($log, $entry);

    return array_slice(array_values($log), 0, $max);
}

/**
 * Build one audit entry.
 *
 * @param string      $slug     Validated slug, or '' if none was valid.
 * @param string      $outcome  Response status or error code.
 * @param string|null $previous Installed version before the attempt.
 * @param string|null $current  Installed version after the attempt.
 * @param bool|null   $health_ok
 * @param string|null $message
 * @return array
 */
function papertrail_wordpress_agent_audit_entry($slug, $outcome, $previous, $current, $health_ok, $message)
{
    return [
        'time' => gmdate('c'),
        'slug' => (string) $slug,
        'outcome' => (string) $outcome,
        'previous_version' => $previous,
        'current_version' => $current,
        'health_ok' => $health_ok,
        'message' => $message,
    ];
}

/**
 * Build the audit entry for what the route callback is about to return.
 *
 * @param string         $slug     Validated slug, or ''.
 * @param string|null    $previous Installed version before the attempt, if known.
 * @param array|WP_Error $response
 * @return array
 */
function papertrail_wordpress_agent_audit_entry_for_response($slug, $previous, $response)
{
    if (is_wp_error($response)) {
        return papertrail_wordpress_agent_audit_entry($slug, $response->get_error_code(), $previous, null, null, $response->get_error_message());
    }

    return papertrail_wordpress_agent_audit_entry(
        $slug,
        $response['status'],
        $response['previous_version'],
        $response['current_version'],
        $response['health']['ok'],
        null
    );
}

/**
 * Prepend an entry to the stored (non-autoloaded) audit log.
 */
function papertrail_wordpress_agent_record_update_attempt(array $entry): void
{
    $log = get_option(PAPERTRAIL_WP_AGENT_UPDATE_LOG_OPTION, []);
    if (! is_array($log)) {
        $log = [];
    }

    update_option(PAPERTRAIL_WP_AGENT_UPDATE_LOG_OPTION, papertrail_wordpress_agent_append_audit_entry($log, $entry), false);
}

// --- Route callback -------------------------------------------------------------

/**
 * The version the update_plugins transient offers for $file ('' if none).
 * Entries may be objects or arrays (premium updaters vary), as in
 * papertrail_wordpress_agent_build_packages().
 *
 * @param mixed  $transient get_site_transient('update_plugins').
 * @param string $file
 * @return string
 */
function papertrail_wordpress_agent_offered_version($transient, $file)
{
    if (! is_object($transient) || ! isset($transient->response) || ! is_array($transient->response) || ! isset($transient->response[$file])) {
        return '';
    }

    $entry = $transient->response[$file];
    $update = is_object($entry) ? get_object_vars($entry) : (array) $entry;

    return (isset($update['new_version']) && is_scalar($update['new_version'])) ? (string) $update['new_version'] : '';
}

/**
 * POST papertrail/v1/update-plugin
 *
 * Updates one installed plugin to the version WordPress's update data offers.
 * Only `slug` and `min_version` are read from the request. Every call that
 * reaches here (token and IP already checked) writes exactly one audit entry.
 *
 * @param WP_REST_Request $request
 * @return array|WP_Error
 */
function papertrail_wordpress_agent_rest_update_plugin(WP_REST_Request $request)
{
    $context = ['slug' => '', 'previous_version' => null];

    try {
        $response = papertrail_wordpress_agent_perform_update($request, $context);
    } catch (Throwable $e) {
        papertrail_wordpress_agent_record_update_attempt(papertrail_wordpress_agent_audit_entry(
            $context['slug'],
            'exception',
            $context['previous_version'],
            null,
            null,
            get_class($e) . ': ' . $e->getMessage()
        ));
        throw $e;
    }

    papertrail_wordpress_agent_record_update_attempt(
        papertrail_wordpress_agent_audit_entry_for_response($context['slug'], $context['previous_version'], $response)
    );

    return $response;
}

/**
 * Spec Steps 1-11. Fills $context (slug, previous_version) for the audit entry.
 *
 * @param WP_REST_Request $request
 * @param array           $context
 * @return array|WP_Error
 */
function papertrail_wordpress_agent_perform_update(WP_REST_Request $request, array &$context)
{
    // Step 1: validate input.
    $slug = $request->get_param('slug');
    if (! papertrail_wordpress_agent_is_valid_slug($slug)) {
        return new WP_Error(
            'papertrail_invalid_slug',
            __('The slug is missing or invalid.', 'papertrail-wordpress-agent'),
            ['status' => 400]
        );
    }
    $context['slug'] = $slug;

    $min = $request->get_param('min_version');
    if ($min === null || $min === '') {
        $min = '';
    } elseif (! papertrail_wordpress_agent_is_valid_min_version($min)) {
        return new WP_Error(
            'papertrail_invalid_min_version',
            __('The min_version is invalid.', 'papertrail-wordpress-agent'),
            ['status' => 400]
        );
    }

    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

    // Step 2: file modifications must be allowed.
    if ((defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS) || ! wp_is_file_mod_allowed('papertrail_plugin_update')) {
        return new WP_Error(
            'papertrail_file_mods_disallowed',
            __('File modifications are disabled on this site.', 'papertrail-wordpress-agent'),
            ['status' => 409]
        );
    }

    // Step 3: resolve the slug to exactly one installed plugin file.
    $file = papertrail_wordpress_agent_resolve_plugin_file($slug, get_plugins(), plugin_basename(PAPERTRAIL_WP_AGENT_FILE));
    if (is_wp_error($file)) {
        return $file;
    }

    // Step 4: lock (core's atomic upgrader lock, loaded by the require_once
    // of class-wp-upgrader.php above; released on every path), then Steps 5-11.
    return papertrail_wordpress_agent_with_update_lock($slug, function () use ($slug, $file, $min, &$context) {
        return papertrail_wordpress_agent_update_locked($slug, $file, $min, $context);
    });
}

/**
 * Spec Steps 5-11, run while holding the lock.
 *
 * @param string $slug
 * @param string $file Resolved plugin file.
 * @param string $min  min_version, '' if not given.
 * @param array  $context
 * @return array|WP_Error
 */
function papertrail_wordpress_agent_update_locked($slug, $file, $min, array &$context)
{
    // Step 5.
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        set_time_limit(300);
    }

    // Read the installed version under the lock, in case another update
    // finished while this request was resolving.
    wp_clean_plugins_cache(false);
    $installed = get_plugins();
    if (! isset($installed[$file])) {
        return new WP_Error(
            'papertrail_plugin_not_found',
            __('No installed plugin matches that slug.', 'papertrail-wordpress-agent'),
            ['status' => 404]
        );
    }
    $previous = isset($installed[$file]['Version']) ? (string) $installed[$file]['Version'] : '';
    $context['previous_version'] = $previous;

    // Step 6: refresh update data.
    papertrail_wordpress_agent_refresh_plugin_updates();
    $available = papertrail_wordpress_agent_offered_version(get_site_transient('update_plugins'), $file);

    // Step 7: decide.
    $decision = papertrail_wordpress_agent_update_decision($previous, $available, $min);
    if ($decision !== 'update') {
        return papertrail_wordpress_agent_build_update_result([
            'status' => $decision,
            'slug' => $slug,
            'plugin_file' => $file,
            'active' => papertrail_wordpress_agent_is_plugin_file_active($file),
            'previous_version' => $previous,
            'current_version' => $previous,
            'available_version' => $available === '' ? null : $available,
            'min_version' => $min,
            'health' => papertrail_wordpress_agent_health_result(false, null, null),
        ]);
    }

    // Step 8: direct filesystem access only; REST can't supply FTP credentials.
    if (get_filesystem_method() !== 'direct' || WP_Filesystem() !== true) {
        return new WP_Error(
            'papertrail_filesystem_unavailable',
            __('WordPress cannot write to the plugin directory without credentials.', 'papertrail-wordpress-agent'),
            ['status' => 500]
        );
    }

    // Step 9: upgrade. bulk_upgrade() (as core's AJAX updater uses) keeps an
    // active plugin active; upgrade() deactivates it outside cron and relies on
    // a browser redirect to reactivate it.
    $skin = new WP_Ajax_Upgrader_Skin();
    $upgrader = new Plugin_Upgrader($skin);
    try {
        $result = $upgrader->bulk_upgrade([$file]);
    } catch (Throwable $e) {
        // bulk_upgrade() turns maintenance mode on and only turns it off at
        // the end, so an exception would leave the site in maintenance mode.
        $upgrader->maintenance_mode(false);
        throw $e;
    }

    $failure = papertrail_wordpress_agent_upgrade_failure_message($result, $file, $skin);
    if ($failure !== null) {
        return new WP_Error(
            'papertrail_update_failed',
            sprintf(__('Plugin update failed: %s', 'papertrail-wordpress-agent'), $failure),
            ['status' => 502]
        );
    }

    // Step 10: re-read the installed version.
    wp_clean_plugins_cache(false);
    $after = get_plugins();
    $current = isset($after[$file]['Version']) ? (string) $after[$file]['Version'] : '';

    // Step 11: loopback health check.
    $health = papertrail_wordpress_agent_run_health_check();

    // bulk_upgrade() ends with wp_clean_plugins_cache(true), which deletes
    // the update_plugins transient. wp-admin rebuilds it from
    // upgrader_process_complete (admin-filters.php), which isn't loaded over
    // REST, so rebuild it here or /dependencies reports stale data until cron.
    // Done after the health check so a slow wordpress.org call doesn't delay it.
    wp_update_plugins();

    return papertrail_wordpress_agent_build_update_result([
        'status' => 'updated',
        'slug' => $slug,
        'plugin_file' => $file,
        'active' => papertrail_wordpress_agent_is_plugin_file_active($file),
        'previous_version' => $previous,
        'current_version' => $current,
        'available_version' => $available,
        'min_version' => $min,
        'health' => $health,
    ]);
}

/**
 * Refresh the update_plugins transient. wp_update_plugins() skips the remote
 * check for 12 hours after the last one, and a CVE fix is usually newer than
 * that, so clear last_checked first. Cached responses are kept, so a failed
 * remote check leaves the previous data in place.
 */
function papertrail_wordpress_agent_refresh_plugin_updates()
{
    $current = get_site_transient('update_plugins');
    if (is_object($current) && isset($current->last_checked)) {
        $current->last_checked = 0;
        set_site_transient('update_plugins', $current);
    }

    wp_update_plugins();
}

/**
 * Whether a plugin file is active on this site or network-wide.
 */
function papertrail_wordpress_agent_is_plugin_file_active($file)
{
    return is_plugin_active($file) || (is_multisite() && is_plugin_active_for_network($file));
}

/**
 * Work out whether Plugin_Upgrader::bulk_upgrade() failed, mirroring core's
 * wp_ajax_update_plugin().
 *
 * @param mixed                 $result bulk_upgrade()'s return value.
 * @param string                $file
 * @param WP_Ajax_Upgrader_Skin $skin
 * @return string|null The failure message, or null on success.
 */
function papertrail_wordpress_agent_upgrade_failure_message($result, $file, $skin)
{
    $messages = [];

    if (is_wp_error($skin->result)) {
        $messages[] = $skin->result->get_error_message();
    }

    if ($skin->get_errors()->has_errors()) {
        // Core returns a comma-joined string; tolerate an array too.
        $skin_messages = $skin->get_error_messages();
        foreach ((array) $skin_messages as $message) {
            $messages[] = $message;
        }
    }

    if (is_wp_error($result)) {
        $messages[] = $result->get_error_message();
    }

    $item = (is_array($result) && isset($result[$file])) ? $result[$file] : null;

    if ($messages === [] && is_array($item)) {
        return null;
    }

    if ($messages === []) {
        if ($item === true) {
            $messages[] = 'WordPress found no update package for this plugin.';
        } elseif ($result === false) {
            $messages[] = 'Could not connect to the filesystem.';
        } else {
            $messages[] = 'The upgrader reported a failure without a message.';
        }
    }

    $messages = array_map('wp_strip_all_tags', array_map('strval', $messages));
    $messages = array_unique(array_filter($messages, 'strlen'));

    if ($messages === []) {
        return 'The plugin update failed without an error message.';
    }

    return implode('; ', $messages);
}

/**
 * Loopback request to the front-end home page, 15 s timeout. A cache-busting
 * query argument and a no-cache header keep page caches from answering for
 * the site.
 *
 * @return array health_result() shape.
 */
function papertrail_wordpress_agent_run_health_check()
{
    $response = wp_remote_get(add_query_arg('papertrail_health', time(), home_url('/')), [
        'timeout' => 15,
        'headers' => ['Cache-Control' => 'no-cache'],
        'sslverify' => apply_filters('https_local_ssl_verify', false),
    ]);

    if (is_wp_error($response)) {
        return papertrail_wordpress_agent_health_result(true, null, $response->get_error_message());
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code === 0) {
        return papertrail_wordpress_agent_health_result(true, null, 'No HTTP status in the loopback response.');
    }

    return papertrail_wordpress_agent_health_result(true, $code, null);
}
