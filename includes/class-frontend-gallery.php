<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class PS_Frontend_Gallery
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
        add_shortcode('pocket_showroom', [$this, 'render_gallery']);
        add_shortcode('ps_collection', [$this, 'render_collection']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('wp_ajax_ps_get_product_modal', [$this, 'ajax_get_product_modal']);
        add_action('wp_ajax_nopriv_ps_get_product_modal', [$this, 'ajax_get_product_modal']);
        // Fix #10: Load More AJAX
        add_action('wp_ajax_ps_load_more', [$this, 'ajax_load_more']);
        add_action('wp_ajax_nopriv_ps_load_more', [$this, 'ajax_load_more']);
        // v3.7.0: 非缓存 nonce 自愈端点 —— 被缓存的页面可能带着过期 nonce，
        // 前端收到 -1/403 时调用此端点取新 nonce 后重试一次。
        add_action('wp_ajax_ps_refresh_nonce', [$this, 'ajax_refresh_nonce']);
        add_action('wp_ajax_nopriv_ps_refresh_nonce', [$this, 'ajax_refresh_nonce']);
        // v3.7.0: 阻止 JS 优化/缓存插件延迟或改写我们的脚本标签
        add_filter('script_loader_tag', [$this, 'harden_script_tag'], 10, 2);
        add_action('wp_head', [$this, 'print_critical_layout_css'], 15);
        add_action('wp_head', [$this, 'maybe_hide_layout_elements'], 999);
        // Fix #23: 产品更新时清除缓存的最后更新日期
        add_action('save_post_ps_item', [$this, 'clear_last_updated_cache']);
        // Fix #28: Override the single product layout
        add_filter('the_content', [$this, 'render_single_product'], 99);
        // P0-4 (v3.8.0): 服务端注入 ps-share-mode body class，替代 <head> 内脆弱的 document.body 脚本
        add_filter('body_class', [$this, 'add_share_mode_body_class']);
        // Fix #29 (2026-08-15): CPT 存档页主题渲染为空壳 —— 301 到可配置的展厅落地页
        add_action('template_redirect', [$this, 'redirect_archive_to_showroom']);
    }

    /**
     * 当 URL 携带 ?pshare=1 时在服务端给 <body> 添加 ps-share-mode 类名，避免首屏闪烁与 document.body 尚未挂载报错
     */
    public function add_share_mode_body_class(array $classes): array
    {
        if (isset($_GET['pshare']) && sanitize_text_field(wp_unslash($_GET['pshare'])) === '1') {
            if (!in_array('ps-share-mode', $classes, true)) {
                $classes[] = 'ps-share-mode';
            }
        }
        return $classes;
    }

    /**
     * 将 #rgb / #rrggbb / rgb() / rgba() 颜色值解析为 "r, g, b" 三元组，供 --ps-primary-rgb 使用
     */
    private function color_to_rgb_triplet(string $color, string $fallback = '0, 124, 186'): string
    {
        $color = trim($color);
        if (preg_match('/^#([0-9a-fA-F]{3})$/', $color, $m)) {
            $r = hexdec($m[1][0] . $m[1][0]);
            $g = hexdec($m[1][1] . $m[1][1]);
            $b = hexdec($m[1][2] . $m[1][2]);
            return $r . ', ' . $g . ', ' . $b;
        }
        if (preg_match('/^#([0-9a-fA-F]{6})$/', $color, $m)) {
            $r = hexdec(substr($m[1], 0, 2));
            $g = hexdec(substr($m[1], 2, 2));
            $b = hexdec(substr($m[1], 4, 2));
            return $r . ', ' . $g . ', ' . $b;
        }
        if (preg_match('/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})(?:\s*,\s*(?:0|1|0?\.\d+|1\.0+))?\s*\)$/i', $color, $m)) {
            $r = (int) $m[1];
            $g = (int) $m[2];
            $b = (int) $m[3];
            if ($r <= 255 && $g <= 255 && $b <= 255) {
                return $r . ', ' . $g . ', ' . $b;
            }
        }
        return $fallback;
    }

    /**
     * 清理产品标题中的 HTML 标签并解码一次实体，防止 esc_html 输出 &amp;amp; 双重转义
     */
    private function decode_clean_title(string $raw_title): string
    {
        return html_entity_decode(wp_strip_all_tags($raw_title), ENT_QUOTES, 'UTF-8');
    }

    public function redirect_archive_to_showroom()
    {
        if (is_post_type_archive('ps_item') && !is_singular()) {
            $redirect_url = trim((string) apply_filters(
                'ps_archive_redirect_url',
                (string) get_option('ps_archive_redirect_url', '/pocket-showroom/')
            ));
            if ($redirect_url === '' || strpos($redirect_url, '//') === 0) {
                return;
            }
            $target_url = (strpos($redirect_url, '/') === 0)
                ? home_url($redirect_url)
                : esc_url_raw($redirect_url);
            if ($target_url === '') {
                return;
            }
            wp_redirect($target_url, 301);
            exit;
        }
    }

    public function enqueue_assets()
    {
        wp_register_style('ps-gallery-css', PS_CORE_URL . 'assets/gallery-style.css', [], PS_CORE_VERSION);

        // v3.7.0: jQuery 依赖已移除 —— 前端脚本改为零依赖原生 JS。
        // 线上 Seraphinite 缓存页会把 jquery-core/jquery-migrate 整个删掉，
        // 旧脚本首行 jQuery(document).ready() 直接 ReferenceError，全部交互失效。
        wp_register_script('ps-gallery-js', PS_CORE_URL . 'assets/gallery-script.js', [], PS_CORE_VERSION, true);

        // Fix #30 (2026-08-15): 单条 ps_item 页从未 enqueue 样式 —— 裸文本输出根源
        if (is_singular('ps_item')) {
            wp_enqueue_style('ps-gallery-css');
        }

        // 兼容保留：老版本靠这个全局变量拿配置。v3.7.0 起前端优先读
        // [data-ps-config] 属性（纯标记，优化器不会延迟/剥离），此处仅作兜底。
        wp_localize_script('ps-gallery-js', 'ps_ajax', $this->get_ajax_config());
    }

    /**
     * v3.7.0: 看门狗引导脚本。
     * 若 2.5 秒后前端脚本仍未初始化（被优化器延迟、被缓存页剥离、或因任何
     * 原因没执行），就用 document.createElement 重新注入一份 —— 运行时注入
     * 的 <script> 不经过服务端 HTML 改写，任何缓存/优化插件都拦不住。
     */
    private function print_bootstrap(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $js = '(function(){setTimeout(function(){'
            . 'if(window.__psGalleryBooted){return;}'
            . 'var c=document.querySelector(".ps-gallery-container");'
            . 'if(c&&c.getAttribute("data-ps-ready")==="1"){return;}'
            . 'var s=document.createElement("script");'
            . 's.src=' . wp_json_encode(PS_CORE_URL . 'assets/gallery-script.js', JSON_UNESCAPED_SLASHES) . '+'
            . '"?psboot="+Date.now();'
            . 's.async=true;'
            . '(document.body||document.documentElement).appendChild(s);'
            . '},2500);})();';

        wp_add_inline_script('ps-gallery-js', $js, 'after');
    }

    /**
     * v3.7.0: 前端 AJAX 配置（data 属性与 ps_ajax 全局共用同一份）
     */
    private function get_ajax_config(): array
    {
        return [
            'url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('ps_gallery_nonce'),
            'refresh_action' => 'ps_refresh_nonce',
            'watermark_text' => $this->get_frontend_watermark_text(),
            'i18n' => [
                'load_more' => __('Load More', 'pocket-showroom'),
                'loading' => __('Loading...', 'pocket-showroom'),
                // Fix F2: Add missing i18n strings
                'modal_loading' => __('Loading...', 'pocket-showroom'),
                'modal_error' => __('Error loading details.', 'pocket-showroom'),
                'network_error' => __('Network error, please try again.', 'pocket-showroom'),
                'timeout_error' => __('Request timed out, please try again.', 'pocket-showroom'),
                'no_results' => __('No items found.', 'pocket-showroom'),
                'error' => __('Error loading products.', 'pocket-showroom'),
                'untitled' => __('Untitled', 'pocket-showroom'),
                'link_copied' => __('Link copied!', 'pocket-showroom'),
                'qr_error' => __('QR code failed to load. Please copy the link below.', 'pocket-showroom'),
            ],
        ];
    }

    /**
     * v3.7.0: 把配置塞进 HTML 属性。
     * 缓存/优化插件（Seraphinite、WP Rocket、LiteSpeed…）会把内联脚本改成
     * type="o/js-lzl" 之类延迟执行，导致 ps_ajax 未定义；HTML 属性不会被动。
     */
    private function config_attr(): string
    {
        return ' data-ps-config="' . esc_attr(wp_json_encode($this->get_ajax_config())) . '"';
    }

    /**
     * v3.7.0: 给我们的脚本标签加"别优化我"标记。
     * 主流优化器（Autoptimize / WP Rocket / LiteSpeed / SiteGround）识别这些属性；
     * Seraphinite 若不识别也无害 —— 脚本本身已零依赖。
     */
    public function harden_script_tag(string $tag, string $handle): string
    {
        if ('ps-gallery-js' !== $handle) {
            return $tag;
        }
        if (false !== strpos($tag, 'data-no-optimize')) {
            return $tag;
        }
        $attrs = ' data-no-optimize="1" data-no-lazy="1" data-cfasync="false"';
        return str_replace('<script ', '<script' . $attrs . ' ', $tag);
    }

    /**
     * Collect (and lazily generate) WebP srcset candidates for an attachment.
     * When $ensure_520 is true and original width > 560, writes a 520w q78 WebP once
     * so mobile 4G devices fetch ~28 KB instead of 120+ KB 768w images.
     */
    private function get_webp_sources(int $att_id, bool $ensure_520 = false): array
    {
        if ($att_id <= 0) {
            return [];
        }
        // 单次请求内缓存，避免 wp_head 预加载与正文渲染重复读盘与转码
        static $cache = [];
        $cache_key = $att_id . ':' . ($ensure_520 ? '1' : '0');
        if (isset($cache[$cache_key])) {
            return $cache[$cache_key];
        }

        $uploads = wp_get_upload_dir();
        $meta = wp_get_attachment_metadata($att_id);
        if (empty($meta['file']) || empty($uploads['basedir']) || empty($uploads['baseurl'])) {
            $cache[$cache_key] = [];
            return [];
        }
        $sub_dir = dirname($meta['file']);
        if ($sub_dir === '.' || $sub_dir === DIRECTORY_SEPARATOR || $sub_dir === '') {
            $base_dir = untrailingslashit($uploads['basedir']);
            $base_url = untrailingslashit($uploads['baseurl']);
        } else {
            $base_dir = trailingslashit($uploads['basedir']) . ltrim($sub_dir, '/\\');
            $base_url = trailingslashit($uploads['baseurl']) . ltrim(str_replace('\\', '/', $sub_dir), '/');
        }
        $full_path = trailingslashit($uploads['basedir']) . ltrim((string) $meta['file'], '/\\');
        if (!file_exists($full_path)) {
            $cache[$cache_key] = [];
            return [];
        }

        $ensure_webp_file = static function (string $src_path): string {
            if (!file_exists($src_path)) {
                return '';
            }
            if (preg_match('/\.webp$/i', $src_path)) {
                return basename($src_path);
            }
            if (file_exists($src_path . '.webp') && filesize($src_path . '.webp') > 500) {
                return basename($src_path . '.webp');
            }
            $own = preg_replace('/\.(jpe?g|png)$/i', '', $src_path) . '.webp';
            if (file_exists($own) && filesize($own) > 500) {
                return basename($own);
            }
            if (function_exists('evg_ari_make_webp')) {
                $made = evg_ari_make_webp($src_path, 80);
                if ($made && file_exists($made)) {
                    return basename($made);
                }
            }
            $info = @getimagesize($src_path);
            if (!$info || empty($info['mime']) || !function_exists('imagewebp')) {
                return '';
            }
            $im = null;
            if ($info['mime'] === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
                $im = @imagecreatefromjpeg($src_path);
            } elseif ($info['mime'] === 'image/png' && function_exists('imagecreatefrompng')) {
                $im = @imagecreatefrompng($src_path);
            }
            if (!$im) {
                return '';
            }
            if (function_exists('imagepalettetotruecolor')) {
                @imagepalettetotruecolor($im);
            }
            if ($info['mime'] === 'image/png') {
                imagealphablending($im, false);
                imagesavealpha($im, true);
            }
            // 原子写入：先落临时文件再 rename，防止并发请求读到半截 WebP
            $tmp_path = $own . '.tmp-' . (function_exists('getmypid') ? (int) getmypid() : 0) . '-' . mt_rand(1000, 9999);
            $ok = @imagewebp($im, $tmp_path, 80);
            imagedestroy($im);
            if ($ok && file_exists($tmp_path) && filesize($tmp_path) > 0) {
                @chmod($tmp_path, 0644);
                if (@rename($tmp_path, $own)) {
                    return basename($own);
                }
                @unlink($tmp_path);
            } elseif (file_exists($tmp_path)) {
                @unlink($tmp_path);
            }
            return '';
        };

        $by_w = [];
        if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
            foreach ($meta['sizes'] as $sz) {
                $w = isset($sz['width']) ? (int) $sz['width'] : 0;
                if ($w < 180 || empty($sz['file']) || isset($by_w[$w])) {
                    continue;
                }
                $wf = $ensure_webp_file(trailingslashit($base_dir) . $sz['file']);
                if ($wf !== '') {
                    $by_w[$w] = trailingslashit($base_url) . $wf;
                }
            }
        }
        $orig_w = isset($meta['width']) ? (int) $meta['width'] : 0;
        if ($orig_w >= 180 && !isset($by_w[$orig_w])) {
            $wf = $ensure_webp_file($full_path);
            if ($wf !== '') {
                $by_w[$orig_w] = trailingslashit($base_url) . $wf;
            }
        }

        if ($ensure_520 && $orig_w > 500 && function_exists('imagewebp')) {
            $stem = preg_replace('/\.(webp|jpe?g|png)$/i', '', basename($full_path));
            $w460_name = $stem . '-ps460w.webp';
            $w460_path = trailingslashit($base_dir) . $w460_name;
            if (!file_exists($w460_path) || filesize($w460_path) < 500) {
                $info = @getimagesize($full_path);
                $im = null;
                if ($info && !empty($info['mime'])) {
                    if ($info['mime'] === 'image/webp' && function_exists('imagecreatefromwebp')) {
                        $im = @imagecreatefromwebp($full_path);
                    } elseif ($info['mime'] === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
                        $im = @imagecreatefromjpeg($full_path);
                    } elseif ($info['mime'] === 'image/png' && function_exists('imagecreatefrompng')) {
                        $im = @imagecreatefrompng($full_path);
                    }
                }
                if ($im) {
                    if (function_exists('imagepalettetotruecolor')) {
                        @imagepalettetotruecolor($im);
                    }
                    $sw = imagesx($im);
                    $sh = imagesy($im);
                    if ($sw > 460 && $sh > 0) {
                        $th = max(1, (int) round($sh * (460 / $sw)));
                        $canvas = imagecreatetruecolor(460, $th);
                        imagealphablending($canvas, false);
                        imagesavealpha($canvas, true);
                        imagecopyresampled($canvas, $im, 0, 0, 0, 0, 460, $th, $sw, $sh);
                        $tmp_460 = $w460_path . '.tmp-' . (function_exists('getmypid') ? (int) getmypid() : 0) . '-' . mt_rand(1000, 9999);
                        if (@imagewebp($canvas, $tmp_460, 74) && file_exists($tmp_460) && filesize($tmp_460) > 0) {
                            @chmod($tmp_460, 0644);
                            if (!@rename($tmp_460, $w460_path)) {
                                @unlink($tmp_460);
                            }
                        } elseif (file_exists($tmp_460)) {
                            @unlink($tmp_460);
                        }
                        imagedestroy($canvas);
                    }
                    imagedestroy($im);
                }
            }
            if (file_exists($w460_path) && filesize($w460_path) >= 500) {
                $by_w[460] = trailingslashit($base_url) . $w460_name;
            }
        }

        ksort($by_w, SORT_NUMERIC);
        $out = [];
        foreach ($by_w as $w => $u) {
            $out[] = ['url' => $u, 'width' => (int) $w];
        }
        $cache[$cache_key] = $out;
        return $out;
    }

    /**
     * Inline above-the-fold layout CSS so ps-gallery-css can load asynchronously without CLS.
     */
    public function print_critical_layout_css(): void
    {
        if (is_admin()) {
            return;
        }
        $is_single = is_singular('ps_item');
        $is_gallery = false;
        if (!$is_single && is_singular()) {
            $post = get_queried_object();
            $content = ($post instanceof WP_Post) ? (string) $post->post_content : '';
            $is_gallery = is_page('pocket-showroom')
                || has_shortcode($content, 'pocket_showroom')
                || has_shortcode($content, 'ps_collection');
        }
        if (!$is_single && !$is_gallery) {
            return;
        }
        $hero_sizes = '(max-width:600px) 260px, (max-width:960px) 92vw, 580px';
        if ($is_single) {
            $post_id = (int) get_queried_object_id();
            if ($post_id > 0) {
                $gallery_ids = $this->get_gallery_attachment_ids($post_id);
                $hero_id = !empty($gallery_ids) ? (int) $gallery_ids[0] : (int) get_post_thumbnail_id($post_id);
                if ($hero_id > 0) {
                    $webp_sources = $this->get_webp_sources($hero_id, true);
                    if (count($webp_sources) >= 2) {
                        $parts = [];
                        foreach ($webp_sources as $s) {
                            $parts[] = $s['url'] . ' ' . $s['width'] . 'w';
                        }
                        echo '<link rel="preload" as="image" type="image/webp" fetchpriority="high" imagesrcset="' . esc_attr(implode(', ', $parts)) . '" imagesizes="' . esc_attr($hero_sizes) . "\" />\n";
                    } else {
                        $hero_url = wp_get_attachment_image_url($hero_id, 'large');
                        $hero_srcset = wp_get_attachment_image_srcset($hero_id, 'large');
                        if ($hero_url) {
                            echo '<link rel="preload" as="image" fetchpriority="high" href="' . esc_url($hero_url) . '"';
                            if ($hero_srcset) {
                                echo ' imagesrcset="' . esc_attr($hero_srcset) . '" imagesizes="' . esc_attr($hero_sizes) . '"';
                            }
                            echo " />\n";
                        }
                    }
                }
            }
        }
        $defaults = class_exists('PS_Settings') ? PS_Settings::get_defaults() : [];
        $primary_default = (string) ($defaults['primary_color'] ?? '#007cba');
        $btn_text_default = (string) ($defaults['button_text_color'] ?? '#ffffff');
        $primary_color = (string) (get_option('ps_primary_color', $primary_default) ?: $primary_default);
        $btn_text_color = (string) (get_option('ps_button_text_color', $btn_text_default) ?: $btn_text_default);
        $primary_rgb = $this->color_to_rgb_triplet($primary_color);
        $card_ratio = (string) (get_option('ps_card_aspect_ratio', '3/4') ?: '3/4');
        if (!in_array($card_ratio, ['1/1', '3/4', '4/3', '16/9', '9/16', 'auto'], true)) {
            $card_ratio = '3/4';
        }
        $cta_scale = (string) (get_option('ps_banner_cta_scale', '1') ?: '1');
        $share_scale = (string) (get_option('ps_banner_share_scale', '1') ?: '1');
        echo "<style id=\"ps-critical-layout\">"
            . ":root{--ps-primary-color:" . esc_attr($primary_color) . ";--ps-button-text-color:" . esc_attr($btn_text_color) . ";--ps-primary-rgb:" . esc_attr($primary_rgb) . ";--ps-bg-color:#fff;--ps-bg-secondary:#fafafa;--ps-border-color:#e5e5e5;--ps-text-secondary:#666;--ps-text-light:#888;--ps-cta-scale:" . esc_attr($cta_scale) . ";--ps-share-scale:" . esc_attr($share_scale) . ";--ps-card-ratio:" . esc_attr($card_ratio) . "}"
            . "picture.egc-auto-pic{display:contents}"
            . ".ps-banner{position:relative;overflow:hidden;width:100%;box-sizing:border-box;height:85vh;display:flex;align-items:center;justify-content:center;margin-bottom:40px;color:#fff;text-align:center}"
            . ".ps-banner-bg{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:center;z-index:0;pointer-events:none}"
            . ".ps-banner-overlay{position:absolute;inset:0;z-index:1}"
            . ".ps-banner-content{position:relative;z-index:2;max-width:1100px;box-sizing:border-box;padding:20px}"
            . ".ps-banner h1{font-family:var(--primitive-font-heading,'Archivo'),sans-serif;font-size:52px;margin:0 0 45px;font-weight:700;color:var(--ps-title-color,#fff);line-height:1.1;letter-spacing:.02em}"
            . ".ps-banner-desc{font-size:18px;line-height:1.7;color:var(--ps-desc-color,rgba(255,255,255,.92));max-width:900px;margin:0 auto;text-align:center;font-weight:300;letter-spacing:.015em}"
            . ".ps-banner-cta-btn{padding:calc(12px * var(--ps-cta-scale,1)) calc(28px * var(--ps-cta-scale,1));font-size:calc(14px * var(--ps-cta-scale,1))}"
            . ".ps-banner-share-btn{display:inline-flex;align-items:center;gap:calc(8px * var(--ps-share-scale,1));padding:calc(10px * var(--ps-share-scale,1)) calc(22px * var(--ps-share-scale,1));background:rgba(255,255,255,.15);border:1px solid rgba(255,255,255,.3);border-radius:30px;color:#fff;font-size:calc(13px * var(--ps-share-scale,1));font-weight:500;letter-spacing:.5px;margin-left:12px;vertical-align:middle}"
            . ".ps-banner-share-btn svg{width:calc(16px * var(--ps-share-scale,1));height:calc(16px * var(--ps-share-scale,1));fill:#fff;flex-shrink:0}"
            . ".ps-product-count{position:absolute;bottom:40px;right:40px;z-index:3;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.2);border-radius:8px;padding:18px 30px;text-align:center;min-width:120px}"
            . ".ps-count-inner{margin-bottom:5px}.ps-product-count-mobile{display:none}.ps-product-count-desktop{display:block}"
            . ".ps-gallery-container{max-width:1400px;margin:0 auto;padding:0 20px;font-family:var(--primitive-font-body,'Manrope'),-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;letter-spacing:.01em;line-height:1.6}"
            . ".ps-gallery-filters{margin-bottom:24px;display:flex;flex-direction:column;gap:16px;padding:15px;background:var(--ps-bg-color);border-radius:8px}"
            . "#ps-search{padding:14px 20px;width:100%;max-width:400px;border:1px solid #E5E7EB;border-radius:9999px;font-size:15px;background:#F9FAFB;outline:none;align-self:flex-start;box-sizing:border-box}"
            . ".ps-filter-buttons{margin-bottom:15px;display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-start}"
            . ".ps-filter-btn{padding:10px 20px;border:1px solid var(--ps-border-color);background:#fff;border-radius:9999px;font-size:14px;font-weight:500;color:var(--ps-text-secondary);letter-spacing:.02em;white-space:nowrap;flex-shrink:0}"
            . ".ps-filter-btn.active{background:var(--ps-primary-color);color:var(--ps-button-text-color,#fff);border-color:var(--ps-primary-color)}"
            . ".ps-gallery-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:16px}"
            . ".ps-card{background:#fff;border:1px solid #f0f0f0;border-radius:4px;overflow:hidden}"
            . ".ps-gallery-grid .ps-card{display:flex;flex-direction:column;height:100%}"
            . ".ps-card-image{position:relative;aspect-ratio:var(--ps-card-ratio,3/4);background:var(--ps-bg-secondary);overflow:hidden;display:flex;align-items:center;justify-content:center}"
            . ".ps-card-image img{width:100%;height:100%;object-fit:contain;display:block}"
            . ".ps-gallery-grid .ps-card-image{aspect-ratio:4/3!important;height:auto!important;min-height:0!important;overflow:hidden;background:#f5f5f5}"
            . ".ps-gallery-grid .ps-card-image img{width:100%!important;height:100%!important;object-fit:cover!important;object-position:center!important;display:block}"
            . ".ps-card-overlay{position:absolute;inset:0;opacity:0;pointer-events:none}"
            . ".ps-banner svg,.ps-gallery-container svg{width:18px;height:18px;flex-shrink:0}"
            . ".ps-share-btn{position:absolute;top:10px;right:10px;width:36px;height:36px;padding:0;border-radius:50%;border:0;display:flex;align-items:center;justify-content:center;opacity:0;z-index:10}"
            . ".ps-card-body{padding:15px;margin-top:auto}.ps-card-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:5px}.ps-model{font-size:12px;color:var(--ps-text-light);text-transform:uppercase;font-weight:600}"
            . ".ps-card .ps-title,.ps-card .ps-price,.ps-modal,.ps-share-sheet-overlay,.ps-qr-modal-overlay{display:none}"
            . ".ps-toast{position:fixed;bottom:80px;left:50%;transform:translateX(-50%);opacity:0;pointer-events:none}"
            . ".ps-load-more-wrap{text-align:center;padding:40px 0 20px}.ps-load-more-btn{display:inline-block;padding:14px 48px;border:2px solid var(--ps-primary-color);border-radius:30px;font-size:14px;font-weight:600}"
            . ".ps-count-number{display:block;font-size:36px;font-weight:800;line-height:1}.ps-count-label{display:block;font-size:11px;text-transform:uppercase;letter-spacing:1.5px;font-weight:600}.ps-last-updated{font-size:11px;padding-top:5px;margin-top:5px;border-top:1px solid rgba(255,255,255,.2)}"
            . "@media(min-width:768px){.ps-gallery-grid{grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:24px}.ps-gallery-filters{flex-direction:row;justify-content:space-between;align-items:flex-start;gap:20px}.ps-filter-buttons{flex:1}#ps-search{width:250px;max-width:250px;margin-top:0}}"
            . "@media(max-width:768px){.ps-banner{height:auto;min-height:400px;padding:60px 20px;flex-direction:column;justify-content:center}.ps-banner h1{font-size:36px;margin-bottom:20px;letter-spacing:.01em}.ps-banner-buttons{margin-top:20px!important;margin-bottom:20px!important}.ps-banner-content{display:flex;flex-direction:column;align-items:center;width:100%}.ps-product-count-desktop{display:none!important}.ps-product-count-mobile{display:inline-block!important}.ps-banner .ps-product-count-mobile{position:relative;bottom:auto;right:auto;left:auto;margin-top:20px;padding:12px 18px;min-width:110px;width:auto;border:1px solid rgba(255,255,255,.2);border-radius:8px;text-align:center}.ps-banner-desc{font-size:16px;margin-bottom:20px;max-width:95%;letter-spacing:.01em}.ps-count-number{font-size:24px}}"
            . "@media(max-width:767px){.ps-gallery-filters{position:relative;top:auto;padding:0;border-radius:0;margin-bottom:16px}.ps-filter-buttons-wrapper{position:relative;width:100%;overflow:hidden}.ps-filter-buttons{flex-wrap:nowrap;overflow-x:auto;padding-bottom:4px}#ps-search{width:100%;max-width:100%;box-sizing:border-box}}"
            . "@media(max-width:480px){.ps-banner{height:auto;min-height:350px;padding:50px 15px}.ps-banner h1{font-size:32px;margin-bottom:20px;letter-spacing:.01em}.ps-banner-desc{font-size:15px;margin-bottom:15px;max-width:90%;letter-spacing:.005em}.ps-banner-buttons{margin-top:15px!important;margin-bottom:15px!important}.ps-banner .ps-product-count-mobile{margin-top:15px;padding:8px 12px;min-width:90px}.ps-count-number{font-size:20px}.ps-count-label{font-size:9px}}"
            . "body.single-ps_item .entry-title,body.single-ps_item .entry-meta,body.single-ps_item .cat-links,body.single-ps_item .widget-area,body.single-ps_item .page-header-image-single,body.single-ps_item .entry-header,body.single-ps_item footer.entry-meta{display:none!important}"
            . "body.single-ps_item .site-content,body.single-ps_item .content-area,body.single-ps_item .site-main,body.single-ps_item .inside-article,body.single-ps_item .entry-summary,body.single-ps_item .entry-content,body.single-ps_item article{padding:0!important;margin:0!important}"
            . "body.single-ps_item #content .grid-container{max-width:1240px}"
            . ".ps-single-product-wrapper,.ps-single-product-wrapper *{box-sizing:border-box}.ps-single-product-wrapper svg{width:18px;height:18px;flex-shrink:0}"
            . ".ps-single-product-wrapper{max-width:100%;margin:0 auto;background:#fff;font-family:var(--primitive-font-body,'Manrope'),-apple-system,BlinkMacSystemFont,'Segoe UI',Arial,sans-serif;color:#10131A;padding:24px clamp(20px,4vw,48px) 88px}"
            . ".ps-single-content{padding:8px 0 0;display:flex;flex-direction:column}.ps-single-gallery{display:flex;flex-direction:column;gap:clamp(16px,2vw,24px)}"
            . ".ps-gitem{position:relative;margin:0;border-radius:20px;overflow:hidden;background:#F4F4F2}.ps-gitem img{width:100%;height:auto;display:block}"
            . "@media(min-width:961px){.ps-single-product-wrapper{display:grid;grid-template-columns:minmax(0,1.08fr) minmax(0,1fr);gap:clamp(40px,5vw,72px);padding-top:48px;max-width:1240px}.ps-single-product-wrapper .ps-single-content{padding:0;max-width:520px}}"
            . ".ps-single-card{background:#fff;padding:26px 0;border-bottom:1px solid #E2E6EE}.ps-single-card:last-child{border-bottom:none}.ps-card-highlight{padding-top:18px;padding-bottom:26px}"
            . ".ps-single-product-wrapper .ps-card-highlight[data-eyebrow]:not([data-eyebrow=\"\"])::before{content:attr(data-eyebrow);display:block;font-family:var(--primitive-font-heading,'Archivo'),sans-serif;font-size:11px;font-weight:700;letter-spacing:.22em;color:#6B7686;margin-bottom:10px}"
            . ".ps-single-title{font-family:var(--primitive-font-heading,'Archivo'),sans-serif;font-size:22px;font-weight:700;color:#0C0F16;margin:0 0 16px;line-height:1.2;letter-spacing:-.015em}"
            . ".ps-single-product-wrapper .ps-single-title{font-size:clamp(27px,3vw,38px);line-height:1.12;letter-spacing:-.02em;margin-bottom:18px}"
            . ".ps-single-meta-flex{display:flex;justify-content:flex-start;align-items:center;flex-wrap:wrap;gap:12px 32px}.ps-meta-item{display:flex;flex-direction:column;gap:6px}"
            . ".ps-meta-label{font-family:var(--primitive-font-heading,'Archivo'),sans-serif;font-size:10.5px;color:#6B7686;text-transform:uppercase;letter-spacing:.16em;font-weight:600}"
            . ".ps-model-badge{font-family:var(--primitive-font-mono,'Space Mono',monospace);font-size:14px;font-weight:500;color:#fff;background:#0C0F16;padding:5px 14px;border-radius:999px;display:inline-block;width:fit-content}"
            . ".ps-price-amount{font-family:var(--primitive-font-heading,'Archivo'),sans-serif;font-size:24px;font-weight:700;color:#0C0F16;letter-spacing:-.01em}"
            . ".ps-cta-card{padding:24px 0}.ps-cta-row{display:flex;gap:12px;flex-wrap:wrap;align-items:center}"
            . ".ps-cta-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;border-radius:999px;padding:15px 30px;font-family:var(--primitive-font-heading,'Archivo'),sans-serif;font-size:13.5px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;text-decoration:none;white-space:nowrap}"
            . ".ps-cta-primary{background:#0C0F16;color:#fff;flex:1 1 auto;min-width:190px}.ps-cta-wa{background:#fff;color:#0C0F16;border:1.5px solid #CDD3DF}"
            . ".ps-cta-copy{width:50px;height:50px;flex:0 0 50px;border-radius:999px;border:1.5px solid #CDD3DF;background:#fff;color:#5B6675;display:inline-flex;align-items:center;justify-content:center}"
            . ".ps-cta-note{margin:14px 0 0;font-size:12.5px;letter-spacing:.05em;color:#6B7686}"
            . ".ps-card-title{font-family:var(--primitive-font-heading,'Archivo'),sans-serif;font-size:12.5px;font-weight:700;color:#0C0F16;margin:0 0 18px;text-transform:uppercase;letter-spacing:.16em}"
            . ".ps-specs-list{display:flex;flex-direction:column}.ps-spec-row{display:flex;gap:24px;padding:13px 0;border-bottom:1px solid #EEF0F4;font-size:15px;line-height:1.55}.ps-spec-row:last-child{border-bottom:none}.ps-spec-key{color:#6B7686;width:38%;flex-shrink:0;font-size:13.5px;padding-top:1px}.ps-spec-val{color:#10131A;font-weight:500;flex:1;word-break:break-word}"
            . ".ps-variants-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px}.ps-variant-box{background:#F7F8FA;border:1px solid #EEF0F4;border-radius:12px;padding:14px 12px;text-align:center}.ps-variant-label{font-family:var(--primitive-font-heading,'Archivo'),sans-serif;font-size:10.5px;color:#6B7686;margin-bottom:4px;text-transform:uppercase;letter-spacing:.12em;font-weight:600}.ps-variant-val{font-family:var(--primitive-font-heading,'Archivo'),sans-serif;font-size:14.5px;font-weight:600;color:#10131A}"
            . "#ps-global-toast{position:fixed;bottom:80px;left:50%;transform:translateX(-50%);opacity:0;pointer-events:none}"
            . "@media(max-width:960px){.ps-single-product-wrapper{padding:14px 16px 72px}.ps-gitem{border-radius:14px}.ps-single-product-wrapper .ps-single-title{font-size:24px}.ps-cta-primary{width:100%;flex:1 1 100%;min-width:0}.ps-cta-wa{flex:1 1 auto}.ps-cta-copy{width:52px;height:52px;flex:0 0 52px}.ps-spec-row{font-size:14.5px}.ps-spec-key{width:42%}}"
            . "@media(max-width:768px){.ps-single-title{font-size:18px!important;margin-top:5px!important;margin-bottom:5px!important;line-height:1.3!important;font-weight:700}.ps-single-card{padding:10px 0!important;margin-bottom:8px!important;border-radius:0!important;box-shadow:none!important;border-bottom:1px solid #f0f0f0}.ps-single-card:last-child{border-bottom:none}.ps-single-meta-flex{margin-top:5px!important}.ps-meta-item{margin-bottom:5px!important}.ps-meta-label,.ps-meta-val,.ps-model-badge,.ps-price-amount{font-size:13px!important}.ps-price-amount{font-size:16px!important}.ps-card-title{font-size:13px!important;margin-bottom:8px!important;color:#666}.ps-specs-list{margin-top:5px!important}.ps-spec-row{padding:4px 0!important}.ps-spec-key,.ps-spec-val{font-size:13px!important}.ps-variants-grid{gap:5px!important}.ps-variant-box{padding:6px!important}.ps-variant-label,.ps-variant-val{font-size:12px!important;margin-bottom:2px!important}.ps-single-desc{font-size:13px!important;line-height:1.5!important;color:#555}.ps-single-desc p{margin-bottom:8px!important}}"
            . "</style>\n";
    }

    /**
     * v3.7.0: 非缓存 nonce 自愈端点。
     * 这里刻意不做 nonce 校验（此端点存在的意义就是修复过期 nonce）；
     * 它只返回一个匿名访客可用的公开 nonce，不泄露任何私有数据。
     */
    public function ajax_refresh_nonce()
    {
        nocache_headers();
        wp_send_json_success([
            'nonce' => wp_create_nonce('ps_gallery_nonce'),
        ]);
    }

    /**
     * Fix #23: 清除缓存的最后更新日期
     */
    public function clear_last_updated_cache()
    {
        delete_transient('ps_last_updated_date');
    }

    private function can_view_showroom_content(): bool
    {
        if (!class_exists('PS_B2B_Access_Control')) {
            return true;
        }

        return PS_B2B_Access_Control::can_view_showroom_content();
    }

    private function get_private_showroom_markup(): string
    {
        if (!class_exists('PS_B2B_Access_Control')) {
            return '<p>' . esc_html__('This showroom is currently unavailable.', 'pocket-showroom') . '</p>';
        }

        return PS_B2B_Access_Control::get_login_page_markup(true);
    }

    private function get_frontend_watermark_text(): string
    {
        $defaults = class_exists('PS_Settings') ? PS_Settings::get_defaults() : ['text' => 'Pocket Showroom'];
        return get_option('ps_enable_watermark') ? get_option('ps_watermark_text', $defaults['text']) : '';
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
            if ($show_variant !== '1') {
                continue;
            }

            $label = isset($variant['label']) ? trim((string) $variant['label']) : '';
            $value = isset($variant['value']) ? trim((string) $variant['value']) : '';
            if ($label === '' && $value === '') {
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

    /**
     * Build width, height, srcset, and sizes attributes from attachment metadata.
     */
    private function build_img_attrs($att_id, $size = 'large', $sizes_attr = '')
    {
        $att_id = (int) $att_id;
        if ($att_id <= 0) {
            return '';
        }
        $meta = wp_get_attachment_metadata($att_id);
        $src  = wp_get_attachment_image_src($att_id, $size);
        $w = 0;
        $h = 0;
        if (is_array($meta) && !empty($meta['sizes'][$size]['width']) && !empty($meta['sizes'][$size]['height'])) {
            $w = (int) $meta['sizes'][$size]['width'];
            $h = (int) $meta['sizes'][$size]['height'];
        } elseif (is_array($src) && !empty($src[1]) && !empty($src[2])) {
            $w = (int) $src[1];
            $h = (int) $src[2];
        } elseif (is_array($meta) && !empty($meta['width']) && !empty($meta['height'])) {
            $w = (int) $meta['width'];
            $h = (int) $meta['height'];
        }
        $attrs = ($w > 0 && $h > 0) ? ' width="' . $w . '" height="' . $h . '"' : '';
        $srcset = wp_get_attachment_image_srcset($att_id, $size);
        if (is_string($srcset) && $srcset !== '') {
            $sizes = $sizes_attr !== '' ? $sizes_attr : wp_get_attachment_image_sizes($att_id, $size);
            $attrs .= ' srcset="' . esc_attr($srcset) . '"';
            if (is_string($sizes) && $sizes !== '') {
                $attrs .= ' sizes="' . esc_attr($sizes) . '"';
            }
        }
        return $attrs;
    }

    /**
     * Fix #25: 抽取产品卡片 HTML 为公共方法，消除 render_gallery 和 ajax_load_more 的重复代码
     *
     * @param string $watermark_text 水印文本
     */
    private function render_card_html($watermark_text)
    {
        $thumb_id  = (int) get_post_thumbnail_id(get_the_ID());
        $thumb_url = get_the_post_thumbnail_url(get_the_ID(), 'medium');
        // v3.6.7: local placeholder (via.placeholder.com is a dead/flaky third party)
        if (!$thumb_url) {
            $thumb_url = 'data:image/svg+xml;charset=utf-8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="300" height="400"><rect width="100%" height="100%" fill="#f0f1f3"/><text x="50%" y="50%" font-family="Arial,sans-serif" font-size="20" fill="#9aa0a6" text-anchor="middle" dominant-baseline="middle">No Image</text></svg>');
        }
        $clean_card_title = $this->decode_clean_title(get_the_title());
        $model = (string) get_post_meta(get_the_ID(), '_ps_model', true);
        // v3.6.9 (2026-09-03): card body shows image + model only (client request) — title & price removed

        // Get Terms for Filter & Search
        $item_terms = get_the_terms(get_the_ID(), 'ps_category');
        $term_slugs = [];
        $term_names = [];
        if ($item_terms && !is_wp_error($item_terms)) {
            foreach ($item_terms as $t) {
                $term_slugs[] = $t->slug;
                $term_names[] = html_entity_decode((string) $t->name, ENT_QUOTES, 'UTF-8');
            }
        }
        $cat_slug = !empty($term_slugs) ? implode(' ', $term_slugs) : 'uncategorized';
        $search_parts = array_filter([$clean_card_title, $model, implode(' ', $term_names)], static function ($v) {
            return trim((string) $v) !== '';
        });
        $search_blob = implode(' ', $search_parts);
        $search_attr = function_exists('mb_strtolower') ? mb_strtolower($search_blob, 'UTF-8') : strtolower($search_blob);
        ?>
        <div class="ps-card" data-id="<?php echo get_the_ID(); ?>" data-cat="<?php echo esc_attr($cat_slug); ?>"
            data-search="<?php echo esc_attr($search_attr); ?>"
            role="button" tabindex="0" aria-label="<?php echo esc_attr(sprintf(__('View details: %s', 'pocket-showroom'), $clean_card_title)); ?>">
            <div class="ps-card-image">
                <img src="<?php echo esc_url($thumb_url); ?>" alt="<?php the_title_attribute(); ?>"<?php echo $thumb_id ? $this->build_img_attrs($thumb_id, 'medium', '(max-width:640px) 46vw, 280px') : ' width="300" height="400"'; ?> loading="lazy" decoding="async">
                <?php if ($watermark_text): ?>
                    <div class="ps-watermark"><?php echo esc_html($watermark_text); ?></div>
                <?php endif; ?>
                <button type="button" class="ps-share-btn" data-share-title="<?php echo esc_attr($clean_card_title); ?>"
                    data-share-desc="<?php echo esc_attr($model); ?>"
                    data-share-url="<?php echo esc_url(add_query_arg('pshare', '1', get_permalink())); ?>"
                    data-share-img="<?php echo esc_url($thumb_url); ?>"
                    title="<?php esc_attr_e('Share', 'pocket-showroom'); ?>">
                    <svg viewBox="0 0 24 24">
                        <path
                            d="M18 16.08c-.76 0-1.44.3-1.96.77L8.91 12.7c.05-.23.09-.46.09-.7s-.04-.47-.09-.7l7.05-4.11c.54.5 1.25.81 2.04.81 1.66 0 3-1.34 3-3s-1.34-3-3-3-3 1.34-3 3c0 .24.04.47.09.7L8.04 9.81C7.5 9.31 6.79 9 6 9c-1.66 0-3 1.34-3 3s1.34 3 3 3c.79 0 1.5-.31 2.04-.81l7.12 4.16c-.05.21-.08.43-.08.65 0 1.61 1.31 2.92 2.92 2.92s2.92-1.31 2.92-2.92-1.31-2.92-2.92-2.92z" />
                    </svg>
                </button>
                <div class="ps-card-overlay">
                    <button type="button" class="ps-view-btn"><?php _e('Quick View', 'pocket-showroom'); ?></button>
                </div>
            </div>
            <div class="ps-card-body">
                <div class="ps-card-header">
                    <span class="ps-model"><?php echo esc_html($model); ?></span>
                </div>
            </div>
        </div>
        <?php
    }

    public function render_gallery($atts)
    {
        if (!$this->can_view_showroom_content()) {
            return $this->get_private_showroom_markup();
        }

        // Multi-instance guard: warn if more than one showroom shortcode on page
        global $ps_shortcode_instance_count;
        if (!isset($ps_shortcode_instance_count)) {
            $ps_shortcode_instance_count = 0;
        }
        $ps_shortcode_instance_count++;
        
        if ($ps_shortcode_instance_count > 1) {
            return '<div class="notice notice-warning inline"><p>'
                . esc_html__('Only one [pocket_showroom] or [ps_collection] shortcode is supported per page.', 'pocket-showroom')
                . '</p></div>';
        }

        wp_enqueue_style('ps-gallery-css');
        wp_enqueue_script('ps-gallery-js');
        $this->print_bootstrap();

        $atts = shortcode_atts([
            'posts_per_page' => 20,
        ], $atts, 'pocket_showroom');

        $defaults = class_exists('PS_Settings') ? PS_Settings::get_defaults() : [];
        $watermark_text = $this->get_frontend_watermark_text();

        // Banner Config
        $banner_title = get_option('ps_banner_title', $defaults['banner_title'] ?? 'Pocket Showroom');
        $banner_desc = get_option('ps_banner_desc', $defaults['banner_desc'] ?? 'Discover our latest collection of premium furniture.');
        $banner_button_text = get_option('ps_banner_button_text', $defaults['banner_button_text'] ?? 'Explore Now');
        $banner_button_url = get_option('ps_banner_button_url', $defaults['banner_button_url'] ?? '');
        $banner_image_id = get_option('ps_banner_image_id');
        $overlay_default = (string) ($defaults['banner_overlay_color'] ?? 'rgba(0, 0, 0, 0.4)');
        $primary_default = (string) ($defaults['primary_color'] ?? '#007cba');
        $btn_text_default = (string) ($defaults['button_text_color'] ?? '#ffffff');
        $title_default = (string) ($defaults['banner_title_color'] ?? '#ffffff');
        $desc_default = (string) ($defaults['banner_desc_color'] ?? '#e0e0e0');
        $banner_overlay_color = (string) (get_option('ps_banner_overlay_color', $overlay_default) ?: $overlay_default);
        $primary_color = (string) (get_option('ps_primary_color', $primary_default) ?: $primary_default);
        $button_text_color = (string) (get_option('ps_button_text_color', $btn_text_default) ?: $btn_text_default);
        $banner_title_color = (string) (get_option('ps_banner_title_color', $title_default) ?: $title_default);
        $banner_desc_color = (string) (get_option('ps_banner_desc_color', $desc_default) ?: $desc_default);
        $primary_rgb = $this->color_to_rgb_triplet($primary_color);
        $banner_bg = '';
        if ($banner_image_id) {
            $banner_bg = wp_get_attachment_image_url($banner_image_id, 'full');
        }

        // Count published products
        $count_posts = wp_count_posts('ps_item');
        $published_count = (int) ($count_posts->publish ?? 0);

        // Fix #23: 缓存最后更新日期，避免每次页面加载都查询
        $last_updated = get_transient('ps_last_updated_date');
        if (false === $last_updated) {
            $last_post = get_posts([
                'post_type' => 'ps_item',
                'posts_per_page' => 1,
                'orderby' => 'date',
                'order' => 'DESC',
                'post_status' => 'publish'
            ]);
            $last_updated = '';
            if (!empty($last_post)) {
                $last_updated = get_the_date('F j, Y', $last_post[0]->ID);
            }
            set_transient('ps_last_updated_date', $last_updated, HOUR_IN_SECONDS);
        }

        $posts_per_page = max(1, min(100, intval($atts['posts_per_page'])));
        $args = [
            'post_type' => 'ps_item',
            'posts_per_page' => $posts_per_page,
            'post_status' => 'publish',
            'orderby' => 'date',
            'order' => 'DESC',
        ];

        $query = new WP_Query($args);
        $max_pages = $query->max_num_pages;

        // Get Categories
        $terms = get_terms([
            'taxonomy' => 'ps_category',
            'hide_empty' => false,
        ]);

        ob_start();
        ?>
        <?php
        // Fix #26: CSS 变量改用 wp_add_inline_style 注入，避免内联 <style> 标签
        $card_ratio = (string) (get_option('ps_card_aspect_ratio', '3/4') ?: '3/4');
        // 安全校验：只允许合法的比例值
        $allowed_ratios = ['1/1', '3/4', '4/3', '16/9', '9/16', 'auto'];
        if (!in_array($card_ratio, $allowed_ratios, true)) {
            $card_ratio = '3/4';
        }
        $ratio_css = ($card_ratio === 'auto') ? 'auto' : $card_ratio;

        $banner_cta_scale = (string) (get_option('ps_banner_cta_scale', '1') ?: '1');
        $banner_share_scale = (string) (get_option('ps_banner_share_scale', '1') ?: '1');

        $inline_css = sprintf(
            ':root { --ps-primary-color: %s; --ps-primary-rgb: %s; --ps-button-text-color: %s; --ps-title-color: %s; --ps-desc-color: %s; --ps-cta-scale: %s; --ps-share-scale: %s; } .ps-card-image { --ps-card-ratio: %s; } .ps-banner{position:relative;overflow:hidden} .ps-banner-bg{position:absolute;inset:0;width:100%%;height:100%%;object-fit:cover;object-position:center;z-index:0;pointer-events:none}',
            esc_attr($primary_color),
            esc_attr($primary_rgb),
            esc_attr($button_text_color),
            esc_attr($banner_title_color),
            esc_attr($banner_desc_color),
            esc_attr($banner_cta_scale),
            esc_attr($banner_share_scale),
            esc_attr($ratio_css)
        );
        wp_add_inline_style('ps-gallery-css', $inline_css);
        ?>

        <!-- Banner Section -->
        <?php
        $banner_dims = ($banner_image_id && ($bsrc = wp_get_attachment_image_src($banner_image_id, 'full')) && !empty($bsrc[1]) && !empty($bsrc[2]))
            ? ' width="' . (int) $bsrc[1] . '" height="' . (int) $bsrc[2] . '"'
            : ' width="1920" height="1080"';
        ?>
        <div class="ps-banner" style="background-color:#222;">
            <?php if ($banner_bg): ?>
                <img class="ps-banner-bg" src="<?php echo esc_url($banner_bg); ?>" alt="" aria-hidden="true"<?php echo $banner_dims; ?> loading="eager" decoding="sync" fetchpriority="high">
            <?php endif; ?>
            <div class="ps-banner-overlay" style="background-color: <?php echo esc_attr($banner_overlay_color); ?>;"></div>
            <div class="ps-banner-content">
                <h1><?php echo esc_html($banner_title); ?></h1>
                <div class="ps-banner-desc" style="max-width:900px; margin:0 auto; text-align:center;">
                    <?php echo nl2br(esc_html($banner_desc)); ?>
                </div>
                <div class="ps-banner-buttons"
                    style="margin-top:45px; display:flex; align-items:center; justify-content:center; gap:20px; flex-wrap:wrap;">
                    <?php if ($banner_button_text): ?>
                        <a href="<?php echo esc_url($banner_button_url); ?>" class="ps-banner-cta-btn"
                            style="display:inline-flex; align-items:center; justify-content:center; background-color:<?php echo esc_attr($primary_color); ?>; color:<?php echo esc_attr($button_text_color); ?>; border-radius:4px; font-weight:600; text-decoration:none; transition:opacity 0.3s;"><?php echo esc_html($banner_button_text); ?></a>
                    <?php endif; ?>

                    <?php
                    // 优先使用干净的页面固定链接，避免把 ?cb= / ?utm_* 带进分享 URL
                    $current_url = is_singular() ? get_permalink(get_queried_object_id()) : get_permalink();
                    if (!$current_url) {
                        $current_url = home_url(add_query_arg(null, null));
                    }
                    $share_url = add_query_arg('pshare', '1', $current_url);
                    ?>
                    <button type="button" class="ps-banner-share-btn" data-share-title="<?php echo esc_attr($banner_title); ?>"
                        data-share-desc="<?php echo esc_attr($banner_desc); ?>"
                        data-share-url="<?php echo esc_url($share_url); ?>"
                        data-share-img="<?php echo $banner_bg ? esc_url($banner_bg) : ''; ?>">
                        <svg viewBox="0 0 24 24">
                            <path
                                d="M18 16.08c-.76 0-1.44.3-1.96.77L8.91 12.7c.05-.23.09-.46.09-.7s-.04-.47-.09-.7l7.05-4.11c.54.5 1.25.81 2.04.81 1.66 0 3-1.34 3-3s-1.34-3-3-3-3 1.34-3 3c0 .24.04.47.09.7L8.04 9.81C7.5 9.31 6.79 9 6 9c-1.66 0-3 1.34-3 3s1.34 3 3 3c.79 0 1.5-.31 2.04-.81l7.12 4.16c-.05.21-.08.43-.08.65 0 1.61 1.31 2.92 2.92 2.92s2.92-1.31 2.92-2.92-1.31-2.92-2.92-2.92z" />
                        </svg>
                        Share
                    </button>
                </div> <!-- End Buttons -->

                <!-- Mobile Only Product Count (Inside content flow) -->
                <div class="ps-product-count ps-product-count-mobile">
                    <div class="ps-count-inner">
                        <span class="ps-count-number"><?php echo intval($published_count); ?></span>
                        <span class="ps-count-label"><?php _e('Products Ready', 'pocket-showroom'); ?></span>
                    </div>
                    <?php if ($last_updated): ?>
                        <div class="ps-last-updated">
                            <?php printf(__('Updated: %s', 'pocket-showroom'), $last_updated); ?>
                        </div>
                    <?php endif; ?>
                </div>

            </div>

            <!-- Desktop Only Product Count (Absolute positioned) -->
            <div class="ps-product-count ps-product-count-desktop">
                <div class="ps-count-inner">
                    <span class="ps-count-number"><?php echo intval($published_count); ?></span>
                    <span class="ps-count-label"><?php _e('Products Ready', 'pocket-showroom'); ?></span>
                </div>
                <?php if ($last_updated): ?>
                    <div class="ps-last-updated">
                        <?php printf(__('Updated: %s', 'pocket-showroom'), $last_updated); ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="ps-gallery-container" data-category="all" data-per-page="<?php echo esc_attr((string) $posts_per_page); ?>"<?php echo $this->config_attr(); ?>>
            <!-- Filter Bar -->
            <div class="ps-gallery-filters">
                <!-- Placing search top helps it act as a primary action on mobile -->
                <input type="text" id="ps-search" placeholder="<?php _e('Search products...', 'pocket-showroom'); ?>">

                <?php if (!empty($terms) && !is_wp_error($terms)): ?>
                    <div class="ps-filter-buttons-wrapper">
                        <div class="ps-filter-buttons">
                            <button type="button" class="ps-filter-btn active" data-cat="all"><?php _e('All', 'pocket-showroom'); ?></button>
                            <?php foreach ($terms as $term): ?>
                                <button type="button" class="ps-filter-btn"
                                    data-cat="<?php echo esc_attr($term->slug); ?>"><?php echo esc_html($term->name); ?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Grid -->
            <div class="ps-gallery-grid">
                        <?php if ($query->have_posts()): ?>
                            <?php while ($query->have_posts()):
                                $query->the_post();
                                $this->render_card_html($watermark_text);
                            endwhile; ?>
                        <?php else: ?>
                            <p><?php _e('No items found.', 'pocket-showroom'); ?></p>
                        <?php endif;
                        wp_reset_postdata(); ?>
            </div>

            <!-- Load More Button (Fix #10; 始终渲染容器以便分类筛选后分页切换，单页默认隐藏) -->
            <div class="ps-load-more-wrap" id="ps-load-more-wrap" data-page="1" data-max="<?php echo esc_attr((string) $max_pages); ?>"
                data-per-page="<?php echo esc_attr((string) $posts_per_page); ?>" data-category="all"<?php echo $max_pages > 1 ? '' : ' style="display:none;"'; ?>>
                <button type="button" class="ps-load-more-btn" id="ps-load-more-btn">
                    <?php _e('Load More', 'pocket-showroom'); ?>
                </button>
            </div>

            <!-- Modal -->
            <div id="ps-modal" class="ps-modal" role="dialog" aria-modal="true" aria-label="<?php echo esc_attr__('Product Details', 'pocket-showroom'); ?>">
                <div class="ps-modal-content">
                    <span class="ps-close" role="button" tabindex="0" aria-label="<?php echo esc_attr__('Close', 'pocket-showroom'); ?>">&times;</span>
                    <div id="ps-modal-body">
                        <div class="ps-loader"><?php _e('Loading...', 'pocket-showroom'); ?></div>
                    </div>
                </div>
            </div>

            <!-- Share Sheet -->
            <div class="ps-share-sheet-overlay" id="ps-share-sheet-overlay">
                <div class="ps-share-sheet">
                    <div class="ps-share-sheet-header">
                        <h4>Share</h4>
                        <button type="button" class="ps-share-sheet-close" id="ps-share-sheet-close" aria-label="<?php echo esc_attr__('Close', 'pocket-showroom'); ?>">&times;</button>
                    </div>
                    <div class="ps-share-preview">
                        <img class="ps-share-preview-img" id="ps-share-preview-img" src="" alt="" width="56" height="56">
                        <div class="ps-share-preview-info">
                            <div class="ps-share-preview-title" id="ps-share-preview-title"></div>
                            <div class="ps-share-preview-desc" id="ps-share-preview-desc"></div>
                        </div>
                    </div>
                    <div class="ps-share-options">
                        <button type="button" class="ps-share-option" id="ps-share-whatsapp">
                            <span class="ps-share-option-icon ps-wa-icon">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z" />
                                </svg>
                            </span>
                            <span class="ps-share-option-label">WhatsApp</span>
                        </button>
                        <button type="button" class="ps-share-option" id="ps-share-wechat">
                            <span class="ps-share-option-icon ps-wc-icon">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M8.691 2.188C3.891 2.188 0 5.476 0 9.53c0 2.212 1.17 4.203 3.002 5.55a.59.59 0 01.213.665l-.39 1.48c-.019.07-.048.141-.048.213 0 .163.13.295.29.295a.326.326 0 00.167-.054l1.903-1.114a.864.864 0 01.717-.098 10.16 10.16 0 002.837.403c.276 0 .543-.027.811-.05a6.266 6.266 0 01-.246-1.732c0-3.684 3.382-6.672 7.558-6.672.189 0 .37.017.555.028C16.727 4.842 13.073 2.188 8.691 2.188zm-2.27 3.766a1.113 1.113 0 110 2.226 1.113 1.113 0 010-2.226zm4.572 0a1.113 1.113 0 110 2.226 1.113 1.113 0 010-2.226zm5.322 3.87c-3.668 0-6.644 2.535-6.644 5.66 0 3.126 2.976 5.66 6.644 5.66.836 0 1.635-.145 2.373-.409a.696.696 0 01.58.083l1.546.917a.27.27 0 00.139.045c.13 0 .235-.108.235-.24 0-.06-.023-.116-.039-.173l-.317-1.204a.475.475 0 01.168-.534C21.413 18.584 22.36 16.922 22.36 15.084c0-3.125-2.977-5.66-6.645-5.66zm-2.376 3.255a.93.93 0 110 1.86.93.93 0 010-1.86zm4.752 0a.93.93 0 110 1.86.93.93 0 010-1.86z" />
                                </svg>
                            </span>
                            <span class="ps-share-option-label">WeChat</span>
                        </button>
                        <button type="button" class="ps-share-option" id="ps-share-copy">
                            <span class="ps-share-option-icon ps-copy-icon">
                                <svg viewBox="0 0 24 24">
                                    <path
                                        d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z" />
                                </svg>
                            </span>
                            <span class="ps-share-option-label">Copy Link</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- WeChat QR Modal -->
            <div class="ps-qr-modal-overlay" id="ps-qr-overlay">
                <div class="ps-qr-modal">
                    <h4>WeChat Share</h4>
                    <p>Scan QR code or copy link to share in WeChat</p>
                    <img id="ps-qr-image" src="" alt="QR Code" width="200" height="200">
                    <div class="ps-qr-copy-url">
                        <input type="text" id="ps-qr-url-input" readonly>
                        <button type="button" class="ps-qr-copy-btn" id="ps-qr-copy-btn">Copy</button>
                    </div>
                    <button type="button" class="ps-qr-close" id="ps-qr-close">Close</button>
                </div>
            </div>

            <!-- Toast -->
            <div class="ps-toast" id="ps-toast">Link copied!</div>

        </div>
        <?php
        return ob_get_clean();
    }

    public function render_collection($atts)
    {
        if (!$this->can_view_showroom_content()) {
            return $this->get_private_showroom_markup();
        }

        wp_enqueue_style('ps-gallery-css');
        wp_enqueue_script('ps-gallery-js');
        $this->print_bootstrap();

        $atts = shortcode_atts([
            'category'      => '',
            'posts_per_page' => 20,
        ], $atts, 'ps_collection');

        $category_slug = sanitize_text_field($atts['category']);

        if (empty($category_slug)) {
            $queried = get_queried_object();

            if ($queried instanceof WP_Term && $queried->taxonomy === 'ps_category') {
                $category_slug = $queried->slug;
            } elseif ($queried instanceof WP_Post && $queried->post_type === 'page') {
                $candidate = $queried->post_name;
                $term_check = get_term_by('slug', $candidate, 'ps_category');
                if ($term_check) {
                    $category_slug = $candidate;
                } else {
                    return '<p>' . sprintf(
                        esc_html__('Page slug "%s" does not match any ps_category. Please ensure the page slug equals the target collection slug.', 'pocket-showroom'),
                        esc_html($candidate)
                    ) . '</p>';
                }
            }
        }

        if (empty($category_slug)) {
            return '<p>' . esc_html__('Collection not found.', 'pocket-showroom') . '</p>';
        }

        $term = get_term_by('slug', $category_slug, 'ps_category');
        if (!$term || is_wp_error($term)) {
            return '<p>' . esc_html__('Collection not found.', 'pocket-showroom') . '</p>';
        }

        // Multi-instance guard: warn if more than one ps_collection on page
        static $instance_count = 0;
        // Share static variable with render_gallery to prevent cross-shortcode conflicts
        global $ps_shortcode_instance_count;
        if (!isset($ps_shortcode_instance_count)) {
            $ps_shortcode_instance_count = 0;
        }
        $ps_shortcode_instance_count++;
        
        if ($ps_shortcode_instance_count > 1) {
            return '<div class="notice notice-warning inline"><p>'
                . esc_html__('Only one [pocket_showroom] or [ps_collection] shortcode is supported per page.', 'pocket-showroom')
                . '</p></div>';
        }

        $watermark_text = $this->get_frontend_watermark_text();
        $posts_per_page = max(1, min(100, intval($atts['posts_per_page'])));

        // CSS variables (same pattern as render_gallery)
        $card_ratio = (string) (get_option('ps_card_aspect_ratio', '3/4') ?: '3/4');
        $allowed_ratios = ['1/1', '3/4', '4/3', '16/9', '9/16', 'auto'];
        if (!in_array($card_ratio, $allowed_ratios, true)) {
            $card_ratio = '3/4';
        }
        $ratio_css = ($card_ratio === 'auto') ? 'auto' : $card_ratio;

        $defaults = class_exists('PS_Settings') ? PS_Settings::get_defaults() : [];
        $primary_default = (string) ($defaults['primary_color'] ?? '#007cba');
        $btn_text_default = (string) ($defaults['button_text_color'] ?? '#ffffff');
        $title_default = (string) ($defaults['banner_title_color'] ?? '#ffffff');
        $desc_default = (string) ($defaults['banner_desc_color'] ?? '#e0e0e0');
        $primary_color = (string) (get_option('ps_primary_color', $primary_default) ?: $primary_default);
        $button_text_color = (string) (get_option('ps_button_text_color', $btn_text_default) ?: $btn_text_default);
        $banner_title_color = (string) (get_option('ps_banner_title_color', $title_default) ?: $title_default);
        $banner_desc_color = (string) (get_option('ps_banner_desc_color', $desc_default) ?: $desc_default);
        $banner_cta_scale = (string) (get_option('ps_banner_cta_scale', $defaults['banner_cta_scale'] ?? '1') ?: '1');
        $banner_share_scale = (string) (get_option('ps_banner_share_scale', $defaults['banner_share_scale'] ?? '1') ?: '1');
        $primary_rgb = $this->color_to_rgb_triplet($primary_color);

        $inline_css = sprintf(
            ':root { --ps-primary-color: %s; --ps-primary-rgb: %s; --ps-button-text-color: %s; --ps-title-color: %s; --ps-desc-color: %s; --ps-cta-scale: %s; --ps-share-scale: %s; } .ps-card-image { --ps-card-ratio: %s; } .ps-banner{position:relative;overflow:hidden} .ps-banner-bg{position:absolute;inset:0;width:100%%;height:100%%;object-fit:cover;object-position:center;z-index:0;pointer-events:none}',
            esc_attr($primary_color),
            esc_attr($primary_rgb),
            esc_attr($button_text_color),
            esc_attr($banner_title_color),
            esc_attr($banner_desc_color),
            esc_attr($banner_cta_scale),
            esc_attr($banner_share_scale),
            esc_attr($ratio_css)
        );
        wp_add_inline_style('ps-gallery-css', $inline_css);

        // WP_Query with category scope (include children)
        $args = [
            'post_type'      => 'ps_item',
            'posts_per_page' => $posts_per_page,
            'post_status'    => 'publish',
            'orderby'        => 'date',
            'order'          => 'DESC',
            'tax_query'      => [
                [
                    'taxonomy'  => 'ps_category',
                    'field'     => 'term_id',
                    'terms'     => $term->term_id,
                    'include_children' => true,
                ],
            ],
        ];

        $query = new WP_Query($args);
        $max_pages = $query->max_num_pages;

        // Get direct child terms for filter
        $child_terms = get_terms([
            'taxonomy'   => 'ps_category',
            'parent'     => $term->term_id,
            'hide_empty' => false,
        ]);

        ob_start();
        ?>
        <div class="ps-gallery-container" data-category="<?php echo esc_attr($category_slug); ?>" data-per-page="<?php echo esc_attr((string) $posts_per_page); ?>"<?php echo $this->config_attr(); ?>>
            <!-- Filter Bar -->
            <div class="ps-gallery-filters">
                <input type="text" id="ps-search" placeholder="<?php echo esc_attr__('Search products...', 'pocket-showroom'); ?>">

                <?php if (!empty($child_terms) && !is_wp_error($child_terms)): ?>
                    <div class="ps-filter-buttons-wrapper">
                        <div class="ps-filter-buttons">
                            <button type="button" class="ps-filter-btn active" data-cat="all"><?php echo esc_html__('All', 'pocket-showroom'); ?></button>
                            <?php foreach ($child_terms as $child): ?>
                                <button type="button" class="ps-filter-btn"
                                    data-cat="<?php echo esc_attr($child->slug); ?>"><?php echo esc_html($child->name); ?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Grid -->
            <div class="ps-gallery-grid">
                <?php if ($query->have_posts()): ?>
                    <?php while ($query->have_posts()):
                        $query->the_post();
                        $this->render_card_html($watermark_text);
                    endwhile; ?>
                <?php else: ?>
                    <p><?php echo esc_html__('No items found.', 'pocket-showroom'); ?></p>
                <?php endif;
                wp_reset_postdata(); ?>
            </div>

            <div class="ps-load-more-wrap" id="ps-load-more-wrap"
                data-page="1"
                data-max="<?php echo esc_attr((string) $max_pages); ?>"
                data-per-page="<?php echo esc_attr((string) $posts_per_page); ?>"
                data-category="<?php echo esc_attr($category_slug); ?>"<?php echo $max_pages > 1 ? '' : ' style="display:none;"'; ?>>
                <button type="button" class="ps-load-more-btn" id="ps-load-more-btn">
                    <?php echo esc_html__('Load More', 'pocket-showroom'); ?>
                </button>
            </div>

            <!-- Modal -->
            <div id="ps-modal" class="ps-modal" role="dialog" aria-modal="true" aria-label="<?php echo esc_attr__('Product Details', 'pocket-showroom'); ?>">
                <div class="ps-modal-content">
                    <span class="ps-close" role="button" tabindex="0" aria-label="<?php echo esc_attr__('Close', 'pocket-showroom'); ?>">&times;</span>
                    <div id="ps-modal-body">
                        <div class="ps-loader"><?php echo esc_html__('Loading...', 'pocket-showroom'); ?></div>
                    </div>
                </div>
            </div>

            <!-- Share Sheet -->
            <div class="ps-share-sheet-overlay" id="ps-share-sheet-overlay">
                <div class="ps-share-sheet">
                    <div class="ps-share-sheet-header">
                        <h4>Share</h4>
                        <button type="button" class="ps-share-sheet-close" id="ps-share-sheet-close" aria-label="<?php echo esc_attr__('Close', 'pocket-showroom'); ?>">&times;</button>
                    </div>
                    <div class="ps-share-preview">
                        <img class="ps-share-preview-img" id="ps-share-preview-img" src="" alt="" width="56" height="56">
                        <div class="ps-share-preview-info">
                            <div class="ps-share-preview-title" id="ps-share-preview-title"></div>
                            <div class="ps-share-preview-desc" id="ps-share-preview-desc"></div>
                        </div>
                    </div>
                    <div class="ps-share-options">
                        <button type="button" class="ps-share-option" id="ps-share-whatsapp">
                            <span class="ps-share-option-icon ps-wa-icon">
                                <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/></svg>
                            </span>
                            <span class="ps-share-option-label">WhatsApp</span>
                        </button>
                        <button type="button" class="ps-share-option" id="ps-share-wechat">
                            <span class="ps-share-option-icon ps-wc-icon">
                                <svg viewBox="0 0 24 24"><path d="M8.691 2.188C3.891 2.188 0 5.476 0 9.53c0 2.212 1.17 4.203 3.002 5.55a.59.59 0 01.213.665l-.39 1.48c-.019.07-.048.141-.048.213 0 .163.13.295.29.295a.326.326 0 00.167-.054l1.903-1.114a.864.864 0 01.717-.098 10.16 10.16 0 002.837.403c.276 0 .543-.027.811-.05a6.266 6.266 0 01-.246-1.732c0-3.684 3.382-6.672 7.558-6.672.189 0 .37.017.555.028C16.727 4.842 13.073 2.188 8.691 2.188zm-2.27 3.766a1.113 1.113 0 110 2.226 1.113 1.113 0 010-2.226zm4.572 0a1.113 1.113 0 110 2.226 1.113 1.113 0 010-2.226zm5.322 3.87c-3.668 0-6.644 2.535-6.644 5.66 0 3.126 2.976 5.66 6.644 5.66.836 0 1.635-.145 2.373-.409a.696.696 0 01.58.083l1.546.917a.27.27 0 00.139.045c.13 0 .235-.108.235-.24 0-.06-.023-.116-.039-.173l-.317-1.204a.475.475 0 01.168-.534C21.413 18.584 22.36 16.922 22.36 15.084c0-3.125-2.977-5.66-6.645-5.66zm-2.376 3.255a.93.93 0 110 1.86.93.93 0 010-1.86zm4.752 0a.93.93 0 110 1.86.93.93 0 010-1.86z"/></svg>
                            </span>
                            <span class="ps-share-option-label">WeChat</span>
                        </button>
                        <button type="button" class="ps-share-option" id="ps-share-copy">
                            <span class="ps-share-option-icon ps-copy-icon">
                                <svg viewBox="0 0 24 24"><path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/></svg>
                            </span>
                            <span class="ps-share-option-label">Copy Link</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- WeChat QR Modal -->
            <div class="ps-qr-modal-overlay" id="ps-qr-overlay">
                <div class="ps-qr-modal">
                    <h4>WeChat Share</h4>
                    <p>Scan QR code or copy link to share in WeChat</p>
                    <img id="ps-qr-image" src="" alt="QR Code" width="200" height="200">
                    <div class="ps-qr-copy-url">
                        <input type="text" id="ps-qr-url-input" readonly>
                        <button type="button" class="ps-qr-copy-btn" id="ps-qr-copy-btn">Copy</button>
                    </div>
                    <button type="button" class="ps-qr-close" id="ps-qr-close">Close</button>
                </div>
            </div>

            <!-- Toast -->
            <div class="ps-toast" id="ps-toast">Link copied!</div>

        </div>
        <?php
        return ob_get_clean();
    }

    public function ajax_get_product_modal()
    {
        check_ajax_referer('ps_gallery_nonce', 'nonce');

        if (!$this->can_view_showroom_content()) {
            echo '<p>' . esc_html__('Private showroom. Please log in to continue.', 'pocket-showroom') . '</p>';
            wp_die();
        }

        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        
        global $post;
        $post = get_post($post_id);

        // Validate post exists, is correct type and is published
        if (!$post || $post->post_type !== 'ps_item' || $post->post_status !== 'publish') {
            echo '<p>' . esc_html__('Product not found.', 'pocket-showroom') . '</p>';
            wp_die();
        }

        $watermark_text = $this->get_frontend_watermark_text();

        // Get Gallery Images
        $gallery_ids = $this->get_gallery_attachment_ids($post_id);
        $images_html = '';

        $wrap_img = function ($img_tag) use ($watermark_text) {
            if ($watermark_text) {
                return '<div class="ps-modal-img-wrapper">' . $img_tag . '<div class="ps-watermark">' . esc_html($watermark_text) . '</div></div>';
            }
            return '<div class="ps-modal-img-wrapper">' . $img_tag . '</div>';
        };

        $clean_modal_title = $this->decode_clean_title(get_the_title($post_id));

        if (!empty($gallery_ids)) {
            $ps_modal_idx = 0;
            foreach ($gallery_ids as $id) {
                $img_url = wp_get_attachment_image_url($id, 'large');
                if ($img_url) {
                    $ps_modal_alt = trim((string) get_post_meta($id, '_wp_attachment_image_alt', true));
                    if ($ps_modal_alt === '') {
                        $ps_modal_alt = $clean_modal_title . ($ps_modal_idx > 0 ? ' - ' . ($ps_modal_idx + 1) : '');
                    }
                    $img_tag = '<img src="' . esc_url($img_url) . '" class="ps-modal-img" alt="' . esc_attr($ps_modal_alt) . '" loading="lazy">';
                    $images_html .= $wrap_img($img_tag);
                }
                $ps_modal_idx++;
            }
        } else {
            $thumb = get_the_post_thumbnail_url($post_id, 'large');
            if ($thumb) {
                $img_tag = '<img src="' . esc_url($thumb) . '" class="ps-modal-img" alt="' . esc_attr($clean_modal_title) . '">';
                $images_html = $wrap_img($img_tag);
            }
        }

        // Meta
        $model = get_post_meta($post_id, '_ps_model', true);
        $material = get_post_meta($post_id, '_ps_material', true);
        $moq = get_post_meta($post_id, '_ps_moq', true);
        $loading = get_post_meta($post_id, '_ps_loading', true);
        $lead_time = get_post_meta($post_id, '_ps_lead_time', true);
        $price = get_post_meta($post_id, '_ps_list_price', true);

        // Visibility Toggles
        $show_model = $this->get_toggle_meta($post_id, '_ps_show_model');
        $show_list_price = $this->get_toggle_meta($post_id, '_ps_show_list_price');
        $show_material = $this->get_toggle_meta($post_id, '_ps_show_material');
        $show_moq = $this->get_toggle_meta($post_id, '_ps_show_moq');
        $show_loading = $this->get_toggle_meta($post_id, '_ps_show_loading');
        $show_lead_time = $this->get_toggle_meta($post_id, '_ps_show_lead_time');

        // Variants
        $variants = $this->get_visible_size_variants($post_id);

        // Dynamic Specs (Custom Fields)
        $dynamic_specs = $this->get_visible_dynamic_specs($post_id);

        $has_specs = ($show_material === '1' && !empty($material))
            || ($show_moq === '1' && !empty($moq))
            || ($show_loading === '1' && !empty($loading))
            || ($show_lead_time === '1' && !empty($lead_time))
            || !empty($dynamic_specs);

        $modal_share_url = add_query_arg('pshare', '1', get_permalink($post_id));
        ?>
        <div class="ps-modal-layout">
            <div class="ps-modal-gallery">
                <?php echo $images_html; ?>
            </div>
            <div class="ps-modal-info ps-single-content">
                <!-- 卡片 1: 基础信息 -->
                <div class="ps-single-card ps-card-highlight">
                    <h2 class="ps-single-title"><?php echo esc_html($clean_modal_title); ?></h2>

                    <div class="ps-single-meta-flex">
                        <?php if ($show_model === '1' && $model): ?>
                            <div class="ps-meta-item">
                                <span class="ps-meta-label">Model</span>
                                <span class="ps-meta-val ps-model-badge"><?php echo esc_html($model); ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($show_list_price === '1' && $price): ?>
                            <div class="ps-meta-item ps-price-flag">
                                <span class="ps-meta-label">Price</span>
                                <span class="ps-meta-val ps-price-amount"><?php echo esc_html($price); ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- 卡片 2: 规格参数列表（无可见参数时不输出空卡片） -->
                <?php if ($has_specs): ?>
                <div class="ps-single-card">
                    <h3 class="ps-card-title">Specifications</h3>
                    <div class="ps-specs-list">
                        <?php if ($show_material === '1' && $material): ?>
                            <div class="ps-spec-row">
                                <span class="ps-spec-key">Material</span>
                                <span class="ps-spec-val"><?php echo esc_html($material); ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($show_moq === '1' && $moq): ?>
                            <div class="ps-spec-row">
                                <span class="ps-spec-key">MOQ</span>
                                <span class="ps-spec-val"><?php echo esc_html($moq); ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($show_loading === '1' && $loading): ?>
                            <div class="ps-spec-row">
                                <span class="ps-spec-key">40HQ Loading</span>
                                <span class="ps-spec-val"><?php echo esc_html($loading); ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($show_lead_time === '1' && $lead_time): ?>
                            <div class="ps-spec-row">
                                <span class="ps-spec-key">Lead Time</span>
                                <span class="ps-spec-val"><?php echo esc_html($lead_time); ?></span>
                            </div>
                        <?php endif; ?>

                        <!-- 动态参数 -->
                        <?php if (!empty($dynamic_specs)): ?>
                            <?php foreach ($dynamic_specs as $spec): ?>
                                <div class="ps-spec-row">
                                    <span class="ps-spec-key"><?php echo esc_html($spec['key']); ?></span>
                                    <span class="ps-spec-val"><?php echo esc_html($spec['val']); ?></span>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- 卡片 3: 可选尺寸 (如果有) -->
                <?php if (!empty($variants)): ?>
                    <div class="ps-single-card">
                        <h3 class="ps-card-title">Available Sizes</h3>
                        <div class="ps-variants-grid">
                            <?php foreach ($variants as $v): ?>
                                <div class="ps-variant-box">
                                    <div class="ps-variant-label"><?php echo esc_html($v['label']); ?></div>
                                    <div class="ps-variant-val"><?php echo esc_html($v['value']); ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- 卡片 4: 产品详情/描述 -->
                <?php if (trim($post->post_content)): ?>
                    <div class="ps-single-card ps-desc-card">
                        <h3 class="ps-card-title">Details</h3>
                        <div class="ps-single-desc">
                            <?php echo wp_kses_post(wpautop($post->post_content)); ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php do_action('ps_frontend_after_add_to_cart'); ?>

                <!-- Share Buttons in Modal (事件委托，无内联 onclick) -->
                <div class="ps-modal-share-row">
                    <button type="button" class="ps-modal-share-btn ps-whatsapp"
                        data-share-action="whatsapp"
                        data-share-title="<?php echo esc_attr($clean_modal_title); ?>"
                        data-share-url="<?php echo esc_url($modal_share_url); ?>">
                        <svg viewBox="0 0 24 24" fill="currentColor">
                            <path
                                d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z" />
                        </svg>
                        WhatsApp
                    </button>
                    <button type="button" class="ps-modal-share-btn ps-wechat"
                        data-share-action="wechat"
                        data-share-url="<?php echo esc_url($modal_share_url); ?>">
                        <svg viewBox="0 0 24 24" fill="currentColor">
                            <path
                                d="M8.691 2.188C3.891 2.188 0 5.476 0 9.53c0 2.212 1.17 4.203 3.002 5.55a.59.59 0 01.213.665l-.39 1.48c-.019.07-.048.141-.048.213 0 .163.13.295.29.295a.326.326 0 00.167-.054l1.903-1.114a.864.864 0 01.717-.098 10.16 10.16 0 002.837.403c.276 0 .543-.027.811-.05a6.266 6.266 0 01-.246-1.732c0-3.684 3.382-6.672 7.558-6.672.189 0 .37.017.555.028C16.727 4.842 13.073 2.188 8.691 2.188zm-2.27 3.766a1.113 1.113 0 110 2.226 1.113 1.113 0 010-2.226zm4.572 0a1.113 1.113 0 110 2.226 1.113 1.113 0 010-2.226zm5.322 3.87c-3.668 0-6.644 2.535-6.644 5.66 0 3.126 2.976 5.66 6.644 5.66.836 0 1.635-.145 2.373-.409a.696.696 0 01.58.083l1.546.917a.27.27 0 00.139.045c.13 0 .235-.108.235-.24 0-.06-.023-.116-.039-.173l-.317-1.204a.475.475 0 01.168-.534C21.413 18.584 22.36 16.922 22.36 15.084c0-3.125-2.977-5.66-6.645-5.66zm-2.376 3.255a.93.93 0 110 1.86.93.93 0 010-1.86zm4.752 0a.93.93 0 110 1.86.93.93 0 010-1.86z" />
                        </svg>
                        WeChat
                    </button>
                </div>
            </div>
        </div>
        <?php
        wp_die();
    }

    /**
     * Fix #10: Load More AJAX handler — 返回下一页产品卡片 HTML
     */
    public function ajax_load_more()
    {
        check_ajax_referer('ps_gallery_nonce', 'nonce');

        if (!$this->can_view_showroom_content()) {
            wp_send_json_error([
                'message' => __('Private showroom. Please log in to continue.', 'pocket-showroom'),
            ], 403);
        }

        $page = max(1, isset($_POST['page']) ? absint($_POST['page']) : 1);
        $per_page = isset($_POST['per_page']) ? max(1, min(100, absint($_POST['per_page']))) : 20;
        $category = isset($_POST['category']) ? sanitize_text_field(wp_unslash($_POST['category'])) : 'all';

        $args = [
            'post_type' => 'ps_item',
            'posts_per_page' => $per_page,
            'paged' => $page,
            'post_status' => 'publish',
            'orderby' => 'date',
            'order' => 'DESC',
        ];

        if ($category !== 'all' && !empty($category)) {
            // v3.6.7: resolve slug to term_id + include children so AJAX pages match
            // the initial [ps_collection] render (which uses term_id + include_children).
            $cat_term = get_term_by('slug', $category, 'ps_category');
            if ($cat_term && !is_wp_error($cat_term)) {
                $args['tax_query'] = [
                    [
                        'taxonomy'        => 'ps_category',
                        'field'           => 'term_id',
                        'terms'           => (int) $cat_term->term_id,
                        'include_children'=> true,
                    ],
                ];
            } else {
                $args['tax_query'] = [
                    [
                        'taxonomy' => 'ps_category',
                        'field'    => 'slug',
                        'terms'    => $category,
                    ],
                ];
            }
        }

        $query = new WP_Query($args);
        $max_pages = $query->max_num_pages;
        $watermark_text = $this->get_frontend_watermark_text();

        ob_start();
        if ($query->have_posts()) {
            while ($query->have_posts()) {
                $query->the_post();
                $this->render_card_html($watermark_text);
            }
        }
        wp_reset_postdata();
        $html = ob_get_clean();

        wp_send_json_success([
            'html' => $html,
            'max_pages' => $max_pages
        ]);
    }

    /**
     * Fix #27: 使用 body class 限定 CSS 作用域，避免全局选择器冲突
     * 兼容 Top 20+ WordPress 主题的 header / footer / sidebar 选择器
     */
    public function maybe_hide_layout_elements()
    {
        if (isset($_GET['pshare']) && sanitize_text_field(wp_unslash($_GET['pshare'])) === '1') {
            ?>
            <style>
                /* --- 通用 HTML5 / 常见 class --- */
                body.ps-share-mode header,
                body.ps-share-mode footer,
                body.ps-share-mode .site-header,
                body.ps-share-mode .site-footer,
                body.ps-share-mode #masthead,
                body.ps-share-mode #colophon,
                body.ps-share-mode .sidebar,
                body.ps-share-mode #secondary,
                body.ps-share-mode .widget-area,
                body.ps-share-mode nav.main-navigation,
                /* --- Elementor / Hello Elementor --- */
                body.ps-share-mode .elementor-location-header,
                body.ps-share-mode .elementor-location-footer,
                body.ps-share-mode [data-elementor-type="header"],
                body.ps-share-mode [data-elementor-type="footer"],
                /* --- Divi --- */
                body.ps-share-mode #main-header,
                body.ps-share-mode #main-footer,
                body.ps-share-mode #top-header,
                body.ps-share-mode .et-l--header,
                body.ps-share-mode .et-l--footer,
                body.ps-share-mode #et-footer-nav,
                /* --- Avada --- */
                body.ps-share-mode .fusion-header-wrapper,
                body.ps-share-mode .fusion-footer,
                body.ps-share-mode .fusion-footer-widget-area,
                body.ps-share-mode .fusion-sliding-bar-wrapper,
                /* --- Astra --- */
                body.ps-share-mode .ast-above-header,
                body.ps-share-mode .ast-below-header,
                body.ps-share-mode .main-header-bar-wrap,
                body.ps-share-mode .ast-footer-overlay,
                body.ps-share-mode .site-below-footer-wrap,
                body.ps-share-mode .ast-above-footer,
                /* --- OceanWP --- */
                body.ps-share-mode #site-header,
                body.ps-share-mode #site-navigation-wrap,
                body.ps-share-mode .footer-widgets,
                body.ps-share-mode #footer-bottom,
                /* --- GeneratePress --- */
                body.ps-share-mode .site-info,
                /* --- Neve --- */
                body.ps-share-mode .hfg_header,
                body.ps-share-mode .hfg_footer,
                body.ps-share-mode .nv-header,
                /* --- Kadence --- */
                body.ps-share-mode .site-header-row,
                body.ps-share-mode .site-footer-wrap,
                /* --- Blocksy --- */
                body.ps-share-mode header[data-id="type-1"],
                body.ps-share-mode footer.ct-footer,
                /* --- BeTheme --- */
                body.ps-share-mode #Header_wrapper,
                body.ps-share-mode #Top_bar,
                body.ps-share-mode #Footer,
                /* --- Sydney --- */
                body.ps-share-mode .header-wrap,
                /* --- Enfold --- */
                body.ps-share-mode #header,
                body.ps-share-mode #socket,
                body.ps-share-mode .avia-footer,
                /* --- WordPress admin bar --- */
                body.ps-share-mode #wpadminbar {
                    display: none !important;
                }

                body.ps-share-mode {
                    padding: 0 !important;
                    margin: 0 !important;
                    background: #fff;
                }

                body.ps-share-mode .ps-gallery-container,
                body.ps-share-mode .ps-single-product-wrapper {
                    margin: 0 auto !important;
                    width: 100% !important;
                    max-width: 100% !important;
                    padding: 20px;
                }
            </style>
            <?php
        }
    }

    /**
     * Fix #28: 统一前端产品详情页布局 (Mobile-first, Mini-program style)
     * 忽略后台编辑器（如 Elementor 等）自由排版，强制使用统一样式
     */
    public function render_single_product($content)
    {
        if (!is_singular('ps_item') || !in_the_loop() || !is_main_query()) {
            return $content;
        }

        if (!$this->can_view_showroom_content()) {
            return $this->get_private_showroom_markup();
        }

        $post_id = get_the_ID();

        // --- 收集数据 ---
        $watermark_text = $this->get_frontend_watermark_text();
        $model = get_post_meta($post_id, '_ps_model', true);
        $material = get_post_meta($post_id, '_ps_material', true);
        $moq = get_post_meta($post_id, '_ps_moq', true);
        $loading = get_post_meta($post_id, '_ps_loading', true);
        $lead_time = get_post_meta($post_id, '_ps_lead_time', true);
        $price = get_post_meta($post_id, '_ps_list_price', true);
        $variants = $this->get_visible_size_variants($post_id);
        $dynamic_specs = $this->get_visible_dynamic_specs($post_id);

        // Visibility Toggles
        $show_model = $this->get_toggle_meta($post_id, '_ps_show_model');
        $show_list_price = $this->get_toggle_meta($post_id, '_ps_show_list_price');
        $show_material = $this->get_toggle_meta($post_id, '_ps_show_material');
        $show_moq = $this->get_toggle_meta($post_id, '_ps_show_moq');
        $show_loading = $this->get_toggle_meta($post_id, '_ps_show_loading');
        $show_lead_time = $this->get_toggle_meta($post_id, '_ps_show_lead_time');

        $has_specs = ($show_material === '1' && !empty($material))
            || ($show_moq === '1' && !empty($moq))
            || ($show_loading === '1' && !empty($loading))
            || ($show_lead_time === '1' && !empty($lead_time))
            || !empty($dynamic_specs);

        // 图廊配置（2026-08-15 改版：弃 swiper 轮播，竖排全展示 + 末图钉顶）
        $gallery_ids = $this->get_gallery_attachment_ids($post_id);
        $images_html = '';

        $wrap_img = function ($img_tag) use ($watermark_text) {
            if ($watermark_text) {
                return '<figure class="ps-gitem">' . $img_tag . '<div class="ps-watermark">' . esc_html($watermark_text) . '</div></figure>';
            }
            return '<figure class="ps-gitem">' . $img_tag . '</figure>';
        };

        $clean_title = $this->decode_clean_title(get_the_title());

        // v3.8.0: 可配置展厅品牌眉标与 B2B 询盘 CTA（兼容多站点部署与过滤钩子）
        $showroom_eyebrow = trim((string) apply_filters(
            'ps_showroom_eyebrow',
            (string) get_option('ps_showroom_eyebrow', '')
        ));
        $raw_inquiry_url = trim((string) apply_filters(
            'ps_inquiry_url',
            (string) get_option('ps_inquiry_url', '/contact/')
        ));
        $inquiry_href = '';
        if ($raw_inquiry_url !== '' && strpos($raw_inquiry_url, '//') !== 0) {
            $base_inquiry_url = (strpos($raw_inquiry_url, '/') === 0)
                ? home_url($raw_inquiry_url)
                : $raw_inquiry_url;
            $inquiry_href = add_query_arg('model', $model ? $model : $clean_title, $base_inquiry_url);
        }
        $whatsapp_url = trim((string) apply_filters(
            'ps_whatsapp_url',
            (string) get_option('ps_whatsapp_url', '')
        ));
        $whatsapp_greeting = trim((string) apply_filters(
            'ps_whatsapp_greeting',
            (string) get_option('ps_whatsapp_greeting', 'Hi, I would like to inquire about:')
        ));
        $wa_href = '';
        if ($whatsapp_url !== '') {
            $wa_message = ($whatsapp_greeting !== '' ? $whatsapp_greeting . ' ' : '')
                . $clean_title
                . ($model ? ' (Model ' . $model . ')' : '')
                . ': ' . get_permalink();
            $wa_sep = (strpos($whatsapp_url, '?') !== false) ? '&' : '?';
            $wa_href = $whatsapp_url . $wa_sep . 'text=' . rawurlencode($wa_message);
        }
        $cta_note = trim((string) apply_filters(
            'ps_cta_note',
            (string) get_option('ps_cta_note', '')
        ));

        $hero_sizes = '(max-width:600px) 260px, (max-width:960px) 92vw, 580px';
        $wrap_webp = function (int $att_id, string $img_tag, bool $is_hero) use ($hero_sizes): string {
            $sources = $this->get_webp_sources($att_id, $is_hero);
            if (count($sources) < 2) {
                return $img_tag;
            }
            $parts = [];
            foreach ($sources as $s) {
                $parts[] = $s['url'] . ' ' . $s['width'] . 'w';
            }
            $sizes = $is_hero ? $hero_sizes : '(max-width:900px) 92vw, 580px';
            return '<picture class="egc-auto-pic"><source type="image/webp" srcset="' . esc_attr(implode(', ', $parts)) . '" sizes="' . esc_attr($sizes) . '">' . $img_tag . '</picture>';
        };

        if (!empty($gallery_ids)) {
            $ps_single_idx = 0;
            foreach ($gallery_ids as $id) {
                $img_url = wp_get_attachment_image_url($id, 'large');
                if ($img_url) {
                    // v3.6.7: prefer attachment alt, fallback = title + index (aligns with modal Fix #37)
                    $ps_single_alt = trim((string) get_post_meta($id, '_wp_attachment_image_alt', true));
                    if ($ps_single_alt === '') {
                        $ps_single_alt = $clean_title . ($ps_single_idx > 0 ? ' - ' . ($ps_single_idx + 1) : '');
                    }
                    $slot_sizes = ($ps_single_idx === 0) ? $hero_sizes : '(max-width:900px) 92vw, 580px';
                    $img_attrs = $this->build_img_attrs($id, 'large', $slot_sizes);
                    $load_attr = ($ps_single_idx > 0) ? ' loading="lazy" decoding="async"' : ' loading="eager" fetchpriority="high" decoding="sync"';
                    $img_tag = '<img src="' . esc_url($img_url) . '" alt="' . esc_attr($ps_single_alt) . '"' . $img_attrs . $load_attr . '>';
                    $images_html .= $wrap_img($wrap_webp((int) $id, $img_tag, $ps_single_idx === 0));
                }
                $ps_single_idx++;
            }
        } else {
            $thumb_id = (int) get_post_thumbnail_id($post_id);
            $thumb    = get_the_post_thumbnail_url($post_id, 'large');
            if ($thumb) {
                $img_attrs = $thumb_id ? $this->build_img_attrs($thumb_id, 'large', $hero_sizes) : '';
                $img_tag = '<img src="' . esc_url($thumb) . '" alt="' . esc_attr($clean_title) . '"' . $img_attrs . ' loading="eager" fetchpriority="high" decoding="sync">';
                $images_html = $wrap_img($thumb_id ? $wrap_webp($thumb_id, $img_tag, true) : $img_tag);
            }
        }

        // --- 构建 HTML ---
        ob_start();
        ?>
        <div class="ps-single-product-wrapper">
            <!-- 1. 竖排图廊：随页滚动逐张展示，最后一张 sticky 钉顶（右栏再长也不丢图） -->
            <div class="ps-single-gallery">
                <?php echo $images_html; ?>
            </div>

            <!-- 内容区域：卡片式结构 -->
            <div class="ps-single-content">

                <!-- 卡片 1: 基础信息 -->
                <div class="ps-single-card ps-card-highlight"<?php echo $showroom_eyebrow !== '' ? ' data-eyebrow="' . esc_attr($showroom_eyebrow) . '"' : ''; ?>>
                    <h1 class="ps-single-title"><?php echo esc_html($clean_title); ?></h1>

                    <div class="ps-single-meta-flex">
                        <?php if ($show_model === '1' && $model): ?>
                            <div class="ps-meta-item">
                                <span class="ps-meta-label">Model</span>
                                <span class="ps-meta-val ps-model-badge"><?php echo esc_html($model); ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($show_list_price === '1' && $price): ?>
                            <div class="ps-meta-item ps-price-flag">
                                <span class="ps-meta-label">Price</span>
                                <span class="ps-meta-val ps-price-amount"><?php echo esc_html($price); ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- 卡片 1.5: B2B 询盘 CTA -->
                <div class="ps-single-card ps-cta-card">
                    <div class="ps-cta-row">
                        <?php if ($inquiry_href !== ''): ?>
                            <a class="ps-cta-btn ps-cta-primary" href="<?php echo esc_url($inquiry_href); ?>">
                                Get Factory Quote
                            </a>
                        <?php endif; ?>
                        <?php if ($wa_href !== ''): ?>
                            <a class="ps-cta-btn ps-cta-wa" href="<?php echo esc_url($wa_href); ?>" target="_blank" rel="noopener noreferrer">
                                WhatsApp Us
                            </a>
                        <?php endif; ?>
                        <button type="button" class="ps-cta-copy" onclick="psCopyCurrentUrl()" aria-label="Copy link" title="Copy link">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor">
                                <path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z" />
                            </svg>
                        </button>
                    </div>
                    <?php if ($cta_note !== ''): ?>
                        <p class="ps-cta-note"><?php echo esc_html($cta_note); ?></p>
                    <?php endif; ?>
                </div>

                <!-- 卡片 2: 规格参数列表（无可见参数时不输出空卡片） -->
                <?php if ($has_specs): ?>
                <div class="ps-single-card">
                    <h3 class="ps-card-title">Specifications</h3>
                    <div class="ps-specs-list">
                        <?php if ($show_material === '1' && $material): ?>
                            <div class="ps-spec-row">
                                <span class="ps-spec-key">Material</span>
                                <span class="ps-spec-val"><?php echo esc_html($material); ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($show_moq === '1' && $moq): ?>
                            <div class="ps-spec-row">
                                <span class="ps-spec-key">MOQ</span>
                                <span class="ps-spec-val"><?php echo esc_html($moq); ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($show_loading === '1' && $loading): ?>
                            <div class="ps-spec-row">
                                <span class="ps-spec-key">40HQ Loading</span>
                                <span class="ps-spec-val"><?php echo esc_html($loading); ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($show_lead_time === '1' && $lead_time): ?>
                            <div class="ps-spec-row">
                                <span class="ps-spec-key">Lead Time</span>
                                <span class="ps-spec-val"><?php echo esc_html($lead_time); ?></span>
                            </div>
                        <?php endif; ?>

                        <!-- 动态参数 -->
                        <?php if (!empty($dynamic_specs)): ?>
                            <?php foreach ($dynamic_specs as $spec): ?>
                                <div class="ps-spec-row">
                                    <span class="ps-spec-key"><?php echo esc_html($spec['key']); ?></span>
                                    <span class="ps-spec-val"><?php echo esc_html($spec['val']); ?></span>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- 卡片 3: 可选尺寸 (如果有) -->
                <?php if (!empty($variants)): ?>
                    <div class="ps-single-card">
                        <h3 class="ps-card-title">Available Sizes</h3>
                        <div class="ps-variants-grid">
                            <?php foreach ($variants as $v): ?>
                                <div class="ps-variant-box">
                                    <div class="ps-variant-label"><?php echo esc_html($v['label']); ?></div>
                                    <div class="ps-variant-val"><?php echo esc_html($v['value']); ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- 卡片 4: 产品详情/描述 -->
                <?php if (trim($content)): ?>
                    <div class="ps-single-card ps-desc-card">
                        <h3 class="ps-card-title">Details</h3>
                        <div class="ps-single-desc">
                            <?php echo do_shortcode($content); ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php do_action('ps_frontend_after_add_to_cart'); ?>

            </div>

            <!-- 底部工具栏（已并入 CTA 卡：ps-cta-copy） -->

            <!-- Toast 通知 -->
            <div class="ps-toast" id="ps-global-toast">Link Copied</div>
        </div>

        <script>
            function psCopyCurrentUrl() {
                var url = window.location.href;
                function fallbackCopy(text) {
                    var ta = document.createElement('textarea');
                    ta.value = text;
                    ta.setAttribute('readonly', '');
                    ta.style.cssText = 'position:fixed;opacity:0;left:-9999px;top:0;';
                    document.body.appendChild(ta);
                    ta.select();
                    try {
                        ta.setSelectionRange(0, text.length);
                    } catch (e) { /* noop */ }
                    try {
                        document.execCommand('copy');
                    } catch (e) { /* noop */ }
                    document.body.removeChild(ta);
                }
                function showCopiedToast() {
                    var toast = document.getElementById('ps-global-toast');
                    if (!toast) {
                        return;
                    }
                    if (window.__psSingleToastTimer) {
                        clearTimeout(window.__psSingleToastTimer);
                    }
                    toast.classList.add('show');
                    window.__psSingleToastTimer = setTimeout(function () {
                        toast.classList.remove('show');
                        window.__psSingleToastTimer = null;
                    }, 2000);
                }
                if (navigator.clipboard) {
                    if (navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(url).then(showCopiedToast, function () {
                            fallbackCopy(url);
                            showCopiedToast();
                        });
                        return;
                    }
                }
                fallbackCopy(url);
                showCopiedToast();
            }
        </script>
        <?php
        return ob_get_clean();
    }
}
