<?php
/**
 * GitHub Plugin Updater
 * 
 * Enables automatic updates forWordPress plugins hosted on GitHub.
 * 
 * @package Pocket Showroom Core
 * @version 2.0.0
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('PocketShowroom_Core_Updater')) {
    class PocketShowroom_Core_Updater
    {
        /**
         * GitHub repository owner (username or organization)
         * @var string
         */
        private $github_user;


        /**
         * GitHub repository name
         * @var string
         */
        private $github_repo;

        /**
         * Plugin basename (folder/main-file.php)
         * @var string
         */
        private $plugin_basename;

        /**
         * Current plugin version
         * @var string
         */
        private $current_version;

        /**
         * Cache key for transient
         * @var string
         */
        private $cache_key;

        /**
         * Cache expiration in seconds (1 hour, filterable via ps_updater_cache_ttl)
         * @var int
         */
        private $cache_expiration = 3600;

        /**
         * 失败结果的负缓存时间（15 分钟），防止 GitHub 不可达或限流时反复阻塞后台请求
         * @var int
         */
        private $negative_cache_expiration = 900;

        /**
         * 单次 PHP 请求进程内静态缓存，避免同一次请求中多次触发远端查询
         * @var array<string, object|false>
         */
        private static $runtime_cache = [];

        /**
         * Initialize the updater.
         *
         * @param string $github_user GitHub username or organization
         * @param string $github_repo GitHub repository name
         * @param string $plugin_file Full path to the main plugin file
         */
        public function __construct($github_user, $github_repo, $plugin_file)
        {
            $this->github_user = (string) $github_user;
            $this->github_repo = (string) $github_repo;
            $this->plugin_basename = plugin_basename($plugin_file);
            $this->current_version = PS_CORE_VERSION;
            $this->cache_key = 'ps_github_updater_' . md5($this->github_user . '/' . $this->github_repo);

            // Hook into WordPress update system (WP 5.0–6.7+ 经典瞬态钩子 + WP 5.8+ Update URI 原生钩子)
            add_filter('site_transient_update_plugins', [$this, 'check_for_update']);
            add_filter('pre_set_site_transient_update_plugins', [$this, 'check_for_update']);
            add_filter('update_plugins_github.com', [$this, 'filter_update_plugins_uri'], 10, 4);
            add_filter('plugins_api', [$this, 'plugin_popup'], 10, 3);
            add_filter('upgrader_source_selection', [$this, 'fix_source_directory'], 10, 4);
            add_filter('upgrader_post_install', [$this, 'after_install'], 10, 3);

            // 与 WordPress 原生“重新检查（Check Again）”和瞬态清空联动，避免 1 小时缓存遮挡刚发布的新版
            add_action('delete_site_transient_update_plugins', [$this, 'clear_update_cache']);
            add_action('admin_init', [$this, 'maybe_clear_cache_on_force_check'], 5);

            // Add "Check for updates" link and notices
            add_action('admin_init', [$this, 'manual_check_trigger']);
            add_filter('plugin_action_links_' . $this->plugin_basename, [$this, 'add_check_update_link']);
            add_action('admin_notices', [$this, 'display_update_notice']);
        }

        /**
         * 在插件列表页添加“检查更新”操作链接（仅对拥有更新插件权限的用户可见）。
         *
         * @param array $links Existing plugin action links
         * @return array Modified links
         */
        public function add_check_update_link($links)
        {
            if (!current_user_can('update_plugins')) {
                return $links;
            }

            $check_url = wp_nonce_url(admin_url('plugins.php?ps_check_update=1'), 'ps_check_update');
            $check_link = '<a href="' . esc_url($check_url) . '">' . esc_html__('Check for Updates', 'pocket-showroom') . '</a>';
            array_push($links, $check_link);
            return $links;
        }

        /**
         * 展示手动检查更新的结果提示条。
         */
        public function display_update_notice()
        {
            if (!current_user_can('update_plugins')) {
                return;
            }

            if (isset($_GET['ps_update_failed'])) {
                echo '<div class="notice notice-error is-dismissible"><p><strong>Pocket Showroom Core:</strong> '
                    . esc_html__('Unable to fetch update information from GitHub. Please check SSL/network connectivity or API rate limits.', 'pocket-showroom')
                    . '</p></div>';
            } elseif (isset($_GET['ps_update_available'])) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>Pocket Showroom Core:</strong> '
                    . esc_html__('A new version is available! Please view update details in the plugins list below.', 'pocket-showroom')
                    . '</p></div>';
            } elseif (isset($_GET['ps_update_none'])) {
                echo '<div class="notice notice-info is-dismissible"><p><strong>Pocket Showroom Core:</strong> '
                    . esc_html__('You are already running the latest version.', 'pocket-showroom')
                    . '</p></div>';
            }
        }

        /**
         * 清空进程内与站点级 GitHub 更新缓存（供手动检查、WordPress 原生“重新检查”或瞬态失效钩子调用）。
         */
        public function clear_update_cache(): void
        {
            unset(self::$runtime_cache[$this->cache_key]);
            delete_site_transient($this->cache_key);
        }

        /**
         * 当管理员在“仪表盘 -> 更新”点击 WordPress 原生“重新检查”（?force-check=1）时，
         * 同步清空本插件 GitHub 缓存，确保刚推到 GitHub 的新版本能第一时间被检测到。
         */
        public function maybe_clear_cache_on_force_check(): void
        {
            if (!empty($_GET['force-check']) && current_user_can('update_plugins')) {
                $this->clear_update_cache();
            }
        }

        /**
         * 处理后台手动检查更新请求，强制清空缓存、触发 WordPress 刷新更新队列后安全重定向回插件页。
         */
        public function manual_check_trigger()
        {
            if (!isset($_GET['ps_check_update']) || !current_user_can('update_plugins')) {
                return;
            }

            check_admin_referer('ps_check_update');

            // 清空进程内缓存与站点级 transient 强制刷新
            $this->clear_update_cache();
            delete_site_transient('update_plugins');

            $remote = $this->get_remote_info();

            if (!$remote) {
                wp_safe_redirect(add_query_arg('ps_update_failed', '1', admin_url('plugins.php')));
                exit;
            }

            // 立刻重建 WordPress 插件更新瞬态，保证重定向到 plugins.php 后马上展示黄色更新提示条
            if (function_exists('wp_clean_plugins_cache')) {
                wp_clean_plugins_cache(true);
            }
            if (function_exists('wp_update_plugins')) {
                wp_update_plugins();
            }

            if (version_compare($this->current_version, $remote->version, '<')) {
                wp_safe_redirect(add_query_arg('ps_update_available', '1', admin_url('plugins.php')));
            } else {
                wp_safe_redirect(add_query_arg('ps_update_none', '1', admin_url('plugins.php')));
            }
            exit;
        }

        /**
         * WordPress 5.8+ Update URI 原生过滤钩子（update_plugins_github.com）。
         * 当插件头声明了 Update URI: https://github.com/evolution301/pocket-showroom-core 时，
         * WordPress 核心会直接通过此钩子询问本插件最新版本，彻底避免与 WordPress.org 同名冲突。
         *
         * @param array|false $update      现有更新响应（默认 false）。
         * @param array       $plugin_data 当前插件头部元数据。
         * @param string      $plugin_file 插件相对路径。
         * @param string[]    $locales     可用语言列表。
         * @return array|false 规范化更新数组或原值。
         */
        public function filter_update_plugins_uri($update, $plugin_data, $plugin_file, $locales = [])
        {
            if ($plugin_file !== $this->plugin_basename) {
                return $update;
            }

            $remote_info = $this->get_remote_info();
            if (!$remote_info || empty($remote_info->version)) {
                return $update;
            }

            $slug = dirname($this->plugin_basename);

            if (version_compare($this->current_version, $remote_info->version, '<')) {
                return [
                    'id' => $this->plugin_basename,
                    'slug' => $slug,
                    'version' => $remote_info->version,
                    'url' => $remote_info->url,
                    'package' => $remote_info->download_url,
                    'tested' => $remote_info->tested ?? '6.7',
                    'requires_php' => $remote_info->requires_php ?? '7.4',
                ];
            }

            return false;
        }

        /**
         * 返回当前版本与 GitHub 最新版本的实时对照状态，供后台 Troubleshooting 页面可视化诊断。
         *
         * @param bool $force_refresh 是否跳过缓存实时请求 GitHub。
         * @return array<string, mixed>
         */
        public function get_update_status(bool $force_refresh = false): array
        {
            if ($force_refresh) {
                $this->clear_update_cache();
            }

            $remote = $this->get_remote_info();

            if (!$remote) {
                return [
                    'current_version' => $this->current_version,
                    'remote_version' => '',
                    'has_update' => false,
                    'reachable' => false,
                    'source' => 'none',
                    'download_url' => '',
                    'release_url' => "https://github.com/{$this->github_user}/{$this->github_repo}/releases",
                    'last_updated' => '',
                ];
            }

            return [
                'current_version' => $this->current_version,
                'remote_version' => (string) $remote->version,
                'has_update' => version_compare($this->current_version, (string) $remote->version, '<'),
                'reachable' => true,
                'source' => isset($remote->source) ? (string) $remote->source : 'github_api',
                'download_url' => (string) $remote->download_url,
                'release_url' => (string) $remote->url,
                'last_updated' => isset($remote->last_updated) ? (string) $remote->last_updated : '',
            ];
        }

        /**
         * 注入 WordPress 插件更新检查瞬态数据（包含可用更新与已是最新状态）。
         *
         * @param mixed $transient WordPress update transient
         * @return mixed Modified transient
         */
        public function check_for_update($transient)
        {
            if (!is_object($transient)) {
                return $transient;
            }

            // Get remote version info
            $remote_info = $this->get_remote_info();

            if (!$remote_info) {
                return $transient;
            }

            if (!isset($transient->response) || !is_array($transient->response)) {
                $transient->response = [];
            }
            if (!isset($transient->no_update) || !is_array($transient->no_update)) {
                $transient->no_update = [];
            }

            $slug = dirname($this->plugin_basename);

            // Compare versions
            if (version_compare($this->current_version, $remote_info->version, '<')) {
                $plugin_data = [
                    'id' => $this->plugin_basename,
                    'plugin' => $this->plugin_basename,
                    'slug' => $slug,
                    'new_version' => $remote_info->version,
                    'url' => $remote_info->url,
                    'package' => $remote_info->download_url,
                    'tested' => $remote_info->tested ?? '6.7',
                    'requires_php' => $remote_info->requires_php ?? '7.4',
                ];

                $transient->response[$this->plugin_basename] = (object) $plugin_data;
                unset($transient->no_update[$this->plugin_basename]);
            } else {
                $no_update_data = [
                    'id' => $this->plugin_basename,
                    'plugin' => $this->plugin_basename,
                    'slug' => $slug,
                    'new_version' => $this->current_version,
                    'url' => $remote_info->url,
                    'package' => '',
                    'tested' => $remote_info->tested ?? '6.7',
                    'requires_php' => $remote_info->requires_php ?? '7.4',
                ];

                $transient->no_update[$this->plugin_basename] = (object) $no_update_data;
                unset($transient->response[$this->plugin_basename]);
            }

            return $transient;
        }

        /**
         * 获取可选 GitHub 访问令牌（优先读取 wp-config.php 中的 PS_GITHUB_TOKEN 常量，其次读取后台设置 ps_github_token）。
         *
         * @return string
         */
        private function get_github_token(): string
        {
            if (defined('PS_GITHUB_TOKEN') && is_string(PS_GITHUB_TOKEN) && trim(PS_GITHUB_TOKEN) !== '') {
                return trim(PS_GITHUB_TOKEN);
            }
            return trim((string) get_option('ps_github_token', ''));
        }

        /**
         * 从 GitHub Releases 获取最新版本信息（带进程内静态缓存、API→Web 免限流双通道降级与 15 分钟失败负缓存）。
         *
         * @return object|false Version info object or false on failure
         */
        private function get_remote_info()
        {
            // 1. 进程内静态缓存命中
            if (array_key_exists($this->cache_key, self::$runtime_cache)) {
                return self::$runtime_cache[$this->cache_key];
            }

            // 2. 站点级 transient 缓存命中（区分正常缓存与失败负缓存）
            $cached = get_site_transient($this->cache_key);
            if ($cached !== false) {
                if (is_array($cached) && !empty($cached['error'])) {
                    self::$runtime_cache[$this->cache_key] = false;
                    return false;
                }
                if (is_object($cached) && !empty($cached->version)) {
                    self::$runtime_cache[$this->cache_key] = $cached;
                    return $cached;
                }
            }

            // 3. 主通道：GitHub REST Releases API（含完整变更日志与资产列表）
            $info = $this->fetch_remote_info_via_api();

            // 4. 备用通道：免 API 限流 Web JSON 通道（当共享主机遇到 api.github.com 403/429 限流或波动时自动接管）
            if (!$info) {
                $info = $this->fetch_remote_info_via_web();
            }

            if (!$info) {
                set_site_transient($this->cache_key, ['error' => true], $this->negative_cache_expiration);
                self::$runtime_cache[$this->cache_key] = false;
                return false;
            }

            $ttl = (int) apply_filters('ps_updater_cache_ttl', $this->cache_expiration);
            if ($ttl < 60) {
                $ttl = 60;
            }

            set_site_transient($this->cache_key, $info, $ttl);
            self::$runtime_cache[$this->cache_key] = $info;

            return $info;
        }

        /**
         * 主通道：通过 GitHub REST API 拉取最新 Release 元数据与安装包地址。
         *
         * @return object|false
         */
        private function fetch_remote_info_via_api()
        {
            $headers = [
                'Accept' => 'application/vnd.github.v3+json',
                'User-Agent' => 'WordPress/' . get_bloginfo('version') . '; ' . home_url(),
            ];

            $token = $this->get_github_token();
            if ($token !== '') {
                $headers['Authorization'] = 'Bearer ' . $token;
            }

            $response = wp_remote_get(
                "https://api.github.com/repos/{$this->github_user}/{$this->github_repo}/releases/latest",
                [
                    'timeout' => 10,
                    'sslverify' => apply_filters('ps_updater_sslverify', true),
                    'headers' => $headers,
                ]
            );

            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                $err_detail = is_wp_error($response)
                    ? $response->get_error_message()
                    : ('HTTP ' . wp_remote_retrieve_response_code($response));
                error_log('Pocket Showroom Updater: GitHub API request failed (' . $err_detail . '), trying web fallback.');
                return false;
            }

            $release = json_decode(wp_remote_retrieve_body($response));

            if (!$release || !isset($release->tag_name)) {
                error_log('Pocket Showroom Updater: Invalid JSON payload from GitHub Releases API.');
                return false;
            }

            $tag_name = trim((string) $release->tag_name);
            $version = ltrim($tag_name, 'vV');
            if ($version === '') {
                return false;
            }

            // 优先使用 Release 附件中的白名单构建 ZIP（pocket-showroom-core.zip）
            $download_url = '';
            if (!empty($release->assets) && is_array($release->assets)) {
                foreach ($release->assets as $asset) {
                    if (
                        isset($asset->name, $asset->browser_download_url) &&
                        strpos((string) $asset->name, '.zip') !== false &&
                        strpos((string) $asset->name, 'pocket-showroom-core') !== false
                    ) {
                        $download_url = (string) $asset->browser_download_url;
                        break;
                    }
                }
            }

            if ($download_url === '') {
                $download_url = "https://github.com/{$this->github_user}/{$this->github_repo}/archive/refs/tags/" . rawurlencode($tag_name) . '.zip';
            }

            if (!$this->is_allowed_package_host($download_url)) {
                error_log('Pocket Showroom Updater: Blocked untrusted update package URL: ' . $download_url);
                return false;
            }

            return (object) [
                'version' => $version,
                'url' => isset($release->html_url) ? (string) $release->html_url : "https://github.com/{$this->github_user}/{$this->github_repo}/releases/tag/" . rawurlencode($tag_name),
                'download_url' => $download_url,
                'requires_php' => '7.4',
                'tested' => '6.7',
                'last_updated' => isset($release->published_at) ? (string) $release->published_at : '',
                'changelog' => isset($release->body) ? (string) $release->body : '',
                'source' => 'github_api',
            ];
        }

        /**
         * 免 API 限流备用通道：直接请求 github.com/{user}/{repo}/releases/latest (Accept: application/json)，
         * 绕开共享主机 IP 常见的 api.github.com 60次/小时 403 限流。
         *
         * @return object|false
         */
        private function fetch_remote_info_via_web()
        {
            $web_url = "https://github.com/{$this->github_user}/{$this->github_repo}/releases/latest";
            $sslverify = apply_filters('ps_updater_sslverify', true);
            $user_agent = 'WordPress/' . get_bloginfo('version') . '; ' . home_url();

            $response = wp_remote_get(
                $web_url,
                [
                    'timeout' => 10,
                    'sslverify' => $sslverify,
                    'headers' => [
                        'Accept' => 'application/json',
                        'User-Agent' => $user_agent,
                    ],
                ]
            );

            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                $err_detail = is_wp_error($response)
                    ? $response->get_error_message()
                    : ('HTTP ' . wp_remote_retrieve_response_code($response));
                error_log('Pocket Showroom Updater: GitHub web fallback also failed (' . $err_detail . ').');
                return false;
            }

            $body = (string) wp_remote_retrieve_body($response);
            $payload = json_decode($body);
            $tag_name = '';

            if (is_object($payload) && !empty($payload->tag_name)) {
                $tag_name = trim((string) $payload->tag_name);
            } elseif (preg_match('#/releases/tag/([vV]?[0-9]+\.[0-9]+(?:\.[0-9]+)?(?:-[A-Za-z0-9._-]+)?)#', $body, $m)) {
                $tag_name = trim($m[1]);
            }

            $version = ltrim($tag_name, 'vV');
            if ($tag_name === '' || $version === '') {
                error_log('Pocket Showroom Updater: Could not parse tag_name from GitHub web fallback.');
                return false;
            }

            // 优先探测 Release 附件包 pocket-showroom-core.zip（HEAD 请求确认存在），否则回退标签源码包
            $asset_url = "https://github.com/{$this->github_user}/{$this->github_repo}/releases/download/" . rawurlencode($tag_name) . '/pocket-showroom-core.zip';
            $download_url = "https://github.com/{$this->github_user}/{$this->github_repo}/archive/refs/tags/" . rawurlencode($tag_name) . '.zip';

            if (function_exists('wp_remote_head')) {
                $head = wp_remote_head($asset_url, [
                    'timeout' => 8,
                    'redirection' => 0,
                    'sslverify' => $sslverify,
                    'headers' => ['User-Agent' => $user_agent],
                ]);
                $head_code = is_wp_error($head) ? 0 : (int) wp_remote_retrieve_response_code($head);
                if (in_array($head_code, [200, 301, 302, 303, 307, 308], true)) {
                    $download_url = $asset_url;
                }
            } else {
                $download_url = $asset_url;
            }

            if (!$this->is_allowed_package_host($download_url)) {
                error_log('Pocket Showroom Updater: Blocked untrusted fallback package URL: ' . $download_url);
                return false;
            }

            $release_url = "https://github.com/{$this->github_user}/{$this->github_repo}/releases/tag/" . rawurlencode($tag_name);

            return (object) [
                'version' => $version,
                'url' => $release_url,
                'download_url' => $download_url,
                'requires_php' => '7.4',
                'tested' => '6.7',
                'last_updated' => '',
                'changelog' => 'Release ' . $tag_name . ' — view full release notes at ' . $release_url,
                'source' => 'github_web',
            ];
        }

        /**
         * 供应链校验：更新包必须使用 HTTPS 协议，且主机位于官方 GitHub 域名白名单内。
         *
         * @param string $url Candidate package URL
         * @return bool
         */
        private function is_allowed_package_host($url): bool
        {
            $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
            if ($scheme !== 'https') {
                return false;
            }

            $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
            if ($host === '') {
                return false;
            }

            $allowed = [
                'github.com',
                'api.github.com',
                'codeload.github.com',
                'objects.githubusercontent.com',
                'github-releases.githubusercontent.com',
                'release-assets.githubusercontent.com',
            ];
            return in_array($host, $allowed, true);
        }

        /**
         * Display plugin information in the update popup.
         *
         * @param false|object|array $result Plugin info
         * @param string $action Action being performed
         * @param object $args Extra arguments
         * @return object|false Plugin info object
         */
        public function plugin_popup($result, $action, $args)
        {
            if ($action !== 'plugin_information') {
                return $result;
            }

            if (!isset($args->slug) || $args->slug !== dirname($this->plugin_basename)) {
                return $result;
            }

            $remote_info = $this->get_remote_info();

            if (!$remote_info) {
                return $result;
            }

            $author_url = 'https://github.com/' . rawurlencode($this->github_user);
            $repo_url = $author_url . '/' . rawurlencode($this->github_repo);

            return (object) [
                'name' => 'Pocket Showroom Core',
                'slug' => dirname($this->plugin_basename),
                'version' => $remote_info->version,
                'author' => '<a href="' . esc_url($author_url) . '">Evolution301</a>',
                'author_profile' => esc_url($author_url),
                'last_updated' => $remote_info->last_updated,
                'homepage' => esc_url($repo_url),
                'short_description' => 'A modern B2B product catalog with CSV import, multi-image gallery, and interactive frontend.',
                'sections' => [
                    'description' => '<p>A modern B2B product catalog with CSV import, multi-image gallery, and interactive frontend.</p>',
                    'changelog' => '<pre>' . esc_html($remote_info->changelog) . '</pre>',
                ],
                'download_link' => $remote_info->download_url,
                'tested' => $remote_info->tested ?? '6.7',
                'requires_php' => $remote_info->requires_php ?? '7.4',
            ];
        }

        /**
         * 安装前修正解压目录名称（例如将 GitHub 源码包 pocket-showroom-core-3.8.0/ 重命名为 pocket-showroom-core/）。
         * 通过 upgrader_source_selection 在覆盖插件目录之前完成规范化，从根本上避免安装后删目录自毁。
         *
         * @param string $source        解压后的临时源目录路径。
         * @param string $remote_source 解压根目录路径。
         * @param object $upgrader      WP_Upgrader 实例。
         * @param array  $hook_extra    额外上下文参数。
         * @return string|\WP_Error 规范化后的源目录路径或错误对象。
         */
        public function fix_source_directory($source, $remote_source, $upgrader, $hook_extra = [])
        {
            global $wp_filesystem;

            if (!is_array($hook_extra) || !isset($hook_extra['plugin']) || $hook_extra['plugin'] !== $this->plugin_basename) {
                return $source;
            }

            if (empty($source) || empty($remote_source) || !$wp_filesystem) {
                return $source;
            }

            $expected_slug = dirname($this->plugin_basename);
            if ($expected_slug === '.' || $expected_slug === '') {
                return $source;
            }

            $normalized_source = untrailingslashit((string) $source);
            if (basename($normalized_source) === $expected_slug) {
                return $source;
            }

            if (!$wp_filesystem->exists($normalized_source)) {
                return $source;
            }

            $corrected_source = trailingslashit((string) $remote_source) . $expected_slug;
            $normalized_corrected = untrailingslashit($corrected_source);

            // 若临时目录里已有同名目标且与当前源路径不同，先移除避免 move 失败
            if ($normalized_corrected !== $normalized_source && $wp_filesystem->exists($normalized_corrected)) {
                $wp_filesystem->delete($normalized_corrected, true);
            }

            if ($wp_filesystem->move($normalized_source, $normalized_corrected)) {
                return trailingslashit($normalized_corrected);
            }

            error_log('Pocket Showroom Updater: Failed to rename extracted package folder from ' . $normalized_source . ' to ' . $normalized_corrected);
            return new WP_Error(
                'ps_updater_rename_failed',
                __('Unable to rename the update package directory.', 'pocket-showroom')
            );
        }

        /**
         * 安装后兜底校验目录路径：绝不删除同路径目标，并严格按 WordPress 契约返回 $response。
         *
         * @param bool|\WP_Error $response   Filter response
         * @param array          $hook_extra Extra hook arguments
         * @param array          $result     Installation result data
         * @return bool|\WP_Error 原样返回 $response
         */
        public function after_install($response, $hook_extra, $result)
        {
            // Check if this is our plugin
            if (!is_array($hook_extra) || !isset($hook_extra['plugin']) || $hook_extra['plugin'] !== $this->plugin_basename) {
                return $response;
            }

            if (!is_array($result) || empty($result['destination'])) {
                return $response;
            }

            global $wp_filesystem;
            if (!$wp_filesystem) {
                return $response;
            }

            $plugin_folder = untrailingslashit(WP_PLUGIN_DIR . '/' . dirname($this->plugin_basename));
            $temp_folder = untrailingslashit((string) $result['destination']);

            // 规范化路径与真实路径双重比对，防止尾部斜杠或符号链接差异触发误删
            $norm_plugin = str_replace('\\', '/', $plugin_folder);
            $norm_temp = str_replace('\\', '/', $temp_folder);
            $real_plugin = realpath($plugin_folder);
            $real_temp = realpath($temp_folder);

            $is_same_dir = ($norm_temp === $norm_plugin)
                || ($real_plugin !== false && $real_temp !== false && $real_plugin === $real_temp);

            if (!$is_same_dir && $wp_filesystem->exists($temp_folder)) {
                if ($wp_filesystem->exists($plugin_folder)) {
                    $wp_filesystem->delete($plugin_folder, true);
                }
                if (!$wp_filesystem->move($temp_folder, $plugin_folder)) {
                    error_log('Pocket Showroom Updater: Failed to move plugin directory in after_install from ' . $temp_folder . ' to ' . $plugin_folder);
                }
            }

            // WordPress upgrader_post_install 契约要求返回 $response（而非 $result）
            return $response;
        }
    }
}
