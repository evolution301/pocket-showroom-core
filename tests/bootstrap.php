<?php
/**
 * PHPUnit bootstrap for Pocket Showroom Core tests.
 *
 * Provides WordPress function stubs so that plugin classes can be loaded
 * and tested in isolation without a full WordPress installation.
 *
 * @package PocketShowroom\Tests
 */

// ─── WordPress Constants ─────────────────────────────────────────────────────
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/../');
}
if (!defined('PS_CORE_PATH')) {
    define('PS_CORE_PATH', dirname(__DIR__) . '/');
}
if (!defined('PS_CORE_URL')) {
    define('PS_CORE_URL', 'http://example.com/wp-content/plugins/pocket-showroom-core/');
}
if (!defined('PS_CORE_VERSION')) {
    // 动态从主插件文件解析版本号，避免测试常量与插件版本脱节
    $ps_detected_version = '0.0.0';
    $ps_main_file = dirname(__DIR__) . '/pocket-showroom-core.php';
    if (is_readable($ps_main_file)) {
        $ps_main_src = (string) file_get_contents($ps_main_file);
        if (preg_match("/define\(\s*'PS_CORE_VERSION'\s*,\s*'([^']+)'\s*\)/", $ps_main_src, $ps_ver_match)) {
            $ps_detected_version = $ps_ver_match[1];
        }
    }
    define('PS_CORE_VERSION', $ps_detected_version);
}
if (!defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}
if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}
if (!defined('WP_PLUGIN_DIR')) {
    define('WP_PLUGIN_DIR', sys_get_temp_dir() . '/ps-test-plugins');
}

// ─── WordPress Function Stubs ────────────────────────────────────────────────

if (!function_exists('add_action')) {
    function add_action($tag, $callback, $priority = 10, $accepted_args = 1) {}
}
if (!function_exists('add_filter')) {
    /** @var array In-memory filter registry for tests */
    global $_wp_filters;
    if (!isset($_wp_filters) || !is_array($_wp_filters)) {
        $_wp_filters = [];
    }
    function add_filter($tag, $callback, $priority = 10, $accepted_args = 1) {
        global $_wp_filters;
        $_wp_filters[$tag][(int) $priority][] = $callback;
        return true;
    }
}
if (!function_exists('remove_filter')) {
    function remove_filter($tag, $callback, $priority = 10) {
        global $_wp_filters;
        if (!isset($_wp_filters[$tag][(int) $priority])) {
            return false;
        }
        foreach ($_wp_filters[$tag][(int) $priority] as $idx => $registered) {
            if ($registered === $callback) {
                unset($_wp_filters[$tag][(int) $priority][$idx]);
                return true;
            }
        }
        return false;
    }
}
if (!function_exists('do_action')) {
    function do_action($tag, ...$args) {}
}
if (!function_exists('apply_filters')) {
    function apply_filters($tag, $value, ...$args) {
        global $_wp_filters;
        if (empty($_wp_filters[$tag]) || !is_array($_wp_filters[$tag])) {
            return $value;
        }
        $priorities = $_wp_filters[$tag];
        ksort($priorities);
        foreach ($priorities as $callbacks) {
            foreach ($callbacks as $callback) {
                $value = call_user_func($callback, $value, ...$args);
            }
        }
        return $value;
    }
}
if (!function_exists('register_rest_route')) {
    function register_rest_route($namespace, $route, $args = []) {}
}
if (!function_exists('register_taxonomy')) {
    function register_taxonomy($taxonomy, $object_type, $args = []) { return true; }
}
if (!function_exists('get_option')) {
    /** @var array In-memory option store for tests */
    global $_wp_options;
    if (!isset($_wp_options) || !is_array($_wp_options)) {
        $_wp_options = [];
    }
    function get_option($option, $default = false) {
        global $_wp_options;
        return $_wp_options[$option] ?? $default;
    }
}
if (!function_exists('update_option')) {
    function update_option($option, $value, $autoload = null) {
        global $_wp_options;
        $_wp_options[$option] = $value;
        return true;
    }
}
if (!function_exists('delete_option')) {
    function delete_option($option) {
        global $_wp_options;
        unset($_wp_options[$option]);
        return true;
    }
}
if (!function_exists('add_option')) {
    function add_option($option, $value = '', $deprecated = '', $autoload = 'yes') {
        global $_wp_options;
        if (isset($_wp_options[$option])) {
            return false;
        }
        $_wp_options[$option] = $value;
        return true;
    }
}
if (!function_exists('get_transient')) {
    /** @var array In-memory transient store for tests */
    global $_wp_transients;
    if (!isset($_wp_transients) || !is_array($_wp_transients)) {
        $_wp_transients = [];
    }
    function get_transient($transient) {
        global $_wp_transients;
        return $_wp_transients[$transient] ?? false;
    }
}
if (!function_exists('set_transient')) {
    function set_transient($transient, $value, $expiration = 0) {
        global $_wp_transients;
        $_wp_transients[$transient] = $value;
        return true;
    }
}
if (!function_exists('delete_transient')) {
    function delete_transient($transient) {
        global $_wp_transients;
        unset($_wp_transients[$transient]);
        return true;
    }
}
if (!function_exists('wp_generate_password')) {
    function wp_generate_password($length = 12, $special_chars = true) {
        return str_repeat('a', $length);
    }
}
if (!function_exists('wp_unslash')) {
    function wp_unslash($value) {
        if (is_array($value)) {
            return array_map('wp_unslash', $value);
        }
        if (is_string($value)) {
            return stripslashes($value);
        }
        return $value;
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str) { return trim(strip_tags((string) $str)); }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) {
        return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
    }
}
if (!function_exists('sanitize_html_class')) {
    function sanitize_html_class($class, $fallback = '') {
        $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $class);
        return $sanitized !== '' ? $sanitized : (string) $fallback;
    }
}
if (!function_exists('sanitize_file_name')) {
    function sanitize_file_name($filename) {
        $filename = (string) $filename;
        $filename = preg_replace('/[?\[\]\/\\\\=<>:;,\'"&$#*()|~`!{}%+^@]+/', '-', $filename);
        $filename = preg_replace('/\s+/', '-', (string) $filename);
        $filename = preg_replace('/-+/', '-', (string) $filename);
        return trim((string) $filename, ".-_ ");
    }
}
if (!function_exists('absint')) {
    function absint($value) { return abs((int) $value); }
}
if (!function_exists('wp_kses_post')) {
    function wp_kses_post($data) { return $data; }
}
if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags($text, $remove_breaks = false) {
        $text = strip_tags((string) $text);
        if ($remove_breaks) {
            $text = preg_replace('/[\r\n\t ]+/', ' ', $text);
        }
        return trim((string) $text);
    }
}
if (!function_exists('strip_shortcodes')) {
    function strip_shortcodes($content) {
        return (string) preg_replace('/\[\/?[a-zA-Z0-9_-]+(?:\s[^\]]*)?\]/', '', (string) $content);
    }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($url, $protocols = null) {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }
        $sanitized = filter_var($url, FILTER_SANITIZE_URL);
        if (!is_string($sanitized) || $sanitized === '') {
            return '';
        }
        if (is_array($protocols) && preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $sanitized, $m)) {
            $scheme = strtolower($m[1]);
            $allowed = array_map('strtolower', $protocols);
            if (!in_array($scheme, $allowed, true)) {
                return '';
            }
        }
        return $sanitized;
    }
}
if (!function_exists('esc_url')) {
    function esc_url($url) { return htmlspecialchars(esc_url_raw($url), ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_html')) {
    function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_attr')) {
    function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_js')) {
    function esc_js($text) {
        $safe = htmlspecialchars((string) $text, ENT_COMPAT, 'UTF-8');
        $safe = preg_replace('/&#(x)?0*(?(1)27|39);?/i', "'", $safe);
        $safe = str_replace("\r", '', (string) $safe);
        $safe = str_replace("\n", '\\n', addslashes($safe));
        return $safe;
    }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, $options = 0, $depth = 512) {
        return json_encode($data, $options, $depth);
    }
}
if (!function_exists('add_query_arg')) {
    function add_query_arg(...$args) {
        if (isset($args[0]) && is_array($args[0])) {
            $params = $args[0];
            $url = (string) ($args[1] ?? '');
        } else {
            $params = [(string) ($args[0] ?? '') => $args[1] ?? ''];
            $url = (string) ($args[2] ?? '');
        }

        $fragment = '';
        if (strpos($url, '#') !== false) {
            [$url, $fragment] = explode('#', $url, 2);
            $fragment = '#' . $fragment;
        }

        $base = $url;
        $existing = [];
        if (strpos($url, '?') !== false) {
            [$base, $qs] = explode('?', $url, 2);
            parse_str($qs, $existing);
        }

        foreach ($params as $k => $v) {
            if ($v === false) {
                unset($existing[$k]);
            } else {
                $existing[$k] = $v;
            }
        }

        $query = http_build_query($existing);
        return $base . ($query !== '' ? '?' . $query : '') . $fragment;
    }
}
if (!function_exists('wp_http_validate_url')) {
    function wp_http_validate_url($url) {
        $url = trim((string) $url);
        if ($url === '' || preg_match('/[\s\x00-\x1f]/', $url)) {
            return false;
        }
        $parsed = parse_url($url);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            return false;
        }
        $scheme = strtolower((string) $parsed['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        return $url;
    }
}
if (!function_exists('wp_upload_dir')) {
    function wp_upload_dir() {
        return ['basedir' => sys_get_temp_dir() . '/ps-test-uploads', 'baseurl' => 'http://example.com/wp-content/uploads'];
    }
}
if (!function_exists('wp_mkdir_p')) {
    function wp_mkdir_p($target) {
        if (!is_dir($target)) mkdir($target, 0755, true);
        return true;
    }
}
if (!function_exists('get_bloginfo')) {
    function get_bloginfo($show = '') {
        global $_ps_test_bloginfo;
        if (is_array($_ps_test_bloginfo ?? null) && isset($_ps_test_bloginfo[$show])) {
            return $_ps_test_bloginfo[$show];
        }
        return 'Test Site';
    }
}
if (!function_exists('get_site_url')) {
    function get_site_url() { return 'http://example.com'; }
}
if (!function_exists('home_url')) {
    function home_url($path = '') { return 'http://example.com/' . ltrim((string) $path, '/'); }
}
if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1) {
        return ($component === -1) ? parse_url($url) : parse_url($url, $component);
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) { return $thing instanceof WP_Error; }
}
if (!function_exists('__')) {
    function __($text, $domain = 'default') { return $text; }
}
if (!function_exists('esc_html__')) {
    function esc_html__($text, $domain = 'default') { return esc_html(__($text, $domain)); }
}
if (!function_exists('wp_reset_postdata')) {
    function wp_reset_postdata() {}
}
if (!function_exists('wp_is_post_revision')) {
    function wp_is_post_revision($post) { return false; }
}
if (!function_exists('get_post_type_archive_link')) {
    function get_post_type_archive_link($post_type) {
        return 'http://example.com/' . urlencode((string) $post_type) . '/';
    }
}
if (!function_exists('get_post')) {
    function get_post($id = null) {
        global $_ps_test_posts;
        if ($id !== null && isset($_ps_test_posts[$id])) {
            return $_ps_test_posts[$id];
        }
        return null;
    }
}
if (!function_exists('get_post_field')) {
    function get_post_field($field, $post = null, $context = 'display') {
        global $_ps_test_posts;
        if (is_object($post)) {
            return $post->$field ?? '';
        }
        $post_id = (int) $post;
        if (isset($_ps_test_posts[$post_id])) {
            $entry = $_ps_test_posts[$post_id];
            if (is_object($entry)) {
                return $entry->$field ?? '';
            }
            if (is_array($entry)) {
                return $entry[$field] ?? '';
            }
        }
        return '';
    }
}
if (!function_exists('get_the_ID')) {
    function get_the_ID() {
        global $post;
        return ($post instanceof WP_Post) ? (int) $post->ID : 0;
    }
}
if (!function_exists('get_the_title')) {
    function get_the_title($id = 0) {
        global $_ps_test_posts, $post;
        $post_id = is_object($id) ? (int) ($id->ID ?? 0) : (int) $id;
        if ($post_id === 0 && $post instanceof WP_Post) {
            return (string) $post->post_title;
        }
        if ($post_id > 0 && isset($_ps_test_posts[$post_id])) {
            $entry = $_ps_test_posts[$post_id];
            if (is_object($entry)) {
                return (string) ($entry->post_title ?? '');
            }
            if (is_array($entry)) {
                return (string) ($entry['post_title'] ?? '');
            }
        }
        return '';
    }
}
if (!function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key = '', $single = false) {
        global $_ps_test_post_meta;
        if ($key !== '' && isset($_ps_test_post_meta[$post_id][$key])) {
            return $_ps_test_post_meta[$post_id][$key];
        }
        if ($key === '' && isset($_ps_test_post_meta[$post_id])) {
            return $_ps_test_post_meta[$post_id];
        }
        return $single ? '' : [];
    }
}
if (!function_exists('delete_post_meta')) {
    function delete_post_meta($post_id, $meta_key, $meta_value = '') {
        global $_ps_test_post_meta;
        unset($_ps_test_post_meta[$post_id][$meta_key]);
        return true;
    }
}
if (!function_exists('get_post_thumbnail_id')) {
    function get_post_thumbnail_id($post_id = null) {
        global $_ps_test_thumbnails;
        return (int) ($_ps_test_thumbnails[(int) $post_id] ?? 0);
    }
}
if (!function_exists('has_post_thumbnail')) {
    function has_post_thumbnail($post_id = null) {
        return get_post_thumbnail_id($post_id) > 0;
    }
}
if (!function_exists('delete_post_thumbnail')) {
    function delete_post_thumbnail($post_id) {
        global $_ps_test_thumbnails;
        unset($_ps_test_thumbnails[(int) $post_id]);
        return true;
    }
}
if (!function_exists('wp_get_attachment_image_url')) {
    function wp_get_attachment_image_url($attachment_id, $size = 'thumbnail') {
        global $_ps_test_attachment_urls;
        return $_ps_test_attachment_urls[(int) $attachment_id] ?? false;
    }
}
if (!function_exists('get_the_terms')) {
    function get_the_terms($post_id, $taxonomy) {
        global $_ps_test_post_terms;
        return $_ps_test_post_terms[(int) $post_id][$taxonomy] ?? false;
    }
}
if (!function_exists('get_terms')) {
    function get_terms($args = []) { return []; }
}
if (!function_exists('get_permalink')) {
    function get_permalink($post_id = 0) {
        global $post;
        $id = is_object($post_id) ? (int) ($post_id->ID ?? 0) : (int) $post_id;
        if ($id === 0 && $post instanceof WP_Post) {
            $id = (int) $post->ID;
        }
        return 'http://example.com/?p=' . $id;
    }
}
if (!function_exists('wp_attachment_is_image')) {
    function wp_attachment_is_image($post_id) { return false; }
}
if (!function_exists('_prime_post_caches')) {
    function _prime_post_caches($ids, $update_term_cache = true, $update_meta_cache = true) {}
}
if (!function_exists('get_posts')) {
    /**
     * Stub with a test hook: set $_ps_test_get_posts_handler to a
     * callable($args): array to resolve posts per query (used to simulate
     * existing products found by SKU).
     */
    function get_posts($args = []) {
        global $_ps_test_get_posts_handler;
        if (is_callable($_ps_test_get_posts_handler ?? null)) {
            return call_user_func($_ps_test_get_posts_handler, $args);
        }
        return [];
    }
}
if (!function_exists('current_user_can')) {
    function current_user_can($capability) {
        global $_ps_test_current_user_can;
        if (is_callable($_ps_test_current_user_can ?? null)) {
            return (bool) call_user_func($_ps_test_current_user_can, $capability);
        }
        if (is_bool($_ps_test_current_user_can ?? null)) {
            return $_ps_test_current_user_can;
        }
        return true;
    }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id() { return 1; }
}
if (!function_exists('wp_create_nonce')) {
    function wp_create_nonce($action = -1) { return 'test_nonce_' . (string) $action; }
}
if (!function_exists('wp_verify_nonce')) {
    function wp_verify_nonce($nonce, $action = -1) { return true; }
}
if (!function_exists('check_ajax_referer')) {
    function check_ajax_referer($action = -1, $query_arg = false, $stop = true) { return true; }
}
if (!function_exists('check_admin_referer')) {
    function check_admin_referer($action = -1, $query_arg = '_wpnonce') { return true; }
}
if (!function_exists('wp_send_json_success')) {
    /**
     * Mimics wp_send_json_success() + wp_die(): records the payload and
     * interrupts execution so handler code paths after the call never run.
     */
    function wp_send_json_success($data = null, $status_code = null) {
        throw new PS_Json_Response(true, $data, $status_code !== null ? (int) $status_code : null);
    }
}
if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null, $status_code = null) {
        throw new PS_Json_Response(false, $data, $status_code !== null ? (int) $status_code : null);
    }
}
if (!function_exists('wp_redirect')) {
    function wp_redirect($location, $status = 302) { return true; }
}
if (!function_exists('wp_safe_redirect')) {
    function wp_safe_redirect($location, $status = 302) { return true; }
}
if (!function_exists('wp_die')) {
    function wp_die($message = '', $title = '', $args = []) {}
}
if (!function_exists('admin_url')) {
    function admin_url($path = '') { return 'http://example.com/wp-admin/' . $path; }
}
if (!function_exists('current_time')) {
    function current_time($type, $gmt = 0) {
        return ($type === 'mysql') ? date('Y-m-d H:i:s') : time();
    }
}
if (!function_exists('wp_insert_post')) {
    /**
     * Stub with test hooks: set $_ps_test_insert_post_handler to a
     * callable($postarr): mixed to override the result per row.
     * Inserts are recorded in $_ps_test_inserted_posts.
     */
    function wp_insert_post($postarr, $wp_error = false) {
        global $_ps_test_insert_post_handler, $_ps_test_inserted_posts, $_ps_test_next_post_id;
        if (!isset($_ps_test_inserted_posts) || !is_array($_ps_test_inserted_posts)) {
            $_ps_test_inserted_posts = [];
        }
        if (!isset($_ps_test_next_post_id)) {
            $_ps_test_next_post_id = 1000;
        }
        $_ps_test_inserted_posts[] = $postarr;
        if (is_callable($_ps_test_insert_post_handler ?? null)) {
            return call_user_func($_ps_test_insert_post_handler, $postarr);
        }
        return $_ps_test_next_post_id++;
    }
}
if (!function_exists('wp_update_post')) {
    /**
     * Stub with test hooks: set $_ps_test_update_post_handler to override.
     * Updates are recorded in $_ps_test_updated_posts. Returns the post ID
     * by default (matching WP success semantics).
     */
    function wp_update_post($postarr, $wp_error = false) {
        global $_ps_test_update_post_handler, $_ps_test_updated_posts;
        if (!isset($_ps_test_updated_posts) || !is_array($_ps_test_updated_posts)) {
            $_ps_test_updated_posts = [];
        }
        if (is_callable($_ps_test_update_post_handler ?? null)) {
            return call_user_func($_ps_test_update_post_handler, $postarr);
        }
        $_ps_test_updated_posts[] = $postarr;
        return (int) ($postarr['ID'] ?? 0);
    }
}
if (!function_exists('update_post_meta')) {
    /** Writes are recorded in $_ps_test_post_meta[$post_id][$meta_key]. */
    function update_post_meta($post_id, $meta_key, $meta_value) {
        global $_ps_test_post_meta;
        if (!isset($_ps_test_post_meta) || !is_array($_ps_test_post_meta)) {
            $_ps_test_post_meta = [];
        }
        $_ps_test_post_meta[$post_id][$meta_key] = $meta_value;
        return true;
    }
}
if (!function_exists('wp_set_object_terms')) {
    function wp_set_object_terms($post_id, $terms, $taxonomy, $append = false) { return []; }
}
if (!function_exists('set_post_thumbnail')) {
    function set_post_thumbnail($post_id, $thumbnail_id) {
        global $_ps_test_thumbnails;
        $_ps_test_thumbnails[(int) $post_id] = (int) $thumbnail_id;
        return true;
    }
}
if (!function_exists('wp_get_attachment_url')) {
    function wp_get_attachment_url($post_id = 0) {
        global $_ps_test_attachment_urls;
        return $_ps_test_attachment_urls[(int) $post_id] ?? false;
    }
}
if (!function_exists('download_url')) {
    function download_url($url, $timeout = 300, $signature_verification = false) {
        global $_ps_test_download_url_handler;
        if (is_callable($_ps_test_download_url_handler ?? null)) {
            return call_user_func($_ps_test_download_url_handler, $url);
        }
        return new WP_Error('download_disabled', 'download_url stub handler not configured');
    }
}
if (!function_exists('media_handle_sideload')) {
    function media_handle_sideload($file_array, $post_id = 0, $desc = null, $post_data = []) {
        global $_ps_test_sideload_handler;
        if (is_callable($_ps_test_sideload_handler ?? null)) {
            return call_user_func($_ps_test_sideload_handler, $file_array, $post_id);
        }
        return new WP_Error('sideload_disabled', 'media_handle_sideload stub handler not configured');
    }
}
if (!function_exists('wp_list_pluck')) {
    function wp_list_pluck($list, $field) {
        return array_map(function ($item) use ($field) {
            return is_object($item) ? ($item->$field ?? null) : ($item[$field] ?? null);
        }, $list);
    }
}
if (!function_exists('get_the_content')) {
    function get_the_content() { return ''; }
}
if (!function_exists('size_format')) {
    function size_format($bytes, $decimals = 0) {
        return round($bytes / 1024, $decimals) . ' KB';
    }
}
if (!function_exists('__return_true')) {
    function __return_true() { return true; }
}
if (!function_exists('register_setting')) {
    function register_setting($option_group, $option_name, $args = []) {
        global $_ps_test_registered_settings;
        if (!isset($_ps_test_registered_settings) || !is_array($_ps_test_registered_settings)) {
            $_ps_test_registered_settings = [];
        }
        $_ps_test_registered_settings[$option_name] = [
            'group' => $option_group,
            'args' => $args,
        ];
    }
}
if (!function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field($str) { return trim(strip_tags((string) $str)); }
}
if (!function_exists('get_attached_file')) {
    function get_attached_file($attachment_id, $unfiltered = false) {
        global $_ps_test_attached_files;
        return $_ps_test_attached_files[(int) $attachment_id] ?? false;
    }
}
if (!function_exists('wp_get_attachment_image_src')) {
    function wp_get_attachment_image_src($attachment_id, $size = 'thumbnail', $icon = false) {
        $url = wp_get_attachment_image_url($attachment_id, $size);
        return $url ? [$url, 0, 0, false] : false;
    }
}
if (!function_exists('flush_rewrite_rules')) {
    function flush_rewrite_rules($hard = true) {}
}
if (!function_exists('trailingslashit')) {
    function trailingslashit($value) {
        return untrailingslashit($value) . '/';
    }
}
if (!function_exists('untrailingslashit')) {
    function untrailingslashit($value) {
        return rtrim((string) $value, '/\\');
    }
}
if (!function_exists('plugin_basename')) {
    function plugin_basename($file) {
        $file = str_replace('\\', '/', (string) $file);
        $plugin_dir = str_replace('\\', '/', untrailingslashit(WP_PLUGIN_DIR));
        if (strpos($file, $plugin_dir . '/') === 0) {
            return ltrim(substr($file, strlen($plugin_dir) + 1), '/');
        }
        $parent = basename(dirname($file));
        $base = basename($file);
        return ($parent !== '' && $parent !== '.') ? ($parent . '/' . $base) : $base;
    }
}
if (!function_exists('get_site_transient')) {
    global $_wp_site_transients;
    if (!isset($_wp_site_transients) || !is_array($_wp_site_transients)) {
        $_wp_site_transients = [];
    }
    function get_site_transient($transient) {
        global $_wp_site_transients;
        return $_wp_site_transients[$transient] ?? false;
    }
}
if (!function_exists('set_site_transient')) {
    function set_site_transient($transient, $value, $expiration = 0) {
        global $_wp_site_transients;
        $_wp_site_transients[$transient] = $value;
        return true;
    }
}
if (!function_exists('delete_site_transient')) {
    function delete_site_transient($transient) {
        global $_wp_site_transients;
        unset($_wp_site_transients[$transient]);
        return true;
    }
}
if (!function_exists('wp_remote_get')) {
    function wp_remote_get($url, $args = []) {
        global $_ps_test_remote_get_handler;
        if (is_callable($_ps_test_remote_get_handler ?? null)) {
            return call_user_func($_ps_test_remote_get_handler, $url, $args);
        }
        return new WP_Error('http_disabled', 'wp_remote_get stub handler not configured');
    }
}
if (!function_exists('wp_remote_head')) {
    function wp_remote_head($url, $args = []) {
        global $_ps_test_remote_head_handler;
        if (is_callable($_ps_test_remote_head_handler ?? null)) {
            return call_user_func($_ps_test_remote_head_handler, $url, $args);
        }
        return ['response' => ['code' => 200], 'body' => ''];
    }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($response) {
        if (is_wp_error($response) || !is_array($response)) {
            return '';
        }
        return (int) ($response['response']['code'] ?? 0);
    }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($response) {
        if (is_wp_error($response) || !is_array($response)) {
            return '';
        }
        return (string) ($response['body'] ?? '');
    }
}
if (!function_exists('wp_nonce_url')) {
    function wp_nonce_url($actionurl, $action = -1, $name = '_wpnonce') {
        return add_query_arg($name, wp_create_nonce($action), $actionurl);
    }
}
if (!function_exists('is_admin')) {
    function is_admin() {
        global $_ps_test_query_state;
        return !empty($_ps_test_query_state['is_admin']);
    }
}
if (!function_exists('is_singular')) {
    function is_singular($post_types = '') {
        global $_ps_test_query_state;
        $singular = $_ps_test_query_state['is_singular'] ?? false;
        if ($post_types === '') {
            return (bool) $singular;
        }
        if (is_string($singular)) {
            return $singular === $post_types;
        }
        return (bool) $singular;
    }
}
if (!function_exists('is_post_type_archive')) {
    function is_post_type_archive($post_types = '') {
        global $_ps_test_query_state;
        $archive = $_ps_test_query_state['is_post_type_archive'] ?? false;
        if ($post_types === '') {
            return (bool) $archive;
        }
        if (is_string($archive)) {
            return $archive === $post_types;
        }
        return (bool) $archive;
    }
}
if (!function_exists('is_page')) {
    function is_page($page = '') {
        global $_ps_test_query_state;
        return !empty($_ps_test_query_state['is_page']);
    }
}
if (!function_exists('has_shortcode')) {
    function has_shortcode($content, $tag) {
        return strpos((string) $content, '[' . (string) $tag) !== false;
    }
}
if (!function_exists('get_the_excerpt')) {
    function get_the_excerpt($post = null) {
        global $_ps_test_posts;
        $post_id = is_object($post) ? (int) ($post->ID ?? 0) : (int) $post;
        if ($post_id > 0 && isset($_ps_test_posts[$post_id])) {
            $entry = $_ps_test_posts[$post_id];
            if (is_object($entry)) {
                return (string) ($entry->post_excerpt ?? '');
            }
            if (is_array($entry)) {
                return (string) ($entry['post_excerpt'] ?? '');
            }
        }
        return '';
    }
}
if (!function_exists('get_the_post_thumbnail_url')) {
    function get_the_post_thumbnail_url($post = null, $size = 'post-thumbnail') {
        $post_id = is_object($post) ? (int) ($post->ID ?? 0) : (int) $post;
        $thumb_id = get_post_thumbnail_id($post_id);
        return $thumb_id > 0 ? wp_get_attachment_image_url($thumb_id, $size) : false;
    }
}
if (!function_exists('wp_trim_words')) {
    function wp_trim_words($text, $num_words = 55, $more = null) {
        $more = $more === null ? '&hellip;' : (string) $more;
        $text = wp_strip_all_tags((string) $text, true);
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!$words || count($words) <= $num_words) {
            return $text;
        }
        return implode(' ', array_slice($words, 0, (int) $num_words)) . $more;
    }
}
if (!function_exists('add_shortcode')) {
    function add_shortcode($tag, $callback) {}
}
if (!function_exists('wp_register_style')) {
    function wp_register_style($handle, $src, $deps = [], $ver = false, $media = 'all') {}
}
if (!function_exists('wp_register_script')) {
    function wp_register_script($handle, $src, $deps = [], $ver = false, $in_footer = false) {}
}
if (!function_exists('wp_enqueue_style')) {
    function wp_enqueue_style($handle, $src = '', $deps = [], $ver = false, $media = 'all') {}
}
if (!function_exists('wp_enqueue_script')) {
    function wp_enqueue_script($handle, $src = '', $deps = [], $ver = false, $in_footer = false) {}
}
if (!function_exists('wp_localize_script')) {
    function wp_localize_script($handle, $object_name, $l10n) {}
}
if (!function_exists('wp_add_inline_script')) {
    function wp_add_inline_script($handle, $data, $position = 'after') {
        global $_ps_test_inline_scripts;
        if (!isset($_ps_test_inline_scripts) || !is_array($_ps_test_inline_scripts)) {
            $_ps_test_inline_scripts = [];
        }
        $_ps_test_inline_scripts[$handle][] = [
            'data' => $data,
            'position' => $position,
        ];
        return true;
    }
}
if (!function_exists('in_the_loop')) {
    function in_the_loop() {
        global $_ps_test_query_state;
        return !empty($_ps_test_query_state['in_the_loop']);
    }
}
if (!function_exists('is_main_query')) {
    function is_main_query() {
        global $_ps_test_query_state;
        return !empty($_ps_test_query_state['is_main_query']);
    }
}
if (!function_exists('wp_get_upload_dir')) {
    function wp_get_upload_dir() {
        return wp_upload_dir();
    }
}
if (!function_exists('wp_get_attachment_metadata')) {
    function wp_get_attachment_metadata($attachment_id = 0, $unfiltered = false) {
        return [];
    }
}

// ─── WordPress Stub Classes ──────────────────────────────────────────────────

if (!class_exists('PS_Json_Response')) {
    /**
     * Thrown by the wp_send_json_success() / wp_send_json_error() stubs to
     * emulate the wp_die() that follows them in WordPress. Tests catch it to
     * inspect the AJAX payload and HTTP status code.
     */
    class PS_Json_Response extends \Exception
    {
        public $success;
        public $data;
        public ?int $status_code;

        public function __construct(bool $success, $data = null, ?int $status_code = null)
        {
            parent::__construct($success ? 'wp_send_json_success' : 'wp_send_json_error');
            $this->success     = $success;
            $this->data        = $data;
            $this->status_code = $status_code;
        }
    }
}

if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public $data;
        public $status;

        public function __construct($data = null, $status = 200)
        {
            $this->data   = $data;
            $this->status = $status;
        }

        public function get_data() { return $this->data; }
        public function get_status() { return $this->status; }
    }
}

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        protected $code;
        protected $message;
        protected $data;

        public function __construct($code = '', $message = '', $data = '')
        {
            $this->code    = $code;
            $this->message = $message;
            $this->data    = $data;
        }

        public function get_error_code()    { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data()    { return $this->data; }
    }
}

if (!class_exists('WP_Query')) {
    class WP_Query
    {
        public $found_posts  = 0;
        public $max_num_pages = 0;
        public $posts         = [];

        public function __construct($args = []) {}
        public function have_posts() { return false; }
        public function the_post()   {}
    }
}

if (!class_exists('WP_Post')) {
    class WP_Post
    {
        public $ID = 0;
        public $post_title = '';
        public $post_content = '';
        public $post_excerpt = '';
        public $post_type = 'post';
        public $post_status = 'publish';
        public $post_parent = 0;

        public function __construct(array $props = [])
        {
            foreach ($props as $k => $v) {
                $this->$k = $v;
            }
        }
    }
}

// ─── Load Plugin Source Files ────────────────────────────────────────────────

require_once dirname(__DIR__) . '/includes/class-settings.php';
require_once dirname(__DIR__) . '/includes/class-rest-api.php';
require_once dirname(__DIR__) . '/includes/class-csv-importer.php';
require_once dirname(__DIR__) . '/includes/class-image-watermarker.php';
require_once dirname(__DIR__) . '/includes/class-plugin-updater.php';
require_once dirname(__DIR__) . '/includes/class-social-share.php';
require_once dirname(__DIR__) . '/includes/class-frontend-gallery.php';
