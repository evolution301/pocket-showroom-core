<?php
/**
 * Plugin Name: Pocket Showroom Core
 * Description: A modern B2B product catalog with CSV import, multi-image gallery, and interactive frontend.
 * Version:     3.8.1
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * Author:      JOHN
 * Update URI:  https://github.com/evolution301/pocket-showroom-core
 * Text Domain: pocket-showroom
 * Domain Path: /languages
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// ─── Constants ────────────────────────────────────────────────────────────────
define('PS_CORE_VERSION', '3.8.1');
define('PS_CORE_PATH', plugin_dir_path(__FILE__));
define('PS_CORE_URL', plugin_dir_url(__FILE__));

// GitHub Updater
define('PS_GITHUB_USER', 'evolution301');
define('PS_GITHUB_REPO', 'pocket-showroom-core');

/**
 * Safely load a required plugin file.
 *
 * Core files should still exist in a healthy package, but this guard prevents
 * a full-site fatal during installation or partial uploads. Missing files are
 * surfaced as admin notices instead.
 */
function ps_core_require_file(string $relative_path): bool
{
    $full_path = PS_CORE_PATH . ltrim($relative_path, '/');

    if (!file_exists($full_path)) {
        if (!isset($GLOBALS['ps_core_missing_files']) || !is_array($GLOBALS['ps_core_missing_files'])) {
            $GLOBALS['ps_core_missing_files'] = [];
        }
        if (!in_array($relative_path, $GLOBALS['ps_core_missing_files'], true)) {
            $GLOBALS['ps_core_missing_files'][] = $relative_path;
        }
        return false;
    }

    require_once $full_path;
    return true;
}

/**
 * Display admin notice when a partial upload leaves required files missing.
 */
function ps_core_missing_files_notice(): void
{
    if (!current_user_can('activate_plugins')) {
        return;
    }

    $missing_files = $GLOBALS['ps_core_missing_files'] ?? [];
    if (!is_array($missing_files) || empty($missing_files)) {
        return;
    }

    echo '<div class="notice notice-error"><p><strong>Pocket Showroom Core:</strong> ';
    echo esc_html__('Some plugin files are missing. Please delete the incomplete upload and reinstall the plugin ZIP.', 'pocket-showroom');
    echo '<br>' . esc_html(implode(', ', $missing_files));
    echo '</p></div>';
}
add_action('admin_notices', 'ps_core_missing_files_notice');

// ─── Load Classes ─────────────────────────────────────────────────────────────
ps_core_require_file('includes/class-cpt-registry.php');
ps_core_require_file('includes/class-meta-fields.php');
ps_core_require_file('includes/class-social-share.php');
ps_core_require_file('includes/class-csv-importer.php');
ps_core_require_file('includes/class-frontend-gallery.php');
ps_core_require_file('includes/class-settings.php');
ps_core_require_file('includes/class-image-watermarker.php');
ps_core_require_file('includes/class-rest-api.php');
ps_core_require_file('includes/class-plugin-updater.php');

// ─── Bootstrap ────────────────────────────────────────────────────────────────
/**
 * 在 init 钩子加载插件多语言文本域，避免 WordPress 6.7+ 过早加载翻译触发提示。
 */
function ps_core_load_textdomain(): void
{
    load_plugin_textdomain('pocket-showroom', false, dirname(plugin_basename(__FILE__)) . '/languages');
}
add_action('init', 'ps_core_load_textdomain');

/**
 * 初始化所有插件功能模块。
 * 挂载在 plugins_loaded，确保 WP 核心完全加载后再运行。
 */
function ps_core_init_plugin(): void
{
    if (class_exists('PS_CPT_Registry')) {
        PS_CPT_Registry::get_instance();
    }
    if (class_exists('PS_Meta_Fields')) {
        PS_Meta_Fields::get_instance();
    }
    if (class_exists('PS_Social_Share')) {
        PS_Social_Share::get_instance();
    }
    if (class_exists('PS_CSV_Importer')) {
        PS_CSV_Importer::get_instance();
    }
    if (class_exists('PS_Frontend_Gallery')) {
        PS_Frontend_Gallery::get_instance();
    }
    if (class_exists('PS_Settings')) {
        PS_Settings::get_instance();
    }
    if (class_exists('PS_Image_Watermarker')) {
        PS_Image_Watermarker::get_instance();
    }
    if (class_exists('PS_REST_API')) {
        PS_REST_API::get_instance();
    }
}
add_action('plugins_loaded', 'ps_core_init_plugin');

// ─── GitHub Updater ───────────────────────────────────────────────────────────
/**
 * 在 plugins_loaded 时初始化 GitHub 自动更新检查器，
 * 以确保自动更新与计划任务链路也能注册更新钩子。
 */
function ps_core_get_updater(): ?PocketShowroom_Core_Updater
{
    static $updater = null;
    if ($updater === null && class_exists('PocketShowroom_Core_Updater')) {
        $updater = new PocketShowroom_Core_Updater(PS_GITHUB_USER, PS_GITHUB_REPO, __FILE__);
    }
    return $updater;
}

function ps_core_init_updater(): void
{
    ps_core_get_updater();
}
add_action('plugins_loaded', 'ps_core_init_updater', 20);

// ─── Plugin Action Links ──────────────────────────────────────────────────────
/**
 * 在插件列表页 "Deactivate" 旁添加 Settings 和 Add New Item 快捷链接。
 *
 * @param array $links 原始链接数组。
 * @return array 修改后的链接数组。
 */
function ps_core_action_links(array $links): array
{
    $settings_link = '<a href="' . esc_url(admin_url('edit.php?post_type=ps_item&page=ps-settings')) . '">' . esc_html__('Settings', 'pocket-showroom') . '</a>';
    $add_new_link = '<a href="' . esc_url(admin_url('post-new.php?post_type=ps_item')) . '">' . esc_html__('Add New Item', 'pocket-showroom') . '</a>';
    array_unshift($links, $settings_link, $add_new_link);
    return $links;
}
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'ps_core_action_links');

// ─── One-Time Fix for Existing Toggles ──────────────────────────────────────────
// Removed the admin_init script that queried all products (posts_per_page => -1)
// to prevent memory exhaustion (OOM) on large sites.
