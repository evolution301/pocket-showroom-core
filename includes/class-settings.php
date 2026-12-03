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
            'sanitize_callback' => function ($v) {
                $allowed = ['tl', 'tc', 'tr', 'ml', 'mc', 'mr', 'bl', 'bc', 'br'];
                return in_array($v, $allowed, true) ? $v : 'br';
            },
            'default' => 'br',
        ]);
        register_setting('ps_settings_group', 'ps_watermark_rotation', [
            'type' => 'string',
            'sanitize_callback' => function ($v) {
                return in_array((string) $v, ['0', '45', '90', '-45'], true) ? (string) $v : '0';
            },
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
    }

    /**
     * Security (v3.6.8): accept only #rgb / #rrggbb / rgba(r,g,b,a) color values.
     */
    public static function sanitize_color_value($value)
    {
        $value = trim((string) $value);
        if (preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value)) {
            return $value;
        }
        if (preg_match('/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(,\s*(0|1|0?\.\d+)\s*)?\)$/', $value)) {
            return $value;
        }
        return '';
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
        $position = get_option('ps_watermark_position', $defaults['position']);
        $rotation = get_option('ps_watermark_rotation', $defaults['rotation']);

        $image_url = '';
        if ($image_id) {
            $img = wp_get_attachment_image_src($image_id, 'medium');
            if ($img)
                $image_url = $img[0];
        }

        // Banner Data
        $banner_image_id = get_option('ps_banner_image_id', $defaults['banner_image_id']);
        $banner_title = get_option('ps_banner_title', $defaults['banner_title']);
        $banner_desc = get_option('ps_banner_desc', $defaults['banner_desc']);
        $banner_overlay_color = get_option('ps_banner_overlay_color', $defaults['banner_overlay_color']);
        $primary_color = get_option('ps_primary_color', $defaults['primary_color']);
        $button_text_color = get_option('ps_button_text_color', $defaults['button_text_color']);
        $banner_title_color = get_option('ps_banner_title_color', $defaults['banner_title_color']);
        $banner_desc_color = get_option('ps_banner_desc_color', $defaults['banner_desc_color']);
        $banner_cta_scale = get_option('ps_banner_cta_scale', $defaults['banner_cta_scale']);
        $banner_share_scale = get_option('ps_banner_share_scale', $defaults['banner_share_scale']);

        $banner_image_url = '';
        if ($banner_image_id) {
            $b_img = wp_get_attachment_image_src($banner_image_id, 'large');
            if ($b_img)
                $banner_image_url = $b_img[0];
        }
        // Helper to locate template
        $template_path = PS_CORE_PATH . 'templates/admin-settings.php';
        if (file_exists($template_path)) {
            include $template_path;
        } else {
            echo '<div class="error"><p>' . __('Settings template not found.', 'pocket-showroom') . '</p></div>';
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
            'banner_overlay_color' => 'rgba(46, 125, 50, 0.4)',
            'primary_color' => '#007cba',
            'button_text_color' => '#ffffff',
            'banner_title_color' => '#ffffff',
            'banner_desc_color' => 'rgba(255, 255, 255, 0.95)',
            'banner_cta_scale' => '1',
            'banner_share_scale' => '1',
            'card_aspect_ratio' => '3/4',
        ];
    }
}
