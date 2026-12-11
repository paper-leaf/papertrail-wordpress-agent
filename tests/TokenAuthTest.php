<?php

use PHPUnit\Framework\TestCase;

/**
 * The token guard is the only thing between the public internet and the plugin
 * list, so its branches are worth pinning down.
 */
final class TokenAuthTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['papertrail_test_options'] = [];
    }

    private function storeToken(string $plain): void
    {
        $GLOBALS['papertrail_test_options']['papertrail_wordpress_agent_token'] = hash('sha256', $plain);
    }

    public function test_read_token_prefers_custom_header(): void
    {
        $request = new WP_REST_Request(['PaperTrail-Token' => '  secret-123  ']);

        $this->assertSame('secret-123', papertrail_wordpress_agent_read_request_token($request));
    }

    public function test_read_token_falls_back_to_bearer(): void
    {
        $request = new WP_REST_Request(['Authorization' => 'Bearer secret-123']);

        $this->assertSame('secret-123', papertrail_wordpress_agent_read_request_token($request));
    }

    public function test_read_token_custom_header_wins_over_bearer(): void
    {
        $request = new WP_REST_Request([
            'PaperTrail-Token' => 'from-header',
            'Authorization'    => 'Bearer from-bearer',
        ]);

        $this->assertSame('from-header', papertrail_wordpress_agent_read_request_token($request));
    }

    public function test_read_token_empty_when_no_headers(): void
    {
        $this->assertSame('', papertrail_wordpress_agent_read_request_token(new WP_REST_Request()));
    }

    public function test_check_token_errors_when_no_token_stored(): void
    {
        $result = papertrail_wordpress_agent_check_token(new WP_REST_Request(['PaperTrail-Token' => 'anything']));

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('papertrail_no_token', $result->get_error_code());
        $this->assertSame(['status' => 401], $result->get_error_data());
    }

    public function test_check_token_errors_on_missing_token(): void
    {
        $this->storeToken('correct-horse');

        $result = papertrail_wordpress_agent_check_token(new WP_REST_Request());

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('papertrail_invalid_token', $result->get_error_code());
    }

    public function test_check_token_errors_on_wrong_token(): void
    {
        $this->storeToken('correct-horse');

        $result = papertrail_wordpress_agent_check_token(new WP_REST_Request(['PaperTrail-Token' => 'wrong']));

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('papertrail_invalid_token', $result->get_error_code());
    }

    public function test_check_token_passes_with_correct_header_token(): void
    {
        $this->storeToken('correct-horse');

        $result = papertrail_wordpress_agent_check_token(new WP_REST_Request(['PaperTrail-Token' => 'correct-horse']));

        $this->assertTrue($result);
    }

    public function test_check_token_passes_with_correct_bearer_token(): void
    {
        $this->storeToken('correct-horse');

        $result = papertrail_wordpress_agent_check_token(new WP_REST_Request(['Authorization' => 'Bearer correct-horse']));

        $this->assertTrue($result);
    }
}
