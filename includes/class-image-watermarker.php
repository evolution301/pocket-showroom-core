<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class PS_Image_Watermarker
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
        add_filter('wp_generate_attachment_metadata', [$this, 'process_image_watermark'], 10, 2);
    }

    /**
     * 为上传的展厅产品图片添加水印（支持 JPEG / PNG / WebP，保留透明通道）。
     *
     * @param mixed $metadata      WordPress 生成的附件元数据。
     * @param int   $attachment_id 附件文章 ID。
     * @return mixed 原始附件元数据。
     */
    public function process_image_watermark($metadata, $attachment_id)
    {
        // P0-3: 最先检查水印总开关，未开启时直接跳过，避免无谓的数据库查询
        if (!get_option('ps_enable_watermark')) {
            return $metadata;
        }

        // Security (v3.6.7): 仅对展厅产品（ps_item）或 CSV 批量导入中的图片打水印，
        // 避免误伤站点的博客配图、主题 Logo 等其它媒体文件。
        $is_import = class_exists('PS_CSV_Importer') && PS_CSV_Importer::$importing;
        if (!$is_import) {
            $parent_id = (int) get_post_field('post_parent', $attachment_id);
            $parent_ok = false;
            if ($parent_id > 0) {
                $parent_ok = get_post_field('post_type', $parent_id) === 'ps_item';
            }
            if (!$parent_ok) {
                return $metadata;
            }
        }

        // 防御性校验：附件元数据中必须存在有效的文件相对路径
        if (!is_array($metadata) || empty($metadata['file']) || !is_string($metadata['file'])) {
            return $metadata;
        }

        // Check if GD extension is available
        if (!extension_loaded('gd')) {
            error_log('Pocket Showroom: GD extension not loaded, skipping watermark.');
            return $metadata;
        }

        $defaults = class_exists('PS_Settings') ? PS_Settings::get_defaults() : [
            'type' => 'text',
            'text' => 'Pocket Showroom',
            'opacity' => 60,
            'size' => 20,
            'position' => 'br',
            'rotation' => '0',
        ];

        $type = (string) get_option('ps_watermark_type', $defaults['type']);

        // Validation
        $wm_image_path = '';
        if ($type === 'text') {
            $text = (string) get_option('ps_watermark_text', $defaults['text']);
            if (trim($text) === '') {
                return $metadata;
            }
        } else {
            $image_id = (int) get_option('ps_watermark_image_id', 0);
            if ($image_id <= 0) {
                return $metadata;
            }
            $wm_image_path = (string) get_attached_file($image_id);
            if ($wm_image_path === '' || !file_exists($wm_image_path)) {
                return $metadata;
            }
        }

        // 归一化旧版位置值 mc -> c，确保居中水印正常工作
        $position = (string) get_option('ps_watermark_position', $defaults['position']);
        if ($position === 'mc') {
            $position = 'c';
        }

        // 缓存所有设置，避免在循环中重复调用 get_option（修复 #11）
        $settings = [
            'type' => $type,
            'opacity' => max(0, min(100, (int) get_option('ps_watermark_opacity', $defaults['opacity']))),
            'size_pct' => max(1, min(100, (int) get_option('ps_watermark_size', $defaults['size']))),
            'position' => $position,
            'rotation' => (int) get_option('ps_watermark_rotation', $defaults['rotation']),
        ];

        if ($settings['type'] === 'text') {
            $settings['text'] = (string) get_option('ps_watermark_text', $defaults['text']);
        } else {
            $settings['wm_image_path'] = $wm_image_path;
        }

        // Get upload directory
        $upload_dir = wp_upload_dir();
        if (empty($upload_dir['basedir']) || !is_string($upload_dir['basedir'])) {
            return $metadata;
        }
        $base_dir = rtrim($upload_dir['basedir'], '/\\');

        // 1. Watermark Original File
        $original_rel = ltrim($metadata['file'], '/\\');
        $original_path = $base_dir . '/' . $original_rel;
        $this->apply_watermark_logic($original_path, $settings);

        // 2. Watermark Generated Thumbnail Sizes（规避根目录文件 dirname === '.' 拼出 /./）
        if (!empty($metadata['sizes']) && is_array($metadata['sizes'])) {
            $file_dir = dirname($original_rel);
            $dir_prefix = ($file_dir === '.' || $file_dir === '' || $file_dir === '/' || $file_dir === '\\')
                ? ''
                : trim($file_dir, '/\\') . '/';

            foreach ($metadata['sizes'] as $size_info) {
                if (is_array($size_info) && !empty($size_info['file']) && is_string($size_info['file'])) {
                    $path = $base_dir . '/' . $dir_prefix . ltrim($size_info['file'], '/\\');
                    $this->apply_watermark_logic($path, $settings);
                }
            }
        }

        return $metadata;
    }

    /**
     * 按文件类型读取 GD 图像资源（支持 JPEG / PNG / WebP）。
     *
     * @param string $path 图片绝对路径。
     * @param string $mime MIME 类型。
     * @return resource|\GdImage|false GD 图像对象或 false。
     */
    private function load_gd_image(string $path, string $mime)
    {
        switch ($mime) {
            case 'image/jpeg':
                return function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : false;
            case 'image/png':
                return function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : false;
            case 'image/webp':
                return function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false;
            default:
                return false;
        }
    }

    /**
     * 对单张图片执行水印合成与落盘。
     *
     * @param string $target_path 目标图片路径。
     * @param array  $settings    水印配置数组。
     * @return void
     */
    private function apply_watermark_logic(string $target_path, array $settings): void
    {
        if (!file_exists($target_path)) {
            return;
        }

        $type = (string) ($settings['type'] ?? 'text');
        $opacity = max(0, min(100, (int) ($settings['opacity'] ?? 60)));
        $size_pct = max(1, min(100, (int) ($settings['size_pct'] ?? 20)));
        $position = (string) ($settings['position'] ?? 'br');
        if ($position === 'mc') {
            $position = 'c';
        }
        $rotation = (int) ($settings['rotation'] ?? 0);

        if ($opacity <= 0) {
            return;
        }

        // Load Target Image
        $target_info = @getimagesize($target_path);
        if (!$target_info || empty($target_info['mime'])) {
            return; // Guard against non-image files
        }

        $mime = (string) $target_info['mime'];
        $image = $this->load_gd_image($target_path, $mime);
        if (!$image) {
            error_log('Pocket Showroom: Failed to load target image for watermarking: ' . $target_path);
            return;
        }

        // 将索引色 PNG 转为真彩色，避免后续透明合成色彩失真
        if (function_exists('imagepalettetotruecolor') && !imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        // Enable alpha blending and preserve alpha channel for target image
        imagealphablending($image, true);
        imagesavealpha($image, true);

        $target_w = imagesx($image);
        $target_h = imagesy($image);
        if ($target_w <= 0 || $target_h <= 0) {
            imagedestroy($image);
            return;
        }

        // --- Create Watermark Layer (GD Image) ---
        $wm_layer = null;

        if ($type === 'image') {
            $wm_path = isset($settings['wm_image_path']) ? (string) $settings['wm_image_path'] : '';
            if ($wm_path === '' || !file_exists($wm_path)) {
                imagedestroy($image);
                return;
            }

            $wm_info = @getimagesize($wm_path);
            if (!$wm_info || empty($wm_info['mime'])) {
                imagedestroy($image);
                return;
            }

            $wm_src = $this->load_gd_image($wm_path, (string) $wm_info['mime']);
            if (!$wm_src) {
                error_log('Pocket Showroom: Failed to load watermark logo image: ' . $wm_path);
                imagedestroy($image);
                return;
            }

            $wm_src_w = imagesx($wm_src);
            $wm_src_h = imagesy($wm_src);
            if ($wm_src_w <= 0 || $wm_src_h <= 0) {
                imagedestroy($wm_src);
                imagedestroy($image);
                return;
            }

            // 按目标图宽度百分比计算水印尺寸，严格转换为 int 适配 PHP 8 strict_types=1
            $target_wm_w = max(1, (int) round($target_w * ($size_pct / 100)));
            $aspect = $wm_src_h / $wm_src_w;
            $target_wm_h = max(1, (int) round($target_wm_w * $aspect));

            $wm_layer = imagecreatetruecolor($target_wm_w, $target_wm_h);
            if (!$wm_layer) {
                imagedestroy($wm_src);
                imagedestroy($image);
                return;
            }
            imagealphablending($wm_layer, false);
            imagesavealpha($wm_layer, true);
            $transparent = imagecolorallocatealpha($wm_layer, 0, 0, 0, 127);
            imagefill($wm_layer, 0, 0, $transparent);

            imagecopyresampled($wm_layer, $wm_src, 0, 0, 0, 0, $target_wm_w, $target_wm_h, $wm_src_w, $wm_src_h);
            imagedestroy($wm_src);
        } else {
            // Text Watermark
            $text = isset($settings['text']) ? (string) $settings['text'] : 'Pocket Showroom';
            $font = 5;
            $fw = imagefontwidth($font) * strlen($text);
            $fh = imagefontheight($font);

            $layer_w = max(1, (int) round($fw + 10));
            $layer_h = max(1, (int) round($fh + 10));

            // Create a temporary transparent image for the text
            $wm_layer = imagecreatetruecolor($layer_w, $layer_h);
            if (!$wm_layer) {
                imagedestroy($image);
                return;
            }
            imagealphablending($wm_layer, false);
            imagesavealpha($wm_layer, true);
            $transparent = imagecolorallocatealpha($wm_layer, 0, 0, 0, 127);
            imagefill($wm_layer, 0, 0, $transparent);

            // White Text (fully opaque on the watermark layer; final opacity applied during merge)
            $white = imagecolorallocatealpha($wm_layer, 255, 255, 255, 0);
            imagestring($wm_layer, $font, 5, 5, $text, $white);
        }

        // --- Apply Rotation ---
        if ($rotation !== 0 && $wm_layer) {
            $bg_transparent = imagecolorallocatealpha($wm_layer, 0, 0, 0, 127);
            $rotated = imagerotate($wm_layer, (float) $rotation, $bg_transparent);
            if ($rotated) {
                imagedestroy($wm_layer);
                $wm_layer = $rotated;
                imagealphablending($wm_layer, false);
                imagesavealpha($wm_layer, true);
            }
        }

        if (!$wm_layer) {
            imagedestroy($image);
            return;
        }

        $wm_w = imagesx($wm_layer);
        $wm_h = imagesy($wm_layer);

        // 若旋转或长文本导致水印尺寸超出目标图片（例如 150x150 缩略图），按比例等比缩小以防越界/负坐标
        if ($wm_w > $target_w || $wm_h > $target_h) {
            $scale = min($target_w / max(1, $wm_w), $target_h / max(1, $wm_h));
            $scaled_w = max(1, (int) floor($wm_w * $scale));
            $scaled_h = max(1, (int) floor($wm_h * $scale));
            $scaled_layer = imagecreatetruecolor($scaled_w, $scaled_h);
            if (!$scaled_layer) {
                imagedestroy($wm_layer);
                imagedestroy($image);
                return;
            }
            imagealphablending($scaled_layer, false);
            imagesavealpha($scaled_layer, true);
            $transparent = imagecolorallocatealpha($scaled_layer, 0, 0, 0, 127);
            imagefill($scaled_layer, 0, 0, $transparent);
            imagecopyresampled($scaled_layer, $wm_layer, 0, 0, 0, 0, $scaled_w, $scaled_h, $wm_w, $wm_h);
            imagedestroy($wm_layer);
            $wm_layer = $scaled_layer;
            $wm_w = $scaled_w;
            $wm_h = $scaled_h;
        }

        // --- Calculate Position (strict int + clamped inside target bounds) ---
        $padding = 20;

        // Horizontal
        if (strpos($position, 'l') !== false) {
            $raw_x = $padding; // Left
        } elseif (strpos($position, 'r') !== false) {
            $raw_x = $target_w - $wm_w - $padding; // Right
        } else {
            $raw_x = ($target_w - $wm_w) / 2; // Center
        }

        // Vertical
        if (strpos($position, 't') !== false) {
            $raw_y = $padding; // Top
        } elseif (strpos($position, 'b') !== false) {
            $raw_y = $target_h - $wm_h - $padding; // Bottom
        } else {
            $raw_y = ($target_h - $wm_h) / 2; // Middle
        }

        $dest_x = max(0, min($target_w - $wm_w, (int) round($raw_x)));
        $dest_y = max(0, min($target_h - $wm_h, (int) round($raw_y)));

        // --- Merge with Opacity (alpha-safe for transparent PNG/WebP and opaque JPEG) ---
        $this->imagecopymerge_alpha($image, $wm_layer, $dest_x, $dest_y, 0, 0, $wm_w, $wm_h, $opacity);

        // Save
        switch ($mime) {
            case 'image/jpeg':
                imagejpeg($image, $target_path, 90);
                break;
            case 'image/png':
                imagepng($image, $target_path);
                break;
            case 'image/webp':
                if (function_exists('imagewebp')) {
                    imagewebp($image, $target_path, 90);
                }
                break;
        }

        imagedestroy($image);
        imagedestroy($wm_layer);
    }

    /**
     * 安全合成带透明度的水印层：直接缩放水印层 Alpha 通道再使用 imagecopy 叠合，
     * 完整保留透明 PNG / WebP 背景，避免出现黑色不透明矩形块。
     *
     * @param resource|\GdImage $dst_im 目标图像。
     * @param resource|\GdImage $src_im 水印图像。
     * @param int               $dst_x  目标 X 坐标。
     * @param int               $dst_y  目标 Y 坐标。
     * @param int               $src_x  源 X 坐标。
     * @param int               $src_y  源 Y 坐标。
     * @param int               $src_w  合成宽度。
     * @param int               $src_h  合成高度。
     * @param int               $pct    不透明度百分比 (0-100)。
     * @return void
     */
    private function imagecopymerge_alpha($dst_im, $src_im, int $dst_x, int $dst_y, int $src_x, int $src_y, int $src_w, int $src_h, int $pct): void
    {
        $pct = max(0, min(100, $pct));
        // 安全检查: 确保宽高和透明度为正数，防止 GD 库异常
        if ($src_w <= 0 || $src_h <= 0 || $pct <= 0) {
            return;
        }

        imagealphablending($dst_im, true);
        imagesavealpha($dst_im, true);

        // 100% 不透明时无需逐像素缩放 Alpha，直接叠合即可
        if ($pct >= 100) {
            imagecopy($dst_im, $src_im, $dst_x, $dst_y, $src_x, $src_y, $src_w, $src_h);
            return;
        }

        $wm_copy = imagecreatetruecolor($src_w, $src_h);
        if (!$wm_copy) {
            return;
        }

        imagealphablending($wm_copy, false);
        imagesavealpha($wm_copy, true);
        $transparent = imagecolorallocatealpha($wm_copy, 0, 0, 0, 127);
        imagefill($wm_copy, 0, 0, $transparent);
        imagecopy($wm_copy, $src_im, 0, 0, $src_x, $src_y, $src_w, $src_h);

        $opacity_factor = $pct / 100.0;
        for ($y = 0; $y < $src_h; $y++) {
            for ($x = 0; $x < $src_w; $x++) {
                $rgba = imagecolorat($wm_copy, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                if ($alpha === 127) {
                    continue;
                }
                $new_alpha = (int) round(127 - ((127 - $alpha) * $opacity_factor));
                $new_alpha = max(0, min(127, $new_alpha));
                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;
                $color = imagecolorallocatealpha($wm_copy, $r, $g, $b, $new_alpha);
                imagesetpixel($wm_copy, $x, $y, $color);
            }
        }

        imagecopy($dst_im, $wm_copy, $dst_x, $dst_y, 0, 0, $src_w, $src_h);
        imagedestroy($wm_copy);
    }
}
