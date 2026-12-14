<?php

use PHPUnit\Framework\TestCase;

final class PackagesTest extends TestCase
{
    public function test_plugin_slug_from_subdirectory_file(): void
    {
        $this->assertSame('wordpress-seo', papertrail_wordpress_agent_plugin_slug('wordpress-seo/wp-seo.php'));
    }

    public function test_plugin_slug_from_single_file_plugin(): void
    {
        $this->assertSame('hello', papertrail_wordpress_agent_plugin_slug('hello.php'));
    }

    public function test_plugin_slug_from_nested_path(): void
    {
        $this->assertSame('a/b', papertrail_wordpress_agent_plugin_slug('a/b/plugin.php'));
    }

    public function test_build_packages_marks_active_and_updates(): void
    {
        $installed = [
            'akismet/akismet.php' => [
                'Name'       => 'Akismet Anti-Spam',
                'Version'    => '5.0',
                'AuthorName' => 'Automattic',
                'AuthorURI'  => 'https://automattic.com',
                'PluginURI'  => 'https://akismet.com',
            ],
            'hello.php' => [
                'Name'    => 'Hello Dolly',
                'Version' => '1.7.2',
            ],
        ];
        $active    = ['akismet/akismet.php'];
        $available = [
            'akismet/akismet.php' => (object) ['new_version' => '5.3'],
        ];

        $packages = papertrail_wordpress_agent_build_packages($installed, $active, $available);

        $this->assertCount(2, $packages);

        $akismet = $packages[0];
        $this->assertSame('akismet', $akismet['name']);
        $this->assertSame('Akismet Anti-Spam', $akismet['title']);
        $this->assertTrue($akismet['active']);
        $this->assertTrue($akismet['update_available']);
        $this->assertSame('5.3', $akismet['new_version']);

        $hello = $packages[1];
        $this->assertSame('hello', $hello['name']);
        $this->assertFalse($hello['active']);
        $this->assertFalse($hello['update_available']);
        $this->assertSame('', $hello['new_version']);
    }

    public function test_build_packages_falls_back_to_slug_when_name_missing(): void
    {
        $packages = papertrail_wordpress_agent_build_packages(
            ['some-plugin/some-plugin.php' => ['Version' => '1.0']],
            [],
            []
        );

        $this->assertSame('some-plugin', $packages[0]['title']);
    }

    public function test_build_packages_accepts_update_as_array(): void
    {
        $packages = papertrail_wordpress_agent_build_packages(
            ['x/x.php' => ['Name' => 'X', 'Version' => '1.0']],
            [],
            ['x/x.php' => ['new_version' => '2.0']]
        );

        $this->assertTrue($packages[0]['update_available']);
        $this->assertSame('2.0', $packages[0]['new_version']);
    }
}
