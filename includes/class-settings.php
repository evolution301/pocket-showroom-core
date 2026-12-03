<?php
declare(strict_types=1);

if (!defined('ABSPATH'))
    exit;

class PS_Settings
{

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
        add_action('admin_menu', [$this, 'add_settings_page']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_scripts']);

        add_action('wp_ajax_ps_flush_permalinks', [$this, 'ajax_flush_permalinks']);
    }

    public function enqueue_admin_scripts($hook)
    {
        if ('ps_item_page_ps-settings' !== $hook) {
            return;
        }

        wp_enqueue_media();
        // 加载共用基础样式 + Settings 页专属样式（两者分离，修改互不影响）
        wp_enqueue_style('ps-admin-shared', PS_CORE_URL . 'assets/admin-shared.css', [], PS_CORE_VERSION);
        wp_enqueue_style('ps-admin-settings', PS_CORE_URL . 'assets/admin-settings-v3.css', ['ps-admin-shared'], PS_CORE_VERSION);
        wp_enqueue_script('ps-admin-script', PS_CORE_URL . 'assets/admin-script.js', ['jquery', 'jquery-ui-sortable'], PS_CORE_VERSION, true);
        wp_localize_script('ps-admin-script', 'ps_admin_vars', [
            'select_images' => __('Select Product Images', 'pocket-showroom'),
            'add_to_gallery' => __('Add to Gallery', 'pocket-showroom'),
            'variant_name_placeholder' => __('Variant Name', 'pocket-showroom'),
            'dimensions_placeholder' => __('Dimensions', 'pocket-showroom'),
            'field_name_placeholder' => __('Field Name', 'pocket-showroom'),
            'value_placeholder' => __('Value', 'pocket-showroom'),
            'explore_now' => __('Explore Now', 'pocket-showroom'),
            'banner_title_fallback' => __('Banner Title', 'pocket-showroom'),
            'banner_desc_fallback' => __('Banner description goes here.', 'pocket-showroom'),
            'select_banner_image' => __('Select Banner Image', 'pocket-showroom'),
            'use_this_image' => __('Use this image', 'pocket-showroom'),
            'no_image' => __('No Image', 'pocket-showroom'),
            'select_watermark_image' => __('Select Watermark Image', 'pocket-showroom'),
            'no_image_parens' => __('(No Image)', 'pocket-showroom'),
        ]);
    }

    public function add_settings_page()
    {
        add_submenu_page(
            'edit.php?post_type=ps_item',
            'Pocket Showroom Settings',
            'Settings',
            'manage_options',
            'ps-settings',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings()
    {
        // Security (v3.6.8): every option now has an explicit sanitize callback,
        // so no raw markup can be persisted via the settings form (defense in depth
        // against CSRF/stored XSS even for multi-admin teams).
        register_setting('ps_settings_group', 'ps_enable_watermark', [
            'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 0,
        ]);
        register_setting('ps_settings_group', 'ps_watermark_type', [
            'type' => 'string',
            'sanitize_callback' => function ($v) {
                return in_array($v, ['text', 'image'], true) ? $v : 'text';
            },
            'default' => 'text',
        ]);
        register_setting('ps_settings_group', 'ps_watermark_text', [
            'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '',
        ]);
        register_setting('ps_settings_group', 'ps_watermark_image_id', [
            'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 0,
        ]);
        register_setting('ps_settings_group', 'ps_watermark_opacity', [
            'type' => 'integer',
            'sanitize_callback' => function ($v) {
                return max(0, min(100, absint($v)));
            },
            'default' => 60,
        ]);
        register_setting('ps_settings_group', 'ps_watermark_size', [
            'type' => 'integer',
            'sanitize_callback' => function ($v) {
                return max(0, min(100, absint($v)));
            },
            'default' => 20,
        ]);
        register_setting('ps_settings_group', 'ps_watermark_position', [
            'type' => 'string',
            'sanitize_callback' => [__CLASS__, 'sanitize_watermark_position'],
            'default' => 'br',
        ]);
        register_setting('ps_settings_group', 'ps_watermark_rotation', [
            'type' => 'string',
            'sanitize_callback' => [__CLASS__, 'sanitize_watermark_rotation'],
            'default' => '0',
        ]);

        // Banner Settings
        register_setting('ps_settings_group', 'ps_banner_image_id', [
            'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 0,
        ]);
        register_setting('ps_settings_group', 'ps_banner_title', [
            'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '',
        ]);
        register_setting('ps_settings_group', 'ps_banner_desc', [
            'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field', 'default' => '',
        ]);
        register_setting('ps_settings_group', 'ps_banner_button_text', [
            'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '',
        ]);
        register_setting('ps_settings_group', 'ps_banner_button_url', [
            'type' => 'string', 'sanitize_callback' => 'esc_url_raw', 'default' => '',
        ]);
        foreach ([
            'ps_banner_overlay_color',
            'ps_primary_color',
            'ps_button_text_color',
            'ps_banner_title_color',
            'ps_banner_desc_color',
        ] as $color_option) {
            register_setting('ps_settings_group', $color_option, [
                'type' => 'string',
                'sanitize_callback' => [__CLASS__, 'sanitize_color_value'],
                'default' => '',
            ]);
        }
        foreach (['ps_banner_cta_scale', 'ps_banner_share_scale'] as $scale_option) {
            register_setting('ps_settings_group', $scale_option, [
                'type' => 'number',
                'sanitize_callback' => [__CLASS__, 'sanitize_scale_value'],
                'default' => 1,
            ]);
        }

        // Card Display Settings
        register_setting('ps_settings_group', 'ps_card_aspect_ratio', [
            'type' => 'string',
            'sanitize_callback' => function ($v) {
                $allowed = ['1/1', '3/4', '4/3', '16/9', '9/16', 'auto'];
                return in_array($v, $allowed, true) ? $v : '3/4';
            },
            'default' => '3/4',
        ]);
        register_setting('ps_settings_group', 'ps_api_allowed_origins', [
            'type' => 'string',
            'sanitize_callback' => 'sanitize_textarea_field',
            'default' => '',
        ]);

        // v3.8.0: API 鉴权开关与可配置品牌/询盘/归档重定向项
        register_setting('ps_settings_group', 'ps_api_require_key', [
            'type' => 'string',
            'sanitize_callback' => [__CLASS__, 'sanitize_checkbox_flag'],
            'default' => '0',
        ]);
        register_setting('ps_settings_group', 'ps_showroom_eyebrow', [
            'type' => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default' => '',
        ]);
        register_setting('ps_settings_group', 'ps_inquiry_url', [
            'type' => 'string',
            'sanitize_callback' => [__CLASS__, 'sanitize_inquiry_url'],
            'default' => '/contact/',
        ]);
        register_setting('ps_settings_group', 'ps_whatsapp_url', [
            'type' => 'string',
            'sanitize_callback' => [__CLASS__, 'sanitize_whatsapp_url'],
            'default' => '',
        ]);
        register_setting('ps_settings_group', 'ps_whatsapp_greeting', [
            'type' => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default' => 'Hi, I would like to inquire about:',
        ]);
        register_setting('ps_settings_group', 'ps_cta_note', [
            'type' => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default' => '',
        ]);
        register_setting('ps_settings_group', 'ps_archive_redirect_url', [
            'type' => 'string',
            'sanitize_callback' => [__CLASS__, 'sanitize_archive_redirect_url'],
            'default' => '/pocket-showroom/',
        ]);
        // v3.8.1: 可选 GitHub 访问令牌（公开仓库留空即可；私有仓库或高并发主机可按需填写）
        register_setting('ps_settings_group', 'ps_github_token', [
            'type' => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default' => '',
        ]);
    }

    /**
     * 校验并清洗颜色值：仅接受合法的 #rgb / #rrggbb / rgb(r,g,b) / rgba(r,g,b,a)。
     * 严格校验 RGB 通道在 0-255、Alpha 通道在 0-1（兼容 0 / 1 / 1.0 / 1.00 / 0.5 / .5）。
     *
     * @param mixed $value 原始输入值。
     * @return string 清洗后的合法颜色值；非法时返回空字符串。
     */
    public static function sanitize_color_value($value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        if (preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value)) {
            return $value;
        }

        if (preg_match('/^rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)$/i', $value, $matches)) {
            $r = (int) $matches[1];
            $g = (int) $matches[2];
            $b = (int) $matches[3];
            if ($r <= 255 && $g <= 255 && $b <= 255) {
                return $value;
            }
            return '';
        }

        if (preg_match('/^rgba\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*((?:0(?:\.\d+)?|1(?:\.0+)?|\.\d+))\s*\)$/i', $value, $matches)) {
            $r = (int) $matches[1];
            $g = (int) $matches[2];
            $b = (int) $matches[3];
            $a = (float) $matches[4];
            if ($r <= 255 && $g <= 255 && $b <= 255 && $a >= 0.0 && $a <= 1.0) {
                return $value;
            }
            return '';
        }

        return '';
    }

    /**
     * 校验并归一化水印位置（兼容旧值 mc -> c）。
     *
     * @param mixed $value 原始位置值。
     * @return string 合法九宫格位置标识。
     */
    public static function sanitize_watermark_position($value): string
    {
        $pos = trim((string) $value);
        if ($pos === 'mc') {
            $pos = 'c';
        }
        $allowed = ['tl', 'tc', 'tr', 'ml', 'c', 'mr', 'bl', 'bc', 'br'];
        return in_array($pos, $allowed, true) ? $pos : 'br';
    }

    /**
     * 校验水印旋转角度白名单（包含 -90）。
     *
     * @param mixed $value 原始旋转角度。
     * @return string 合法旋转角度字符串。
     */
    public static function sanitize_watermark_rotation($value): string
    {
        $rotation = trim((string) $value);
        $allowed = ['0', '45', '-45', '90', '-90'];
        return in_array($rotation, $allowed, true) ? $rotation : '0';
    }

    /**
     * 将复选框开关归一化为字符串 '1' 或 '0'。
     *
     * @param mixed $value 原始开关值。
     * @return string '1' 或 '0'。
     */
    public static function sanitize_checkbox_flag($value): string
    {
        return ((string) $value === '1') ? '1' : '0';
    }

    /**
     * 清洗站内相对路径（单斜杠开头）或完整 http/https URL，拒绝 // 协议相对地址与非法协议。
     *
     * @param mixed  $value       原始输入。
     * @param string $default     非法时回退的默认值。
     * @param bool   $allow_empty 是否允许保留空字符串。
     * @return string 清洗后的安全路径或 URL。
     */
    public static function sanitize_path_or_url($value, string $default = '', bool $allow_empty = true): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return $allow_empty ? '' : $default;
        }

        // 拦截 protocol-relative URL (//evil.com)
        if (strpos($value, '//') === 0) {
            return $default;
        }

        // 允许站内相对路径 (/path/...)
        if (strpos($value, '/') === 0) {
            $sanitized = esc_url_raw($value, ['http', 'https']);
            if ($sanitized !== '' && strpos($sanitized, '/') === 0 && strpos($sanitized, '//') !== 0) {
                return $sanitized;
            }
            return $default;
        }

        // 允许完整的 http/https URL
        if (preg_match('#^https?://#i', $value)) {
            $sanitized = esc_url_raw($value, ['http', 'https']);
            if ($sanitized !== '' && preg_match('#^https?://#i', $sanitized)) {
                return $sanitized;
            }
        }

        return $default;
    }

    /**
     * 清洗询盘跳转地址（默认 /contact/）。
     *
     * @param mixed $value 原始询盘地址。
     * @return string 合法相对路径或完整 URL。
     */
    public static function sanitize_inquiry_url($value): string
    {
        return self::sanitize_path_or_url($value, '/contact/', false);
    }

    /**
     * 清洗归档页重定向地址（允许空字符串关闭强制重定向）。
     *
     * @param mixed $value 原始重定向地址。
     * @return string 空字符串、合法相对路径或完整 URL。
     */
    public static function sanitize_archive_redirect_url($value): string
    {
        return self::sanitize_path_or_url($value, '/pocket-showroom/', true);
    }

    /**
     * 清洗 WhatsApp 链接：仅允许空字符串或官方 https://wa.me / https://api.whatsapp.com 链接。
     *
     * @param mixed $value 原始 WhatsApp 链接。
     * @return string 合法 WhatsApp HTTPS 链接或空字符串。
     */
    public static function sanitize_whatsapp_url($value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        $sanitized = esc_url_raw($value, ['https']);
        if ($sanitized === '') {
            return '';
        }

        $scheme = strtolower((string) wp_parse_url($sanitized, PHP_URL_SCHEME));
        $host = strtolower((string) wp_parse_url($sanitized, PHP_URL_HOST));

        if ($scheme !== 'https' || !in_array($host, ['wa.me', 'api.whatsapp.com'], true)) {
            return '';
        }

        return $sanitized;
    }

    /**
     * Security (v3.6.8): clamp UI scale factors into 0.5 - 2.0.
     */
    public static function sanitize_scale_value($value)
    {
        $value = (float) $value;
        return (string) max(0.5, min(2.0, $value));
    }

    public function ajax_flush_permalinks()
    {
        check_ajax_referer('ps_flush_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error();
        }
        flush_rewrite_rules();
        wp_send_json_success(__('Permalinks flushed successfully.', 'pocket-showroom'));
    }

    public function render_settings_page()
    {
        $defaults = self::get_defaults();

        $type = get_option('ps_watermark_type', $defaults['type']);
        $text = get_option('ps_watermark_text', $defaults['text']);
        $image_id = get_option('ps_watermark_image_id', $defaults['image_id']);
        $opacity = get_option('ps_watermark_opacity', $defaults['opacity']);
        $size = get_option('ps_watermark_size', $defaults['size']);
        $position = self::sanitize_watermark_position(get_option('ps_watermark_position', $defaults['position']));
        $rotation = self::sanitize_watermark_rotation(get_option('ps_watermark_rotation', $defaults['rotation']));

        $image_url = '';
        if ($image_id) {
            $img = wp_get_attachment_image_src((int) $image_id, 'medium');
            if ($img)
                $image_url = $img[0];
        }

        // Banner Data（所有颜色项均使用 ?: $default 兜底，防止历史空字符串导致前端丢失样式）
        $banner_image_id = get_option('ps_banner_image_id', $defaults['banner_image_id']);
        $banner_title = get_option('ps_banner_title', $defaults['banner_title']);
        $banner_desc = get_option('ps_banner_desc', $defaults['banner_desc']);
        $banner_overlay_color = get_option('ps_banner_overlay_color', $defaults['banner_overlay_color']) ?: $defaults['banner_overlay_color'];
        $primary_color = get_option('ps_primary_color', $defaults['primary_color']) ?: $defaults['primary_color'];
        $button_text_color = get_option('ps_button_text_color', $defaults['button_text_color']) ?: $defaults['button_text_color'];
        $banner_title_color = get_option('ps_banner_title_color', $defaults['banner_title_color']) ?: $defaults['banner_title_color'];
        $banner_desc_color = get_option('ps_banner_desc_color', $defaults['banner_desc_color']) ?: $defaults['banner_desc_color'];
        $banner_cta_scale = get_option('ps_banner_cta_scale', $defaults['banner_cta_scale']);
        $banner_share_scale = get_option('ps_banner_share_scale', $defaults['banner_share_scale']);

        // v3.8.0 新增配置项（透传给 templates/admin-settings.php）
        $api_require_key = self::sanitize_checkbox_flag(get_option('ps_api_require_key', $defaults['api_require_key']));
        $showroom_eyebrow = (string) get_option('ps_showroom_eyebrow', $defaults['showroom_eyebrow']);
        $inquiry_url = (string) (get_option('ps_inquiry_url', $defaults['inquiry_url']) ?: $defaults['inquiry_url']);
        $whatsapp_url = (string) get_option('ps_whatsapp_url', $defaults['whatsapp_url']);
        $whatsapp_greeting = (string) get_option('ps_whatsapp_greeting', $defaults['whatsapp_greeting']);
        $cta_note = (string) get_option('ps_cta_note', $defaults['cta_note']);
        $archive_redirect_url = (string) get_option('ps_archive_redirect_url', $defaults['archive_redirect_url']);
        $github_token = (string) get_option('ps_github_token', '');

        $banner_image_url = '';
        if ($banner_image_id) {
            $b_img = wp_get_attachment_image_src((int) $banner_image_id, 'large');
            if ($b_img)
                $banner_image_url = $b_img[0];
        }
        // Helper to locate template
        $template_path = PS_CORE_PATH . 'templates/admin-settings.php';
        if (file_exists($template_path)) {
            include $template_path;
        } else {
            echo '<div class="error"><p>' . esc_html__('Settings template not found.', 'pocket-showroom') . '</p></div>';
        }
    }

    public static function get_defaults(): array
    {
        return [
            'type' => 'text',
            'text' => 'Pocket Showroom',
            'image_id' => '',
            'opacity' => 60,
            'size' => 20,
            'position' => 'br',
            'rotation' => '0',
            'banner_image_id' => '',
            'banner_title' => 'Pocket Showroom',
            'banner_desc' => 'Discover our latest collection of premium furniture.',
            'banner_button_text' => 'Explore Now',
            'banner_button_url' => '',
            'banner_overlay_color' => 'rgba(0, 0, 0, 0.4)',
            'primary_color' => '#007cba',
            'button_text_color' => '#ffffff',
            'banner_title_color' => '#ffffff',
            'banner_desc_color' => '#e0e0e0',
            'banner_cta_scale' => '1',
            'banner_share_scale' => '1',
            'card_aspect_ratio' => '3/4',
            'api_require_key' => '0',
            'showroom_eyebrow' => '',
            'inquiry_url' => '/contact/',
            'whatsapp_url' => '',
            'whatsapp_greeting' => 'Hi, I would like to inquire about:',
            'cta_note' => '',
            'archive_redirect_url' => '/pocket-showroom/',
        ];
    }
}
