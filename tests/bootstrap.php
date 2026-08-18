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
    define('PS_CORE_VERSION', '3.4.21');
}
if (!defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}

// ─── WordPress Function Stubs ────────────────────────────────────────────────

if (!function_exists('add_action')) {
    function add_action($tag, $callback, $priority = 10, $accepted_args = 1) {}
}
if (!function_exists('add_filter')) {
    function add_filter($tag, $callback, $priority = 10, $accepted_args = 1) {}
}
if (!function_exists('do_action')) {
    function do_action($tag, ...$args) {}
}
if (!function_exists('apply_filters')) {
    function apply_filters($tag, $value, ...$args) { return $value; }
}
if (!function_exists('register_rest_route')) {
    function register_rest_route($namespace, $route, $args = []) {}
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
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str) { return trim((string) $str); }
}
if (!function_exists('absint')) {
    function absint($value) { return abs((int) $value); }
}
if (!function_exists('wp_kses_post')) {
    function wp_kses_post($data) { return $data; }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($url) { return filter_var($url, FILTER_SANITIZE_URL) ?: ''; }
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
    function get_bloginfo($show = '') { return 'Test Site'; }
}
if (!function_exists('get_site_url')) {
    function get_site_url() { return 'http://example.com'; }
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
if (!function_exists('wp_reset_postdata')) {
    function wp_reset_postdata() {}
}
if (!function_exists('get_post')) {
    function get_post($id = null) { return null; }
}
if (!function_exists('get_the_ID')) {
    function get_the_ID() { return 0; }
}
if (!function_exists('get_the_title')) {
    function get_the_title($id = 0) { return ''; }
}
if (!function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key = '', $single = false) {
        return $single ? '' : [];
    }
}
if (!function_exists('get_post_thumbnail_id')) {
    function get_post_thumbnail_id($post_id = null) { return 0; }
}
if (!function_exists('wp_get_attachment_image_url')) {
    function wp_get_attachment_image_url($attachment_id, $size = 'thumbnail') { return false; }
}
if (!function_exists('get_the_terms')) {
    function get_the_terms($post_id, $taxonomy) { return false; }
}
if (!function_exists('get_terms')) {
    function get_terms($args = []) { return []; }
}
if (!function_exists('get_permalink')) {
    function get_permalink($post_id = 0) { return 'http://example.com/?p=' . $post_id; }
}
if (!function_exists('wp_attachment_is_image')) {
    function wp_attachment_is_image($post_id) { return false; }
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
    function current_user_can($capability) { return true; }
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
        throw new PS_Json_Response(true, $data);
    }
}
if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null, $status_code = null) {
        throw new PS_Json_Response(false, $data);
    }
}
if (!function_exists('wp_redirect')) {
    function wp_redirect($location, $status = 302) { return true; }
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
    function set_post_thumbnail($post_id, $thumbnail_id) { return true; }
}
if (!function_exists('wp_get_attachment_url')) {
    function wp_get_attachment_url($post_id = 0) { return false; }
}
if (!function_exists('has_post_thumbnail')) {
    function has_post_thumbnail($post_id = null) { return false; }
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

// ─── WordPress Stub Classes ──────────────────────────────────────────────────

if (!class_exists('PS_Json_Response')) {
    /**
     * Thrown by the wp_send_json_success() / wp_send_json_error() stubs to
     * emulate the wp_die() that follows them in WordPress. Tests catch it to
     * inspect the AJAX payload.
     */
    class PS_Json_Response extends \Exception
    {
        public $success;
        public $data;

        public function __construct(bool $success, $data = null)
        {
            parent::__construct($success ? 'wp_send_json_success' : 'wp_send_json_error');
            $this->success = $success;
            $this->data    = $data;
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

// ─── Load Plugin Source Files ────────────────────────────────────────────────

require_once dirname(__DIR__) . '/includes/class-rest-api.php';
require_once dirname(__DIR__) . '/includes/class-csv-importer.php';
