<?php
/**
 * Tests for PS_Frontend_Gallery — covers color_to_rgb_triplet,
 * add_share_mode_body_class, decode_clean_title, print_bootstrap unescaped
 * slashes (output-buffer.php obfuscation compatibility), and cross-module
 * option/filter contract consistency with PS_Settings & PS_REST_API.
 *
 * @package PocketShowroom\Tests
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class FrontendGalleryTest extends TestCase
{
    private PS_Frontend_Gallery $gallery;

    protected function setUp(): void
    {
        $this->resetGlobals();

        $ref = new ReflectionClass(PS_Frontend_Gallery::class);
        $this->gallery = $ref->newInstanceWithoutConstructor();
    }

    protected function tearDown(): void
    {
        $this->resetGlobals();
    }

    private function resetGlobals(): void
    {
        global $_wp_options, $_wp_filters, $_ps_test_posts, $_ps_test_post_meta,
               $_ps_test_thumbnails, $_ps_test_attachment_urls, $_ps_test_query_state,
               $_ps_test_inline_scripts, $_ps_test_registered_settings, $post;

        $_wp_options = [];
        $_wp_filters = [];
        $_ps_test_posts = [];
        $_ps_test_post_meta = [];
        $_ps_test_thumbnails = [];
        $_ps_test_attachment_urls = [];
        $_ps_test_query_state = [];
        $_ps_test_inline_scripts = [];
        $_ps_test_registered_settings = [];
        $_GET = [];
        $post = null;
    }

    // ── color_to_rgb_triplet ──────────────────────────────────────────────

    public function test_color_to_rgb_triplet_parses_hex_rgb_rgba_and_falls_back_on_invalid(): void
    {
        $this->assertSame('0, 124, 186', $this->callPrivate('color_to_rgb_triplet', ['#007cba']));
        $this->assertSame('255, 255, 255', $this->callPrivate('color_to_rgb_triplet', ['#fff']));
        $this->assertSame('0, 0, 0', $this->callPrivate('color_to_rgb_triplet', ['rgba(0, 0, 0, 0.91)']));
        $this->assertSame('255, 255, 255', $this->callPrivate('color_to_rgb_triplet', ['rgba(255, 255, 255, 1.00)']));
        $this->assertSame('12, 34, 56', $this->callPrivate('color_to_rgb_triplet', ['rgb(12, 34, 56)']));
        $this->assertSame('10, 20, 30', $this->callPrivate('color_to_rgb_triplet', ['rgba(10, 20, 30, .5)']));

        // 非法或超界颜色回退到默认三元组
        $this->assertSame('0, 124, 186', $this->callPrivate('color_to_rgb_triplet', ['rgb(999, 0, 0)']));
        $this->assertSame('0, 124, 186', $this->callPrivate('color_to_rgb_triplet', ['rgba(0, 0, 0, 1.5)']));
        $this->assertSame('0, 124, 186', $this->callPrivate('color_to_rgb_triplet', ['not-a-color']));
        $this->assertSame('1, 2, 3', $this->callPrivate('color_to_rgb_triplet', ['', '1, 2, 3']));
    }

    // ── add_share_mode_body_class ─────────────────────────────────────────

    public function test_add_share_mode_body_class_adds_class_only_when_pshare_is_1(): void
    {
        // 未传 ?pshare=1 时原样返回
        $_GET = [];
        $this->assertSame(['page', 'single'], $this->gallery->add_share_mode_body_class(['page', 'single']));

        // ?pshare=0 不触发分享模式
        $_GET['pshare'] = '0';
        $this->assertSame(['page'], $this->gallery->add_share_mode_body_class(['page']));

        // ?pshare=1 服务端追加 ps-share-mode，且重复调用不重复插入
        $_GET['pshare'] = '1';
        $with_share = $this->gallery->add_share_mode_body_class(['page']);
        $this->assertSame(['page', 'ps-share-mode'], $with_share);
        $this->assertSame(['page', 'ps-share-mode'], $this->gallery->add_share_mode_body_class($with_share));
    }

    // ── decode_clean_title ────────────────────────────────────────────────

    public function test_decode_clean_title_avoids_double_escaping_when_passed_to_esc_html(): void
    {
        $decoded = $this->callPrivate('decode_clean_title', ['Sofa &amp; Chair']);
        $this->assertSame('Sofa & Chair', $decoded);

        $escaped = esc_html($decoded);
        $this->assertSame('Sofa &amp; Chair', $escaped);
        $this->assertStringNotContainsString('&amp;amp;', $escaped);

        // 同时清理 HTML 标签和数字实体
        $stripped = $this->callPrivate('decode_clean_title', ['<b>Oak</b> &amp; Velvet &#8211; 2026']);
        $this->assertSame('Oak & Velvet – 2026', $stripped);
        $this->assertSame('Oak &amp; Velvet – 2026', esc_html($stripped));
    }

    // ── print_bootstrap (JSON_UNESCAPED_SLASHES) ──────────────────────────

    public function test_print_bootstrap_emits_unescaped_slashes_for_output_buffer_obfuscation(): void
    {
        global $_ps_test_inline_scripts;

        $this->callPrivate('print_bootstrap');

        $this->assertArrayHasKey('ps-gallery-js', $_ps_test_inline_scripts);
        $this->assertNotEmpty($_ps_test_inline_scripts['ps-gallery-js']);

        $entry = $_ps_test_inline_scripts['ps-gallery-js'][0];
        $this->assertSame('after', $entry['position']);

        $expected_url = PS_CORE_URL . 'assets/gallery-script.js';
        $this->assertStringContainsString('"' . $expected_url . '"', $entry['data']);
        $this->assertStringContainsString('/wp-content/plugins/pocket-showroom-core/assets/gallery-script.js', $entry['data']);
        $this->assertStringNotContainsString('\\/', $entry['data']);
    }

    // ── Cross-module option & filter contract consistency ─────────────────

    public function test_settings_and_frontend_option_filter_contract_consistency(): void
    {
        global $_ps_test_registered_settings, $_wp_options, $_ps_test_query_state,
               $_ps_test_posts, $_ps_test_post_meta, $post;

        // 1. 核验 PS_Settings 注册了全部 8 个跨模块共享配置键
        $settings_ref = new ReflectionClass(PS_Settings::class);
        $settings = $settings_ref->newInstanceWithoutConstructor();
        $settings->register_settings();

        $contract_options = [
            'ps_banner_desc_color',
            'ps_showroom_eyebrow',
            'ps_inquiry_url',
            'ps_whatsapp_url',
            'ps_whatsapp_greeting',
            'ps_cta_note',
            'ps_archive_redirect_url',
            'ps_api_require_key',
        ];
        foreach ($contract_options as $opt) {
            $this->assertArrayHasKey($opt, $_ps_test_registered_settings, "PS_Settings must register {$opt}");
        }

        // 2. 核验 PS_Settings::get_defaults() 包含所有对应默认项且默认值一致
        $defaults = PS_Settings::get_defaults();
        $this->assertSame('#e0e0e0', $defaults['banner_desc_color']);
        $this->assertSame('', $defaults['showroom_eyebrow']);
        $this->assertSame('/contact/', $defaults['inquiry_url']);
        $this->assertSame('', $defaults['whatsapp_url']);
        $this->assertSame('Hi, I would like to inquire about:', $defaults['whatsapp_greeting']);
        $this->assertSame('', $defaults['cta_note']);
        $this->assertSame('/pocket-showroom/', $defaults['archive_redirect_url']);
        $this->assertSame('0', $defaults['api_require_key']);

        // 3. 核验 PS_Frontend_Gallery::render_single_product() 严格消费选项并支持对应过滤器
        $item = new WP_Post([
            'ID' => 701,
            'post_title' => 'Sofa &amp; Chair',
            'post_content' => 'Crafted frame',
            'post_type' => 'ps_item',
            'post_status' => 'publish',
        ]);
        $_ps_test_posts[701] = $item;
        $_ps_test_post_meta[701] = [
            '_ps_model' => 'SC-701',
            '_ps_show_model' => '1',
        ];
        $post = $item;
        $_ps_test_query_state = [
            'is_singular' => 'ps_item',
            'in_the_loop' => true,
            'is_main_query' => true,
        ];

        // 3a. 空默认配置：不渲染 data-eyebrow、WhatsApp 按钮和 CTA 备注，询盘走 /contact/
        $html_default = $this->gallery->render_single_product('');
        $this->assertStringContainsString('<h1 class="ps-single-title">Sofa &amp; Chair</h1>', $html_default);
        $this->assertStringNotContainsString('&amp;amp;', $html_default);
        $this->assertStringNotContainsString('data-eyebrow=', $html_default);
        $this->assertStringNotContainsString('ps-cta-wa', $html_default);
        $this->assertStringNotContainsString('ps-cta-note', $html_default);
        $this->assertStringContainsString('http://example.com/contact/?model=SC-701', $html_default);
        $this->assertStringContainsString('onclick="psCopyCurrentUrl()"', $html_default);

        // 3b. 配置全部新选项后，单品页精确输出 eyebrow / inquiry / WhatsApp / greeting / CTA note
        $_wp_options['ps_showroom_eyebrow'] = 'EVERGO SHOWROOM';
        $_wp_options['ps_inquiry_url'] = '/rfq/';
        $_wp_options['ps_whatsapp_url'] = 'https://wa.me/8613800138000';
        $_wp_options['ps_whatsapp_greeting'] = 'Hello factory team:';
        $_wp_options['ps_cta_note'] = 'MOQ 10 pcs · 25-day lead time';

        $html_configured = $this->gallery->render_single_product('');
        $this->assertStringContainsString('data-eyebrow="EVERGO SHOWROOM"', $html_configured);
        $this->assertStringContainsString('http://example.com/rfq/?model=SC-701', $html_configured);
        $this->assertStringContainsString('https://wa.me/8613800138000?text=' . rawurlencode('Hello factory team: Sofa & Chair (Model SC-701): http://example.com/?p=701'), $html_configured);
        $this->assertStringContainsString('<p class="ps-cta-note">MOQ 10 pcs · 25-day lead time</p>', $html_configured);

        // 3c. 同名过滤器可覆盖后台选项，且 archive_redirect_url 为空或 // 时安全不重定向
        add_filter('ps_showroom_eyebrow', function () {
            return 'CUSTOM BRAND';
        });
        add_filter('ps_cta_note', function () {
            return 'Filtered note';
        });
        $html_filtered = $this->gallery->render_single_product('');
        $this->assertStringContainsString('data-eyebrow="CUSTOM BRAND"', $html_filtered);
        $this->assertStringContainsString('<p class="ps-cta-note">Filtered note</p>', $html_filtered);

        // 4. 归档页重定向在选项为空字符串或 protocol-relative // 时直接返回（不触发 exit）
        $_ps_test_query_state = [
            'is_post_type_archive' => 'ps_item',
            'is_singular' => false,
        ];
        $_wp_options['ps_archive_redirect_url'] = '';
        $this->gallery->redirect_archive_to_showroom();

        $_wp_options['ps_archive_redirect_url'] = '//evil.example.com/phish';
        $this->gallery->redirect_archive_to_showroom();
        $this->addToAssertionCount(1);
    }

    // ── Helper ────────────────────────────────────────────────────────────

    private function callPrivate(string $method, array $args = [])
    {
        $ref = new ReflectionMethod(PS_Frontend_Gallery::class, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($this->gallery, $args);
    }
}
