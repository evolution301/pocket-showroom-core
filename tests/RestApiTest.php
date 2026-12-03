<?php
/**
 * Tests for PS_REST_API — covers sanitize_per_page, handle_ping,
 * verify_api_key (optional public vs strict hash_equals), _ps_show_*
 * visibility filtering, get_banner color fallbacks, fixed-window rate
 * limiting (ps_api_rate_* + ps_rest_client_ip), and scoped CORS headers.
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
        $this->resetGlobals();

        // Create instance WITHOUT calling the private constructor
        // (avoids add_action side-effects and auto-generating an API key).
        $ref = new ReflectionClass(PS_REST_API::class);
        $this->api = $ref->newInstanceWithoutConstructor();
    }

    protected function tearDown(): void
    {
        $this->resetGlobals();
    }

    /**
     * 重置各测试用例共享的内存态 WordPress 桩全局变量。
     */
    private function resetGlobals(): void
    {
        global $_wp_options, $_wp_transients, $_wp_filters,
               $_ps_test_posts, $_ps_test_post_meta, $_ps_test_thumbnails,
               $_ps_test_attachment_urls, $_ps_test_post_terms, $_ps_test_bloginfo;

        $_wp_options = [];
        $_wp_transients = [];
        $_wp_filters = [];
        $_ps_test_posts = [];
        $_ps_test_post_meta = [];
        $_ps_test_thumbnails = [];
        $_ps_test_attachment_urls = [];
        $_ps_test_post_terms = [];
        $_ps_test_bloginfo = [];
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_ORIGIN']);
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

    // ── verify_api_key (public default vs strict key enforcement) ─────────

    public function test_verify_api_key_allows_public_read_only_when_require_key_is_zero(): void
    {
        global $_wp_options;
        // 默认未设置或显式为 '0' 时，小程序公开只读访问无需 X-API-Key
        $request = $this->createMockRequest(null);
        $this->assertTrue($this->api->verify_api_key($request));
        $this->assertTrue($this->api->verify_api_key_with_rate_limit($request));

        $_wp_options['ps_api_require_key'] = '0';
        $this->assertTrue($this->api->verify_api_key($request));
    }

    public function test_verify_api_key_missing_returns_401(): void
    {
        global $_wp_options;
        $_wp_options['ps_api_require_key'] = '1';

        $request = $this->createMockRequest(null);
        $result = $this->api->verify_api_key($request);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('rest_forbidden', $result->get_error_code());
        $this->assertSame(401, $result->get_error_data()['status']);
    }

    public function test_verify_api_key_empty_string_returns_401(): void
    {
        global $_wp_options;
        $_wp_options['ps_api_require_key'] = '1';

        $request = $this->createMockRequest('');
        $result = $this->api->verify_api_key($request);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame(401, $result->get_error_data()['status']);
    }

    public function test_verify_api_key_invalid_returns_403(): void
    {
        global $_wp_options;
        $_wp_options['ps_api_require_key'] = '1';
        $_wp_options['ps_api_key'] = 'ps_valid_key_123';

        $request = $this->createMockRequest('ps_wrong_key');
        $result = $this->api->verify_api_key($request);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame(403, $result->get_error_data()['status']);
    }

    public function test_verify_api_key_valid_returns_true(): void
    {
        global $_wp_options;
        $_wp_options['ps_api_require_key'] = '1';
        $_wp_options['ps_api_key'] = 'ps_valid_key_123';

        $request = $this->createMockRequest('ps_valid_key_123');
        $result = $this->api->verify_api_key($request);

        $this->assertTrue($result);
    }

    public function test_verify_api_key_uses_strict_hash_equals_and_rejects_empty_stored_key(): void
    {
        global $_wp_options;
        $_wp_options['ps_api_require_key'] = '1';

        // 未配置服务端 Key 时，即便请求携带任意非空 Key 也必须返回 403
        $_wp_options['ps_api_key'] = '';
        $empty_stored = $this->api->verify_api_key($this->createMockRequest('ps_anything'));
        $this->assertInstanceOf(WP_Error::class, $empty_stored);
        $this->assertSame(403, $empty_stored->get_error_data()['status']);

        // 科学计数法形式的字符串在松散比较 (==) 下会误判相等，hash_equals 必须严格拒绝
        $_wp_options['ps_api_key'] = '0e12345678901234567890';
        $juggled = $this->api->verify_api_key($this->createMockRequest('0e99999999999999999999'));
        $this->assertInstanceOf(WP_Error::class, $juggled);
        $this->assertSame(403, $juggled->get_error_data()['status']);

        // 精确字节一致返回 true
        $exact = $this->api->verify_api_key($this->createMockRequest('0e12345678901234567890'));
        $this->assertTrue($exact);
    }

    // ── _ps_show_* visibility filtering in summary & detail ───────────────

    public function test_format_product_summary_respects_visibility_toggles(): void
    {
        global $_ps_test_posts, $_ps_test_post_meta;

        $_ps_test_posts[101] = new WP_Post([
            'ID' => 101,
            'post_title' => 'Executive Sofa',
            'post_type' => 'ps_item',
            'post_status' => 'publish',
        ]);
        $_ps_test_post_meta[101] = [
            '_ps_model' => 'SF-801',
            '_ps_list_price' => '$1,280',
            '_ps_show_model' => '0',
            '_ps_show_list_price' => '0',
        ];

        $hidden = $this->callPrivate('format_product_summary', [101]);
        $this->assertSame('Executive Sofa', $hidden['title']);
        $this->assertSame('', $hidden['model']);
        $this->assertSame('', $hidden['price']);

        $_ps_test_post_meta[101]['_ps_show_model'] = '1';
        $_ps_test_post_meta[101]['_ps_show_list_price'] = '1';

        $visible = $this->callPrivate('format_product_summary', [101]);
        $this->assertSame('SF-801', $visible['model']);
        $this->assertSame('$1,280', $visible['price']);
    }

    public function test_get_product_detail_respects_all_visibility_toggles(): void
    {
        global $_ps_test_posts, $_ps_test_post_meta;

        $_ps_test_posts[202] = new WP_Post([
            'ID' => 202,
            'post_title' => 'Walnut Dining Table',
            'post_content' => 'Solid wood frame',
            'post_type' => 'ps_item',
            'post_status' => 'publish',
        ]);
        $_ps_test_post_meta[202] = [
            '_ps_model' => 'DT-202',
            '_ps_list_price' => '$890',
            '_ps_material' => 'American Walnut',
            '_ps_moq' => '10 pcs',
            '_ps_loading' => '40HQ: 65 pcs',
            '_ps_lead_time' => '25 days',
            '_ps_size_variants' => [
                ['label' => '180cm', 'value' => '180x90x75cm', 'show' => '1'],
            ],
            '_ps_dynamic_specs' => [
                ['key' => 'Finish', 'val' => 'Matte Lacquer', 'show' => '1'],
            ],
            '_ps_show_model' => '0',
            '_ps_show_list_price' => '0',
            '_ps_show_material' => '0',
            '_ps_show_moq' => '0',
            '_ps_show_loading' => '0',
            '_ps_show_lead_time' => '0',
            '_ps_show_sizes' => '0',
            '_ps_show_custom_fields' => '0',
        ];

        $resp_hidden = $this->api->get_product($this->createMockRequest(null, ['id' => 202]));
        $this->assertSame(200, $resp_hidden->get_status());
        $data = $resp_hidden->get_data();

        $this->assertSame('', $data['model']);
        $this->assertSame('', $data['price']);
        $this->assertSame('', $data['material']);
        $this->assertSame('', $data['moq']);
        $this->assertSame('', $data['loading']);
        $this->assertSame('', $data['leadTime']);
        $this->assertSame([], $data['sizeVariants']);
        $this->assertSame([], $data['dynamicSpecs']);

        // 全部切回可见后，所有字段应完整返回
        foreach ([
            '_ps_show_model',
            '_ps_show_list_price',
            '_ps_show_material',
            '_ps_show_moq',
            '_ps_show_loading',
            '_ps_show_lead_time',
            '_ps_show_sizes',
            '_ps_show_custom_fields',
        ] as $toggle) {
            $_ps_test_post_meta[202][$toggle] = '1';
        }

        $resp_visible = $this->api->get_product($this->createMockRequest(null, ['id' => 202]));
        $visible = $resp_visible->get_data();
        $this->assertSame('DT-202', $visible['model']);
        $this->assertSame('$890', $visible['price']);
        $this->assertSame('American Walnut', $visible['material']);
        $this->assertSame('10 pcs', $visible['moq']);
        $this->assertSame('40HQ: 65 pcs', $visible['loading']);
        $this->assertSame('25 days', $visible['leadTime']);
        $this->assertCount(1, $visible['sizeVariants']);
        $this->assertCount(1, $visible['dynamicSpecs']);
    }

    // ── get_banner empty-string color ?: $default fallback ────────────────

    public function test_get_banner_falls_back_to_defaults_when_color_options_are_empty_strings(): void
    {
        global $_wp_options;
        $_wp_options['ps_banner_overlay_color'] = '';
        $_wp_options['ps_primary_color'] = '';
        $_wp_options['ps_button_text_color'] = '';
        $_wp_options['ps_banner_title_color'] = '';
        $_wp_options['ps_banner_desc_color'] = '';

        $response = $this->api->get_banner();
        $this->assertSame(200, $response->get_status());

        $data = $response->get_data();
        $this->assertSame('rgba(0, 0, 0, 0.4)', $data['overlayColor']);
        $this->assertSame('#007cba', $data['primaryColor']);
        $this->assertSame('#ffffff', $data['buttonTextColor']);
        $this->assertSame('#ffffff', $data['titleColor']);
        $this->assertSame('#e0e0e0', $data['descColor']);
    }

    // ── Fixed-window rate limiting (ps_api_rate_* + ps_rest_client_ip) ────

    public function test_rate_limit_allows_first_request_and_enforces_fixed_window_bucket(): void
    {
        global $_wp_transients;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';

        $request = $this->createMockRequest(null);
        $this->assertTrue($this->api->check_rate_limit($request));

        // 确认使用固定分钟桶键名 ps_api_rate_<md5>_<bucket>
        $keys = array_keys($_wp_transients);
        $this->assertCount(1, $keys);
        $expected_prefix = 'ps_api_rate_' . md5('203.0.113.10') . '_';
        $this->assertStringStartsWith($expected_prefix, $keys[0]);
        $this->assertSame(1, $_wp_transients[$keys[0]]);

        // 达到每分钟 100 次上限后返回 429
        $_wp_transients[$keys[0]] = 100;
        $blocked = $this->api->check_rate_limit($request);
        $this->assertInstanceOf(WP_Error::class, $blocked);
        $this->assertSame('rate_limit_exceeded', $blocked->get_error_code());
        $this->assertSame(429, $blocked->get_error_data()['status']);
    }

    public function test_rate_limit_respects_ps_rest_client_ip_filter(): void
    {
        global $_wp_transients;
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';

        // 预先把代理节点 IP 的分钟桶填满
        $bucket = (int) floor(time() / 60);
        $_wp_transients['ps_api_rate_' . md5('10.0.0.1') . '_' . $bucket] = 100;

        // 通过 ps_rest_client_ip 过滤器解析真实客户端 IP 后，应独立计数并放行
        add_filter('ps_rest_client_ip', function () {
            return '198.51.100.77';
        });

        $request = $this->createMockRequest(null);
        $this->assertTrue($this->api->check_rate_limit($request));

        $filtered_key_prefix = 'ps_api_rate_' . md5('198.51.100.77') . '_';
        $matched = array_filter(array_keys($_wp_transients), function (string $k) use ($filtered_key_prefix): bool {
            return strpos($k, $filtered_key_prefix) === 0;
        });
        $this->assertCount(1, $matched);
    }

    // ── verify_api_key_with_rate_limit ────────────────────────────────────

    public function test_combined_auth_enforces_api_key_only_when_enabled(): void
    {
        global $_wp_options;
        $request = $this->createMockRequest(null);

        // 默认关闭 API Key 强制鉴权时放行
        $this->assertTrue($this->api->verify_api_key_with_rate_limit($request));

        // 开启强制鉴权时缺少 Key 应返回 401
        $_wp_options['ps_api_require_key'] = '1';
        $_wp_options['ps_api_key'] = 'ps_secret_key';
        $denied = $this->api->verify_api_key_with_rate_limit($request);
        $this->assertInstanceOf(WP_Error::class, $denied);
        $this->assertSame(401, $denied->get_error_data()['status']);

        // 携带有效 Key 时放行
        $allowed = $this->api->verify_api_key_with_rate_limit($this->createMockRequest('ps_secret_key'));
        $this->assertTrue($allowed);
    }

    // ── CORS scoping (real HTTP headers via built-in PHP HTTP server) ─────

    public function test_cors_headers_are_scoped_and_never_emit_credentials_with_wildcard(): void
    {
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!$sock) {
            $this->markTestSkipped('Local loopback socket unavailable: ' . $errstr);
        }
        $addr = (string) stream_socket_get_name($sock, false);
        fclose($sock);

        $bootstrap_path = var_export(__DIR__ . '/bootstrap.php', true);
        $router = sys_get_temp_dir() . '/ps_cors_test_router_' . getmypid() . '_' . mt_rand(1000, 9999) . '.php';
        $router_code = <<<PHP
<?php
require_once {$bootstrap_path};
global \$_wp_options, \$_wp_filters;
\$_wp_options = [];
\$_wp_filters = [];
\$_wp_options['ps_api_allowed_origins'] = isset(\$_GET['allowed']) ? (string) \$_GET['allowed'] : '';
if (isset(\$_GET['origin']) && \$_GET['origin'] !== '') {
    \$_SERVER['HTTP_ORIGIN'] = (string) \$_GET['origin'];
} else {
    unset(\$_SERVER['HTTP_ORIGIN']);
}
\$route = isset(\$_GET['route']) ? (string) \$_GET['route'] : '/pocket-showroom/v1/products';
\$ref = new ReflectionClass(PS_REST_API::class);
\$api = \$ref->newInstanceWithoutConstructor();
\$api->add_cors_support();
\$req = new class (\$route) {
    private string \$route;
    public function __construct(string \$route) { \$this->route = \$route; }
    public function get_route(): string { return \$this->route; }
};
apply_filters('rest_pre_serve_request', false, null, \$req);
echo 'ok';
PHP;
        file_put_contents($router, $router_code);

        $proc = proc_open(
            [PHP_BINARY, '-S', $addr, $router],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            @unlink($router);
            $this->markTestSkipped('Unable to launch PHP built-in HTTP server.');
        }

        try {
            // 等待内置 HTTP 服务就绪
            $ready = false;
            for ($i = 0; $i < 40; $i++) {
                $probe = @stream_socket_client('tcp://' . $addr, $e1, $e2, 0.2);
                if ($probe) {
                    fclose($probe);
                    $ready = true;
                    break;
                }
                usleep(25000);
            }
            $this->assertTrue($ready, 'Built-in PHP server failed to start in time.');

            // 1. 非展厅路由（/wp/v2/posts）不得被注入任何 CORS 响应头
            $h_other = $this->httpGetHeaders($addr, '/?' . http_build_query([
                'route' => '/wp/v2/posts',
                'allowed' => '*',
                'origin' => 'https://any.example.com',
            ]));
            $this->assertArrayNotHasKey('access-control-allow-origin', $h_other);
            $this->assertArrayNotHasKey('vary', $h_other);

            // 2. 通配符 * 绝不可输出 Access-Control-Allow-Credentials: true，且仅允许 GET, OPTIONS
            $h_wild = $this->httpGetHeaders($addr, '/?' . http_build_query([
                'route' => '/pocket-showroom/v1/products',
                'allowed' => '*',
                'origin' => 'https://any.example.com',
            ]));
            $this->assertSame('Origin', $h_wild['vary'] ?? '');
            $this->assertSame('*', $h_wild['access-control-allow-origin'] ?? '');
            $this->assertSame('GET, OPTIONS', $h_wild['access-control-allow-methods'] ?? '');
            $this->assertArrayNotHasKey('access-control-allow-credentials', $h_wild);

            // 3. 明确允许的来源（带尾部斜杠归一）返回对应 Origin + Credentials: true + GET, OPTIONS
            $h_allow = $this->httpGetHeaders($addr, '/?' . http_build_query([
                'route' => '/pocket-showroom/v1/products',
                'allowed' => "https://client.example.com/\nhttps://partner.example.com",
                'origin' => 'https://client.example.com',
            ]));
            $this->assertSame('Origin', $h_allow['vary'] ?? '');
            $this->assertSame('https://client.example.com', $h_allow['access-control-allow-origin'] ?? '');
            $this->assertSame('GET, OPTIONS', $h_allow['access-control-allow-methods'] ?? '');
            $this->assertSame('true', $h_allow['access-control-allow-credentials'] ?? '');

            // 4. 不在白名单内的来源不得下发 Allow-Origin / Allow-Credentials
            $h_deny = $this->httpGetHeaders($addr, '/?' . http_build_query([
                'route' => '/pocket-showroom/v1/products',
                'allowed' => 'https://client.example.com',
                'origin' => 'https://evil.example.com',
            ]));
            $this->assertSame('Origin', $h_deny['vary'] ?? '');
            $this->assertArrayNotHasKey('access-control-allow-origin', $h_deny);
            $this->assertArrayNotHasKey('access-control-allow-credentials', $h_deny);
        } finally {
            proc_terminate($proc);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($proc);
            @unlink($router);
        }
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
     * 向本地测试 HTTP 服务发起 GET 请求并解析小写响应头映射。
     *
     * @return array<string, string>
     */
    private function httpGetHeaders(string $addr, string $path): array
    {
        $client = stream_socket_client('tcp://' . $addr, $errno, $errstr, 2.0);
        $this->assertNotFalse($client, 'Failed to connect to local CORS test server: ' . $errstr);

        fwrite($client, "GET {$path} HTTP/1.0\r\nHost: {$addr}\r\nConnection: close\r\n\r\n");
        $raw = (string) stream_get_contents($client);
        fclose($client);

        $parts = explode("\r\n\r\n", $raw, 2);
        $lines = explode("\r\n", $parts[0] ?? '');
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            [$k, $v] = explode(':', $line, 2);
            $headers[strtolower(trim($k))] = trim($v);
        }
        return $headers;
    }

    /**
     * 通过反射调用 PS_REST_API 的私有辅助方法。
     */
    private function callPrivate(string $method, array $args = [])
    {
        $ref = new ReflectionMethod(PS_REST_API::class, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($this->api, $args);
    }

    /**
     * Build a minimal mock that mimics WP_REST_Request::get_header() and get_param().
     */
    private function createMockRequest(?string $api_key, array $params = []): object
    {
        return new class ($api_key, $params) {
            private ?string $key;
            private array $params;

            public function __construct(?string $key, array $params)
            {
                $this->key = $key;
                $this->params = $params;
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
                return $this->params[$name] ?? null;
            }
        };
    }
}
