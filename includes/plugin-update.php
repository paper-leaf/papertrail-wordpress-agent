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
 * Read the fatal-error result core prints into a scrape loopback response
 * (wp_finalize_scraping_edited_file_errors()), as
 * WP_Automatic_Updater::has_fatal_error() does. Only a fatal error has a
 * `type` key; core prints `true` when there was none.
 *
 * @param string $body Response body.
 * @param string $key  The scrape key sent with the request.
 * @return array{found: bool, fatal: bool, message: string|null} found is false
 *         when the markers for $key are missing (cache, host block, maintenance
 *         page). message is "PHP Fatal error: <first line> in <file> on line
 *         <line>" when fatal; later lines are a stack trace that can hold
 *         argument values.
 */
function papertrail_wordpress_agent_parse_scrape_result(string $body, string $key): array
{
    $none = ['found' => false, 'fatal' => false, 'message' => null];

    $start = "###### wp_scraping_result_start:$key ######";
    $end = "###### wp_scraping_result_end:$key ######";

    $from = strpos($body, $start);
    if ($from === false) {
        return $none;
    }
    $from += strlen($start);

    $to = strpos($body, $end, $from);
    if ($to === false) {
        return $none;
    }

    $result = json_decode(trim(substr($body, $from, $to - $from)), true);

    // A `code` key (core's scrape_nonce_failure) means no check ran.
    if (is_array($result) && ! isset($result['type']) && array_key_exists('code', $result)) {
        return $none;
    }

    if (! is_array($result) || ! isset($result['type'])) {
        return ['found' => true, 'fatal' => false, 'message' => null];
    }

    $message = isset($result['message']) && is_scalar($result['message']) ? (string) $result['message'] : '';

    return [
        'found' => true,
        'fatal' => true,
        'message' => sprintf(
            'PHP Fatal error: %s in %s on line %d',
            explode("\n", $message, 2)[0],
            isset($result['file']) && is_string($result['file']) ? $result['file'] : 'unknown',
            isset($result['line']) && is_numeric($result['line']) ? (int) $result['line'] : 0
        ),
    ];
}

/**
 * Whether an update can be checked for a fatal error and rolled back, as
 * core's auto-updater does: the plugin was active before the update, core is
 * 6.6+ (restore_temp_backup() takes a list), and the plugin has its own folder
 * (core makes no backup of single-file plugins in the plugins root).
 */
function papertrail_wordpress_agent_can_roll_back(bool $was_active, string $wp_version, string $file): bool
{
    return $was_active && version_compare($wp_version, '6.6', '>=') && dirname($file) !== '.';
}

/**
 * Health result for the scrape loopback. ok only when no fatal error was found
 * and the response had a status below 500 (the same rule as health_result());
 * a fatal error, a transport error, missing scrape markers, a missing status or
 * a 5xx is not ok. Only a fatal error leads to a rollback; missing markers keep
 * the update (we can't tell), unlike core, which rolls back.
 *
 * @param int|null    $http_status
 * @param string|null $transport_error
 * @param array       $parsed parse_scrape_result() output.
 * @return array health_result() shape.
 */
function papertrail_wordpress_agent_scrape_health(?int $http_status, ?string $transport_error, array $parsed): array
{
    if ($transport_error !== null) {
        $error = $transport_error;
    } elseif (! $parsed['found']) {
        $error = 'The home page response had no fatal-error check result (a page cache or the host may be blocking the check), so the update was kept.';
    } elseif ($parsed['fatal']) {
        $error = (string) $parsed['message'];
    } elseif ($http_status === null) {
        $error = 'No HTTP status in the loopback response.';
    } elseif ($http_status >= 500) {
        $error = sprintf('The home page returned HTTP %d without a PHP fatal error, so the update was kept.', $http_status);
    } else {
        $error = null;
    }

    return [
        'checked' => true,
        'ok' => $error === null,
        'http_status' => $http_status,
        'error' => $error,
    ];
}

/**
 * The error returned when an update caused a fatal error.
 *
 * @param string      $attempted        Version the update installed.
 * @param string|null $restored         Version installed after the restore.
 * @param string      $fatal            parse_scrape_result() message.
 * @param string|null $rollback_error   null if the restore worked.
 * @return WP_Error papertrail_update_rolled_back (502) or
 *                  papertrail_rollback_failed (500). The message carries the
 *                  fatal error so the audit entry records it.
 */
function papertrail_wordpress_agent_rollback_error(string $attempted, ?string $restored, string $fatal, ?string $rollback_error)
{
    if ($rollback_error === null) {
        return new WP_Error(
            'papertrail_update_rolled_back',
            sprintf(
                __('Version %1$s caused a fatal error, so version %2$s was restored. %3$s', 'papertrail-wordpress-agent'),
                $attempted,
                (string) $restored,
                $fatal
            ),
            [
                'status' => 502,
                'attempted_version' => $attempted,
                'restored_version' => $restored,
                'fatal_error' => $fatal,
            ]
        );
    }

    return new WP_Error(
        'papertrail_rollback_failed',
        sprintf(
            __('Version %1$s caused a fatal error and the previous version could not be restored; the site may be down. %2$s Restore error: %3$s', 'papertrail-wordpress-agent'),
            $attempted,
            $fatal,
            $rollback_error
        ),
        [
            'status' => 500,
            'attempted_version' => $attempted,
            'fatal_error' => $fatal,
            'rollback_error' => $rollback_error,
        ]
    );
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
 * After our own lock it also takes core's 'auto_updater' lock (core's default
 * release timeout), the one WP_Automatic_Updater::run() holds, so our updates
 * and core's background updates never overlap and remove each other's
 * .maintenance file. Both are released on every path, ours last.
 *
 * @param string   $slug
 * @param callable $fn
 * @return mixed $fn()'s result, or a 409 WP_Error if either lock is held.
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
        if (! WP_Upgrader::create_lock('auto_updater')) {
            return new WP_Error(
                'papertrail_update_in_progress',
                __("WordPress's own background updates are running, or a previous update was interrupted. Try again later.", 'papertrail-wordpress-agent'),
                ['status' => 409]
            );
        }

        try {
            return $fn();
        } finally {
            WP_Upgrader::release_lock('auto_updater');
        }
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

    // Whether the plugin was active before the update decides the fatal-error
    // check in Step 11, as in core's auto-updater.
    $was_active = papertrail_wordpress_agent_is_plugin_file_active($file);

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

    // Step 11: for an active plugin in its own folder on 6.6+, check the home
    // page for a fatal error and restore the previous version if there is
    // one (core's auto-updater pattern). Otherwise the plain health check.
    $rollback = null;
    if (papertrail_wordpress_agent_can_roll_back($was_active, (string) get_bloginfo('version'), $file)) {
        $check = papertrail_wordpress_agent_fatal_check_and_restore($upgrader, $file, $previous);
        $health = $check['health'];
        if ($check['fatal_error'] !== null) {
            $rollback = papertrail_wordpress_agent_rollback_error(
                $current !== '' ? $current : $available,
                $check['restored_version'],
                $check['fatal_error'],
                $check['rollback_error']
            );
        }
    } else {
        $health = papertrail_wordpress_agent_run_health_check();
    }

    // bulk_upgrade() ends with wp_clean_plugins_cache(true), which deletes
    // the update_plugins transient. wp-admin rebuilds it from
    // upgrader_process_complete (admin-filters.php), which isn't loaded over
    // REST, so rebuild it here or /dependencies reports stale data until cron.
    // Done after the health check so a slow wordpress.org call doesn't delay it.
    if ($rollback !== null) {
        // The rollback result is what must reach the response and the audit;
        // if the refresh throws, the update data just stays stale until cron.
        try {
            wp_update_plugins();
        } catch (Throwable $e) {
            // Deliberately ignored.
        }

        return $rollback;
    }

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

/**
 * Check the home page for a fatal error after updating an active plugin, and
 * restore the previous version from the upgrader's temporary backup if there
 * is one. Mirrors WP_Automatic_Updater::update() (WP 6.6+): maintenance mode
 * stays on for the check and the restore, and is always turned off before
 * this returns or throws.
 *
 * @param Plugin_Upgrader $upgrader The upgrader that ran bulk_upgrade().
 * @param string          $file     Plugin file (in its own folder).
 * @param string          $previous Version installed before the update.
 * @return array{health: array, fatal_error: string|null, restored_version: string|null, rollback_error: string|null}
 */
function papertrail_wordpress_agent_fatal_check_and_restore($upgrader, $file, $previous)
{
    // bulk_upgrade() has already turned maintenance mode off.
    $upgrader->maintenance_mode(true);

    // If this process dies without a Throwable (memory, a timeout), finally
    // won't run; remove our .maintenance at shutdown, but only if it is still
    // the one we wrote.
    papertrail_wordpress_agent_claim_maintenance();

    try {
        $check = papertrail_wordpress_agent_run_fatal_check();
        $out = [
            'health' => $check['health'],
            'fatal_error' => null,
            'restored_version' => null,
            'rollback_error' => null,
        ];

        if (! $check['fatal']) {
            return $out;
        }
        $out['fatal_error'] = $check['message'];

        // Same shape as the hook_extra temp_backup bulk_upgrade() made.
        $backup = [['dir' => 'plugins', 'slug' => dirname($file), 'src' => WP_PLUGIN_DIR]];
        $restored = $upgrader->restore_temp_backup($backup);

        wp_clean_plugins_cache(false);
        $after = get_plugins();
        $version = isset($after[$file]['Version']) ? (string) $after[$file]['Version'] : null;

        if (is_wp_error($restored)) {
            $out['rollback_error'] = implode('; ', $restored->get_error_messages());
        } elseif ($restored !== true) {
            $out['rollback_error'] = 'WordPress did not attempt the restore.';
        } elseif ($version !== $previous) {
            // restore_temp_backup() reports success when there is no backup.
            $out['rollback_error'] = sprintf('No backup was restored; the installed version is %s.', $version === null ? 'unknown' : $version);
        } else {
            $out['restored_version'] = $version;
            // run() also deletes the backup on shutdown, so a failure here
            // only leaves it until then.
            $upgrader->delete_temp_backup($backup);
        }

        return $out;
    } finally {
        // Always, including on a Throwable (which then propagates).
        $upgrader->maintenance_mode(false);
        papertrail_wordpress_agent_release_maintenance();
    }
}

/**
 * Remember the .maintenance file we just wrote and register (once per request)
 * the shutdown cleanup for it.
 */
function papertrail_wordpress_agent_claim_maintenance()
{
    static $registered = false;

    $path = ABSPATH . '.maintenance';
    $content = is_file($path) ? file_get_contents($path) : false;
    $GLOBALS['papertrail_wordpress_agent_owned_maintenance'] = is_string($content) ? $content : null;

    if (! $registered) {
        register_shutdown_function('papertrail_wordpress_agent_maintenance_shutdown');
        $registered = true;
    }
}

/**
 * We turned maintenance mode off ourselves; the shutdown cleanup does nothing.
 */
function papertrail_wordpress_agent_release_maintenance()
{
    $GLOBALS['papertrail_wordpress_agent_owned_maintenance'] = null;
}

/**
 * Shutdown callback: remove our .maintenance if we never turned it off.
 */
function papertrail_wordpress_agent_maintenance_shutdown()
{
    $ours = isset($GLOBALS['papertrail_wordpress_agent_owned_maintenance']) ? $GLOBALS['papertrail_wordpress_agent_owned_maintenance'] : null;
    $GLOBALS['papertrail_wordpress_agent_owned_maintenance'] = null;

    papertrail_wordpress_agent_remove_owned_maintenance(ABSPATH . '.maintenance', $ours);
}

/**
 * Delete $path only if it still holds exactly what we wrote ($ours). null
 * means we have already turned maintenance off, so nothing is deleted.
 *
 * @param string      $path
 * @param string|null $ours
 * @return bool Whether the file was deleted.
 */
function papertrail_wordpress_agent_remove_owned_maintenance(string $path, ?string $ours): bool
{
    if ($ours === null || ! is_file($path)) {
        return false;
    }

    $content = @file_get_contents($path);
    if (! is_string($content) || $content !== $ours) {
        return false;
    }

    return @unlink($path);
}

/**
 * Drop a file from opcache so the next require reads it from disk. Core's
 * wp_opcache_invalidate() skips files without a .php extension, which
 * .maintenance lacks, so this repeats its opcache.restrict_api check and calls
 * opcache_invalidate() directly.
 *
 * @param string $path
 * @return bool
 */
function papertrail_wordpress_agent_opcache_invalidate_file($path)
{
    if (! function_exists('opcache_invalidate')) {
        return false;
    }

    $restrict = (string) ini_get('opcache.restrict_api');
    if ($restrict !== '') {
        $script = isset($_SERVER['SCRIPT_FILENAME']) ? realpath((string) $_SERVER['SCRIPT_FILENAME']) : false;
        if (! is_string($script) || stripos($script, $restrict) !== 0) {
            return false;
        }
    }

    return @opcache_invalidate($path, true);
}

/**
 * Loopback to the home page using core's scrape protocol, as
 * WP_Automatic_Updater::has_fatal_error() does (it is protected, and treats a
 * failed loopback as a fatal error). The scrape key and nonce come from the
 * .maintenance file and let this one request past the maintenance page. Call
 * only while maintenance mode is on.
 *
 * @return array{fatal: bool, message: string|null, health: array}
 */
function papertrail_wordpress_agent_run_fatal_check()
{
    /*
     * .maintenance is a PHP file read with require. bulk_upgrade() wrote one
     * seconds ago, so opcache (shared with the loopback's worker) may still
     * hold that copy: the wrong $upgrading gives a scrape key the maintenance
     * bypass rejects. Invalidate it first; sleeping alone doesn't help where
     * opcache.validate_timestamps is 0.
     */
    papertrail_wordpress_agent_opcache_invalidate_file(ABSPATH . '.maintenance');

    /*
     * As core does before its check (class-wp-automatic-updater.php): without
     * a short delay the loopback can still run the old, cached plugin code and
     * miss the new version's fatal error. Read $upgrading after it, as core
     * does.
     */
    sleep(2);

    $upgrading = papertrail_wordpress_agent_read_upgrading();
    if ($upgrading === null) {
        return [
            'fatal' => false,
            'message' => null,
            'health' => papertrail_wordpress_agent_health_result(true, null, 'The maintenance file could not be read, so the fatal-error check did not run.'),
        ];
    }

    $key = md5((string) $upgrading);
    $nonce = (string) $upgrading;
    $transient = 'scrape_key_' . $key;
    set_transient($transient, $nonce, 30);

    try {
        $url = add_query_arg([
            'wp_scrape_key' => $key,
            'wp_scrape_nonce' => $nonce,
            'papertrail_health' => time(),
        ], home_url('/'));

        $headers = ['Cache-Control' => 'no-cache'];

        // Forward HTTP Basic auth as core does, so the loopback passes a
        // password-protected site. Cookies are not forwarded.
        if (isset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'])) {
            $headers['Authorization'] = 'Basic ' . base64_encode(wp_unslash($_SERVER['PHP_AUTH_USER']) . ':' . wp_unslash($_SERVER['PHP_AUTH_PW']));
        }

        $response = wp_remote_get($url, [
            'timeout' => 30,
            'headers' => $headers,
            'sslverify' => apply_filters('https_local_ssl_verify', false, $url),
        ]);
    } finally {
        delete_transient($transient);
    }

    if (is_wp_error($response)) {
        $parsed = ['found' => false, 'fatal' => false, 'message' => null];
        $health = papertrail_wordpress_agent_scrape_health(null, $response->get_error_message(), $parsed);
    } else {
        $code = (int) wp_remote_retrieve_response_code($response);
        $parsed = papertrail_wordpress_agent_parse_scrape_result((string) wp_remote_retrieve_body($response), $key);
        $health = papertrail_wordpress_agent_scrape_health($code === 0 ? null : $code, null, $parsed);
    }

    return ['fatal' => $parsed['fatal'], 'message' => $parsed['message'], 'health' => $health];
}

/**
 * The $upgrading timestamp from ABSPATH/.maintenance, read the way core reads
 * it (wp_is_maintenance_mode(), has_fatal_error()), or null.
 *
 * @return int|null
 */
function papertrail_wordpress_agent_read_upgrading()
{
    $upgrading = null;
    $maintenance_file = ABSPATH . '.maintenance';

    if (! file_exists($maintenance_file)) {
        return null;
    }

    papertrail_wordpress_agent_opcache_invalidate_file($maintenance_file);
    require $maintenance_file;

    return is_int($upgrading) ? $upgrading : null;
}
