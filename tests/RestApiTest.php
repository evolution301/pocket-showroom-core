<?php
/**
 * Tests for PS_REST_API — covers sanitize_per_page, handle_ping,
 * verify_api_key, check_rate_limit, and route registration entry points.
 *
 * @package PocketShowroom\Tests
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class RestApiTest extends TestCase
{
    private PS_REST_API $api;

    protected function setUp(): void
    {
        // Reset the in-memory option store between tests.
        global $_wp_options;
        $_wp_options = [];

        // Create instance WITHOUT calling the private constructor
        // (avoids add_action side-effects and auto-generating an API key).
        $ref  = new ReflectionClass(PS_REST_API::class);
        $this->api = $ref->newInstanceWithoutConstructor();
    }

    // ── sanitize_per_page ─────────────────────────────────────────────────

    public function test_per_page_default_when_zero(): void
    {
        $this->assertSame(12, $this->api->sanitize_per_page(0));
    }

    public function test_per_page_negative_becomes_absolute(): void
    {
        // absint(-5) → 5, which is ≥ 1, so it passes through.
        $this->assertSame(5, $this->api->sanitize_per_page(-5));
    }

    public function test_per_page_normal_value_unchanged(): void
    {
        $this->assertSame(24, $this->api->sanitize_per_page(24));
    }

    public function test_per_page_capped_at_100(): void
    {
        $this->assertSame(100, $this->api->sanitize_per_page(999));
    }

    public function test_per_page_exactly_100(): void
    {
        $this->assertSame(100, $this->api->sanitize_per_page(100));
    }

    public function test_per_page_boundary_value_1(): void
    {
        $this->assertSame(1, $this->api->sanitize_per_page(1));
    }

    // ── handle_ping ───────────────────────────────────────────────────────

    public function test_ping_returns_200_with_expected_keys(): void
    {
        $response = $this->api->handle_ping();

        $this->assertInstanceOf(WP_REST_Response::class, $response);
        $this->assertSame(200, $response->get_status());

        $data = $response->get_data();
        $this->assertSame('ok', $data['status']);
        $this->assertSame('pocket-showroom', $data['plugin']);
        $this->assertSame(PS_CORE_VERSION, $data['version']);
        $this->assertSame('Test Site', $data['site']);
    }

    // ── verify_api_key ────────────────────────────────────────────────────

    public function test_verify_api_key_missing_returns_401(): void
    {
        $request = $this->createMockRequest(null);
        $result  = $this->api->verify_api_key($request);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('rest_forbidden', $result->get_error_code());
        $this->assertSame(401, $result->get_error_data()['status']);
    }

    public function test_verify_api_key_empty_string_returns_401(): void
    {
        $request = $this->createMockRequest('');
        $result  = $this->api->verify_api_key($request);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame(401, $result->get_error_data()['status']);
    }

    public function test_verify_api_key_invalid_returns_403(): void
    {
        global $_wp_options;
        $_wp_options['ps_api_key'] = 'ps_valid_key_123';

        $request = $this->createMockRequest('ps_wrong_key');
        $result  = $this->api->verify_api_key($request);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame(403, $result->get_error_data()['status']);
    }

    public function test_verify_api_key_valid_returns_true(): void
    {
        global $_wp_options;
        $_wp_options['ps_api_key'] = 'ps_valid_key_123';

        $request = $this->createMockRequest('ps_valid_key_123');
        $result  = $this->api->verify_api_key($request);

        $this->assertTrue($result);
    }

    // ── check_rate_limit ──────────────────────────────────────────────────

    public function test_rate_limit_allows_first_request(): void
    {
        // get_transient() stub returns false → counter starts at 0
        $request = $this->createMockRequest(null);
        $result  = $this->api->check_rate_limit($request);

        $this->assertTrue($result);
    }

    // ── verify_api_key_with_rate_limit ────────────────────────────────────

    public function test_combined_auth_returns_true_when_no_b2b_class(): void
    {
        // PS_B2B_Access_Control does not exist → B2B gate is skipped.
        // Rate limit passes (first request).  API key check is currently
        // commented out in production code → returns true.
        $request = $this->createMockRequest(null);
        $result  = $this->api->verify_api_key_with_rate_limit($request);

        $this->assertTrue($result);
    }

    // ── API_NAMESPACE constant ────────────────────────────────────────────

    public function test_api_namespace_constant(): void
    {
        $this->assertSame('pocket-showroom/v1', PS_REST_API::API_NAMESPACE);
    }

    // ── Singleton ─────────────────────────────────────────────────────────

    public function test_singleton_returns_same_instance(): void
    {
        $a = PS_REST_API::get_instance();
        $b = PS_REST_API::get_instance();

        $this->assertSame($a, $b);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /**
     * Build a minimal mock that mimics WP_REST_Request::get_header().
     */
    private function createMockRequest(?string $api_key): object
    {
        return new class ($api_key) {
            private ?string $key;

            public function __construct(?string $key)
            {
                $this->key = $key;
            }

            public function get_header(string $name)
            {
                if ($name === 'x-api-key') {
                    return $this->key;
                }
                return null;
            }

            public function get_param(string $name)
            {
                return null;
            }
        };
    }
}
