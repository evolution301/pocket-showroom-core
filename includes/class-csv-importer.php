<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * PS_CSV_Importer
 *
 * Implements a 2-phase AJAX batch processing architecture similar to WooCommerce.
 * Phase 1: Upload CSV file, validate type/size, normalize encoding/line-endings, and stage locally.
 * Phase 2: Sequential AJAX calls process the file in batches of 10 rows using a file-position cursor.
 */
class PS_CSV_Importer
{
    private const MAX_UPLOAD_BYTES = 20971520; // 20 MB
    private const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    private const IMPORT_FILENAME_PATTERN = '/^import-[a-zA-Z0-9]{1,32}\.csv$/';

    private static $instance = null;

    /**
     * v3.6.7: import-in-progress flag, read by PS_Image_Watermarker
     * so GD watermarking only applies to product images during an import.
     */
    public static bool $importing = false;

    /**
     * 当前请求内的图片 URL 映射内存缓存，避免同批次导入重复读写 image-url-map.json。
     *
     * @var array<string, array<string, mixed>>|null
     */
    private ?array $image_map_cache = null;

    /**
     * 内存缓存对应的映射文件路径，确保路径切换时不会读取到旧缓存。
     */
    private ?string $image_map_cache_path = null;

    public static function get_instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        add_action('admin_menu', [$this, 'add_import_page']);
        add_action('admin_init', [$this, 'handle_form_submissions']);
        add_action('admin_post_ps_download_template', [$this, 'handle_template_download']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);

        // AJAX handlers
        add_action('wp_ajax_ps_process_batch', [$this, 'handle_batch_process']);
        add_action('wp_ajax_ps_cancel_import', [$this, 'handle_cancel_import']);
    }

    public function enqueue_assets($hook)
    {
        if (strpos((string) $hook, 'ps-import') !== false) {
            wp_enqueue_style('ps-admin-shared', PS_CORE_URL . 'assets/admin-shared.css', [], PS_CORE_VERSION);
            wp_enqueue_script('jquery');
        }
    }

    public function add_import_page()
    {
        add_submenu_page(
            'edit.php?post_type=ps_item',
            'Import / Export',
            'Import / Export',
            'manage_options',
            'ps-import',
            [$this, 'render_import_page']
        );
    }

    /**
     * Dispatcher for forms (Export and Phase 1 Upload)
     */
    public function handle_form_submissions()
    {
        // Handle Export
        if (isset($_POST['ps_action']) && $_POST['ps_action'] === 'export_csv') {
            $this->process_csv_export();
        }

        // Handle Import Upload (Phase 1)
        if (isset($_POST['ps_csv_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_POST['ps_csv_nonce'])), 'ps_csv_import')) {
            $this->process_upload_phase();
        }
    }

    /**
     * 注册上传阶段的后台错误提示（统一做 HTML 转义）。
     *
     * @param string $message 提示消息文本。
     */
    private function add_upload_error_notice(string $message): void
    {
        add_action('admin_notices', static function () use ($message) {
            echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
        });
    }

    /**
     * 第一阶段：校验并接收上传的 CSV 文件（上传状态、.csv 扩展名、20MB 上限），
     * 规范化 UTF-8 编码与换行符后落盘，再通过安全重定向进入分批处理界面。
     */
    private function process_upload_phase()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (empty($_FILES['ps_csv_file']) || !is_array($_FILES['ps_csv_file'])) {
            $this->add_upload_error_notice(__('Please select a file to upload.', 'pocket-showroom'));
            return;
        }

        $file = $_FILES['ps_csv_file'];
        $tmp_name = isset($file['tmp_name']) ? (string) $file['tmp_name'] : '';
        $upload_error = isset($file['error']) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;

        if ($upload_error !== UPLOAD_ERR_OK || $tmp_name === '' || !file_exists($tmp_name)) {
            if ($tmp_name !== '' && file_exists($tmp_name)) {
                @unlink($tmp_name);
            }
            $this->add_upload_error_notice(__('File upload failed. Please select a valid CSV file.', 'pocket-showroom'));
            return;
        }

        $original_name = isset($file['name']) ? (string) $file['name'] : '';
        $ext = strtolower((string) pathinfo($original_name, PATHINFO_EXTENSION));
        if ($ext !== 'csv') {
            @unlink($tmp_name);
            $this->add_upload_error_notice(__('Invalid file type. Please upload a .csv file.', 'pocket-showroom'));
            return;
        }

        $actual_size = @filesize($tmp_name);
        $reported_size = isset($file['size']) ? (int) $file['size'] : 0;
        if ($actual_size === false || $actual_size <= 0 || $actual_size > self::MAX_UPLOAD_BYTES || $reported_size > self::MAX_UPLOAD_BYTES) {
            @unlink($tmp_name);
            $this->add_upload_error_notice(__('CSV file is empty or exceeds the 20 MB limit.', 'pocket-showroom'));
            return;
        }

        // Create imports directory
        $upload_dir = wp_upload_dir();
        $import_dir = $upload_dir['basedir'] . '/ps-imports';
        if (!file_exists($import_dir)) {
            wp_mkdir_p($import_dir);
        }
        // Security (v3.6.7): block direct HTTP access to import staging data (CSV/log/json)
        if (!file_exists($import_dir . '/index.php')) {
            @file_put_contents($import_dir . '/index.php', "<?php // Silence is golden.\n");
        }
        if (!file_exists($import_dir . '/.htaccess')) {
            @file_put_contents($import_dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n");
        }

        $filename = 'import-' . wp_generate_password(8, false) . '.csv';
        $dest_path = $import_dir . '/' . $filename;

        // Read and Normalize Encoding (Handle GBK/UTF-8)
        $content = file_get_contents($tmp_name);
        if ($content === false) {
            @unlink($tmp_name);
            $this->add_upload_error_notice(__('Unable to read uploaded CSV file.', 'pocket-showroom'));
            return;
        }

        // Strip UTF-8 BOM if present
        if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
            $content = substr($content, 3);
        }

        // Detect Encoding safely when mbstring is installed
        if (function_exists('mb_detect_encoding') && function_exists('mb_convert_encoding')) {
            $encoding = mb_detect_encoding($content, ['UTF-8', 'GBK', 'CP936'], true);
            if ($encoding && $encoding !== 'UTF-8') {
                $content = mb_convert_encoding($content, 'UTF-8', $encoding);
            }
        }

        // Normalize CR/CRLF to LF so classic Mac/Windows CSV line endings parse cleanly on PHP 7.4–8.4
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        // Save normalized file
        if (file_put_contents($dest_path, $content) === false) {
            @unlink($tmp_name);
            wp_die(esc_html__('Failed to save import file.', 'pocket-showroom'));
        }

        // Clean up temp upload
        @unlink($tmp_name);

        // Redirect to Step 2: Mapping/Processing
        $redirect_url = admin_url('edit.php?post_type=ps_item&page=ps-import&step=import&file=' . urlencode($filename));
        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * UI Renderer
     */
    public function render_import_page()
    {
        $step = sanitize_text_field(wp_unslash((string) ($_GET['step'] ?? 'default')));
        ?>
        <div class="ps-modern-ui wrap">
            <div class="ps-header">
                <div class="ps-title-section">
                    <h1 class="wp-heading-inline" style="font-size: 24px; font-weight: 600;">
                        <?php _e('Data Tools', 'pocket-showroom'); ?>
                    </h1>
                </div>
            </div>

            <?php
            switch ($step) {
                case 'import':
                    $this->render_import_ui();
                    break;
                case 'done':
                    $this->render_done_ui();
                    break;
                default:
                    $this->render_default_ui();
                    break;
            }
            ?>
        </div>
        <?php
    }

    private function render_default_ui()
    {
        ?>
        <div class="ps-tools-container">
            <!-- Import Card -->
            <div class="ps-tool-card ps-import-card">
                <div class="ps-card-icon"><span class="dashicons dashicons-cloud-upload"></span></div>
                <h2><?php _e('Import Products', 'pocket-showroom'); ?></h2>
                <p><?php _e('Bulk create or update products by uploading a CSV file.', 'pocket-showroom'); ?></p>

                <form method="post" enctype="multipart/form-data" class="ps-import-form">
                    <?php wp_nonce_field('ps_csv_import', 'ps_csv_nonce'); ?>
                    <div class="ps-drop-zone" onclick="document.getElementById('ps_csv_file').click();">
                        <span class="dashicons dashicons-media-document"></span>
                        <p id="ps-file-status"><?php _e('Click to select CSV file', 'pocket-showroom'); ?></p>
                        <input type="file" name="ps_csv_file" id="ps_csv_file" accept=".csv" required style="display:none;"
                            onchange="if (this.files && this.files[0]) { document.getElementById('ps-file-status').textContent = this.files[0].name; }" />
                    </div>
                    <button type="submit" class="ps-btn ps-btn-primary ps-full-btn">
                        <?php _e('Upload and Process', 'pocket-showroom'); ?>
                    </button>
                </form>

                <div class="ps-card-footer">
                    <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=ps_download_template'), 'ps_download_template')); ?>" class="ps-text-link">
                        <span class="dashicons dashicons-download"></span>
                        <?php _e('Download Sample Template', 'pocket-showroom'); ?>
                    </a>
                </div>
            </div>

            <!-- Export Card -->
            <div class="ps-tool-card ps-export-card">
                <div class="ps-card-icon"><span class="dashicons dashicons-cloud-download"></span></div>
                <h2><?php _e('Export Products', 'pocket-showroom'); ?></h2>
                <p><?php _e('Download a complete CSV file containing all items.', 'pocket-showroom'); ?></p>
                <div class="ps-export-actions">
                    <form method="post">
                        <?php wp_nonce_field('ps_csv_export', 'ps_export_nonce'); ?>
                        <input type="hidden" name="ps_action" value="export_csv">
                        <button type="submit" class="ps-btn ps-btn-primary ps-full-btn">
                            <?php _e('Export to CSV', 'pocket-showroom'); ?>
                        </button>
                    </form>
                </div>
            </div>
        </div>
        <?php
    }

    private function render_import_ui()
    {
        $filename = sanitize_text_field(wp_unslash((string) ($_GET['file'] ?? '')));
        if (!preg_match(self::IMPORT_FILENAME_PATTERN, $filename)) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Invalid or missing import file.', 'pocket-showroom') . '</p></div>';
            return;
        }

        $import_page_url = esc_url_raw(admin_url('edit.php?post_type=ps_item&page=ps-import'));
        $done_page_url   = esc_url_raw(admin_url('edit.php?post_type=ps_item&page=ps-import&step=done'));
        $batch_nonce     = wp_create_nonce('ps_batch_nonce');
        ?>
        <div id="ps-import-progress" style="background: #fff; padding: 30px; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.08); max-width: 600px; margin: 20px auto;">
            <h3 style="margin-top:0; display:flex; align-items:center; gap:12px; color: #2c3338;">
                <span class="dashicons dashicons-update" id="ps-progress-icon" style="color: #2271b1;"></span>
                <span id="ps-status-title"><?php _e('Analyzing Data...', 'pocket-showroom'); ?></span>
            </h3>

            <div style="margin: 20px 0;">
                <div style="display: flex; justify-content: space-between; margin-bottom: 8px; font-size: 14px; font-weight: 500;">
                    <span id="ps-progress-text">Initializing batch...</span>
                    <span id="ps-progress-percent">0%</span>
                </div>
                <div style="background:#f0f0f1; border-radius:10px; height:12px; overflow:hidden;">
                    <div id="ps-progress-bar" style="background:linear-gradient(90deg, #2271b1, #3598db); height:100%; width:0%; transition:width 0.4s ease; border-radius: 10px;"></div>
                </div>
            </div>

            <div style="background: #f6f7f7; padding: 15px; border-radius: 6px; border: 1px solid #dcdcde;">
                <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; text-align: center;">
                    <div>
                        <div style="font-size: 20px; font-weight: 600; color: #007cba;" id="ps-stats-created">0</div>
                        <div style="font-size: 11px; color: #646970; text-transform: uppercase;"><?php _e('New', 'pocket-showroom'); ?></div>
                    </div>
                    <div>
                        <div style="font-size: 20px; font-weight: 600; color: #2271b1;" id="ps-stats-updated">0</div>
                        <div style="font-size: 11px; color: #646970; text-transform: uppercase;"><?php _e('Updated', 'pocket-showroom'); ?></div>
                    </div>
                    <div>
                        <div style="font-size: 20px; font-weight: 600; color: #d63638;" id="ps-stats-errors">0</div>
                        <div style="font-size: 11px; color: #646970; text-transform: uppercase;"><?php _e('Errors', 'pocket-showroom'); ?></div>
                    </div>
                </div>
            </div>

            <div style="margin-top:25px; display:flex; justify-content:center;">
                <button type="button" id="ps-cancel-import" class="button button-link-delete" style="text-decoration:none;">
                    <?php _e('Cancel Import', 'pocket-showroom'); ?>
                </button>
            </div>
        </div>

        <script>
        jQuery(document).ready(function($) {
            var filename = '<?php echo esc_js($filename); ?>';
            var batchNonce = '<?php echo esc_js($batch_nonce); ?>';
            var importPageUrl = '<?php echo esc_js($import_page_url); ?>';
            var donePageUrl = '<?php echo esc_js($done_page_url); ?>';
            var position = 0;
            var isCancelled = false;
            var consecutiveErrors = 0;
            var maxRetries = 5;

            $('#ps-progress-icon').css('animation', 'rotation 2s infinite linear');

            function processBatch() {
                if (isCancelled) return;

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'ps_process_batch',
                        file: filename,
                        position: position,
                        nonce: batchNonce
                    },
                    timeout: 60000, // 60 seconds timeout
                    success: function(response) {
                        if (isCancelled) return;

                        if (response && response.success) {
                            consecutiveErrors = 0;
                            var data = response.data;
                            if (data.retry) {
                                setTimeout(processBatch, 1200);
                                return;
                            }
                            position = data.position;

                            // Use TOTAL stats from server, no more front-end addition
                            $('#ps-stats-created').text(data.total_stats.created);
                            $('#ps-stats-updated').text(data.total_stats.updated);
                            $('#ps-stats-errors').text(data.total_stats.errors);

                            // Update Progress
                            $('#ps-progress-bar').css('width', data.percentage + '%');
                            $('#ps-progress-percent').text(data.percentage + '%');
                            $('#ps-progress-text').text('Processing sequence ' + position + '...');
                            $('#ps-status-title').text('Importing Products...');

                            if (data.position === 'done') {
                                finishImport(data.total_stats);
                            } else {
                                processBatch();
                            }
                        } else {
                            // If it's a known error (like lost file), don't retry
                            alert('Import stopped: ' + (response && response.data ? response.data.message : 'Unknown error'));
                            window.location.href = importPageUrl;
                        }
                    },
                    error: function(xhr, status, error) {
                        if (isCancelled) return;

                        consecutiveErrors++;
                        if (consecutiveErrors > maxRetries) {
                            $('#ps-progress-icon').css('animation', 'none').removeClass('dashicons-update').addClass('dashicons-warning').css('color', '#d63638');
                            $('#ps-status-title').text('Import Paused (Network Error)');
                            $('#ps-progress-text').text('Stopped after ' + maxRetries + ' consecutive network errors.');
                            return;
                        }

                        // Controlled retry on network errors; server-side stats prevent double counting
                        console.log('Batch error, retrying (' + consecutiveErrors + '/' + maxRetries + ')...', status, error);
                        setTimeout(processBatch, 2000);
                    }
                });
            }

            function finishImport(finalStats) {
                $('#ps-progress-icon').css('animation', 'none').removeClass('dashicons-update').addClass('dashicons-yes-alt').css('color', '#00a32a');
                $('#ps-status-title').text('Import Complete!');
                $('#ps-progress-text').text('All items processed and saved.');
                $('#ps-cancel-import').hide();

                setTimeout(function() {
                    window.location.href = donePageUrl
                        + '&created=' + encodeURIComponent(finalStats.created)
                        + '&updated=' + encodeURIComponent(finalStats.updated)
                        + '&errors=' + encodeURIComponent(finalStats.errors);
                }, 2000);
            }

            $('#ps-cancel-import').on('click', function() {
                if (confirm('Cancel this import? Progress so far will be saved.')) {
                    isCancelled = true;
                    var $btn = $(this);
                    $btn.prop('disabled', true).text('Cancelling...');

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'ps_cancel_import',
                            file: filename,
                            position: position,
                            nonce: batchNonce
                        },
                        timeout: 15000
                    }).always(function() {
                        window.location.href = importPageUrl;
                    });
                }
            });

            // Start processing
            processBatch();
        });
        </script>
        <style>
            @keyframes rotation { from { transform: rotate(0deg); } to { transform: rotate(359deg); } }
        </style>
        <?php
    }

    private function render_done_ui()
    {
        $created = (int) ($_GET['created'] ?? 0);
        $updated = (int) ($_GET['updated'] ?? 0);
        $errors  = (int) ($_GET['errors'] ?? 0);
        ?>
        <div style="background: #fff; padding: 40px; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.08); max-width: 600px; margin: 20px auto; text-align: center;">
            <div style="background: #e7f4e9; color: #1e8c45; width: 64px; height: 64px; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;">
                <span class="dashicons dashicons-yes-alt" style="font-size: 32px; height: 32px; width: 32px;"></span>
            </div>
            <h2 style="margin: 0 0 10px; font-weight: 600;"><?php _e('Success!', 'pocket-showroom'); ?></h2>
            <p style="color: #646970; margin-bottom: 30px;"><?php _e('Your product database has been updated.', 'pocket-showroom'); ?></p>

            <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; background: #f6f7f7; padding: 20px; border-radius: 8px; border: 1px solid #dcdcde; margin-bottom: 30px;">
                <div>
                    <div style="font-size: 24px; font-weight: 700; color: #2c3338;"><?php echo $created; ?></div>
                    <div style="font-size: 12px; color: #646970;"><?php _e('Created', 'pocket-showroom'); ?></div>
                </div>
                <div>
                    <div style="font-size: 24px; font-weight: 700; color: #2c3338;"><?php echo $updated; ?></div>
                    <div style="font-size: 12px; color: #646970;"><?php _e('Updated', 'pocket-showroom'); ?></div>
                </div>
                <div>
                    <div style="font-size: 24px; font-weight: 700; color: #d63638;"><?php echo $errors; ?></div>
                    <div style="font-size: 12px; color: #646970;"><?php _e('Errors', 'pocket-showroom'); ?></div>
                </div>
            </div>

            <div style="display: flex; gap: 15px; justify-content: center;">
                <a href="<?php echo esc_url(admin_url('edit.php?post_type=ps_item')); ?>" class="button button-primary button-large"><?php _e('View All Items', 'pocket-showroom'); ?></a>
                <a href="<?php echo esc_url(admin_url('edit.php?post_type=ps_item&page=ps-import')); ?>" class="button button-large"><?php _e('Import More', 'pocket-showroom'); ?></a>
            </div>
        </div>
        <?php
    }

    /**
     * AJAX 分批导入处理器：
     * - 使用 $batch_position 锁定原始游标位置，修复 Batch 0 重试导致的重复导入；
     * - 显式传入 fgetcsv 第 5 参数 '\\' 消除 PHP 8.4 弃用警告；
     * - 使用连续行计数器记录真实 CSV 行号而非字节偏移量。
     */
    public function handle_batch_process()
    {
        check_ajax_referer('ps_batch_nonce', 'nonce');

        // Security (v3.6.7): capability check + strict filename validation (anti path traversal)
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied.'], 403);
        }

        $filename       = sanitize_text_field(wp_unslash((string) ($_POST['file'] ?? '')));
        $position       = max(0, (int) ($_POST['position'] ?? 0));
        $batch_position = $position;
        $batch_size     = 10;

        // v3.6.8 fix: wp_generate_password() emits mixed-case alphanumerics,
        // so the v3.6.7 pattern ([a-z0-9] only, no /i) rejected ~99% of legit import files.
        if (!preg_match(self::IMPORT_FILENAME_PATTERN, $filename)) {
            wp_send_json_error(['message' => 'Invalid file reference.'], 400);
        }

        $upload_dir = wp_upload_dir();
        $file_path  = $upload_dir['basedir'] . '/ps-imports/' . $filename;
        $log_path   = $upload_dir['basedir'] . '/ps-imports/import.log';

        if (!file_exists($file_path)) {
            wp_send_json_error(['message' => 'File lost']);
        }

        // --- STATEFUL STATS ---
        // 仅在瞬态不存在时初始化，绝不因 $position === 0 清空（修复 Batch 0 重放重复导入）
        $stats_key = 'ps_import_' . md5($filename);
        $total_stats = get_transient($stats_key);
        if (!$total_stats || !is_array($total_stats)) {
            $total_stats = [
                'created'             => 0,
                'updated'             => 0,
                'errors'              => 0,
                'processed_rows'      => 0,
                'processed_positions' => [],
                'batch_results'       => [],
            ];
        } else {
            if (!isset($total_stats['processed_positions']) || !is_array($total_stats['processed_positions'])) {
                $total_stats['processed_positions'] = [];
            }
            if (!isset($total_stats['batch_results']) || !is_array($total_stats['batch_results'])) {
                $total_stats['batch_results'] = [];
            }
            if (!isset($total_stats['processed_rows'])) {
                $total_stats['processed_rows'] = 0;
            }
        }

        $batch_lock_key = $this->get_batch_lock_key($filename, $batch_position);
        if (!$this->acquire_lock($batch_lock_key, 120)) {
            $file_size = max(1, (int) filesize($file_path));
            wp_send_json_success([
                'position'    => $batch_position,
                'percentage'  => floor(($batch_position / $file_size) * 100),
                'total_stats' => $total_stats,
                'retry'       => true,
            ]);
            return;
        }

        try {
            self::$importing = true;

            // 幂等重放检测：使用原始 $batch_position 判断（覆盖 Batch 0 及所有后续批次）
            if (in_array($batch_position, $total_stats['processed_positions'], true)) {
                $file_size = max(1, (int) filesize($file_path));
                $recorded_position = $total_stats['batch_results'][(string) $batch_position] ?? $batch_position;
                $percentage = $recorded_position === 'done'
                    ? 100
                    : floor((((int) $recorded_position) / $file_size) * 100);

                wp_send_json_success([
                    'position'    => $recorded_position,
                    'percentage'  => $percentage,
                    'total_stats' => $total_stats,
                ]);
                return;
            }

            $handle = fopen($file_path, 'rb');
            if (!$handle) {
                wp_send_json_error(['message' => 'Unable to open CSV file.']);
            }

            // --- DELIMITER AUTO-DETECTION ---
            $first_line = fgets($handle);
            $delimiter = (strpos((string) $first_line, ';') !== false && strpos((string) $first_line, ',') === false) ? ';' : ',';
            rewind($handle);

            // --- HEADER MAPPING ---
            $headers = fgetcsv($handle, 0, $delimiter, '"', '\\');
            if (!$headers) {
                fclose($handle);
                wp_send_json_error(['message' => 'Empty CSV header.']);
            }
            $mapping = $this->auto_map_headers($headers);

            // Batch 0 读取表头后文件指针正好位于第 1 条数据行；后续批次直接定位到上次游标
            if ($batch_position > 0) {
                fseek($handle, $batch_position);
            }

            $b_created = 0;
            $b_updated = 0;
            $b_errors  = 0;
            $processed = 0;
            $base_rows = (int) $total_stats['processed_rows'];

            while ($processed < $batch_size && ($data = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
                $processed++;
                // 记录真实 CSV 行号（第 1 行为表头，数据从第 2 行起算）
                $csv_row_num = $base_rows + $processed + 1;

                $non_empty = array_filter($data, static function ($cell) {
                    return trim((string) $cell) !== '';
                });
                if (empty($non_empty)) {
                    continue;
                }

                $sku = (isset($mapping['sku']) && $mapping['sku'] !== false && isset($data[$mapping['sku']]))
                    ? $this->normalize_sku((string) $data[$mapping['sku']])
                    : 'N/A';
                error_log(sprintf("[%s] >>> Row %d | SKU=%s | processing...\n", date('H:i:s'), $csv_row_num, $sku), 3, $log_path);

                $result = $this->process_single_row($data, $mapping, $log_path);
                if ($result === 'created') {
                    $b_created++;
                } elseif ($result === 'updated') {
                    $b_updated++;
                } elseif ($result === 'error') {
                    $b_errors++;
                }

                error_log(sprintf("[%s] <<< Row %d | SKU=%s | result=%s\n", date('H:i:s'), $csv_row_num, $sku, $result), 3, $log_path);
            }

            $new_position = (int) ftell($handle);
            $file_size    = max(1, (int) filesize($file_path));
            $is_done      = feof($handle) || ($new_position >= $file_size);
            fclose($handle);

            // Update Global Stats using original $batch_position key
            $total_stats['created'] += $b_created;
            $total_stats['updated'] += $b_updated;
            $total_stats['errors']  += $b_errors;
            $total_stats['processed_rows'] += $processed;
            $total_stats['processed_positions'][] = $batch_position;
            $total_stats['batch_results'][(string) $batch_position] = $is_done ? 'done' : $new_position;
            set_transient($stats_key, $total_stats, HOUR_IN_SECONDS);

            if ($is_done) {
                delete_transient($stats_key);
                @unlink($file_path);
                $new_position = 'done';
                $percentage   = 100;
            } else {
                $percentage = floor(($new_position / $file_size) * 100);
            }

            wp_send_json_success([
                'position'    => $new_position,
                'percentage'  => $percentage,
                'total_stats' => $total_stats,
            ]);
        } finally {
            self::$importing = false;
            $this->release_lock($batch_lock_key);
        }
    }

    /**
     * 两阶段智能表头映射（严格保证单列绝不会同时映射到两个字段）：
     * - 第一阶段：归一化后精确匹配；
     * - 第二阶段：对未分配列与未映射字段做子串匹配，按关键词长度降序与起始位置升序择优。
     *
     * @param array $headers CSV 首行表头数组。
     * @return array<string, int|false> 字段键到列下标的映射表。
     */
    private function auto_map_headers($headers)
    {
        $map = [
            'title' => false, 'sku' => false, 'price' => false, 'category' => false,
            'desc' => false, 'material' => false, 'moq' => false, 'loading' => false,
            'lead_time' => false, 'images' => false, 'variants' => false, 'custom' => false,
        ];

        $keywords = [
            'title'     => ['name', 'product name', 'product title', 'title', '标题', '产品名称', '款名', '产品名'],
            'sku'       => ['sku', 'model', 'model no', 'item #', 'item no', 'code', '型号', '货号', '项目号', '编号'],
            'price'     => ['price', 'list price', 'exw', 'exw price', 'fob', '价格', '单价', '美金价'],
            'category'  => ['category', 'category name', 'taxonomy', 'collection', '系列', '分类', '类目'],
            'desc'      => ['description', 'content', 'details', 'info', '详情', '描述', '介绍'],
            'material'  => ['material', 'fabric', 'wood', '质地', '材质', '面料'],
            'moq'       => ['moq', 'minimum', 'order qty', '起订量', '最小起订'],
            'loading'   => ['loading', 'pack', 'container', '40hq', '装箱', '装柜'],
            'lead_time' => ['lead time', 'delivery time', 'lead', 'delivery', 'time', 'days', '交期', '货期', '生产周期'],
            'images'    => ['images', 'image', 'photo', 'url', 'pic', 'link', '图片', '照片', '图链'],
            'variants'  => ['variants', 'variant', 'size variants', 'size', 'color', 'dimension', '属性', '规格', '尺寸', '颜色'],
            'custom'    => ['custom fields', 'custom', 'extra', 'specs', 'spec', 'parameter', '参数', '自定义', '备注'],
        ];

        $normalized = [];
        foreach ($headers as $idx => $header) {
            $raw_header = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $header);
            $h = strtolower(trim($raw_header));
            $h = trim((string) preg_replace('/\s+/u', ' ', $h));
            if ($h === '') {
                continue;
            }
            $normalized[$idx] = [
                'raw'   => $h,
                'clean' => rtrim($h, ".:： "),
            ];
        }

        $used_cols = [];

        // 第一阶段：精确匹配（命中即锁定该列，避免被后续字段重复占用）
        foreach ($normalized as $idx => $info) {
            foreach ($keywords as $key => $kws) {
                if ($map[$key] !== false) {
                    continue;
                }
                foreach ($kws as $kw) {
                    if ($info['raw'] === $kw || $info['clean'] === $kw) {
                        $map[$key] = $idx;
                        $used_cols[$idx] = true;
                        break 2;
                    }
                }
            }
        }

        // 第二阶段：子串匹配（仅针对尚未占用的列与未映射的字段，按关键词特异度排序）
        $candidates = [];
        $field_order = array_flip(array_keys($keywords));
        foreach ($normalized as $idx => $info) {
            if (isset($used_cols[$idx])) {
                continue;
            }
            foreach ($keywords as $key => $kws) {
                if ($map[$key] !== false) {
                    continue;
                }
                foreach ($kws as $kw) {
                    $pos = strpos($info['raw'], $kw);
                    if ($pos !== false) {
                        $kw_len = function_exists('mb_strlen') ? mb_strlen($kw, 'UTF-8') : strlen($kw);
                        $candidates[] = [
                            'idx'         => $idx,
                            'key'         => $key,
                            'kw_len'      => $kw_len,
                            'pos'         => $pos,
                            'field_order' => $field_order[$key],
                        ];
                    }
                }
            }
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['kw_len'] !== $b['kw_len']) {
                return $b['kw_len'] <=> $a['kw_len'];
            }
            if ($a['pos'] !== $b['pos']) {
                return $a['pos'] <=> $b['pos'];
            }
            if ($a['idx'] !== $b['idx']) {
                return $a['idx'] <=> $b['idx'];
            }
            return $a['field_order'] <=> $b['field_order'];
        });

        foreach ($candidates as $cand) {
            $idx = $cand['idx'];
            $key = $cand['key'];
            if ($map[$key] !== false || isset($used_cols[$idx])) {
                continue;
            }
            $map[$key] = $idx;
            $used_cols[$idx] = true;
        }

        return $map;
    }

    /**
     * 处理单行 CSV 商品数据（支持全量新建与增量局部更新）。
     * 更新已有商品时，仅覆盖 CSV 中真实存在的列，避免局部更新误清空未提供的字段与展示开关。
     *
     * @param array  $data     单行 CSV 列值。
     * @param array  $map      表头字段映射。
     * @param string $log_path 日志文件路径。
     * @return string 'created' | 'updated' | 'skipped' | 'error'
     */
    private function process_single_row($data, $map, $log_path = '')
    {
        $has_title     = ($map['title'] !== false);
        $has_price     = ($map['price'] !== false);
        $has_category  = ($map['category'] !== false);
        $has_desc      = ($map['desc'] !== false);
        $has_material  = ($map['material'] !== false);
        $has_moq       = ($map['moq'] !== false);
        $has_loading   = ($map['loading'] !== false);
        $has_lead_time = ($map['lead_time'] !== false);
        $has_images    = ($map['images'] !== false);
        $has_variants  = ($map['variants'] !== false);
        $has_custom    = ($map['custom'] !== false);

        $title_val         = ($has_title && isset($data[$map['title']])) ? trim((string) $data[$map['title']]) : '';
        $sku_val           = ($map['sku'] !== false && isset($data[$map['sku']])) ? trim((string) $data[$map['sku']]) : '';

        if ($title_val === '' && $sku_val === '') {
            return 'skipped';
        }

        $sku               = $this->normalize_sku($sku_val);
        $title             = sanitize_text_field($title_val !== '' ? $title_val : $sku);
        $price             = ($has_price && isset($data[$map['price']])) ? sanitize_text_field((string) $data[$map['price']]) : '';
        $category          = ($has_category && isset($data[$map['category']])) ? sanitize_text_field((string) $data[$map['category']]) : '';
        $description       = ($has_desc && isset($data[$map['desc']])) ? wp_kses_post((string) $data[$map['desc']]) : '';
        $material          = ($has_material && isset($data[$map['material']])) ? sanitize_text_field((string) $data[$map['material']]) : '';
        $moq               = ($has_moq && isset($data[$map['moq']])) ? sanitize_text_field((string) $data[$map['moq']]) : '';
        $loading           = ($has_loading && isset($data[$map['loading']])) ? sanitize_text_field((string) $data[$map['loading']]) : '';
        $lead_time         = ($has_lead_time && isset($data[$map['lead_time']])) ? sanitize_text_field((string) $data[$map['lead_time']]) : '';
        $images_raw        = ($has_images && isset($data[$map['images']])) ? (string) $data[$map['images']] : '';
        $variants_raw      = ($has_variants && isset($data[$map['variants']])) ? (string) $data[$map['variants']] : '';
        $custom_fields_raw = ($has_custom && isset($data[$map['custom']])) ? (string) $data[$map['custom']] : '';

        if ($sku === '') {
            if ($log_path) {
                error_log(sprintf("[%s] !!! Missing SKU, row skipped to avoid duplicate product creation.\n", date('H:i:s')), 3, $log_path);
            }
            return 'error';
        }

        $sku_lock_key = $this->get_sku_lock_key($sku);
        if (!$this->acquire_lock($sku_lock_key, 60)) {
            if ($log_path) {
                error_log(sprintf("[%s] !!! SKU=%s is locked by another request, row skipped.\n", date('H:i:s'), $sku), 3, $log_path);
            }
            return 'error';
        }

        try {
            $existing_ids = $this->find_products_by_sku($sku);
            $existing_id  = !empty($existing_ids) ? (int) $existing_ids[0] : 0;

            if (count($existing_ids) > 1 && $log_path) {
                error_log(sprintf("[%s] !!! SKU=%s already has %d products, updating the first match only.\n", date('H:i:s'), $sku, count($existing_ids)), 3, $log_path);
            }

            if ($existing_id > 0) {
                // 增量更新：仅当 CSV 实际包含标题/描述列时才覆盖，保护既有内容
                $post_data = [
                    'ID'            => $existing_id,
                    'post_status'   => 'publish',
                    'post_type'     => 'ps_item',
                    'post_date'     => current_time('mysql'), // Force to top of the list
                    'post_date_gmt' => current_time('mysql', 1),
                ];
                if ($has_title && $title_val !== '') {
                    $post_data['post_title'] = $title;
                }
                if ($has_desc) {
                    $post_data['post_content'] = $description;
                }
                $post_id = wp_update_post($post_data);
            } else {
                $post_data = [
                    'post_title'    => $title,
                    'post_content'  => $description,
                    'post_status'   => 'publish',
                    'post_type'     => 'ps_item',
                    'post_date'     => current_time('mysql'), // Force to top of the list
                    'post_date_gmt' => current_time('mysql', 1),
                ];
                $post_id = wp_insert_post($post_data);
            }

            if (!$post_id || is_wp_error($post_id)) {
                return 'error';
            }

            $is_new = ($existing_id === 0);

            // SKU 与展示开关始终写入
            update_post_meta($post_id, '_ps_model', $sku);
            update_post_meta($post_id, '_ps_show_model', '1');

            // 标量字段与对应可见性开关：新建全写，更新仅写 CSV 中出现的列
            $scalar_fields = [
                [$has_price, '_ps_list_price', '_ps_show_list_price', $price],
                [$has_material, '_ps_material', '_ps_show_material', $material],
                [$has_moq, '_ps_moq', '_ps_show_moq', $moq],
                [$has_loading, '_ps_loading', '_ps_show_loading', $loading],
                [$has_lead_time, '_ps_lead_time', '_ps_show_lead_time', $lead_time],
            ];
            foreach ($scalar_fields as $field_def) {
                [$col_present, $meta_key, $toggle_key, $field_val] = $field_def;
                if ($is_new || $col_present) {
                    update_post_meta($post_id, $meta_key, $field_val);
                    update_post_meta($post_id, $toggle_key, $field_val !== '' ? '1' : '0');
                }
            }

            // Variants (尺寸规格)
            if ($is_new || $has_variants) {
                $variants_trimmed = trim($variants_raw);
                update_post_meta($post_id, '_ps_show_sizes', $variants_trimmed !== '' ? '1' : '0');

                if ($variants_trimmed !== '') {
                    $variants_array = [];
                    $variant_items = explode('|', $variants_trimmed);
                    foreach ($variant_items as $v_item) {
                        $parts = explode(':', trim($v_item), 2);
                        if (count($parts) === 2) {
                            $v_label = sanitize_text_field($parts[0]);
                            $v_value = sanitize_text_field($parts[1]);
                            if ($v_label !== '' || $v_value !== '') {
                                $variants_array[] = [
                                    'label' => $v_label,
                                    'value' => $v_value,
                                    'show'  => '1',
                                ];
                            }
                        }
                    }
                    update_post_meta($post_id, '_ps_size_variants', $variants_array);
                } elseif (!$is_new && $has_variants) {
                    update_post_meta($post_id, '_ps_size_variants', []);
                }
            }

            // Category
            if ($has_category && $category !== '') {
                $categories = array_values(array_filter(array_map('trim', explode(',', $category)), static function ($c) {
                    return $c !== '';
                }));
                if (!empty($categories)) {
                    wp_set_object_terms($post_id, $categories, 'ps_category', false);
                }
            }

            // Custom Fields (动态参数)
            if ($is_new || $has_custom) {
                $custom_trimmed = trim($custom_fields_raw);
                update_post_meta($post_id, '_ps_show_custom_fields', $custom_trimmed !== '' ? '1' : '0');

                if ($custom_trimmed !== '') {
                    $specs_array = [];
                    $spec_items = explode('|', $custom_trimmed);
                    foreach ($spec_items as $s_item) {
                        $parts = explode(':', trim($s_item), 2);
                        if (count($parts) === 2) {
                            $s_key = sanitize_text_field($parts[0]);
                            $s_val = sanitize_text_field($parts[1]);
                            if ($s_key !== '') {
                                $specs_array[] = [
                                    'key'  => $s_key,
                                    'val'  => $s_val,
                                    'show' => '1',
                                ];
                            }
                        }
                    }
                    update_post_meta($post_id, '_ps_dynamic_specs', $specs_array);
                } elseif (!$is_new && $has_custom) {
                    update_post_meta($post_id, '_ps_dynamic_specs', []);
                }
            }

            // Images
            if ($has_images && trim($images_raw) !== '') {
                $urls = array_map('trim', explode(',', $images_raw));
                $gallery_ids = [];
                $is_first = true;
                $img_index = 0;
                foreach ($urls as $url) {
                    if ($url === '') {
                        continue;
                    }
                    $att_id = $this->upload_image_from_url(esc_url_raw($url), (int) $post_id, $is_first, $sku, ++$img_index, $log_path);
                    if ($att_id) {
                        $gallery_ids[] = $att_id;
                    }
                    $is_first = false;
                }
                if (!empty($gallery_ids)) {
                    update_post_meta($post_id, '_ps_gallery_images', implode(',', $gallery_ids));
                }
            }

            return $existing_id ? 'updated' : 'created';
        } finally {
            $this->release_lock($sku_lock_key);
        }
    }

    private function get_product_by_sku($sku)
    {
        $posts = $this->find_products_by_sku($sku, 1);
        return !empty($posts) ? $posts[0] : false;
    }

    private function find_products_by_sku($sku, $limit = -1)
    {
        $sku = $this->normalize_sku($sku);
        if ($sku === '') {
            return [];
        }

        $args = [
            'post_type'      => 'ps_item',
            'post_status'    => ['publish', 'draft', 'pending', 'future', 'private'],
            'meta_query'     => [
                'relation' => 'OR',
                [
                    'key'   => '_ps_model',
                    'value' => $sku,
                ],
                [
                    'key'   => '_bfs_sku',
                    'value' => $sku,
                ],
            ],
            'fields'         => 'ids',
            'posts_per_page' => $limit,
            'orderby'        => 'ID',
            'order'          => 'ASC',
        ];

        return array_map('intval', get_posts($args));
    }

    private function normalize_sku($sku)
    {
        $sku = sanitize_text_field((string) $sku);
        $sku = preg_replace('/\s+/u', ' ', $sku);
        return trim((string) $sku);
    }

    private function get_batch_lock_key($filename, $position)
    {
        return 'ps_batch_lock_' . md5($filename . ':' . (string) $position);
    }

    private function get_sku_lock_key($sku)
    {
        return 'ps_sku_lock_' . md5($this->normalize_sku($sku));
    }

    private function acquire_lock($key, $ttl = 120)
    {
        $now = time();
        $existing = (int) get_option($key, 0);

        if ($existing > 0 && ($now - $existing) < $ttl) {
            return false;
        }

        if ($existing > 0) {
            delete_option($key);
        }

        return add_option($key, (string) $now, '', 'no');
    }

    private function release_lock($key)
    {
        delete_option($key);
    }

    /**
     * 从远程 URL 安全下载图片并写入媒体库：
     * - 校验 http/https 协议与 wp_http_validate_url()，兼容 PHP 7.4（不再使用 str_contains）；
     * - 对无路径 URL（如 https://example.com）做 (string) 转换避免 PHP 8.4 pathinfo TypeError；
     * - 强制扩展名白名单与 sanitize_file_name($sku) 防路径注入。
     *
     * @param string $url         远程图片链接。
     * @param int    $post_id     关联商品文章 ID。
     * @param bool   $is_featured 是否设为特色图。
     * @param string $sku         商品型号，用于生成图片文件名。
     * @param int    $img_index   图片序号。
     * @param string $log_path    日志文件路径。
     * @return int|false 成功返回附件 ID，失败返回 false。
     */
    private function upload_image_from_url($url, $post_id, $is_featured = false, $sku = '', $img_index = 0, $log_path = '')
    {
        $url = trim((string) $url);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (
            $url === ''
            || !in_array($scheme, ['http', 'https'], true)
            || (function_exists('wp_http_validate_url') && !wp_http_validate_url($url))
        ) {
            if ($log_path) {
                error_log(sprintf("[%s]   IMG-%02d | INVALID URL: %s\n", date('H:i:s'), $img_index, $url), 3, $log_path);
            }
            return false;
        }

        if (!function_exists('download_url') || !function_exists('media_handle_sideload')) {
            if (file_exists(ABSPATH . 'wp-admin/includes/image.php')) {
                require_once ABSPATH . 'wp-admin/includes/image.php';
            }
            if (file_exists(ABSPATH . 'wp-admin/includes/file.php')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            if (file_exists(ABSPATH . 'wp-admin/includes/media.php')) {
                require_once ABSPATH . 'wp-admin/includes/media.php';
            }
        }

        $short_url = strlen($url) > 80 ? substr($url, 0, 77) . '...' : $url;

        // --- STEP 1: JSON Mapping File Lookup (in-memory cached per request) ---
        $map = $this->get_image_map();
        if (isset($map[$url])) {
            $cached_id = (int) ($map[$url]['attachment_id'] ?? 0);
            if ($cached_id > 0 && get_post($cached_id)) {
                if ($is_featured) {
                    set_post_thumbnail($post_id, $cached_id);
                }
                if ($log_path) {
                    error_log(sprintf("[%s]   IMG-%02d | CACHE HIT | attachment_id=%d | url=%s\n", date('H:i:s'), $img_index, $cached_id, $short_url), 3, $log_path);
                }
                return $cached_id;
            }
            if ($log_path) {
                error_log(sprintf("[%s]   IMG-%02d | STALE ENTRY (id=%d deleted), re-downloading...\n", date('H:i:s'), $img_index, $cached_id), 3, $log_path);
            }
            unset($map[$url]);
            $this->image_map_cache = $map;
        }

        if ($log_path) {
            error_log(sprintf("[%s]   IMG-%02d | DOWNLOADING | %s\n", date('H:i:s'), $img_index, $short_url), 3, $log_path);
        }

        // --- STEP 2: Download ---
        $start_download = microtime(true);
        $tmp = download_url($url);
        $download_time = round((microtime(true) - $start_download) * 1000);

        if (is_wp_error($tmp)) {
            if ($log_path) {
                error_log(sprintf("[%s]   IMG-%02d | DOWNLOAD FAILED (%dms) | error=%s | url=%s\n", date('H:i:s'), $img_index, $download_time, $tmp->get_error_message(), $short_url), 3, $log_path);
            }
            return false;
        }

        $file_size = file_exists((string) $tmp) ? (int) filesize((string) $tmp) : 0;
        if ($log_path) {
            error_log(sprintf("[%s]   IMG-%02d | DOWNLOADED (%dms, %s) | uploading to media library...\n", date('H:i:s'), $img_index, $download_time, size_format($file_size)), 3, $log_path);
        }

        // --- STEP 3: Rename & Upload to Media Library ---
        $url_path = (string) parse_url($url, PHP_URL_PATH);
        $raw_ext  = strtolower((string) pathinfo($url_path, PATHINFO_EXTENSION));
        $orig_ext = in_array($raw_ext, self::ALLOWED_IMAGE_EXTENSIONS, true) ? $raw_ext : 'jpg';

        $safe_sku = sanitize_file_name((string) $sku);
        if ($safe_sku === '') {
            $safe_sku = 'product';
        }
        $new_filename = $safe_sku . '-' . str_pad((string) $img_index, 2, '0', STR_PAD_LEFT) . '.' . $orig_ext;

        $file_array = ['name' => $new_filename, 'tmp_name' => $tmp];
        $id = media_handle_sideload($file_array, (int) $post_id);

        if (is_wp_error($id)) {
            @unlink((string) $file_array['tmp_name']);
            if ($log_path) {
                error_log(sprintf("[%s]   IMG-%02d | UPLOAD FAILED | error=%s | filename=%s\n", date('H:i:s'), $img_index, $id->get_error_message(), $new_filename), 3, $log_path);
            }
            return false;
        }

        $local_url = wp_get_attachment_url((int) $id);
        $this->save_image_mapping($url, (int) $id, (string) $local_url);

        if ($is_featured) {
            set_post_thumbnail($post_id, (int) $id);
        }
        $featured_tag = $is_featured ? ' [FEATURED]' : '';
        if ($log_path) {
            error_log(sprintf("[%s]   IMG-%02d | OK%s | id=%d | filename=%s | local=%s\n", date('H:i:s'), $img_index, $featured_tag, (int) $id, $new_filename, (string) $local_url), 3, $log_path);
        }

        return (int) $id;
    }

    private function get_image_map_file_path(): string
    {
        $upload_dir = wp_upload_dir();
        return $upload_dir['basedir'] . '/ps-imports/image-url-map.json';
    }

    /**
     * 读取图片 URL 映射表（单次请求内走内存缓存，减少磁盘 I/O）。
     *
     * @return array<string, array<string, mixed>>
     */
    private function get_image_map(): array
    {
        $path = $this->get_image_map_file_path();
        if ($this->image_map_cache !== null && $this->image_map_cache_path === $path) {
            return $this->image_map_cache;
        }

        $data = [];
        if (file_exists($path)) {
            $json = file_get_contents($path);
            $decoded = is_string($json) ? json_decode($json, true) : null;
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }

        $this->image_map_cache = $data;
        $this->image_map_cache_path = $path;
        return $this->image_map_cache;
    }

    private function save_image_mapping($original_url, $attachment_id, $local_url): void
    {
        $map = $this->get_image_map();
        $map[$original_url] = [
            'attachment_id' => $attachment_id,
            'local_url'     => $local_url,
            'imported_at'   => current_time('mysql'),
        ];
        $this->image_map_cache = $map;

        $path = $this->get_image_map_file_path();
        $this->image_map_cache_path = $path;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        file_put_contents($path, json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /**
     * 防范 CSV 公式注入（DDE/Excel 宏执行）：
     * 若单元格以 =、+、-、@、\t 或 \r 开头，则前置单引号进行中性化处理。
     *
     * @param mixed $value 原始单元格值。
     * @return string 安全可导出的字符串。
     */
    private function escape_csv_cell($value): string
    {
        $str = (string) $value;
        if ($str === '') {
            return '';
        }
        $first = $str[0];
        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $str;
        }
        return $str;
    }

    /**
     * 将尺寸规格数组格式化为 "Label:Value | ..." 导出字符串，与导入格式完全对称。
     *
     * @param mixed $variants _ps_size_variants 元数据值。
     * @return string 格式化后的规格字符串。
     */
    private function format_variants_for_export($variants): string
    {
        if (!is_array($variants) || empty($variants)) {
            return '';
        }

        $pairs = [];
        foreach ($variants as $variant) {
            if (!is_array($variant)) {
                continue;
            }
            $label = trim((string) ($variant['label'] ?? ''));
            $value = trim((string) ($variant['value'] ?? ''));
            if ($label !== '' || $value !== '') {
                $pairs[] = $label . ':' . $value;
            }
        }

        return implode(' | ', $pairs);
    }

    /**
     * 将动态参数数组格式化为 "Key:Val | ..." 导出字符串，与导入格式完全对称。
     *
     * @param mixed $specs _ps_dynamic_specs 元数据值。
     * @return string 格式化后的参数字符串。
     */
    private function format_specs_for_export($specs): string
    {
        if (!is_array($specs) || empty($specs)) {
            return '';
        }

        $pairs = [];
        foreach ($specs as $spec) {
            if (!is_array($spec)) {
                continue;
            }
            $key = trim((string) ($spec['key'] ?? ''));
            $val = trim((string) ($spec['val'] ?? ''));
            if ($key !== '') {
                $pairs[] = $key . ':' . $val;
            }
        }

        return implode(' | ', $pairs);
    }

    /**
     * 组装单个产品的 CSV 导出行：
     * 使用原始 post_title / post_content 避免 HTML 实体被二次污染，
     * 完整导出 Variants 与 Specs，并对全部单元格执行公式注入转义。
     *
     * @param int $id 产品文章 ID。
     * @return array<int, string>
     */
    private function build_export_row(int $id): array
    {
        $sku   = (string) get_post_meta($id, '_ps_model', true);
        $price = (string) get_post_meta($id, '_ps_list_price', true);

        $terms = get_the_terms($id, 'ps_category');
        $cat   = ($terms && !is_wp_error($terms)) ? implode(', ', wp_list_pluck($terms, 'name')) : '';

        // Images (主图 + 图库去重)
        $imgs = [];
        if (has_post_thumbnail($id)) {
            $thumb_url = wp_get_attachment_url((int) get_post_thumbnail_id($id));
            if ($thumb_url) {
                $imgs[] = $thumb_url;
            }
        }
        $gallery = (string) get_post_meta($id, '_ps_gallery_images', true);
        if ($gallery !== '') {
            foreach (explode(',', $gallery) as $gid) {
                $gid_int = (int) trim($gid);
                if ($gid_int <= 0) {
                    continue;
                }
                $url = wp_get_attachment_url($gid_int);
                if ($url && !in_array($url, $imgs, true)) {
                    $imgs[] = $url;
                }
            }
        }

        $variants_str = $this->format_variants_for_export(get_post_meta($id, '_ps_size_variants', true));
        $specs_str    = $this->format_specs_for_export(get_post_meta($id, '_ps_dynamic_specs', true));

        $raw_row = [
            (string) get_post_field('post_title', $id),
            $sku,
            $price,
            $cat,
            (string) get_post_field('post_content', $id),
            (string) get_post_meta($id, '_ps_material', true),
            (string) get_post_meta($id, '_ps_moq', true),
            (string) get_post_meta($id, '_ps_loading', true),
            (string) get_post_meta($id, '_ps_lead_time', true),
            implode(',', $imgs),
            $variants_str,
            $specs_str,
        ];

        return array_map([$this, 'escape_csv_cell'], $raw_row);
    }

    /**
     * 分页批量导出全部已发布商品为 UTF-8 CSV（每页 200 条，防大数据量内存溢出）。
     */
    public function process_csv_export()
    {
        check_admin_referer('ps_csv_export', 'ps_export_nonce');
        if (!current_user_can('manage_options')) {
            return;
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=pocket-showroom-' . date('Y-m-d') . '.csv');
        header('Pragma: no-cache');
        header('Expires: 0');

        $output = fopen('php://output', 'w');
        fwrite($output, "\xEF\xBB\xBF"); // UTF-8 BOM

        fputcsv(
            $output,
            ['Name', 'Model', 'Price', 'Category', 'Description', 'Material', 'MOQ', 'Loading', 'Lead Time', 'Images', 'Variants', 'Specs'],
            ',',
            '"',
            '\\'
        );

        $paged    = 1;
        $per_page = 200;

        try {
            do {
                $query = new WP_Query([
                    'post_type'              => 'ps_item',
                    'post_status'            => 'publish',
                    'posts_per_page'         => $per_page,
                    'paged'                  => $paged,
                    'orderby'                => 'ID',
                    'order'                  => 'ASC',
                    'no_found_rows'          => false,
                    'update_post_meta_cache' => true,
                    'update_post_term_cache' => true,
                ]);

                if ($query->have_posts()) {
                    while ($query->have_posts()) {
                        $query->the_post();
                        $id = (int) get_the_ID();
                        fputcsv($output, $this->build_export_row($id), ',', '"', '\\');
                    }
                }

                $max_pages = (int) $query->max_num_pages;
                $paged++;
                wp_reset_postdata();
            } while ($paged <= $max_pages);
        } finally {
            wp_reset_postdata();
        }

        fclose($output);
        exit;
    }

    public function handle_template_download()
    {
        check_admin_referer('ps_download_template');
        // Security (v3.6.7): capability check
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'pocket-showroom'));
        }
        $file = PS_CORE_PATH . 'assets/sample-import.csv';
        if (!file_exists($file)) {
            wp_die(esc_html__('Template not found', 'pocket-showroom'));
        }

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename=showroom-template.csv');
        readfile($file);
        exit;
    }

    /**
     * AJAX 取消正在进行的导入任务：
     * 校验 Nonce、管理员权限和暂存文件名格式后，删除暂存 CSV、清理进度瞬态并释放批次锁。
     */
    public function handle_cancel_import()
    {
        // Security (v3.6.7): nonce + capability check (was a no-op open to any logged-in user)
        check_ajax_referer('ps_batch_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied.'], 403);
        }

        $filename = sanitize_text_field(wp_unslash((string) ($_POST['file'] ?? '')));
        if (!preg_match(self::IMPORT_FILENAME_PATTERN, $filename)) {
            wp_send_json_error(['message' => 'Invalid file reference.'], 400);
        }

        $position   = max(0, (int) ($_POST['position'] ?? 0));
        $upload_dir = wp_upload_dir();
        $file_path  = $upload_dir['basedir'] . '/ps-imports/' . $filename;
        $stats_key  = 'ps_import_' . md5($filename);

        $total_stats = get_transient($stats_key);
        $positions_to_unlock = [$position, 0];
        if (is_array($total_stats) && !empty($total_stats['processed_positions']) && is_array($total_stats['processed_positions'])) {
            foreach ($total_stats['processed_positions'] as $pos) {
                $positions_to_unlock[] = max(0, (int) $pos);
            }
        }
        foreach (array_unique($positions_to_unlock) as $pos) {
            $this->release_lock($this->get_batch_lock_key($filename, $pos));
        }

        delete_transient($stats_key);

        if (file_exists($file_path)) {
            @unlink($file_path);
        }

        wp_send_json_success(['cancelled' => true]);
    }
}
