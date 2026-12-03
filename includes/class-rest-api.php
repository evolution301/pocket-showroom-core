<?php
/**
 * Pocket Showroom REST API
 *
 * @package PocketShowroom
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class PS_REST_API
{
    const API_NAMESPACE = 'pocket-showroom/v1';

    private static $instance = null;

    public static function get_instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        add_action('rest_api_init', [$this, 'register_routes']);
        add_action('init', [$this, 'add_cors_support']);
        
        // Generate API Key on first run
        if (!get_option('ps_api_key')) {
            update_option('ps_api_key', 'ps_' . wp_generate_password(32, false));
        }
    }

    /**
     * 仅为 /pocket-showroom/v1 命名空间下的 REST 路由添加受控 CORS 响应头。
     *
     * 安全约束：不污染其他 WP REST 路由、收窄至 GET/OPTIONS、输出 Vary: Origin、
     * 允许来源做尾部斜杠归一，且通配符 * 时绝不输出 Allow-Credentials: true。
     */
    public function add_cors_support()
    {
        add_filter('rest_pre_serve_request', function ($value, $result, $request) {
            if (headers_sent()) {
                return $value;
            }

            $route = (is_object($request) && method_exists($request, 'get_route'))
                ? (string) $request->get_route()
                : '';
            $namespace_prefix = '/' . self::API_NAMESPACE;
            if ($route !== $namespace_prefix && strpos($route, $namespace_prefix . '/') !== 0) {
                return $value;
            }

            $allowed_origins_str = (string) get_option('ps_api_allowed_origins', '');
            $raw_origins = preg_split('/[\r\n,]+/', $allowed_origins_str) ?: [];
            $allowed_origins = [];
            foreach ($raw_origins as $item) {
                $normalized_item = rtrim(trim($item), '/');
                if ($normalized_item !== '') {
                    $allowed_origins[] = $normalized_item;
                }
            }

            $raw_origin = isset($_SERVER['HTTP_ORIGIN']) ? (string) wp_unslash($_SERVER['HTTP_ORIGIN']) : '';
            $origin = rtrim(trim($raw_origin), '/');
            // 阻止任何回车换行字符，防范响应头注入
            if ($origin !== '' && preg_match('/[\r\n]/', $origin)) {
                $origin = '';
            }

            header('Vary: Origin', false);

            if (empty($allowed_origins)) {
                // 未配置白名单时仅放行同源请求
                if ($this->is_same_origin_request($origin)) {
                    header('Access-Control-Allow-Origin: ' . $origin);
                    header('Access-Control-Allow-Methods: GET, OPTIONS');
                    header('Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce, X-API-Key');
                }
            } else {
                if ($origin !== '' && $origin !== '*' && in_array($origin, $allowed_origins, true)) {
                    header('Access-Control-Allow-Origin: ' . $origin);
                    header('Access-Control-Allow-Methods: GET, OPTIONS');
                    header('Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce, X-API-Key');
                    header('Access-Control-Allow-Credentials: true');
                } elseif (in_array('*', $allowed_origins, true)) {
                    header('Access-Control-Allow-Origin: *');
                    header('Access-Control-Allow-Methods: GET, OPTIONS');
                    header('Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce, X-API-Key');
                }
            }
            return $value;
        }, 10, 3);
    }

    /**
     * Register API routes
     */
    public function register_routes()
    {
        // --- Health Check (public) ---
        register_rest_route(self::API_NAMESPACE, '/ping', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_ping'],
            'permission_callback' => '__return_true',
        ]);

        // --- Product List (requires API Key + rate limit) ---
        register_rest_route(self::API_NAMESPACE, '/products', [
            'methods' => 'GET',
            'callback' => [$this, 'get_products'],
            'permission_callback' => [$this, 'verify_api_key_with_rate_limit'],
            'args' => [
                'page' => [
                    'default' => 1,
                    'sanitize_callback' => 'absint',
                ],
                'per_page' => [
                    'default' => 12,
                    'sanitize_callback' => [$this, 'sanitize_per_page'],
                ],
                'category' => [
                    'default' => '',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'search' => [
                    'default' => '',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        // --- Single Product (requires API Key + rate limit) ---
        register_rest_route(self::API_NAMESPACE, '/products/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_product'],
            'permission_callback' => [$this, 'verify_api_key_with_rate_limit'],
            'args' => [
                'id' => [
                    'validate_callback' => function ($param) {
                        return is_numeric($param);
                    },
                ],
            ],
        ]);

        // --- Categories (requires API Key + rate limit) ---
        register_rest_route(self::API_NAMESPACE, '/categories', [
            'methods' => 'GET',
            'callback' => [$this, 'get_categories'],
            'permission_callback' => [$this, 'verify_api_key_with_rate_limit'],
        ]);

        // --- Banner (requires API Key + rate limit) ---
        register_rest_route(self::API_NAMESPACE, '/banner', [
            'methods' => 'GET',
            'callback' => [$this, 'get_banner'],
            'permission_callback' => [$this, 'verify_api_key_with_rate_limit'],
        ]);
    }

    // =============================================
    // Callbacks
    // =============================================

    /**
     * /ping
     */
    public function handle_ping()
    {
        return new WP_REST_Response([
            'status' => 'ok',
            'plugin' => 'pocket-showroom',
            'version' => defined('PS_CORE_VERSION') ? PS_CORE_VERSION : 'unknown',
            'site' => get_bloginfo('name'),
        ], 200);
    }

    // =============================================
    // Products
    // =============================================

    /**
     * GET /products
     */
    public function get_products($request)
    {
        try {
            $page     = max(1, intval($request->get_param('page') ?: 1));
            $per_page = $this->sanitize_per_page($request->get_param('per_page') ?: 12);
            $category = sanitize_text_field((string) ($request->get_param('category') ?: ''));
            $search   = sanitize_text_field((string) ($request->get_param('search') ?: ''));

            $args = [
                'post_type'      => 'ps_item',
                'post_status'    => 'publish',
                'posts_per_page' => $per_page,
                'paged'          => $page,
                'orderby'        => 'date',
                'order'          => 'DESC',
                'no_found_rows'  => false,
            ];

            // 分类过滤
            if ($category !== '') {
                $args['tax_query'] = [[
                    'taxonomy' => 'ps_category',
                    'field'    => 'slug',
                    'terms'    => $category,
                ]];
            }

            // 关键词搜索：同时匹配标题/正文及产品型号 (_ps_model)，采用 EXISTS 子查询不破坏分页与 found_posts
            $search_filter = null;
            if ($search !== '') {
                $args['s'] = $search;
                $args['ps_search_model'] = $search;
                $search_filter = [$this, 'extend_search_with_model'];
                add_filter('posts_search', $search_filter, 10, 2);
            }

            try {
                $query = new WP_Query($args);
            } finally {
                if ($search_filter !== null) {
                    remove_filter('posts_search', $search_filter, 10);
                }
            }

            $items = [];

            if ($query->have_posts()) {
                try {
                    while ($query->have_posts()) {
                        $query->the_post();
                        try {
                            $items[] = $this->format_product_summary((int) get_the_ID());
                        } catch (\Throwable $row_e) {
                            // 某一行格式化异常时，记录日志但继续处理其余行，不让整页崩溃
                            error_log('[PS REST API] format_product_summary error for post ' . get_the_ID() . ': ' . $row_e->getMessage());
                        }
                    }
                } finally {
                    wp_reset_postdata();
                }
            }

            return new WP_REST_Response([
                'items'       => $items,
                'total'       => (int) $query->found_posts,
                'total_pages' => (int) $query->max_num_pages,
                'page'        => $page,
                'per_page'    => $per_page,
            ], 200);
        } catch (\Throwable $e) {
            error_log('[PS REST API] get_products fatal error: ' . $e->getMessage());
            return new WP_REST_Response(['error' => 'Internal server error'], 500);
        }
    }

    /**
     * 扩展 WP_Query 的搜索 SQL，使其在匹配标题/摘要/正文之外也能按产品型号 (_ps_model) 检索。
     * 使用 EXISTS 子查询，避免 LEFT JOIN 造成重复行及 found_posts 分页计数偏差。
     *
     * @param string   $search_sql 原始搜索 WHERE 片段。
     * @param WP_Query $query      当前 WP_Query 实例。
     * @return string 增强后的搜索 WHERE 片段。
     */
    public function extend_search_with_model(string $search_sql, $query): string
    {
        if (!is_object($query) || !method_exists($query, 'get')) {
            return $search_sql;
        }

        $model_term = trim((string) $query->get('ps_search_model'));
        if ($model_term === '') {
            return $search_sql;
        }

        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return $search_sql;
        }

        $trimmed = trim($search_sql);
        if ($trimmed === '' || stripos($trimmed, 'AND ') !== 0) {
            return $search_sql;
        }

        // 将 post_password 条件保留在外层，防止 OR 逻辑绕过加密文章过滤
        $password_clause = '';
        if (preg_match('/(\s+AND\s+\([^)]*post_password[^)]*\))\s*$/i', $search_sql, $pw_match)) {
            $password_clause = $pw_match[1];
            $search_core = substr($search_sql, 0, -strlen($pw_match[0]));
        } else {
            $search_core = $search_sql;
        }

        $core_body = (string) preg_replace('/^\s*AND\s+/i', '', trim($search_core));
        if ($core_body === '') {
            return $search_sql;
        }

        $like = '%' . $wpdb->esc_like($model_term) . '%';
        $model_exists = $wpdb->prepare(
            "EXISTS (SELECT 1 FROM {$wpdb->postmeta} ps_pm WHERE ps_pm.post_id = {$wpdb->posts}.ID AND ps_pm.meta_key = %s AND ps_pm.meta_value LIKE %s AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} ps_pm_vis WHERE ps_pm_vis.post_id = {$wpdb->posts}.ID AND ps_pm_vis.meta_key = %s AND ps_pm_vis.meta_value = %s))",
            '_ps_model',
            $like,
            '_ps_show_model',
            '0'
        );

        return " AND (({$core_body}) OR {$model_exists}){$password_clause} ";
    }

    /**
     * GET /products/:id
     */
    public function get_product($request)
    {
        try {
            $post_id = intval($request->get_param('id'));
            $post = get_post($post_id);

            if (!$post || $post->post_type !== 'ps_item' || $post->post_status !== 'publish') {
                return new WP_REST_Response(['error' => 'Product not found'], 404);
            }

            return new WP_REST_Response($this->format_product_detail($post), 200);
        } catch (\Throwable $e) {
            error_log('[PS REST API] get_product fatal error: ' . $e->getMessage());
            return new WP_REST_Response(['error' => 'Internal server error'], 500);
        }
    }

    // =============================================
    // Categories
    // =============================================

    /**
     * GET /categories
     */
    public function get_categories()
    {
        try {
            $terms = get_terms([
                'taxonomy'   => 'ps_category',
                'hide_empty' => false,
                'orderby'    => 'name',
                'order'      => 'ASC',
            ]);

            $categories = [];
            if (!is_wp_error($terms) && is_array($terms)) {
                foreach ($terms as $term) {
                    $categories[] = [
                        'id'    => $term->term_id,
                        'name'  => $term->name,
                        'slug'  => $term->slug,
                        'count' => $term->count,
                    ];
                }
            }

            return new WP_REST_Response(['categories' => $categories], 200);
        } catch (\Throwable $e) {
            error_log('[PS REST API] get_categories fatal error: ' . $e->getMessage());
            return new WP_REST_Response(['error' => 'Internal server error'], 500);
        }
    }

    // =============================================
    // Banner
    // =============================================

    /**
     * GET /banner
     */
    public function get_banner()
    {
        try {
            $defaults = class_exists('PS_Settings') ? PS_Settings::get_defaults() : [];
            $banner_image_id = (int) get_option('ps_banner_image_id', 0);
            $banner_bg = '';
            if ($banner_image_id > 0) {
                $url = wp_get_attachment_image_url($banner_image_id, 'full');
                $banner_bg = $url ?: '';
            }

            $default_overlay = $defaults['banner_overlay_color'] ?? 'rgba(0, 0, 0, 0.4)';
            $default_primary = $defaults['primary_color'] ?? '#007cba';
            $default_btn_text = $defaults['button_text_color'] ?? '#ffffff';
            $default_title_color = $defaults['banner_title_color'] ?? '#ffffff';
            $default_desc_color = $defaults['banner_desc_color'] ?? '#e0e0e0';

            return new WP_REST_Response([
                'title'          => get_option('ps_banner_title', $defaults['banner_title'] ?? 'Pocket Showroom'),
                'description'    => get_option('ps_banner_desc', $defaults['banner_desc'] ?? ''),
                'buttonText'     => get_option('ps_banner_button_text', $defaults['banner_button_text'] ?? 'Explore Now'),
                'buttonUrl'      => get_option('ps_banner_button_url', $defaults['banner_button_url'] ?? ''),
                'backgroundUrl'  => $banner_bg,
                'overlayColor'   => get_option('ps_banner_overlay_color', $default_overlay) ?: $default_overlay,
                'primaryColor'   => get_option('ps_primary_color', $default_primary) ?: $default_primary,
                'buttonTextColor'=> get_option('ps_button_text_color', $default_btn_text) ?: $default_btn_text,
                'titleColor'     => get_option('ps_banner_title_color', $default_title_color) ?: $default_title_color,
                'descColor'      => get_option('ps_banner_desc_color', $default_desc_color) ?: $default_desc_color,
            ], 200);
        } catch (\Throwable $e) {
            error_log('[PS REST API] get_banner fatal error: ' . $e->getMessage());
            return new WP_REST_Response(['error' => 'Internal server error'], 500);
        }
    }

    // =============================================
    // Helpers
    // =============================================

    /**
     * 按对应可见性开关读取产品元数据；隐藏时返回空字符串，保持小程序返回结构不变。
     *
     * @param int    $post_id    产品 ID。
     * @param string $meta_key   元数据键名。
     * @param string $toggle_key 对应开关元数据键名。
     * @return string 字段值或空字符串。
     */
    private function get_visible_meta(int $post_id, string $meta_key, string $toggle_key): string
    {
        if ($this->get_toggle_meta($post_id, $toggle_key) !== '1') {
            return '';
        }

        return (string) (get_post_meta($post_id, $meta_key, true) ?: '');
    }

    /**
     * Format for list view
     */
    private function format_product_summary($post_id)
    {
        $post_id = (int) $post_id;
        $model = $this->get_visible_meta($post_id, '_ps_model', '_ps_show_model');
        $price = $this->get_visible_meta($post_id, '_ps_list_price', '_ps_show_list_price');

        $thumb_id  = get_post_thumbnail_id($post_id);
        $thumb_url = ($thumb_id) ? (wp_get_attachment_image_url((int) $thumb_id, 'medium') ?: '') : '';

        // 分类信息
        $terms      = get_the_terms($post_id, 'ps_category');
        $categories = [];
        if ($terms && !is_wp_error($terms) && is_array($terms)) {
            foreach ($terms as $t) {
                $categories[] = [
                    'id'   => $t->term_id,
                    'name' => $t->name,
                    'slug' => $t->slug,
                ];
            }
        }

        return [
            'id'         => $post_id,
            'title'      => (string) get_the_title($post_id),
            'model'      => $model,
            'price'      => $price,
            'thumbnail'  => $thumb_url,
            'categories' => $categories,
        ];
    }

    /**
     * Format for detail view
     */
    private function format_product_detail($post)
    {
        $post_id = (int) $post->ID;

        // Gallery images (full URLs)
        $gallery_ids = $this->get_gallery_attachment_ids($post_id);
        $gallery = [];
        if (!empty($gallery_ids)) {
            foreach ($gallery_ids as $img_id) {
                $url = wp_get_attachment_image_url((int) $img_id, 'large');
                if ($url) {
                    $gallery[] = $url;
                }
            }
        }

        // Add featured image to gallery if not present
        $feat_id = get_post_thumbnail_id($post_id);
        if ($feat_id) {
            $feat_url = wp_get_attachment_image_url((int) $feat_id, 'large');
            if ($feat_url && !in_array($feat_url, $gallery, true)) {
                array_unshift($gallery, $feat_url);
            }
        }

        // Size variants
        $size_variants = $this->get_visible_size_variants($post_id);

        // Dynamic specs
        $dynamic_specs = $this->get_visible_dynamic_specs($post_id);

        // Categories
        $terms = get_the_terms($post_id, 'ps_category');
        $categories = [];
        if ($terms && !is_wp_error($terms) && is_array($terms)) {
            foreach ($terms as $t) {
                $categories[] = [
                    'id' => $t->term_id,
                    'name' => $t->name,
                    'slug' => $t->slug,
                ];
            }
        }

        return [
            'id' => $post_id,
            'title' => (string) get_the_title($post_id),
            'model' => $this->get_visible_meta($post_id, '_ps_model', '_ps_show_model'),
            'price' => $this->get_visible_meta($post_id, '_ps_list_price', '_ps_show_list_price'),
            'material' => $this->get_visible_meta($post_id, '_ps_material', '_ps_show_material'),
            'moq' => $this->get_visible_meta($post_id, '_ps_moq', '_ps_show_moq'),
            'loading' => $this->get_visible_meta($post_id, '_ps_loading', '_ps_show_loading'),
            'leadTime' => $this->get_visible_meta($post_id, '_ps_lead_time', '_ps_show_lead_time'),
            'description' => wp_kses_post(nl2br((string) $post->post_content)),
            'gallery' => $gallery,
            'sizeVariants' => $size_variants,
            'dynamicSpecs' => $dynamic_specs,
            'categories' => $categories,
            'permalink' => get_permalink($post_id),
        ];
    }

    public function sanitize_per_page($value): int
    {
        $per_page = absint((int) $value);
        if ($per_page < 1) {
            $per_page = 12;
        }

        return min(100, $per_page);
    }

    private function get_toggle_meta(int $post_id, string $meta_key): string
    {
        $value = get_post_meta($post_id, $meta_key, true);
        return ($value !== '') ? (string) $value : '1';
    }

    private function get_gallery_attachment_ids(int $post_id): array
    {
        $gallery_ids = (string) get_post_meta($post_id, '_ps_gallery_images', true);
        if ($gallery_ids === '') {
            return [];
        }

        $ids = array_filter(array_map('absint', explode(',', $gallery_ids)));
        $ids = array_values(array_unique($ids));
        if (empty($ids)) {
            return [];
        }

        // 批量预热附件对象与 meta 缓存，消除逐张图片查询的 N+1 开销
        if (function_exists('_prime_post_caches')) {
            _prime_post_caches($ids, false, true);
        }

        $valid_ids = [];
        foreach ($ids as $id) {
            if (get_post($id) && wp_attachment_is_image($id)) {
                $valid_ids[] = $id;
            }
        }

        return $valid_ids;
    }

    private function get_visible_size_variants(int $post_id): array
    {
        if ($this->get_toggle_meta($post_id, '_ps_show_sizes') !== '1') {
            return [];
        }

        $variants = get_post_meta($post_id, '_ps_size_variants', true);
        if (!is_array($variants) || empty($variants)) {
            $legacy_size = trim((string) get_post_meta($post_id, '_ps_size', true));
            if ($legacy_size !== '') {
                return [[
                    'label' => __('Size', 'pocket-showroom'),
                    'value' => $legacy_size,
                    'show' => '1',
                ]];
            }

            return [];
        }

        $visible_variants = [];
        foreach ($variants as $variant) {
            $show_variant = isset($variant['show']) ? (string) $variant['show'] : '1';
            $label = isset($variant['label']) ? trim((string) $variant['label']) : '';
            $value = isset($variant['value']) ? trim((string) $variant['value']) : '';

            if ($show_variant !== '1' || ($label === '' && $value === '')) {
                continue;
            }

            $visible_variants[] = [
                'label' => $label,
                'value' => $value,
                'show' => '1',
            ];
        }

        return $visible_variants;
    }

    private function get_visible_dynamic_specs(int $post_id): array
    {
        if ($this->get_toggle_meta($post_id, '_ps_show_custom_fields') !== '1') {
            return [];
        }

        $dynamic_specs = get_post_meta($post_id, '_ps_dynamic_specs', true);
        if (!is_array($dynamic_specs)) {
            return [];
        }

        $visible_specs = [];
        foreach ($dynamic_specs as $spec) {
            $show_spec = isset($spec['show']) ? (string) $spec['show'] : '1';
            $key = isset($spec['key']) ? trim((string) $spec['key']) : '';
            $val = isset($spec['val']) ? trim((string) $spec['val']) : '';

            if ($show_spec !== '1' || $key === '') {
                continue;
            }

            $visible_specs[] = [
                'key' => $key,
                'val' => $val,
                'show' => '1',
            ];
        }

        return $visible_specs;
    }

    private function is_same_origin_request(string $origin): bool
    {
        if ($origin === '') {
            return false;
        }

        $origin_parts = wp_parse_url($origin);
        $site_parts = wp_parse_url(get_site_url());

        if (empty($origin_parts['scheme']) || empty($origin_parts['host']) || empty($site_parts['scheme']) || empty($site_parts['host'])) {
            return false;
        }

        $origin_port = isset($origin_parts['port']) ? (int) $origin_parts['port'] : ($origin_parts['scheme'] === 'https' ? 443 : 80);
        $site_port = isset($site_parts['port']) ? (int) $site_parts['port'] : ($site_parts['scheme'] === 'https' ? 443 : 80);

        return strtolower((string) $origin_parts['scheme']) === strtolower((string) $site_parts['scheme'])
            && strtolower((string) $origin_parts['host']) === strtolower((string) $site_parts['host'])
            && $origin_port === $site_port;
    }

    /**
     * 校验 API Key（受 ps_api_require_key 开关控制，默认 '0' 保持小程序公开只读访问）。
     * 开启强制鉴权后使用 hash_equals 做常量时间比对，防御计时侧信道攻击。
     *
     * @param WP_REST_Request $request 当前 REST 请求对象。
     * @return true|WP_Error 校验通过返回 true，失败返回 WP_Error。
     */
    public function verify_api_key($request)
    {
        if ((string) get_option('ps_api_require_key', '0') !== '1') {
            return true;
        }

        $api_key = $request->get_header('x-api-key');
        if (empty($api_key)) {
            return new WP_Error('rest_forbidden', 'API Key required', ['status' => 401]);
        }

        $valid_key = (string) get_option('ps_api_key', '');
        if ($valid_key === '' || !hash_equals($valid_key, (string) $api_key)) {
            return new WP_Error('rest_forbidden', 'Invalid API Key', ['status' => 403]);
        }

        return true;
    }

    /**
     * 组合访问校验：B2B 私密展厅权限 + 固定窗口限流 + 可选 API Key 校验。
     */
    public function verify_api_key_with_rate_limit($request)
    {
        if (class_exists('PS_B2B_Access_Control') && !PS_B2B_Access_Control::can_view_showroom_content()) {
            return new WP_Error(
                'ps_private_showroom_locked',
                __('Private showroom. Please log in before requesting product data.', 'pocket-showroom'),
                ['status' => 403]
            );
        }

        // First check rate limit to prevent DDoS/Scraping
        $rate_check = $this->check_rate_limit($request);
        if (is_wp_error($rate_check)) {
            return $rate_check;
        }

        // 默认 ps_api_require_key = '0' 时直接放行；后台开启强制鉴权时校验 X-API-Key
        return $this->verify_api_key($request);
    }

    /**
     * 固定 60 秒时间窗口限流（按分钟桶分片，支持 ps_rest_client_ip 过滤器适配反向代理/CDN）。
     *
     * @param WP_REST_Request $request 当前 REST 请求对象。
     * @return true|WP_Error 未超限返回 true，超限返回 429 WP_Error。
     */
    public function check_rate_limit($request)
    {
        $raw_ip = isset($_SERVER['REMOTE_ADDR']) ? trim((string) wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
        $user_ip = (string) apply_filters('ps_rest_client_ip', $raw_ip, $request);
        if ($user_ip === '') {
            $user_ip = 'unknown';
        }

        $window_bucket = (int) floor(time() / 60);
        $rate_limit_key = 'ps_api_rate_' . md5($user_ip) . '_' . $window_bucket;

        $requests = get_transient($rate_limit_key);
        if (false === $requests) {
            $requests = 0;
        } else {
            $requests = (int) $requests;
        }

        // Limit: 100 requests per fixed 60-second window
        if ($requests >= 100) {
            return new WP_Error(
                'rate_limit_exceeded',
                __('Rate limit exceeded. Please try again later.', 'pocket-showroom'),
                ['status' => 429]
            );
        }

        set_transient($rate_limit_key, $requests + 1, 60);
        return true;
    }
}
