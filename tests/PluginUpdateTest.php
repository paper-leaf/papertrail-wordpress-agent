<?php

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
}
