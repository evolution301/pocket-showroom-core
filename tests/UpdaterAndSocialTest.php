<?php
/**
 * Tests for PocketShowroom_Core_Updater and PS_Social_Share — covers
 * HTTPS/GitHub supply-chain host allowlist, upgrader_source_selection rename,
 * after_install trailing-slash non-self-destruct & $response contract,
 * negative caching on API failures, plus OG/Twitter SEO plugin skip,
 * non-showroom silence, archive URL, price visibility, and entity decoding.
 *
 * @package PocketShowroom\Tests
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class UpdaterAndSocialTest extends TestCase
{
    private string $temp_root;

    protected function setUp(): void
    {
        $this->resetGlobals();
        $this->temp_root = sys_get_temp_dir() . '/ps-updater-test-' . getmypid() . '-' . mt_rand(1000, 9999);
        wp_mkdir_p($this->temp_root);
    }

    protected function tearDown(): void
    {
        $this->removeDirRecursive($this->temp_root);
        $this->removeDirRecursive(WP_PLUGIN_DIR);
        $this->resetGlobals();
    }

    private function resetGlobals(): void
    {
        global $_wp_options, $_wp_transients, $_wp_site_transients, $_wp_filters,
               $_ps_test_posts, $_ps_test_post_meta, $_ps_test_thumbnails,
               $_ps_test_attachment_urls, $_ps_test_remote_get_handler,
               $_ps_test_remote_head_handler, $_ps_test_query_state, $_ps_test_bloginfo,
               $wp_filesystem, $post;

        $_wp_options = [];
        $_wp_transients = [];
        $_wp_site_transients = [];
        $_wp_filters = [];
        $_ps_test_posts = [];
        $_ps_test_post_meta = [];
        $_ps_test_thumbnails = [];
        $_ps_test_attachment_urls = [];
        $_ps_test_remote_get_handler = null;
        $_ps_test_remote_head_handler = null;
        $_ps_test_query_state = [];
        $_ps_test_bloginfo = [];
        $wp_filesystem = null;
        $post = null;
        unset($_GET['force-check']);

        // 重置更新器进程内静态缓存
        $cache_prop = new ReflectionProperty(PocketShowroom_Core_Updater::class, 'runtime_cache');
        $cache_prop->setAccessible(true);
        $cache_prop->setValue(null, []);
    }

    // ── PocketShowroom_Core_Updater ───────────────────────────────────────

    public function test_is_allowed_package_host_enforces_https_and_github_allowlist(): void
    {
        $updater = $this->makeUpdater();
        $method = new ReflectionMethod(PocketShowroom_Core_Updater::class, 'is_allowed_package_host');
        $method->setAccessible(true);

        // 允许官方 GitHub HTTPS 域名
        $this->assertTrue($method->invoke($updater, 'https://github.com/evolution301/pocket-showroom-core/releases/download/v3.8.0/pocket-showroom-core.zip'));
        $this->assertTrue($method->invoke($updater, 'https://api.github.com/repos/evolution301/pocket-showroom-core/zipball/v3.8.0'));
        $this->assertTrue($method->invoke($updater, 'https://codeload.github.com/evolution301/pocket-showroom-core/zip/v3.8.0'));
        $this->assertTrue($method->invoke($updater, 'https://objects.githubusercontent.com/release/file.zip'));
        $this->assertTrue($method->invoke($updater, 'https://release-assets.githubusercontent.com/file.zip'));

        // 拒绝明文 HTTP、伪造子域及非官方域名
        $this->assertFalse($method->invoke($updater, 'http://github.com/evolution301/pocket-showroom-core/releases/download/v3.8.0/pocket-showroom-core.zip'));
        $this->assertFalse($method->invoke($updater, 'http://api.github.com/repos/evolution301/pocket-showroom-core'));
        $this->assertFalse($method->invoke($updater, 'https://evil.example.com/pocket-showroom-core.zip'));
        $this->assertFalse($method->invoke($updater, 'https://github.com.evil.com/pocket-showroom-core.zip'));
        $this->assertFalse($method->invoke($updater, 'ftp://github.com/file.zip'));
        $this->assertFalse($method->invoke($updater, ''));
    }

    public function test_fix_source_directory_renames_github_tag_folder_to_plugin_slug(): void
    {
        global $wp_filesystem;
        $wp_filesystem = $this->createFilesystemDouble();

        $remote_source = $this->temp_root . '/upgrade';
        $extracted_dir = $remote_source . '/pocket-showroom-core-3.8.0';
        wp_mkdir_p($extracted_dir);
        file_put_contents($extracted_dir . '/pocket-showroom-core.php', '<?php // v3.8.0');

        $updater = $this->makeUpdater();
        $result = $updater->fix_source_directory(
            $extracted_dir . '/',
            $remote_source,
            null,
            ['plugin' => 'pocket-showroom-core/pocket-showroom-core.php']
        );

        $expected_dir = $remote_source . '/pocket-showroom-core';
        $this->assertSame(trailingslashit($expected_dir), $result);
        $this->assertDirectoryExists($expected_dir);
        $this->assertFileExists($expected_dir . '/pocket-showroom-core.php');
        $this->assertDirectoryDoesNotExist($extracted_dir);

        // 非本插件更新必须原样放行
        $other = $updater->fix_source_directory(
            '/tmp/other-plugin-1.0/',
            '/tmp',
            null,
            ['plugin' => 'other-plugin/other-plugin.php']
        );
        $this->assertSame('/tmp/other-plugin-1.0/', $other);
    }

    public function test_after_install_with_trailing_slash_does_not_delete_plugin_and_returns_response(): void
    {
        global $wp_filesystem;
        $fs = $this->createFilesystemDouble();
        $wp_filesystem = $fs;

        $installed_dir = untrailingslashit(WP_PLUGIN_DIR) . '/pocket-showroom-core';
        wp_mkdir_p($installed_dir);
        $main_file = $installed_dir . '/pocket-showroom-core.php';
        file_put_contents($main_file, '<?php // installed v3.8.0');

        $updater = $this->makeUpdater();
        // 传入带尾部斜杠的 $result['destination']，模拟真实 WordPress WP_Upgrader::install_package() 行为
        $return_val = $updater->after_install(
            true,
            ['plugin' => 'pocket-showroom-core/pocket-showroom-core.php'],
            ['destination' => $installed_dir . '/']
        );

        // 必须原样返回 $response（true），绝不删除或移动已安装插件目录
        $this->assertTrue($return_val);
        $this->assertSame([], $fs->deleted_paths, 'after_install must NOT delete the installed plugin directory');
        $this->assertSame([], $fs->moved_paths, 'after_install must NOT move when destination already matches');
        $this->assertFileExists($main_file);
    }

    public function test_get_remote_info_negative_caches_error_responses(): void
    {
        global $_ps_test_remote_get_handler, $_wp_site_transients;

        $requested_urls = [];
        $_ps_test_remote_get_handler = function (string $url) use (&$requested_urls) {
            $requested_urls[] = $url;
            return new WP_Error('http_request_failed', 'simulated GitHub timeout');
        };

        $updater = $this->makeUpdater();
        $get_remote = new ReflectionMethod(PocketShowroom_Core_Updater::class, 'get_remote_info');
        $get_remote->setAccessible(true);

        // 1. 首次调用依次尝试 API 通道与免限流 Web 通道，全部失败后写入负缓存 ['error' => true]
        $this->assertFalse($get_remote->invoke($updater));
        $this->assertCount(2, $requested_urls);
        $this->assertStringContainsString('api.github.com/repos/evolution301/pocket-showroom-core/releases/latest', $requested_urls[0]);
        $this->assertStringContainsString('github.com/evolution301/pocket-showroom-core/releases/latest', $requested_urls[1]);

        $cache_key = 'ps_github_updater_' . md5('evolution301/pocket-showroom-core');
        $this->assertSame(['error' => true], $_wp_site_transients[$cache_key] ?? null);

        // 2. 同进程第二次调用命中静态缓存，不再发起网络请求
        $this->assertFalse($get_remote->invoke($updater));
        $this->assertCount(2, $requested_urls);

        // 3. 清空进程内静态缓存模拟新请求，应命中 15 分钟站点级负缓存而不发起网络请求
        $cache_prop = new ReflectionProperty(PocketShowroom_Core_Updater::class, 'runtime_cache');
        $cache_prop->setAccessible(true);
        $cache_prop->setValue(null, []);

        $this->assertFalse($get_remote->invoke($updater));
        $this->assertCount(2, $requested_urls);
    }

    public function test_rate_limited_api_falls_back_to_github_web_channel_and_prompts_update(): void
    {
        global $_ps_test_remote_get_handler, $_ps_test_remote_head_handler;

        $_ps_test_remote_get_handler = function (string $url) {
            if (strpos($url, 'api.github.com') !== false) {
                return ['response' => ['code' => 403], 'body' => '{"message":"API rate limit exceeded"}'];
            }
            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 999, 'tag_name' => 'v9.9.0']),
            ];
        };
        $_ps_test_remote_head_handler = function (string $url) {
            return ['response' => ['code' => 302], 'body' => ''];
        };

        $updater = $this->makeUpdater();
        $transient = (object) ['response' => [], 'no_update' => []];
        $updated = $updater->check_for_update($transient);

        $plugin_key = 'pocket-showroom-core/pocket-showroom-core.php';
        $this->assertArrayHasKey($plugin_key, $updated->response);
        $this->assertSame('9.9.0', $updated->response[$plugin_key]->new_version);
        $this->assertSame(
            'https://github.com/evolution301/pocket-showroom-core/releases/download/v9.9.0/pocket-showroom-core.zip',
            $updated->response[$plugin_key]->package
        );

        $status = $updater->get_update_status(false);
        $this->assertTrue($status['reachable']);
        $this->assertTrue($status['has_update']);
        $this->assertSame('github_web', $status['source']);
        $this->assertSame('9.9.0', $status['remote_version']);
    }

    public function test_filter_update_plugins_uri_and_force_check_cache_clear(): void
    {
        global $_ps_test_remote_get_handler, $_wp_site_transients, $_wp_options;

        $api_calls = 0;
        $captured_auth = '';
        $_wp_options['ps_github_token'] = 'ghp_test_token_123';
        $_ps_test_remote_get_handler = function (string $url, array $args) use (&$api_calls, &$captured_auth) {
            $api_calls++;
            $captured_auth = (string) ($args['headers']['Authorization'] ?? '');
            $tag = ($api_calls === 1) ? ('v' . PS_CORE_VERSION) : 'v9.9.1';
            return [
                'response' => ['code' => 200],
                'body' => json_encode([
                    'tag_name' => $tag,
                    'html_url' => 'https://github.com/evolution301/pocket-showroom-core/releases/tag/' . $tag,
                    'published_at' => '2026-12-04T00:00:00Z',
                    'body' => 'Release notes for ' . $tag,
                    'assets' => [[
                        'name' => 'pocket-showroom-core.zip',
                        'browser_download_url' => 'https://github.com/evolution301/pocket-showroom-core/releases/download/' . $tag . '/pocket-showroom-core.zip',
                    ]],
                ]),
            ];
        };

        $updater = $this->makeUpdater();
        $plugin_key = 'pocket-showroom-core/pocket-showroom-core.php';

        // 1. 首次拉取等于当前版本 -> Update URI 钩子返回 false，并携带后台配置的 GitHub Token
        $first = $updater->filter_update_plugins_uri(false, [], $plugin_key, []);
        $this->assertFalse($first);
        $this->assertSame('Bearer ghp_test_token_123', $captured_auth);
        $this->assertSame(1, $api_calls);

        // 2. 模拟管理员点击 WordPress 原生“重新检查” (?force-check=1) 清空缓存
        $_GET['force-check'] = '1';
        $updater->maybe_clear_cache_on_force_check();
        $cache_key = 'ps_github_updater_' . md5('evolution301/pocket-showroom-core');
        $this->assertArrayNotHasKey($cache_key, $_wp_site_transients);

        // 3. 再次触发 Update URI 钩子立刻拉到新版 v9.9.1
        $second = $updater->filter_update_plugins_uri(false, [], $plugin_key, []);
        $this->assertIsArray($second);
        $this->assertSame('9.9.1', $second['version']);
        $this->assertSame(
            'https://github.com/evolution301/pocket-showroom-core/releases/download/v9.9.1/pocket-showroom-core.zip',
            $second['package']
        );
        $this->assertSame(2, $api_calls);
    }

    // ── PS_Social_Share ───────────────────────────────────────────────────

    public function test_social_share_skips_output_when_seo_filter_is_active(): void
    {
        global $_ps_test_query_state, $_ps_test_posts, $post;

        $item = new WP_Post([
            'ID' => 301,
            'post_title' => 'Luxury Bed',
            'post_type' => 'ps_item',
            'post_status' => 'publish',
        ]);
        $_ps_test_posts[301] = $item;
        $post = $item;
        $_ps_test_query_state = ['is_singular' => 'ps_item'];

        add_filter('ps_social_share_skip_og', '__return_true');

        $html = $this->captureSocialMeta();
        $this->assertSame('', $html);
    }

    public function test_social_share_skips_output_when_rank_math_constant_is_defined(): void
    {
        // 在隔离 PHP 子进程中定义 RANK_MATH_VERSION，避免污染当前测试进程常量空间
        $bootstrap_path = var_export(__DIR__ . '/bootstrap.php', true);
        $script = $this->temp_root . '/check_seo_const.php';
        $code = <<<PHP
<?php
define('RANK_MATH_VERSION', '1.0.220');
require_once {$bootstrap_path};
global \$_ps_test_query_state, \$_ps_test_posts, \$post;
\$item = new WP_Post(['ID' => 302, 'post_title' => 'Sofa', 'post_type' => 'ps_item', 'post_status' => 'publish']);
\$_ps_test_posts[302] = \$item;
\$post = \$item;
\$_ps_test_query_state = ['is_singular' => 'ps_item'];
\$ref = new ReflectionClass(PS_Social_Share::class);
\$share = \$ref->newInstanceWithoutConstructor();
ob_start();
\$share->output_meta_tags();
echo json_encode(['output' => ob_get_clean()]);
PHP;
        file_put_contents($script, $code);

        $proc = proc_open(
            [PHP_BINARY, $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        $this->assertSame(0, $exit, 'Isolated SEO constant check failed: ' . $stderr);
        $decoded = json_decode($stdout, true);
        $this->assertIsArray($decoded);
        $this->assertSame('', $decoded['output']);
    }

    public function test_social_share_skips_non_showroom_pages(): void
    {
        global $_ps_test_query_state, $post;

        $post = new WP_Post([
            'ID' => 401,
            'post_title' => 'About Us',
            'post_content' => 'Regular company page without showroom shortcode.',
            'post_type' => 'page',
        ]);
        $_ps_test_query_state = [
            'is_admin' => false,
            'is_singular' => false,
            'is_post_type_archive' => false,
            'is_page' => true,
        ];

        $this->assertSame('', $this->captureSocialMeta());
    }

    public function test_social_share_archive_uses_post_type_archive_link_and_defaults(): void
    {
        global $_ps_test_query_state, $_wp_options;

        $_ps_test_query_state = [
            'is_admin' => false,
            'is_singular' => false,
            'is_post_type_archive' => 'ps_item',
        ];
        // 空字符串配置应触发 ?: $default 兜底
        $_wp_options['ps_banner_title'] = '';
        $_wp_options['ps_banner_desc'] = '';

        $html = $this->captureSocialMeta();
        $this->assertStringContainsString('<meta property="og:url" content="http://example.com/ps_item/" />', $html);
        $this->assertStringContainsString('<meta property="og:title" content="Pocket Showroom" />', $html);
        $this->assertStringContainsString('<meta property="og:description" content="Discover our latest collection of premium furniture." />', $html);
    }

    public function test_social_share_single_product_respects_show_list_price_toggle(): void
    {
        global $_ps_test_query_state, $_ps_test_posts, $_ps_test_post_meta, $post;

        $item = new WP_Post([
            'ID' => 305,
            'post_title' => 'Marble Coffee Table',
            'post_content' => 'Natural stone top',
            'post_type' => 'ps_item',
            'post_status' => 'publish',
        ]);
        $_ps_test_posts[305] = $item;
        $post = $item;
        $_ps_test_query_state = ['is_singular' => 'ps_item'];

        // 隐藏价格开关 ('0') 时不得输出 product:price:* 标签
        $_ps_test_post_meta[305] = [
            '_ps_list_price' => '450',
            '_ps_show_list_price' => '0',
        ];
        $hidden_html = $this->captureSocialMeta();
        $this->assertStringContainsString('<meta property="og:type" content="product" />', $hidden_html);
        $this->assertStringNotContainsString('product:price:amount', $hidden_html);
        $this->assertStringNotContainsString('product:price:currency', $hidden_html);

        // 开启价格开关 ('1') 时输出 product:price:* 标签
        $_ps_test_post_meta[305]['_ps_show_list_price'] = '1';
        $visible_html = $this->captureSocialMeta();
        $this->assertStringContainsString('<meta property="product:price:amount" content="450" />', $visible_html);
        $this->assertStringContainsString('<meta property="product:price:currency" content="USD" />', $visible_html);
    }

    public function test_social_share_decodes_html_entities_and_strips_shortcodes_cleanly(): void
    {
        global $_ps_test_query_state, $_ps_test_posts, $post;

        $item = new WP_Post([
            'ID' => 306,
            'post_title' => 'Nordic &amp; Oak &#8211; Sofa [ps_data]',
            'post_excerpt' => '',
            'post_content' => '<p>Handcrafted &quot;A+&quot; [gallery id="1"] finish &amp; frame.</p>',
            'post_type' => 'ps_item',
            'post_status' => 'publish',
        ]);
        $_ps_test_posts[306] = $item;
        $post = $item;
        $_ps_test_query_state = ['is_singular' => 'ps_item'];

        $html = $this->captureSocialMeta();

        // 标题与描述不应出现双重实体转义 (&amp;amp;)、数字实体原文 (&#8211;) 或短代码原文
        $this->assertStringContainsString('<meta property="og:title" content="Nordic &amp; Oak – Sofa" />', $html);
        $this->assertStringContainsString('<meta property="og:description" content="Handcrafted &quot;A+&quot; finish &amp; frame." />', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringNotContainsString('&#8211;', $html);
        $this->assertStringNotContainsString('[ps_data]', $html);
        $this->assertStringNotContainsString('[gallery', $html);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function makeUpdater(): PocketShowroom_Core_Updater
    {
        $plugin_file = untrailingslashit(WP_PLUGIN_DIR) . '/pocket-showroom-core/pocket-showroom-core.php';
        return new PocketShowroom_Core_Updater('evolution301', 'pocket-showroom-core', $plugin_file);
    }

    private function captureSocialMeta(): string
    {
        $ref = new ReflectionClass(PS_Social_Share::class);
        $share = $ref->newInstanceWithoutConstructor();
        ob_start();
        $share->output_meta_tags();
        return (string) ob_get_clean();
    }

    /**
     * 轻量级 WP_Filesystem 替身，记录 delete/move 调用并在本地临时目录执行真实文件操作。
     */
    private function createFilesystemDouble(): object
    {
        return new class {
            /** @var string[] */
            public array $deleted_paths = [];
            /** @var array<int, array{0:string,1:string}> */
            public array $moved_paths = [];

            public function exists(string $path): bool
            {
                return file_exists($path);
            }

            public function delete(string $path, bool $recursive = false): bool
            {
                $this->deleted_paths[] = $path;
                if (!file_exists($path)) {
                    return true;
                }
                if (is_file($path)) {
                    return @unlink($path);
                }
                if ($recursive && is_dir($path)) {
                    $items = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($items as $item) {
                        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                    }
                    return @rmdir($path);
                }
                return @rmdir($path);
            }

            public function move(string $source, string $destination): bool
            {
                $this->moved_paths[] = [$source, $destination];
                return @rename($source, $destination);
            }
        };
    }

    private function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
