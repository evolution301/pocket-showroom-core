<?php
/**
 * Social Sharing Meta Tags (Open Graph, Twitter)
 *
 * @package PocketShowroom
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class PS_Social_Share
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
        add_action('wp_head', [$this, 'output_meta_tags']);
    }

    public function output_meta_tags()
    {
        // Only run on frontend
        if (is_admin()) {
            return;
        }

        global $post;

        // v3.6.7: when an SEO plugin already outputs Open Graph / Twitter tags
        // (Rank Math / Yoast / AIOSEO / SEOPress), skip ours to avoid duplicate
        // and conflicting og:* meta on every product page.
        $seo_plugin_active =
            defined('RANK_MATH_VERSION') ||
            defined('WPSEO_VERSION') ||
            defined('AIOSEO_VERSION') ||
            defined('SEOPRESS_VERSION');
        if (apply_filters('ps_social_share_skip_og', $seo_plugin_active)) {
            return;
        }

        // Default values
        $og_title = (string) get_bloginfo('name');
        $og_desc = (string) get_bloginfo('description');
        $og_image = '';
        $og_url = (string) home_url('/');
        $og_type = 'website';
        $og_price = '';

        // 1. Single Product Page
        if (is_singular('ps_item') && $post instanceof WP_Post) {
            $post_id = (int) $post->ID;
            $og_title = (string) get_the_title($post_id);
            $og_desc = (string) get_the_excerpt($post_id);
            if (trim($og_desc) === '') {
                $og_desc = wp_trim_words(strip_shortcodes((string) $post->post_content), 20);
            }
            $og_url = (string) (get_permalink($post_id) ?: home_url('/'));
            $og_type = 'product';

            // Image Priority: Featured -> First Gallery Image
            if (has_post_thumbnail($post_id)) {
                $og_image = (string) (get_the_post_thumbnail_url($post_id, 'large') ?: '');
            } else {
                $gallery = (string) get_post_meta($post_id, '_ps_gallery_images', true);
                if ($gallery !== '') {
                    $ids = explode(',', $gallery);
                    $first_id = isset($ids[0]) ? (int) trim($ids[0]) : 0;
                    if ($first_id > 0) {
                        $og_image = (string) (wp_get_attachment_image_url($first_id, 'large') ?: '');
                    }
                }
            }

            // 仅在价格开关允许显示时输出 product:price 元标签
            $show_price = get_post_meta($post_id, '_ps_show_list_price', true);
            $show_price = ($show_price !== '') ? (string) $show_price : '1';
            if ($show_price === '1') {
                $og_price = trim((string) get_post_meta($post_id, '_ps_list_price', true));
            }
        }
        // 2. Archive or Shortcode Page
        elseif (
            is_post_type_archive('ps_item')
            || (is_page() && $post instanceof WP_Post && (has_shortcode((string) $post->post_content, 'pocket_showroom') || has_shortcode((string) $post->post_content, 'ps_collection')))
        ) {
            $defaults = class_exists('PS_Settings') ? PS_Settings::get_defaults() : [];
            $default_title = $defaults['banner_title'] ?? 'Pocket Showroom';
            $default_desc = $defaults['banner_desc'] ?? 'Browse our latest collection.';

            $og_title = (string) (get_option('ps_banner_title', $default_title) ?: $default_title);
            $og_desc = (string) (get_option('ps_banner_desc', $default_desc) ?: $default_desc);

            $banner_id = (int) get_option('ps_banner_image_id', 0);
            if ($banner_id > 0) {
                $og_image = (string) (wp_get_attachment_image_url($banner_id, 'full') ?: '');
            }

            if (is_post_type_archive('ps_item')) {
                $og_url = (string) (get_post_type_archive_link('ps_item') ?: home_url('/'));
            } else {
                $og_url = (string) (get_permalink((int) $post->ID) ?: home_url('/'));
            }
        } else {
            // 非展厅页面不输出任何 OG/Twitter 标签，避免干扰站点其它页面
            return;
        }

        // 统一清理短代码、HTML 标签与实体编码，避免分享卡片出现双重转义或短代码原文
        $og_title = $this->clean_meta_text($og_title);
        $og_desc = $this->clean_meta_text($og_desc);
        $site_name = $this->clean_meta_text((string) get_bloginfo('name'));

        // Output tags
        echo "\n<!-- Pocket Showroom Social Meta -->\n";

        // Open Graph
        echo '<meta property="og:title" content="' . esc_attr($og_title) . '" />' . "\n";
        echo '<meta property="og:description" content="' . esc_attr($og_desc) . '" />' . "\n";
        if ($og_image !== '') {
            echo '<meta property="og:image" content="' . esc_url($og_image) . '" />' . "\n";
        }
        echo '<meta property="og:url" content="' . esc_url($og_url) . '" />' . "\n";
        echo '<meta property="og:type" content="' . esc_attr($og_type) . '" />' . "\n";
        echo '<meta property="og:site_name" content="' . esc_attr($site_name) . '" />' . "\n";
        if ($og_price !== '') {
            echo '<meta property="product:price:amount" content="' . esc_attr($og_price) . '" />' . "\n";
            echo '<meta property="product:price:currency" content="USD" />' . "\n";
        }

        // Twitter Card
        echo '<meta name="twitter:card" content="summary_large_image" />' . "\n";
        echo '<meta name="twitter:title" content="' . esc_attr($og_title) . '" />' . "\n";
        echo '<meta name="twitter:description" content="' . esc_attr($og_desc) . '" />' . "\n";
        if ($og_image !== '') {
            echo '<meta name="twitter:image" content="' . esc_url($og_image) . '" />' . "\n";
        }

        echo "<!-- End Pocket Showroom Social Meta -->\n\n";
    }

    /**
     * 清理社交分享元数据文本：移除短代码与标签，解码 HTML 实体并压缩空白字符。
     *
     * @param string $text 原始文本。
     * @return string 清洗后的纯文本。
     */
    private function clean_meta_text(string $text): string
    {
        $text = strip_shortcodes($text);
        $text = wp_strip_all_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim((string) $text);
    }
}
