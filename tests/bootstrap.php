<?php
/**
 * PHPUnit bootstrap.
 *
 * These tests exercise the plugin's pure logic (token parsing, the token guard,
 * and the package builder) without a full WordPress install. We define just
 * enough of the WordPress surface for includes/rest.php to load and for the
 * functions under test to run.
 */

require_once __DIR__ . '/../vendor/autoload.php';

// rest.php bails unless ABSPATH is defined.
define('ABSPATH', __DIR__ . '/');

// Namespace constant used by the route registrations in rest.php.
if (! defined('PAPERTRAIL_WP_AGENT_REST_NAMESPACE')) {
    define('PAPERTRAIL_WP_AGENT_REST_NAMESPACE', 'papertrail/v1');
}

// register_activation_hook() in rest.php references this at load time.
if (! defined('PAPERTRAIL_WP_AGENT_FILE')) {
    define('PAPERTRAIL_WP_AGENT_FILE', __DIR__ . '/../papertrail-wordpress-agent.php');
}

// The option name the token guard reads.
if (! defined('PAPERTRAIL_WP_AGENT_TOKEN_OPTION')) {
    define('PAPERTRAIL_WP_AGENT_TOKEN_OPTION', 'papertrail_wordpress_agent_token');
}

/**
 * Option store the stubbed get_option() reads from. Tests set this directly.
 *
 * @var array<string, mixed>
 */
$GLOBALS['papertrail_test_options'] = [];

// --- Minimal WordPress stubs -------------------------------------------------

function add_action(...$args) {}
function register_activation_hook(...$args) {}
function register_deactivation_hook(...$args) {}

function __($text, $domain = 'default')
{
    return $text;
}

function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['papertrail_test_options'])
        ? $GLOBALS['papertrail_test_options'][$name]
        : $default;
}

/**
 * Option writes, backed by the same store as get_option(). add_option() fails
 * when the key exists, like core's (non-racing) behaviour.
 */
function add_option($name, $value = '', $deprecated = '', $autoload = null)
{
    if (array_key_exists($name, $GLOBALS['papertrail_test_options'])) {
        return false;
    }
    $GLOBALS['papertrail_test_options'][$name] = $value;

    return true;
}

function update_option($name, $value, $autoload = null)
{
    $GLOBALS['papertrail_test_options'][$name] = $value;

    return true;
}

function delete_option($name)
{
    if (! array_key_exists($name, $GLOBALS['papertrail_test_options'])) {
        return false;
    }
    unset($GLOBALS['papertrail_test_options'][$name]);

    return true;
}

function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}

function wp_strip_all_tags($string)
{
    return trim(strip_tags((string) $string));
}

/**
 * Stand-in for WP_Error that records just what the tests assert on.
 */
class WP_Error
{
    public $code;
    public $message;
    public $data;

    public function __construct($code = '', $message = '', $data = '')
    {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }

    public function get_error_code()
    {
        return $this->code;
    }

    public function get_error_data()
    {
        return $this->data;
    }

    public function get_error_message()
    {
        return $this->message;
    }
}

/**
 * Stand-in for core's WP_Upgrader lock: create_lock() fails while
 * "<name>.lock" exists (no stale-lock handling; that is core's job).
 */
class WP_Upgrader
{
    public static function create_lock($lock_name, $release_timeout = null)
    {
        return add_option($lock_name . '.lock', time(), '', 'no');
    }

    public static function release_lock($lock_name)
    {
        return delete_option($lock_name . '.lock');
    }
}

/**
 * Stand-in for core's WP_Automatic_Updater: has_fatal_error() is protected and
 * fatal_error_message private, as in core (7.2+). Both are driven by globals.
 */
class WP_Automatic_Updater
{
    private ?string $fatal_error_message = null;

    protected function has_fatal_error()
    {
        $this->fatal_error_message = $GLOBALS['papertrail_test_core_fatal_message'] ?? null;

        return (bool) ($GLOBALS['papertrail_test_core_fatal'] ?? false);
    }
}

/**
 * Stand-in for WP_REST_Request. Headers are normalized the way WordPress does
 * it (lowercased, dashes to underscores) so get_header('papertrail_token') and
 * get_header('authorization') resolve regardless of input casing.
 */
class WP_REST_Request
{
    private $headers = [];
    private $params = [];

    public function __construct(array $headers = [], array $params = [])
    {
        foreach ($headers as $key => $value) {
            $this->headers[$this->normalize($key)] = $value;
        }
        $this->params = $params;
    }

    public function get_param($key)
    {
        return $this->params[$key] ?? null;
    }

    public function get_header($key)
    {
        $key = $this->normalize($key);

        return $this->headers[$key] ?? null;
    }

    private function normalize($key)
    {
        return str_replace('-', '_', strtolower((string) $key));
    }
}

require_once __DIR__ . '/../includes/rest.php';
require_once __DIR__ . '/../includes/plugin-update.php';
