<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PluginUpdateTest extends TestCase
{
    private const LOCK = 'papertrail_wordpress_agent_update.lock';
    private const AUTO_LOCK = 'auto_updater.lock';
    private const OWN = 'papertrail-wordpress-agent/papertrail-wordpress-agent.php';

    public function test_valid_slugs(): void
    {
        foreach (['wordfence', 'wp-seo', 'a', 'acf.pro', 'plugin_9'] as $s) {
            $this->assertTrue(papertrail_wordpress_agent_is_valid_slug($s), $s);
        }
    }

    public function test_invalid_slugs(): void
    {
        foreach (['', 'Wordfence', '-lead', '../etc', 'a/b', 'a b', "wordfence\n", str_repeat('a', 201), ['wordfence'], 123, null] as $s) {
            $this->assertFalse(papertrail_wordpress_agent_is_valid_slug($s));
        }
    }

    public function test_min_version_validation(): void
    {
        foreach (['7.11.1', '1.0.0-beta.2', '2.0+build'] as $v) {
            $this->assertTrue(papertrail_wordpress_agent_is_valid_min_version($v), $v);
        }
        foreach (['', '1.0 ', "1.0\n", '<script>', str_repeat('1', 51), ['1.0'], 1.0, null] as $v) {
            $this->assertFalse(papertrail_wordpress_agent_is_valid_min_version($v));
        }
    }

    public function test_resolve_finds_single_match(): void
    {
        $installed = ['wordfence/wordfence.php' => [], 'hello.php' => []];
        $this->assertSame('wordfence/wordfence.php', papertrail_wordpress_agent_resolve_plugin_file('wordfence', $installed, self::OWN));
        $this->assertSame('hello.php', papertrail_wordpress_agent_resolve_plugin_file('hello', $installed, self::OWN));
    }

    public function test_resolve_not_found(): void
    {
        $result = papertrail_wordpress_agent_resolve_plugin_file('missing', ['hello.php' => []], self::OWN);
        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('papertrail_plugin_not_found', $result->get_error_code());
        $this->assertSame(['status' => 404], $result->get_error_data());
    }

    public function test_resolve_ambiguous(): void
    {
        $result = papertrail_wordpress_agent_resolve_plugin_file('hello', ['hello.php' => [], 'hello/hello.php' => []], self::OWN);
        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('papertrail_plugin_ambiguous', $result->get_error_code());
        $this->assertSame(['status' => 409], $result->get_error_data());
    }

    public function test_resolve_refuses_self(): void
    {
        $installed = [self::OWN => [], 'hello.php' => []];
        $result = papertrail_wordpress_agent_resolve_plugin_file('papertrail-wordpress-agent', $installed, self::OWN);
        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('papertrail_self_update_refused', $result->get_error_code());
        $this->assertSame(['status' => 400], $result->get_error_data());
    }

    #[DataProvider('decisions')]
    public function test_update_decision(string $installed, string $available, string $min, string $expected): void
    {
        $this->assertSame($expected, papertrail_wordpress_agent_update_decision($installed, $available, $min));
    }

    public static function decisions(): array
    {
        return [
            'newer offered, no min'        => ['1.0', '1.1', '', 'update'],
            'newer offered, min unmet'     => ['1.0', '1.2', '1.1', 'update'],
            'min met, newer offered'       => ['1.1', '1.2', '1.1', 'already_current'],
            'min unmet, nothing offered'   => ['1.0', '', '1.1', 'no_update_available'],
            'nothing offered, no min'      => ['1.0', '', '', 'already_current'],
            'offered equals installed'     => ['1.1', '1.1', '', 'already_current'],
            'offered older than installed' => ['1.2', '1.1', '1.3', 'no_update_available'],
            'offered newer but below min'  => ['1.0', '1.1', '1.2', 'update'],
        ];
    }

    public function test_health_ok_on_200(): void
    {
        $this->assertSame(
            ['checked' => true, 'ok' => true, 'http_status' => 200, 'error' => null],
            papertrail_wordpress_agent_health_result(true, 200, null)
        );
    }

    public function test_health_ok_on_404(): void
    {
        $this->assertTrue(papertrail_wordpress_agent_health_result(true, 404, null)['ok']);
    }

    public function test_health_fails_on_500(): void
    {
        $this->assertFalse(papertrail_wordpress_agent_health_result(true, 500, null)['ok']);
    }

    public function test_health_fails_on_error(): void
    {
        $this->assertSame(
            ['checked' => true, 'ok' => false, 'http_status' => null, 'error' => 'cURL error 28'],
            papertrail_wordpress_agent_health_result(true, null, 'cURL error 28')
        );
    }

    public function test_health_not_checked(): void
    {
        $this->assertSame(
            ['checked' => false, 'ok' => null, 'http_status' => null, 'error' => null],
            papertrail_wordpress_agent_health_result(false, null, null)
        );
    }

    private function facts(string $current, string $min): array
    {
        return [
            'status' => 'updated',
            'slug' => 'wordfence',
            'plugin_file' => 'wordfence/wordfence.php',
            'active' => true,
            'previous_version' => '7.10.0',
            'current_version' => $current,
            'available_version' => '7.11.2',
            'min_version' => $min,
            'health' => papertrail_wordpress_agent_health_result(false, null, null),
        ];
    }

    public function test_result_min_version_satisfied(): void
    {
        $result = papertrail_wordpress_agent_build_update_result($this->facts('7.11.2', '7.11.1'));
        $this->assertSame('7.11.1', $result['min_version']);
        $this->assertTrue($result['min_version_satisfied']);
        $this->assertSame('updated', $result['status']);
        $this->assertSame('7.11.2', $result['current_version']);
        $this->assertSame(['checked' => false, 'ok' => null, 'http_status' => null, 'error' => null], $result['health']);
    }

    public function test_result_min_version_unsatisfied(): void
    {
        $result = papertrail_wordpress_agent_build_update_result($this->facts('1.0', '1.1'));
        $this->assertSame('1.1', $result['min_version']);
        $this->assertFalse($result['min_version_satisfied']);
    }

    public function test_result_without_min_version(): void
    {
        $result = papertrail_wordpress_agent_build_update_result($this->facts('1.0', ''));
        $this->assertNull($result['min_version']);
        $this->assertNull($result['min_version_satisfied']);
    }

    private $savedRemoteAddr;
    private $hadRemoteAddr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hadRemoteAddr = array_key_exists('REMOTE_ADDR', $_SERVER);
        $this->savedRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $GLOBALS['papertrail_test_options'] = [];
    }

    protected function tearDown(): void
    {
        if ($this->hadRemoteAddr) {
            $_SERVER['REMOTE_ADDR'] = $this->savedRemoteAddr;
        } else {
            unset($_SERVER['REMOTE_ADDR']);
        }
        $GLOBALS['papertrail_test_options'] = [];
        parent::tearDown();
    }

    public function test_client_ip_uses_remote_addr_by_default(): void
    {
        $server = ['REMOTE_ADDR' => '68.183.199.241', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'];
        $this->assertSame('68.183.199.241', papertrail_wordpress_agent_client_ip($server, ''));
    }

    public function test_client_ip_ignores_forwarded_header_unless_configured(): void
    {
        $this->assertSame('10.0.0.5', papertrail_wordpress_agent_client_ip(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '68.183.199.241'], ''));
    }

    public function test_client_ip_uses_last_entry_of_configured_header(): void
    {
        $server = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '68.183.199.241, 203.0.113.7'];
        $this->assertSame('203.0.113.7', papertrail_wordpress_agent_client_ip($server, 'HTTP_X_FORWARDED_FOR'));
    }

    public function test_client_ip_missing_configured_header_is_empty(): void
    {
        $this->assertSame('', papertrail_wordpress_agent_client_ip(['REMOTE_ADDR' => '68.183.199.241'], 'HTTP_CF_CONNECTING_IP'));
    }

    public function test_client_ip_invalid_value_is_empty(): void
    {
        $this->assertSame('', papertrail_wordpress_agent_client_ip(['REMOTE_ADDR' => 'not-an-ip'], ''));
        $this->assertSame('', papertrail_wordpress_agent_client_ip([], ''));
        $this->assertSame('', papertrail_wordpress_agent_client_ip(['REMOTE_ADDR' => ['68.183.199.241']], ''));
    }

    public function test_allowed_ips_default_and_overrides(): void
    {
        $this->assertSame(['68.183.199.241'], papertrail_wordpress_agent_allowed_ips(null));
        $this->assertSame(['1.1.1.1', '2.2.2.2'], papertrail_wordpress_agent_allowed_ips(' 1.1.1.1, ,2.2.2.2 '));
        $this->assertSame(['1.1.1.1'], papertrail_wordpress_agent_allowed_ips(['1.1.1.1']));
        $this->assertSame([], papertrail_wordpress_agent_allowed_ips(''));
    }

    public function test_ip_allowed(): void
    {
        $this->assertTrue(papertrail_wordpress_agent_ip_allowed('68.183.199.241', ['68.183.199.241']));
        $this->assertFalse(papertrail_wordpress_agent_ip_allowed('68.183.199.24', ['68.183.199.241']));
        $this->assertTrue(papertrail_wordpress_agent_ip_allowed('2001:db8::1', ['2001:0db8:0:0:0:0:0:1']));
        $this->assertFalse(papertrail_wordpress_agent_ip_allowed('', ['68.183.199.241']));
        $this->assertFalse(papertrail_wordpress_agent_ip_allowed('68.183.199.241', []));
        $this->assertFalse(papertrail_wordpress_agent_ip_allowed('68.183.199.241', ['garbage']));
    }

    public function test_ip_allowed_matches_ipv4_mapped_ipv6_both_ways(): void
    {
        $this->assertTrue(papertrail_wordpress_agent_ip_allowed('::ffff:68.183.199.241', ['68.183.199.241']));
        $this->assertTrue(papertrail_wordpress_agent_ip_allowed('68.183.199.241', ['::ffff:68.183.199.241']));
        $this->assertFalse(papertrail_wordpress_agent_ip_allowed('::ffff:68.183.199.24', ['68.183.199.241']));
    }

    public function test_ip_allowed_non_mapped_ipv6_compares_exactly(): void
    {
        // IPv4-compatible (::a.b.c.d) and NAT64 forms are not IPv4-mapped.
        $this->assertFalse(papertrail_wordpress_agent_ip_allowed('::68.183.199.241', ['68.183.199.241']));
        $this->assertFalse(papertrail_wordpress_agent_ip_allowed('64:ff9b::68.183.199.241', ['68.183.199.241']));
        $this->assertTrue(papertrail_wordpress_agent_ip_allowed('2001:db8::1', ['2001:db8::1']));
        $this->assertFalse(papertrail_wordpress_agent_ip_allowed('2001:db8::2', ['2001:db8::1']));
    }

    private function storeToken(string $plain): void
    {
        $GLOBALS['papertrail_test_options']['papertrail_wordpress_agent_token'] = hash('sha256', $plain);
    }

    public function test_update_permission_token_failure_wins(): void
    {
        $_SERVER['REMOTE_ADDR'] = '68.183.199.241';
        $result = papertrail_wordpress_agent_check_update_permission(new WP_REST_Request());
        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('papertrail_no_token', $result->get_error_code());
        $this->assertSame(401, $result->get_error_data()['status']);
    }

    public function test_update_permission_rejects_wrong_ip(): void
    {
        $this->storeToken('secret');
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $result = papertrail_wordpress_agent_check_update_permission(new WP_REST_Request(['PaperTrail-Token' => 'secret']));
        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('papertrail_ip_not_allowed', $result->get_error_code());
        $this->assertSame(['status' => 403, 'client_ip' => '203.0.113.7'], $result->get_error_data());
    }

    public function test_update_permission_allows_papertrail_ip(): void
    {
        $this->storeToken('secret');
        $_SERVER['REMOTE_ADDR'] = '68.183.199.241';
        $this->assertTrue(papertrail_wordpress_agent_check_update_permission(new WP_REST_Request(['PaperTrail-Token' => 'secret'])));
    }

    public function test_update_permission_token_check_runs_before_ip_check(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

        $result = papertrail_wordpress_agent_check_update_permission(new WP_REST_Request());
        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('papertrail_no_token', $result->get_error_code());
        $this->assertSame(['status' => 401], $result->get_error_data());

        $this->storeToken('secret');
        $result = papertrail_wordpress_agent_check_update_permission(new WP_REST_Request(['PaperTrail-Token' => 'wrong']));
        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('papertrail_invalid_token', $result->get_error_code());
        $this->assertSame(['status' => 401], $result->get_error_data());
    }

    public function test_client_ip_header_mode_fails_closed(): void
    {
        $this->assertSame('', papertrail_wordpress_agent_client_ip(['HTTP_X_FORWARDED_FOR' => '1.2.3.4, '], 'HTTP_X_FORWARDED_FOR'));
        $this->assertSame('', papertrail_wordpress_agent_client_ip(['REMOTE_ADDR' => '68.183.199.241', 'HTTP_X_FORWARDED_FOR' => ''], 'HTTP_X_FORWARDED_FOR'));
    }

    public function test_allowed_ips_empty_overrides_allow_nobody(): void
    {
        $this->assertSame([], papertrail_wordpress_agent_allowed_ips(false));
        $this->assertSame([], papertrail_wordpress_agent_allowed_ips([]));
    }
    // --- Lock -----------------------------------------------------------------

    public function test_with_lock_returns_callback_result_and_releases(): void
    {
        $this->assertSame(['ok' => 1], papertrail_wordpress_agent_with_update_lock('a', function () { return ['ok' => 1]; }));
        $this->assertArrayNotHasKey(self::LOCK, $GLOBALS['papertrail_test_options']);
    }

    public function test_with_lock_releases_after_wp_error(): void
    {
        $r = papertrail_wordpress_agent_with_update_lock('a', function () {
            return new WP_Error('papertrail_update_failed', 'x', ['status' => 502]);
        });
        $this->assertSame('papertrail_update_failed', $r->get_error_code());
        $this->assertArrayNotHasKey(self::LOCK, $GLOBALS['papertrail_test_options']);
    }

    public function test_with_lock_releases_after_exception(): void
    {
        try {
            papertrail_wordpress_agent_with_update_lock('a', function () {
                throw new RuntimeException('boom');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertArrayNotHasKey(self::LOCK, $GLOBALS['papertrail_test_options']);
    }

    public function test_with_lock_returns_409_when_held(): void
    {
        $this->assertTrue(WP_Upgrader::create_lock('papertrail_wordpress_agent_update'));
        $ran = false;
        $r = papertrail_wordpress_agent_with_update_lock('a', function () use (&$ran) {
            $ran = true;
            return [];
        });
        $this->assertInstanceOf(WP_Error::class, $r);
        $this->assertSame('papertrail_update_in_progress', $r->get_error_code());
        $this->assertSame(['status' => 409], $r->get_error_data());
        $this->assertFalse($ran);
        // The other holder's lock is untouched.
        $this->assertArrayHasKey(self::LOCK, $GLOBALS['papertrail_test_options']);
    }

    public function test_with_lock_returns_409_when_auto_updater_holds_its_lock(): void
    {
        $held = time();
        $GLOBALS['papertrail_test_options'][self::AUTO_LOCK] = $held;
        $ran = false;
        $r = papertrail_wordpress_agent_with_update_lock('a', function () use (&$ran) {
            $ran = true;
            return [];
        });
        $this->assertInstanceOf(WP_Error::class, $r);
        $this->assertSame('papertrail_update_in_progress', $r->get_error_code());
        $this->assertSame("WordPress's own background updates are running, or a previous update was interrupted. Try again later.", $r->get_error_message());
        $this->assertSame(['status' => 409], $r->get_error_data());
        $this->assertFalse($ran);
        // Our lock is released; core's is untouched.
        $this->assertArrayNotHasKey(self::LOCK, $GLOBALS['papertrail_test_options']);
        $this->assertSame($held, $GLOBALS['papertrail_test_options'][self::AUTO_LOCK]);
    }

    public function test_with_lock_holds_both_locks_during_callback_and_releases_both(): void
    {
        $seen = null;
        $r = papertrail_wordpress_agent_with_update_lock('a', function () use (&$seen) {
            $seen = [
                array_key_exists(self::LOCK, $GLOBALS['papertrail_test_options']),
                array_key_exists(self::AUTO_LOCK, $GLOBALS['papertrail_test_options']),
            ];
            return ['ok' => 1];
        });
        $this->assertSame(['ok' => 1], $r);
        $this->assertSame([true, true], $seen);
        $this->assertArrayNotHasKey(self::LOCK, $GLOBALS['papertrail_test_options']);
        $this->assertArrayNotHasKey(self::AUTO_LOCK, $GLOBALS['papertrail_test_options']);
    }

    public function test_with_lock_releases_both_locks_after_exception(): void
    {
        try {
            papertrail_wordpress_agent_with_update_lock('a', function () {
                throw new RuntimeException('boom');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertArrayNotHasKey(self::LOCK, $GLOBALS['papertrail_test_options']);
        $this->assertArrayNotHasKey(self::AUTO_LOCK, $GLOBALS['papertrail_test_options']);
    }

    // --- Crash rollback helpers ---------------------------------------------------

    private function scrape(string $key, string $json): string
    {
        return "<html>page\n###### wp_scraping_result_start:$key ######\n$json\n###### wp_scraping_result_end:$key ######\n";
    }

    public function test_scrape_result_markers_absent(): void
    {
        $this->assertSame(
            ['found' => false, 'fatal' => false, 'message' => null],
            papertrail_wordpress_agent_parse_scrape_result('<html>cached page</html>', 'abc')
        );
    }

    public function test_scrape_result_true_is_not_fatal(): void
    {
        $this->assertSame(
            ['found' => true, 'fatal' => false, 'message' => null],
            papertrail_wordpress_agent_parse_scrape_result($this->scrape('abc', 'true'), 'abc')
        );
    }

    public function test_scrape_result_fatal_keeps_first_line_of_message(): void
    {
        $json = '{"type":1,"message":"Uncaught Error: x\nStack trace...","file":"/p/a.php","line":7}';
        $this->assertSame(
            ['found' => true, 'fatal' => true, 'message' => 'PHP Fatal error: Uncaught Error: x in /p/a.php on line 7'],
            papertrail_wordpress_agent_parse_scrape_result($this->scrape('abc', $json), 'abc')
        );
    }

    public function test_scrape_result_other_key_is_not_found(): void
    {
        $json = '{"type":1,"message":"boom","file":"/p/a.php","line":7}';
        $this->assertSame(
            ['found' => false, 'fatal' => false, 'message' => null],
            papertrail_wordpress_agent_parse_scrape_result($this->scrape('other', $json), 'abc')
        );
    }

    public function test_scrape_result_malformed_json_is_found_not_fatal(): void
    {
        $this->assertSame(
            ['found' => true, 'fatal' => false, 'message' => null],
            papertrail_wordpress_agent_parse_scrape_result($this->scrape('abc', '{"type":1,'), 'abc')
        );
    }

    public function test_scrape_result_nonce_failure_is_not_found(): void
    {
        // Core prints this (load.php) when the scrape transient doesn't match:
        // no check ran, so it must not count as "no fatal error".
        $json = '{"code":"scrape_nonce_failure","message":"Scrape key check failed. Please try again."}';
        $this->assertSame(
            ['found' => false, 'fatal' => false, 'message' => null],
            papertrail_wordpress_agent_parse_scrape_result($this->scrape('abc', $json), 'abc')
        );
    }

    private function tempMaintenance(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ptmaint');
        file_put_contents($path, $content);

        return $path;
    }

    public function test_remove_owned_maintenance_deletes_our_file(): void
    {
        $path = $this->tempMaintenance('<?php $upgrading = 100; ?>');
        $this->assertTrue(papertrail_wordpress_agent_remove_owned_maintenance($path, '<?php $upgrading = 100; ?>'));
        $this->assertFileDoesNotExist($path);
    }

    public function test_remove_owned_maintenance_keeps_someone_elses_file(): void
    {
        $path = $this->tempMaintenance('<?php $upgrading = 200; ?>');
        $this->assertFalse(papertrail_wordpress_agent_remove_owned_maintenance($path, '<?php $upgrading = 100; ?>'));
        $this->assertFileExists($path);
        unlink($path);
    }

    public function test_remove_owned_maintenance_does_nothing_when_already_cleared(): void
    {
        $path = $this->tempMaintenance('<?php $upgrading = 100; ?>');
        $this->assertFalse(papertrail_wordpress_agent_remove_owned_maintenance($path, null));
        $this->assertFileExists($path);
        unlink($path);
    }

    public function test_remove_owned_maintenance_missing_file(): void
    {
        $path = sys_get_temp_dir() . '/ptmaint-missing-' . uniqid();
        $this->assertFalse(papertrail_wordpress_agent_remove_owned_maintenance($path, '<?php $upgrading = 100; ?>'));
    }

    public function test_can_roll_back(): void
    {
        $this->assertTrue(papertrail_wordpress_agent_can_roll_back(true, '6.6', 'a/a.php'));
        $this->assertTrue(papertrail_wordpress_agent_can_roll_back(true, '7.2', 'a/a.php'));
        $this->assertFalse(papertrail_wordpress_agent_can_roll_back(false, '7.2', 'a/a.php'));
        $this->assertFalse(papertrail_wordpress_agent_can_roll_back(true, '6.5.5', 'a/a.php'));
        $this->assertFalse(papertrail_wordpress_agent_can_roll_back(true, '7.2', 'hello.php'));
    }

    public function test_scrape_health_transport_error(): void
    {
        $this->assertSame(
            ['checked' => true, 'ok' => false, 'http_status' => null, 'error' => 'cURL error 28'],
            papertrail_wordpress_agent_scrape_health(null, 'cURL error 28', ['found' => false, 'fatal' => false, 'message' => null])
        );
    }

    public function test_scrape_health_markers_missing_keeps_status_and_explains(): void
    {
        $h = papertrail_wordpress_agent_scrape_health(200, null, ['found' => false, 'fatal' => false, 'message' => null]);
        $this->assertTrue($h['checked']);
        $this->assertFalse($h['ok']);
        $this->assertSame(200, $h['http_status']);
        $this->assertStringContainsString('fatal-error check result', $h['error']);
    }

    public function test_scrape_health_no_fatal_is_ok(): void
    {
        $this->assertSame(
            ['checked' => true, 'ok' => true, 'http_status' => 200, 'error' => null],
            papertrail_wordpress_agent_scrape_health(200, null, ['found' => true, 'fatal' => false, 'message' => null])
        );
    }

    public function test_scrape_health_no_fatal_but_5xx_is_not_ok(): void
    {
        $h = papertrail_wordpress_agent_scrape_health(500, null, ['found' => true, 'fatal' => false, 'message' => null]);
        $this->assertTrue($h['checked']);
        $this->assertFalse($h['ok']);
        $this->assertSame(500, $h['http_status']);
        $this->assertStringContainsString('HTTP 500', $h['error']);
    }

    public function test_scrape_health_no_fatal_with_4xx_is_ok(): void
    {
        $this->assertSame(
            ['checked' => true, 'ok' => true, 'http_status' => 404, 'error' => null],
            papertrail_wordpress_agent_scrape_health(404, null, ['found' => true, 'fatal' => false, 'message' => null])
        );
    }

    public function test_scrape_health_no_fatal_without_status_is_not_ok(): void
    {
        $h = papertrail_wordpress_agent_scrape_health(null, null, ['found' => true, 'fatal' => false, 'message' => null]);
        $this->assertFalse($h['ok']);
        $this->assertNull($h['http_status']);
        $this->assertIsString($h['error']);
    }

    public function test_scrape_health_fatal_reports_message(): void
    {
        $this->assertSame(
            ['checked' => true, 'ok' => false, 'http_status' => 500, 'error' => 'PHP Fatal error: x in a.php on line 1'],
            papertrail_wordpress_agent_scrape_health(500, null, ['found' => true, 'fatal' => true, 'message' => 'PHP Fatal error: x in a.php on line 1'])
        );
    }

    public function test_rollback_error_rolled_back(): void
    {
        $e = papertrail_wordpress_agent_rollback_error('2.0.0', '1.0.0', 'PHP Fatal error: x in a.php on line 1', null);
        $this->assertSame('papertrail_update_rolled_back', $e->get_error_code());
        $this->assertSame([
            'status' => 502,
            'attempted_version' => '2.0.0',
            'restored_version' => '1.0.0',
            'fatal_error' => 'PHP Fatal error: x in a.php on line 1',
        ], $e->get_error_data());
        $this->assertStringContainsString('PHP Fatal error: x in a.php on line 1', $e->get_error_message());

        // The audit entry carries the fatal error.
        $entry = papertrail_wordpress_agent_audit_entry_for_response('a', '1.0.0', $e);
        $this->assertSame('papertrail_update_rolled_back', $entry['outcome']);
        $this->assertStringContainsString('PHP Fatal error: x in a.php on line 1', $entry['message']);
    }

    public function test_rollback_error_rollback_failed(): void
    {
        $e = papertrail_wordpress_agent_rollback_error('2.0.0', null, 'PHP Fatal error: x in a.php on line 1', 'Could not restore the original version of a.');
        $this->assertSame('papertrail_rollback_failed', $e->get_error_code());
        $this->assertSame([
            'status' => 500,
            'attempted_version' => '2.0.0',
            'fatal_error' => 'PHP Fatal error: x in a.php on line 1',
            'rollback_error' => 'Could not restore the original version of a.',
        ], $e->get_error_data());

        $entry = papertrail_wordpress_agent_audit_entry_for_response('a', '1.0.0', $e);
        $this->assertSame('papertrail_rollback_failed', $entry['outcome']);
        $this->assertStringContainsString('PHP Fatal error: x in a.php on line 1', $entry['message']);
        $this->assertStringContainsString('Could not restore the original version of a.', $entry['message']);
    }

    // --- Audit log ------------------------------------------------------------

    public function test_audit_newest_first_and_trimmed(): void
    {
        $log = [];
        foreach (['a', 'b', 'c'] as $slug) {
            $log = papertrail_wordpress_agent_append_audit_entry($log, ['slug' => $slug], 2);
        }
        $this->assertCount(2, $log);
        $this->assertSame('c', $log[0]['slug']);
        $this->assertSame('b', $log[1]['slug']);
    }

    public function test_audit_default_keeps_50(): void
    {
        $log = [];
        for ($i = 0; $i < 60; $i++) {
            $log = papertrail_wordpress_agent_append_audit_entry($log, ['n' => $i]);
        }
        $this->assertCount(50, $log);
        $this->assertSame(59, $log[0]['n']);
    }

    public function test_audit_entry_from_success_result(): void
    {
        $result = papertrail_wordpress_agent_build_update_result($this->facts('7.11.2', ''));
        $result['health'] = papertrail_wordpress_agent_health_result(true, 200, null);
        $entry = papertrail_wordpress_agent_audit_entry_for_response('wordfence', '7.10.0', $result);
        $this->assertSame('wordfence', $entry['slug']);
        $this->assertSame('updated', $entry['outcome']);
        $this->assertSame('7.10.0', $entry['previous_version']);
        $this->assertSame('7.11.2', $entry['current_version']);
        $this->assertTrue($entry['health_ok']);
        $this->assertNull($entry['message']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT/', $entry['time']);
    }

    public function test_audit_entry_from_error(): void
    {
        $error = new WP_Error('papertrail_update_failed', 'Plugin update failed: no_package', ['status' => 502]);
        $entry = papertrail_wordpress_agent_audit_entry_for_response('wordfence', '7.10.0', $error);
        $this->assertSame('papertrail_update_failed', $entry['outcome']);
        $this->assertSame('7.10.0', $entry['previous_version']);
        $this->assertNull($entry['current_version']);
        $this->assertNull($entry['health_ok']);
        $this->assertSame('Plugin update failed: no_package', $entry['message']);
    }

    public function test_record_attempt_prepends_to_stored_log(): void
    {
        $GLOBALS['papertrail_test_options']['papertrail_wordpress_agent_update_log'] = [['slug' => 'old']];
        papertrail_wordpress_agent_record_update_attempt(['slug' => 'new']);
        $log = $GLOBALS['papertrail_test_options']['papertrail_wordpress_agent_update_log'];
        $this->assertSame(['new', 'old'], array_column($log, 'slug'));
    }

    public function test_record_attempt_replaces_corrupt_log(): void
    {
        $GLOBALS['papertrail_test_options']['papertrail_wordpress_agent_update_log'] = 'garbage';
        papertrail_wordpress_agent_record_update_attempt(['slug' => 'new']);
        $this->assertSame([['slug' => 'new']], $GLOBALS['papertrail_test_options']['papertrail_wordpress_agent_update_log']);
    }

    private function auditLog(): array
    {
        return $GLOBALS['papertrail_test_options']['papertrail_wordpress_agent_update_log'] ?? [];
    }

    public function test_ip_rejection_is_audited_once_per_request(): void
    {
        $this->storeToken('secret');
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $request = new WP_REST_Request(['PaperTrail-Token' => 'secret'], ['slug' => 'wordfence']);

        // WordPress runs the permission callback twice (dispatch + Allow header).
        papertrail_wordpress_agent_check_update_permission($request);
        papertrail_wordpress_agent_check_update_permission($request);

        $log = $this->auditLog();
        $this->assertCount(1, $log);
        $this->assertSame('wordfence', $log[0]['slug']);
        $this->assertSame('papertrail_ip_not_allowed', $log[0]['outcome']);
        $this->assertStringContainsString('203.0.113.7', $log[0]['message']);

        papertrail_wordpress_agent_check_update_permission(new WP_REST_Request(['PaperTrail-Token' => 'secret'], ['slug' => ['x']]));
        $log = $this->auditLog();
        $this->assertCount(2, $log);
        $this->assertSame('', $log[0]['slug']);
    }

    public function test_token_failure_and_allowed_ip_are_not_audited(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        papertrail_wordpress_agent_check_update_permission(new WP_REST_Request([], ['slug' => 'wordfence']));
        $this->storeToken('secret');
        papertrail_wordpress_agent_check_update_permission(new WP_REST_Request(['PaperTrail-Token' => 'wrong'], ['slug' => 'wordfence']));
        $_SERVER['REMOTE_ADDR'] = '68.183.199.241';
        papertrail_wordpress_agent_check_update_permission(new WP_REST_Request(['PaperTrail-Token' => 'secret'], ['slug' => 'wordfence']));
        $this->assertSame([], $this->auditLog());
    }

    // --- Route callback (validation paths; core APIs are not stubbed) ---------

    public function test_callback_rejects_invalid_slug_and_audits(): void
    {
        $r = papertrail_wordpress_agent_rest_update_plugin(new WP_REST_Request([], ['slug' => '../x']));
        $this->assertInstanceOf(WP_Error::class, $r);
        $this->assertSame('papertrail_invalid_slug', $r->get_error_code());
        $this->assertSame(['status' => 400], $r->get_error_data());
        $log = $this->auditLog();
        $this->assertCount(1, $log);
        $this->assertSame('papertrail_invalid_slug', $log[0]['outcome']);
        $this->assertSame('', $log[0]['slug']);
    }

    public function test_callback_rejects_array_slug(): void
    {
        $r = papertrail_wordpress_agent_rest_update_plugin(new WP_REST_Request([], ['slug' => ['a']]));
        $this->assertSame('papertrail_invalid_slug', $r->get_error_code());
    }

    public function test_callback_rejects_invalid_min_version_and_audits(): void
    {
        $r = papertrail_wordpress_agent_rest_update_plugin(new WP_REST_Request([], ['slug' => 'wordfence', 'min_version' => '<x>']));
        $this->assertSame('papertrail_invalid_min_version', $r->get_error_code());
        $this->assertSame(['status' => 400], $r->get_error_data());
        $log = $this->auditLog();
        $this->assertCount(1, $log);
        $this->assertSame('wordfence', $log[0]['slug']);
        $this->assertSame('papertrail_invalid_min_version', $log[0]['outcome']);
    }

    // --- Update transient normalisation ---------------------------------------

    public function test_offered_version_from_object_array_or_missing(): void
    {
        $t = new stdClass();
        $t->response = [
            'a/a.php' => (object) ['new_version' => '2.0'],
            'b/b.php' => ['new_version' => '3.1'],
            'c/c.php' => (object) ['package' => 'x'],
        ];
        $this->assertSame('2.0', papertrail_wordpress_agent_offered_version($t, 'a/a.php'));
        $this->assertSame('3.1', papertrail_wordpress_agent_offered_version($t, 'b/b.php'));
        $this->assertSame('', papertrail_wordpress_agent_offered_version($t, 'c/c.php'));
        $this->assertSame('', papertrail_wordpress_agent_offered_version($t, 'd/d.php'));
        $this->assertSame('', papertrail_wordpress_agent_offered_version(false, 'a/a.php'));
    }

    // --- Upgrade failure message ------------------------------------------------

    public function test_failure_message_null_on_success(): void
    {
        $skin = new Papertrail_Test_Fake_Skin();
        $this->assertNull(papertrail_wordpress_agent_upgrade_failure_message(['a/a.php' => ['destination' => 'x']], 'a/a.php', $skin));
    }

    public function test_failure_message_from_wp_error_result(): void
    {
        $skin = new Papertrail_Test_Fake_Skin();
        $result = new WP_Error('boom', 'Download failed.');
        $this->assertSame('Download failed.', papertrail_wordpress_agent_upgrade_failure_message($result, 'a/a.php', $skin));
    }

    public function test_failure_message_from_skin_errors_string(): void
    {
        $skin = new Papertrail_Test_Fake_Skin(['<p>Could not copy file.</p>']);
        $skin->joined = 'Could not copy file., <b>Disk full</b>';
        $this->assertSame(
            'Could not copy file., Disk full',
            papertrail_wordpress_agent_upgrade_failure_message(['a/a.php' => ['destination' => 'x']], 'a/a.php', $skin)
        );
    }

    public function test_failure_message_from_skin_errors_array(): void
    {
        $skin = new Papertrail_Test_Fake_Skin(['<p>First</p>', 'Second', 'First']);
        $skin->joined = null; // get_error_messages() returns the array.
        $this->assertSame(
            'First; Second',
            papertrail_wordpress_agent_upgrade_failure_message(['a/a.php' => ['destination' => 'x']], 'a/a.php', $skin)
        );
    }

    public function test_failure_message_from_skin_result_error(): void
    {
        $skin = new Papertrail_Test_Fake_Skin();
        $skin->result = new WP_Error('skin', 'Skin failed.');
        $this->assertSame('Skin failed.', papertrail_wordpress_agent_upgrade_failure_message(['a/a.php' => ['destination' => 'x']], 'a/a.php', $skin));
    }

    public function test_failure_message_defaults_when_every_message_is_empty(): void
    {
        $skin = new Papertrail_Test_Fake_Skin(['<p></p>']);
        $skin->joined = '  <br>  ';
        $result = new WP_Error('empty', '');
        $message = papertrail_wordpress_agent_upgrade_failure_message($result, 'a/a.php', $skin);
        $this->assertIsString($message);
        $this->assertNotSame('', $message);
        $this->assertSame('The plugin update failed without an error message.', $message);
    }
}

/**
 * Error store shaped like the WP_Error a WP_Ajax_Upgrader_Skin holds.
 */
final class Papertrail_Test_Fake_Skin_Errors
{
    private $messages;

    public function __construct(array $messages)
    {
        $this->messages = $messages;
    }

    public function has_errors()
    {
        return $this->messages !== [];
    }
}

/**
 * Minimal stand-in for WP_Ajax_Upgrader_Skin: a result property, get_errors()
 * and get_error_messages(). Core joins messages into one string; set $joined
 * to null to return the raw array instead.
 */
final class Papertrail_Test_Fake_Skin
{
    public $result = null;
    public $joined = '';
    private $messages;

    public function __construct(array $messages = [])
    {
        $this->messages = $messages;
        $this->joined   = implode(', ', $messages);
    }

    public function get_errors()
    {
        return new Papertrail_Test_Fake_Skin_Errors($this->messages);
    }

    public function get_error_messages()
    {
        return $this->joined === null ? $this->messages : $this->joined;
    }
}
