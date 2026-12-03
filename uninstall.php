<?php
/**
 * Pocket Showroom — 卸载清理脚本
 *
 * Fix #29: 插件卸载时删除自定义文章类型、选项、瞬态缓存等数据
 *
 * 安全检查: 仅当由 WordPress 卸载程序调用时才执行,
 * 防止未经授权的直接访问。
 *
 * @package PocketShowroom
 */

declare(strict_types=1);

// 安全检查: 如果不是通过 WordPress 卸载程序触发，立即退出
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * 默认保留业务数据，避免站点管理员在后台删除插件时误清空产品库。
 *
 * 如确实需要彻底删除数据，可在 wp-config.php 中显式添加：
 * define('PS_CORE_DELETE_DATA_ON_UNINSTALL', true);
 */
if (!defined('PS_CORE_DELETE_DATA_ON_UNINSTALL') || PS_CORE_DELETE_DATA_ON_UNINSTALL !== true) {
    return;
}

/**
 * ========================================
 * 1. 删除插件选项 (Options)
 * ========================================
 */
$ps_options = [
    // 水印设置
    'ps_enable_watermark',
    'ps_watermark_type',
    'ps_watermark_text',
    'ps_watermark_image_id',
    'ps_watermark_opacity',
    'ps_watermark_size',
    'ps_watermark_position',
    'ps_watermark_rotation',

    // Banner 设置
    'ps_banner_title',
    'ps_banner_desc',
    'ps_banner_button_text',
    'ps_banner_button_url',
    'ps_banner_image_id',
    'ps_banner_overlay_color',

    // 颜色设置
    'ps_primary_color',
    'ps_button_text_color',
    'ps_banner_title_color',
    'ps_banner_desc_color',
    'ps_banner_cta_scale',
    'ps_banner_share_scale',

    // 展厅品牌与转化配置（v3.8.0）
    'ps_showroom_eyebrow',
    'ps_inquiry_url',
    'ps_whatsapp_url',
    'ps_whatsapp_greeting',
    'ps_cta_note',
    'ps_archive_redirect_url',

    // API 与其他设置
    'ps_card_aspect_ratio',
    'ps_api_allowed_origins',
    'ps_api_key',
    'ps_api_require_key',
    'ps_github_token',
    'ps_active_modules',
    'ps_private_password',
];

foreach ($ps_options as $option) {
    delete_option($option);
}

/**
 * ========================================
 * 2. 删除瞬态缓存与锁选项 (Transients & Locks)
 * ========================================
 */
delete_transient('ps_last_updated_date');

global $wpdb;
if (isset($wpdb) && is_object($wpdb)) {
    // 使用 $wpdb->prepare + $wpdb->esc_like 安全清理选项表中的锁与瞬态缓存
    $option_prefixes = [
        'ps_batch_lock_',
        'ps_sku_lock_',
        '_transient_ps_import_',
        '_transient_timeout_ps_import_',
        '_transient_ps_github_updater_',
        '_transient_timeout_ps_github_updater_',
        '_site_transient_ps_github_updater_',
        '_site_transient_timeout_ps_github_updater_',
        '_transient_ps_api_rate_',
        '_transient_timeout_ps_api_rate_',
        '_site_transient_ps_api_rate_',
        '_site_transient_timeout_ps_api_rate_',
        '_transient_ps_admin_notice_',
        '_transient_timeout_ps_admin_notice_',
        '_site_transient_ps_admin_notice_',
        '_site_transient_timeout_ps_admin_notice_',
    ];

    foreach ($option_prefixes as $prefix) {
        $like = $wpdb->esc_like($prefix) . '%';
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $like
            )
        );
    }

    // 多站点环境下同时清理 sitemeta 中的站点级瞬态缓存
    if (function_exists('is_multisite') && is_multisite() && !empty($wpdb->sitemeta)) {
        $site_prefixes = [
            '_site_transient_ps_github_updater_',
            '_site_transient_timeout_ps_github_updater_',
            '_site_transient_ps_api_rate_',
            '_site_transient_timeout_ps_api_rate_',
            '_site_transient_ps_admin_notice_',
            '_site_transient_timeout_ps_admin_notice_',
        ];
        foreach ($site_prefixes as $prefix) {
            $like = $wpdb->esc_like($prefix) . '%';
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s",
                    $like
                )
            );
        }
    }
}

/**
 * ========================================
 * 3. 分批删除自定义文章类型的所有文章及其 Meta（避免一次性 -1 引发 OOM）
 * ========================================
 */
$ps_batch_size = 100;
$ps_prev_batch = [];
$ps_max_batches = 1000;
$ps_batch_count = 0;

do {
    $ps_posts = get_posts([
        'post_type'      => 'ps_item',
        'post_status'    => 'any',
        'posts_per_page' => $ps_batch_size,
        'fields'         => 'ids',
        'no_found_rows'  => true,
        'orderby'        => 'ID',
        'order'          => 'ASC',
    ]);

    if (!is_array($ps_posts) || empty($ps_posts)) {
        break;
    }

    // 防御性退出：若某批次无法继续删除，避免死循环
    if ($ps_posts === $ps_prev_batch || $ps_batch_count >= $ps_max_batches) {
        error_log('Pocket Showroom Uninstall: Aborted ps_item batch deletion due to repeated IDs or batch limit.');
        break;
    }
    $ps_prev_batch = $ps_posts;
    $ps_batch_count++;

    foreach ($ps_posts as $post_id) {
        $post_id = (int) $post_id;

        // 删除所有关联的插件专属 _ps_ 前缀 post meta
        $meta_keys = get_post_custom_keys($post_id);
        if (is_array($meta_keys)) {
            foreach ($meta_keys as $meta_key) {
                if (strpos((string) $meta_key, '_ps_') === 0) {
                    delete_post_meta($post_id, $meta_key);
                }
            }
        }

        // 删除附件（缩略图等）
        $attachments = get_attached_media('', $post_id);
        if (is_array($attachments)) {
            foreach ($attachments as $attachment) {
                if (is_object($attachment) && isset($attachment->ID)) {
                    wp_delete_attachment((int) $attachment->ID, true);
                }
            }
        }

        // 彻底删除文章（跳过回收站）
        wp_delete_post($post_id, true);
    }
} while (count($ps_posts) === $ps_batch_size);

/**
 * ========================================
 * 4. 删除自定义分类法的所有术语
 *    卸载时插件已停用，需先临时注册 ps_category，否则 get_terms() 会返回 invalid_taxonomy
 * ========================================
 */
if (!taxonomy_exists('ps_category')) {
    register_taxonomy('ps_category', 'ps_item');
}

$ps_terms = get_terms([
    'taxonomy'   => 'ps_category',
    'hide_empty' => false,
    'fields'     => 'ids',
]);

if (!is_wp_error($ps_terms) && is_array($ps_terms) && !empty($ps_terms)) {
    foreach ($ps_terms as $term_id) {
        wp_delete_term((int) $term_id, 'ps_category');
    }
}

/**
 * ========================================
 * 5. 清除定时任务 (如有)
 * ========================================
 * 当前无 cron 任务，保留钩子以备将来扩展
 */

/**
 * ========================================
 * 6. 清除角色和权限 (如有自定义)
 * ========================================
 * 当前无自定义角色/权限，保留钩子以备将来扩展
 */

// 刷新重写规则（删除CPT后需要）
flush_rewrite_rules();
