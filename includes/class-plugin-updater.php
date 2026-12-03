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
         * Cache expiration in seconds (12 hours)
         * @var int
         */
        private $cache_expiration = 43200;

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

            // Hook into WordPress update system
            add_filter('site_transient_update_plugins', [$this, 'check_for_update']);
            add_filter('pre_set_site_transient_update_plugins', [$this, 'check_for_update']);
            add_filter('plugins_api', [$this, 'plugin_popup'], 10, 3);
            add_filter('upgrader_source_selection', [$this, 'fix_source_directory'], 10, 4);
            add_filter('upgrader_post_install', [$this, 'after_install'], 10, 3);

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
         * 处理后台手动检查更新请求，强制清空缓存后安全重定向回插件页。
         */
        public function manual_check_trigger()
        {
            if (!isset($_GET['ps_check_update']) || !current_user_can('update_plugins')) {
                return;
            }

            check_admin_referer('ps_check_update');

            // 清空进程内缓存与站点级 transient 强制刷新
            unset(self::$runtime_cache[$this->cache_key]);
            delete_site_transient($this->cache_key);
            delete_site_transient('update_plugins');

            $remote = $this->get_remote_info();

            if (!$remote) {
                wp_safe_redirect(add_query_arg('ps_update_failed', '1', admin_url('plugins.php')));
                exit;
            }

            if (version_compare($this->current_version, $remote->version, '<')) {
                wp_safe_redirect(add_query_arg('ps_update_available', '1', admin_url('plugins.php')));
            } else {
                wp_safe_redirect(add_query_arg('ps_update_none', '1', admin_url('plugins.php')));
            }
            exit;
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
         * 从 GitHub Releases 获取最新版本信息（带进程内静态缓存与 15 分钟失败负缓存）。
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

            // Fetch latest release from GitHub API
            $headers = [
                'Accept' => 'application/vnd.github.v3+json',
                'User-Agent' => 'WordPress/' . get_bloginfo('version') . '; ' . home_url(),
            ];

            if (defined('PS_GITHUB_TOKEN') && PS_GITHUB_TOKEN) {
                $headers['Authorization'] = 'Bearer ' . PS_GITHUB_TOKEN;
            }

            $response = wp_remote_get(
                "https://api.github.com/repos/{$this->github_user}/{$this->github_repo}/releases/latest",
                [
                    'timeout' => 10,
                    // Security: Enable SSL verification (can be disabled via filter for development)
                    'sslverify' => apply_filters('ps_updater_sslverify', true),
                    'headers' => $headers,
                ]
            );

            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                $err_detail = is_wp_error($response)
                    ? $response->get_error_message()
                    : ('HTTP ' . wp_remote_retrieve_response_code($response));
                error_log('Pocket Showroom Updater: GitHub API request failed (' . $err_detail . ').');
                set_site_transient($this->cache_key, ['error' => true], $this->negative_cache_expiration);
                self::$runtime_cache[$this->cache_key] = false;
                return false;
            }

            $release = json_decode(wp_remote_retrieve_body($response));

            if (!$release || !isset($release->tag_name)) {
                error_log('Pocket Showroom Updater: Invalid JSON payload from GitHub Releases API.');
                set_site_transient($this->cache_key, ['error' => true], $this->negative_cache_expiration);
                self::$runtime_cache[$this->cache_key] = false;
                return false;
            }

            // Parse version from tag (remove 'v' prefix if present)
            $version = ltrim((string) $release->tag_name, 'v');

            // Find the zip asset or use source code zip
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

            // Fallback to source code zip
            if (empty($download_url)) {
                $download_url = "https://github.com/{$this->github_user}/{$this->github_repo}/archive/refs/tags/{$release->tag_name}.zip";
            }

            // Security (v3.6.8+): supply-chain guard — 仅允许 HTTPS 且来自官方 GitHub 域名
            if (!$this->is_allowed_package_host($download_url)) {
                error_log('Pocket Showroom Updater: Blocked untrusted update package URL: ' . $download_url);
                set_site_transient($this->cache_key, ['error' => true], $this->negative_cache_expiration);
                self::$runtime_cache[$this->cache_key] = false;
                return false;
            }

            $info = (object) [
                'version' => $version,
                'url' => isset($release->html_url) ? (string) $release->html_url : "https://github.com/{$this->github_user}/{$this->github_repo}",
                'download_url' => $download_url,
                'requires_php' => '7.4',
                'tested' => '6.7',
                'last_updated' => isset($release->published_at) ? (string) $release->published_at : '',
                'changelog' => isset($release->body) ? (string) $release->body : '',
            ];

            // Cache the result
            set_site_transient($this->cache_key, $info, $this->cache_expiration);
            self::$runtime_cache[$this->cache_key] = $info;

            return $info;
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
