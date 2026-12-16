<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PluginUpdateTest extends TestCase
{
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
}
