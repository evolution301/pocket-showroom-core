<?php
/**
 * Tests for PS_Settings and PS_Image_Watermarker — covers color & watermark
 * sanitizers plus real GD transparent PNG text/logo watermarking, rotation,
 * legacy 'mc' -> 'c' normalization, and small-thumbnail clamping/scaling.
 *
 * @package PocketShowroom\Tests
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class SettingsAndWatermarkerTest extends TestCase
{
    private PS_Image_Watermarker $watermarker;
    private string $upload_root;
    /** @var string[] */
    private array $created_files = [];

    protected function setUp(): void
    {
        $this->resetGlobals();

        $ref = new ReflectionClass(PS_Image_Watermarker::class);
        $this->watermarker = $ref->newInstanceWithoutConstructor();

        $upload = wp_upload_dir();
        $this->upload_root = rtrim((string) $upload['basedir'], '/\\');
        wp_mkdir_p($this->upload_root . '/wm-test');
    }

    protected function tearDown(): void
    {
        foreach ($this->created_files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->created_files = [];
        @rmdir($this->upload_root . '/wm-test');
        $this->resetGlobals();
    }

    private function resetGlobals(): void
    {
        global $_wp_options, $_wp_filters, $_ps_test_posts, $_ps_test_attached_files;
        $_wp_options = [];
        $_wp_filters = [];
        $_ps_test_posts = [];
        $_ps_test_attached_files = [];
        PS_CSV_Importer::$importing = false;
    }

    // ── PS_Settings::sanitize_color_value ─────────────────────────────────

    public function test_sanitize_color_value_accepts_valid_hex_rgb_and_rgba(): void
    {
        $this->assertSame('#fff', PS_Settings::sanitize_color_value('#fff'));
        $this->assertSame('#007cba', PS_Settings::sanitize_color_value('#007cba'));
        $this->assertSame('rgb(0, 128, 255)', PS_Settings::sanitize_color_value('rgb(0, 128, 255)'));
        $this->assertSame('rgba(255, 255, 255, 1.00)', PS_Settings::sanitize_color_value('rgba(255, 255, 255, 1.00)'));
        $this->assertSame('rgba(0,0,0,.5)', PS_Settings::sanitize_color_value('rgba(0,0,0,.5)'));
        $this->assertSame('rgba(0, 0, 0, 0)', PS_Settings::sanitize_color_value('rgba(0, 0, 0, 0)'));
        $this->assertSame('rgba(0, 0, 0, 1)', PS_Settings::sanitize_color_value('rgba(0, 0, 0, 1)'));
        $this->assertSame('rgba(10, 20, 30, 0.4)', PS_Settings::sanitize_color_value('rgba(10, 20, 30, 0.4)'));
    }

    public function test_sanitize_color_value_rejects_invalid_channels_alpha_and_css_injection(): void
    {
        $this->assertSame('', PS_Settings::sanitize_color_value('rgb(999, 999, 999)'));
        $this->assertSame('', PS_Settings::sanitize_color_value('rgb(256, 0, 0)'));
        $this->assertSame('', PS_Settings::sanitize_color_value('rgba(0,0,0,1.5)'));
        $this->assertSame('', PS_Settings::sanitize_color_value('rgba(0,0,0,1.01)'));
        $this->assertSame('', PS_Settings::sanitize_color_value('rgba(0,0,0,-0.2)'));
        $this->assertSame('', PS_Settings::sanitize_color_value('rgba(300, 0, 0, 0.5)'));
        $this->assertSame('', PS_Settings::sanitize_color_value('#12345'));
        $this->assertSame('', PS_Settings::sanitize_color_value('#fff; } body { display:none'));
    }

    // ── PS_Settings watermark position & rotation ─────────────────────────

    public function test_sanitize_watermark_position_accepts_c_normalizes_mc_and_rejects_invalid(): void
    {
        $this->assertSame('c', PS_Settings::sanitize_watermark_position('c'));
        $this->assertSame('c', PS_Settings::sanitize_watermark_position('mc'));

        foreach (['tl', 'tc', 'tr', 'ml', 'c', 'mr', 'bl', 'bc', 'br'] as $pos) {
            $this->assertSame($pos, PS_Settings::sanitize_watermark_position($pos));
        }

        $this->assertSame('br', PS_Settings::sanitize_watermark_position('center'));
        $this->assertSame('br', PS_Settings::sanitize_watermark_position(''));
    }

    public function test_sanitize_watermark_rotation_accepts_minus_90_and_rejects_unknown(): void
    {
        foreach (['0', '45', '-45', '90', '-90'] as $rot) {
            $this->assertSame($rot, PS_Settings::sanitize_watermark_rotation($rot));
        }

        $this->assertSame('0', PS_Settings::sanitize_watermark_rotation('180'));
        $this->assertSame('0', PS_Settings::sanitize_watermark_rotation('30'));
        $this->assertSame('0', PS_Settings::sanitize_watermark_rotation('invalid'));
    }

    public function test_sanitize_urls_and_checkbox_flags(): void
    {
        $this->assertSame('1', PS_Settings::sanitize_checkbox_flag('1'));
        $this->assertSame('0', PS_Settings::sanitize_checkbox_flag('0'));
        $this->assertSame('0', PS_Settings::sanitize_checkbox_flag('yes'));

        $this->assertSame('/rfq/', PS_Settings::sanitize_inquiry_url('/rfq/'));
        $this->assertSame('https://example.com/quote', PS_Settings::sanitize_inquiry_url('https://example.com/quote'));
        $this->assertSame('/contact/', PS_Settings::sanitize_inquiry_url('//evil.com/phish'));
        $this->assertSame('/contact/', PS_Settings::sanitize_inquiry_url('javascript:alert(1)'));

        $this->assertSame('', PS_Settings::sanitize_archive_redirect_url(''));
        $this->assertSame('/catalog/', PS_Settings::sanitize_archive_redirect_url('/catalog/'));

        $this->assertSame('https://wa.me/8613800138000', PS_Settings::sanitize_whatsapp_url('https://wa.me/8613800138000'));
        $this->assertSame('https://api.whatsapp.com/send?phone=123', PS_Settings::sanitize_whatsapp_url('https://api.whatsapp.com/send?phone=123'));
        $this->assertSame('', PS_Settings::sanitize_whatsapp_url('http://wa.me/123'));
        $this->assertSame('', PS_Settings::sanitize_whatsapp_url('https://evil.example.com/wa'));
    }

    // ── PS_Image_Watermarker (real GD tests) ──────────────────────────────

    public function test_watermark_disabled_short_circuits_immediately(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not loaded.');
        }

        global $_wp_options;
        $_wp_options['ps_enable_watermark'] = 0;

        $rel = 'wm-test/disabled-' . mt_rand(1000, 9999) . '.png';
        $abs = $this->createTransparentPng($rel, 150, 150);
        $before_hash = sha1_file($abs);

        $metadata = ['file' => $rel];
        $result = $this->watermarker->process_image_watermark($metadata, 999);

        $this->assertSame($metadata, $result);
        $this->assertSame($before_hash, sha1_file($abs));
    }

    public function test_transparent_png_rotated_minus_45_text_watermark_at_c_and_mc_preserves_alpha(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not loaded.');
        }

        foreach (['c', 'mc'] as $position) {
            $this->resetGlobals();
            $this->setupPsItemAttachment(100, 200);

            global $_wp_options;
            $_wp_options['ps_enable_watermark'] = 1;
            $_wp_options['ps_watermark_type'] = 'text';
            $_wp_options['ps_watermark_text'] = 'PS';
            $_wp_options['ps_watermark_opacity'] = 60;
            $_wp_options['ps_watermark_position'] = $position;
            $_wp_options['ps_watermark_rotation'] = '-45';

            $rel = 'wm-test/text-' . $position . '-' . mt_rand(1000, 9999) . '.png';
            $abs = $this->createTransparentPng($rel, 150, 150);

            $metadata = ['file' => $rel];
            $this->watermarker->process_image_watermark($metadata, 200);

            $stats = $this->inspectPngPixels($abs);
            $this->assertSame(150, $stats['width']);
            $this->assertSame(150, $stats['height']);

            // 四个未触碰边角必须保持完全透明（alpha === 127）
            foreach ($stats['corners'] as $label => $alpha) {
                $this->assertSame(127, $alpha, "Corner {$label} lost transparency for position={$position}");
            }

            // 必须存在可见的白色半透明水印像素，且绝不可出现黑色不透明矩形脏像素
            $this->assertGreaterThan(0, $stats['visible_pixels'], "Expected watermark pixels for position={$position}");
            $this->assertSame(0, $stats['black_artifact_pixels'], "Found opaque black artifact pixels for position={$position}");
        }
    }

    public function test_transparent_png_rotated_minus_90_logo_watermark_preserves_transparency(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not loaded.');
        }

        $this->setupPsItemAttachment(101, 201);

        // 生成带透明边距的彩色 PNG Logo（60x30，中间绘制红色实心图形）
        $logo_rel = 'wm-test/logo-' . mt_rand(1000, 9999) . '.png';
        $logo_abs = $this->createColoredLogoPng($logo_rel, 60, 30);

        global $_wp_options, $_ps_test_attached_files;
        $_ps_test_attached_files[501] = $logo_abs;
        $_wp_options['ps_enable_watermark'] = 1;
        $_wp_options['ps_watermark_type'] = 'image';
        $_wp_options['ps_watermark_image_id'] = 501;
        $_wp_options['ps_watermark_opacity'] = 70;
        $_wp_options['ps_watermark_size'] = 30;
        $_wp_options['ps_watermark_position'] = 'c';
        $_wp_options['ps_watermark_rotation'] = '-90';

        $rel = 'wm-test/target-logo-' . mt_rand(1000, 9999) . '.png';
        $abs = $this->createTransparentPng($rel, 150, 150);

        $this->watermarker->process_image_watermark(['file' => $rel], 201);

        $stats = $this->inspectPngPixels($abs);
        $this->assertSame(150, $stats['width']);
        $this->assertSame(150, $stats['height']);
        foreach ($stats['corners'] as $label => $alpha) {
            $this->assertSame(127, $alpha, "Corner {$label} lost transparency with -90° logo watermark");
        }
        $this->assertGreaterThan(0, $stats['visible_pixels'], 'Expected visible logo watermark pixels');
        $this->assertSame(0, $stats['black_artifact_pixels'], 'Found opaque black artifact pixels with logo watermark');
    }

    public function test_small_thumbnail_where_text_exceeds_width_scales_and_clamps_without_error(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not loaded.');
        }

        $this->setupPsItemAttachment(102, 202);

        global $_wp_options;
        $_wp_options['ps_enable_watermark'] = 1;
        $_wp_options['ps_watermark_type'] = 'text';
        $_wp_options['ps_watermark_text'] = 'VERY LONG WATERMARK TEXT EXCEEDING THUMBNAIL WIDTH 1234567890';
        $_wp_options['ps_watermark_opacity'] = 65;
        $_wp_options['ps_watermark_position'] = 'br';
        $_wp_options['ps_watermark_rotation'] = '-45';

        // 极小 60x40 缩略图，长文本旋转后宽高远超目标图，必须等比缩放并安全夹紧坐标
        $rel = 'wm-test/tiny-thumb-' . mt_rand(1000, 9999) . '.png';
        $abs = $this->createTransparentPng($rel, 60, 40);

        $result = $this->watermarker->process_image_watermark(['file' => $rel], 202);
        $this->assertSame(['file' => $rel], $result);

        $stats = $this->inspectPngPixels($abs);
        $this->assertSame(60, $stats['width']);
        $this->assertSame(40, $stats['height']);
        $this->assertGreaterThan(0, $stats['visible_pixels']);
        $this->assertSame(0, $stats['black_artifact_pixels']);
    }

    // ── GD Test Helpers ───────────────────────────────────────────────────

    private function setupPsItemAttachment(int $parent_id, int $attachment_id): void
    {
        global $_ps_test_posts;
        $_ps_test_posts[$parent_id] = new WP_Post([
            'ID' => $parent_id,
            'post_type' => 'ps_item',
            'post_status' => 'publish',
        ]);
        $_ps_test_posts[$attachment_id] = new WP_Post([
            'ID' => $attachment_id,
            'post_type' => 'attachment',
            'post_parent' => $parent_id,
        ]);
    }

    private function createTransparentPng(string $rel_path, int $width, int $height): string
    {
        $abs = $this->upload_root . '/' . ltrim($rel_path, '/');
        $im = imagecreatetruecolor($width, $height);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $transparent = imagecolorallocatealpha($im, 0, 0, 0, 127);
        imagefill($im, 0, 0, $transparent);
        imagepng($im, $abs);
        imagedestroy($im);
        $this->created_files[] = $abs;
        return $abs;
    }

    private function createColoredLogoPng(string $rel_path, int $width, int $height): string
    {
        $abs = $this->upload_root . '/' . ltrim($rel_path, '/');
        $im = imagecreatetruecolor($width, $height);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $transparent = imagecolorallocatealpha($im, 0, 0, 0, 127);
        imagefill($im, 0, 0, $transparent);
        $red = imagecolorallocatealpha($im, 220, 40, 40, 0);
        imagefilledrectangle($im, 10, 6, $width - 11, $height - 7, $red);
        imagepng($im, $abs);
        imagedestroy($im);
        $this->created_files[] = $abs;
        return $abs;
    }

    /**
     * 读取保存后的 PNG 像素，核验四角透明通道、水印可见像素及是否出现黑色不透明伪影。
     *
     * @return array{width:int,height:int,corners:array<string,int>,visible_pixels:int,black_artifact_pixels:int}
     */
    private function inspectPngPixels(string $abs_path): array
    {
        $im = imagecreatefrompng($abs_path);
        $this->assertNotFalse($im, 'Failed to reload watermarked PNG.');

        $w = imagesx($im);
        $h = imagesy($im);

        $corner_coords = [
            'tl' => [0, 0],
            'tr' => [$w - 1, 0],
            'bl' => [0, $h - 1],
            'br' => [$w - 1, $h - 1],
        ];
        $corners = [];
        foreach ($corner_coords as $label => [$cx, $cy]) {
            $rgba = imagecolorat($im, $cx, $cy);
            $corners[$label] = ($rgba >> 24) & 0x7F;
        }

        $visible = 0;
        $black_artifacts = 0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgba = imagecolorat($im, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                // 忽略 GD imagerotate(-45°) 双线性定点舍入产生的 1 级透明误差 (alpha 125-126 / 127)
                if ($alpha < 120) {
                    $visible++;
                    $r = ($rgba >> 16) & 0xFF;
                    $g = ($rgba >> 8) & 0xFF;
                    $b = $rgba & 0xFF;
                    if ($r === 0 && $g === 0 && $b === 0) {
                        $black_artifacts++;
                    }
                }
            }
        }

        imagedestroy($im);

        return [
            'width' => $w,
            'height' => $h,
            'corners' => $corners,
            'visible_pixels' => $visible,
            'black_artifact_pixels' => $black_artifacts,
        ];
    }
}
