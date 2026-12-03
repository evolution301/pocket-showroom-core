<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * PS_CSV_Importer Rewrite
 * 
 * Implements a 2-phase AJAX batch processing architecture similar to WooCommerce.
 * Phase 1: Upload CSV file, normalize encoding, and save to a temporary location.
 * Phase 2: Sequential AJAX calls process the file in batches of 30 rows using a file-position cursor.
 */
class PS_CSV_Importer
{
    private static $instance = null;

    /**
     * v3.6.7: import-in-progress flag, read by PS_Image_Watermarker
     * so GD watermarking only applies to product images during an import.
     */
    public static bool $importing = false;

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
        if (strpos($hook, 'ps-import') !== false) {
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
        if (isset($_POST['ps_action']) && $_POST['ps_action'] == 'export_csv') {
            $this->process_csv_export();
        }

        // Handle Import Upload (Phase 1)
        if (isset($_POST['ps_csv_nonce']) && wp_verify_nonce($_POST['ps_csv_nonce'], 'ps_csv_import')) {
            $this->process_upload_phase();
        }
    }

    /**
     * Phase 1: Upload file, sanitize, and redirect to process UI
     */
    private function process_upload_phase()
    {
        if (!current_user_can('manage_options')) return;

        if (empty($_FILES['ps_csv_file']['tmp_name'])) {
            add_action('admin_notices', function() {
                echo '<div class="notice notice-error"><p>' . __('Please select a file to upload.', 'pocket-showroom') . '</p></div>';
            });
            return;
        }

        $file = $_FILES['ps_csv_file'];
        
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
        $content = file_get_contents($file['tmp_name']);
        if ($content === false) return;

        // Strip UTF-8 BOM if present
        if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
            $content = substr($content, 3);
        }

        // Detect Encoding
        $encoding = mb_detect_encoding($content, ['UTF-8', 'GBK', 'CP936'], true);
        if ($encoding && $encoding !== 'UTF-8') {
            $content = mb_convert_encoding($content, 'UTF-8', $encoding);
        }

        // Save normalized file
        if (file_put_contents($dest_path, $content) === false) {
            wp_die('Failed to save import file.');
        }

        // Clean up temp upload
        @unlink($file['tmp_name']);

        // Redirect to Step 2: Mapping/Processing
        $redirect_url = admin_url('edit.php?post_type=ps_item&page=ps-import&step=import&file=' . urlencode($filename));
        wp_redirect($redirect_url);
        exit;
    }

    /**
     * UI Renderer
     */
    public function render_import_page()
    {
        $step = $_GET['step'] ?? 'default';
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
                            onchange="document.getElementById('ps-file-status').textContent = this.files[0].name;" />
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
        $filename = sanitize_text_field($_GET['file'] ?? '');
        if (empty($filename)) {
            echo '<div class="notice notice-error"><p>No file specified.</p></div>';
            return;
        }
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
            var position = 0;
            var stats = { created: 0, updated: 0, errors: 0 };
            var isCancelled = false;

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
                        nonce: '<?php echo wp_create_nonce("ps_batch_nonce"); ?>'
                    },
                    timeout: 60000, // 60 seconds timeout
                    success: function(response) {
                        if (response.success) {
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
                            alert('Import stopped: ' + (response.data ? response.data.message : 'Unknown error'));
                            window.location.href = '<?php echo admin_url("edit.php?post_type=ps_item&page=ps-import"); ?>';
                        }
                    },
                    error: function(xhr, status, error) {
                        // Silent retry on network errors, server-side stats will prevent double counting
                        console.log('Batch error, retrying...', status, error);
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
                    window.location.href = '<?php echo admin_url("edit.php?post_type=ps_item&page=ps-import&step=done"); ?>' + 
                        '&created=' + finalStats.created + '&updated=' + finalStats.updated + '&errors=' + finalStats.errors;
                }, 2000);
            }

            $('#ps-cancel-import').on('click', function() {
                if (confirm('Cancel this import? Progress so far will be saved.')) {
                    isCancelled = true;
                    window.location.href = '<?php echo admin_url("edit.php?post_type=ps_item&page=ps-import"); ?>';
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
        $created = (int)($_GET['created'] ?? 0);
        $updated = (int)($_GET['updated'] ?? 0);
        $errors = (int)($_GET['errors'] ?? 0);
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
                <a href="<?php echo admin_url('edit.php?post_type=ps_item'); ?>" class="button button-primary button-large"><?php _e('View All Items', 'pocket-showroom'); ?></a>
                <a href="<?php echo admin_url('edit.php?post_type=ps_item&page=ps-import'); ?>" class="button button-large"><?php _e('Import More', 'pocket-showroom'); ?></a>
            </div>
        </div>
        <?php
    }

    /**
     * AJAX Batch Handler
     */
    public function handle_batch_process()
    {
        @ini_set('auto_detect_line_endings', '1');
        check_ajax_referer('ps_batch_nonce', 'nonce');

        // Security (v3.6.7): capability check + strict filename validation (anti path traversal)
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied.'], 403);
        }

        $filename = sanitize_text_field($_POST['file'] ?? '');
        $position = (int)($_POST['position'] ?? 0);
        $batch_size = 10;

        // v3.6.8 fix: wp_generate_password() emits mixed-case alphanumerics,
        // so the v3.6.7 pattern ([a-z0-9] only, no /i) rejected ~99% of legit import files.
        if (!preg_match('/^import-[a-zA-Z0-9]{1,32}\.csv$/', $filename)) {
            wp_send_json_error(['message' => 'Invalid file reference.'], 400);
        }

        $upload_dir = wp_upload_dir();
        $file_path = $upload_dir['basedir'] . '/ps-imports/' . $filename;
        $log_path = $upload_dir['basedir'] . '/ps-imports/import.log';

        if (!file_exists($file_path)) wp_send_json_error(['message' => 'File lost']);

        // --- STATEFUL STATS ---
        $stats_key = 'ps_import_' . md5($filename);
        $total_stats = get_transient($stats_key);
        if (!$total_stats || $position === 0) {
            $total_stats = ['created' => 0, 'updated' => 0, 'errors' => 0, 'processed_positions' => [], 'batch_results' => []];
        } elseif (!isset($total_stats['batch_results']) || !is_array($total_stats['batch_results'])) {
            $total_stats['batch_results'] = [];
        }

        $batch_lock_key = $this->get_batch_lock_key($filename, $position);
        if (!$this->acquire_lock($batch_lock_key, 120)) {
            $file_size = max(1, (int) filesize($file_path));
            wp_send_json_success([
                'position' => $position,
                'percentage' => floor(($position / $file_size) * 100),
                'total_stats' => $total_stats,
                'retry' => true,
            ]);
            return;
        }

        try {
            self::$importing = true;

            // Prevent double processing if AJAX retries
            if (in_array($position, $total_stats['processed_positions'], true)) {
                $file_size = max(1, (int) filesize($file_path));
                $recorded_position = $total_stats['batch_results'][(string) $position] ?? $position;
                $percentage = $recorded_position === 'done'
                    ? 100
                    : floor((((int) $recorded_position) / $file_size) * 100);

                wp_send_json_success([
                    'position' => $recorded_position,
                    'percentage' => $percentage,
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

            fseek($handle, $position);

            // --- MAPPING ---
            if ($position === 0) {
                $headers = fgetcsv($handle, 0, $delimiter);
                if (!$headers) {
                    fclose($handle);
                    wp_send_json_error(['message' => 'Empty CSV header.']);
                }
                $mapping = $this->auto_map_headers($headers);
                $position = ftell($handle);
            } else {
                rewind($handle);
                $headers = fgetcsv($handle, 0, $delimiter);
                $mapping = $this->auto_map_headers($headers);
                fseek($handle, $position);
            }

            $b_created = 0; $b_updated = 0; $b_errors = 0;
            $processed = 0;

            while ($processed < $batch_size && ($data = fgetcsv($handle, 0, $delimiter)) !== false) {
                $processed++;
                if (empty(array_filter($data))) continue;

                $sku = (isset($mapping['sku']) && isset($data[$mapping['sku']])) ? $this->normalize_sku((string) $data[$mapping['sku']]) : 'N/A';
                error_log(sprintf("[%s] >>> Row %d | SKU=%s | processing...\n", date('H:i:s'), $position + $processed, $sku), 3, $log_path);

                $result = $this->process_single_row($data, $mapping, $log_path);
                if ($result === 'created') $b_created++;
                elseif ($result === 'updated') $b_updated++;
                elseif ($result === 'error') $b_errors++;

                error_log(sprintf("[%s] <<< Row %d | SKU=%s | result=%s\n", date('H:i:s'), $position + $processed, $sku, $result), 3, $log_path);
            }

            $new_position = ftell($handle);
            $is_done = feof($handle) || ($new_position >= filesize($file_path));
            fclose($handle);

            // Update Global Stats
            $total_stats['created'] += $b_created;
            $total_stats['updated'] += $b_updated;
            $total_stats['errors']  += $b_errors;
            $total_stats['processed_positions'][] = $position;
            $total_stats['batch_results'][(string) $position] = $is_done ? 'done' : $new_position;
            set_transient($stats_key, $total_stats, HOUR_IN_SECONDS);

            if ($is_done) {
                delete_transient($stats_key);
                @unlink($file_path);
                $new_position = 'done';
                $percentage = 100;
            } else {
                $percentage = floor(($new_position / max(1, filesize($file_path))) * 100);
            }

            wp_send_json_success([
                'position' => $new_position,
                'percentage' => $percentage,
                'total_stats' => $total_stats
            ]);
        } finally {
            self::$importing = false;
            $this->release_lock($batch_lock_key);
        }
    }

    private function auto_map_headers($headers)
    {
        $map = [
            'title' => false, 'sku' => false, 'price' => false, 'category' => false,
            'desc' => false, 'material' => false, 'moq' => false, 'loading' => false,
            'lead_time' => false, 'images' => false, 'variants' => false, 'custom' => false
        ];

        $keywords = [
            'title' => ['name', 'product name', 'title', '标题', '产品名称', '款名', '产品名'],
            'sku' => ['sku', 'model', 'model no', 'item #', 'item no', 'code', '型号', '货号', '项目号', '编号'],
            'price' => ['price', 'list price', 'exw', 'fob', '价格', '单价', '美金价'],
            'category' => ['category', 'taxonomy', 'collection', '系列', '分类', '类目'],
            'desc' => ['description', 'content', 'details', 'info', '详情', '描述', '介绍'],
            'material' => ['material', 'fabric', 'wood', '质地', '材质', '面料'],
            'moq' => ['moq', 'minimum', 'order qty', '起订量', '最小起订'],
            'loading' => ['loading', 'pack', 'container', '40hq', '装箱', '装柜'],
            'lead_time' => ['lead', 'delivery', 'time', 'days', '交期', '货期', '生产周期'],
            'images' => ['image', 'photo', 'url', 'pic', 'link', '图片', '照片', '图链'],
            'variants' => ['variant', 'size', 'color', 'dimension', '属性', '规格', '尺寸', '颜色'],
            'custom' => ['custom', 'extra', 'spec', 'parameter', '参数', '自定义', '备注']
        ];

        foreach ($headers as $idx => $header) {
            $h = strtolower(trim((string)$header));
            if (empty($h)) continue;
            
            foreach ($keywords as $key => $kws) {
                if ($map[$key] !== false) continue;
                foreach ($kws as $kw) {
                    if (strpos($h, $kw) !== false) {
                        $map[$key] = $idx;
                        break;
                    }
                }
            }
        }
        return $map;
    }

    private function process_single_row($data, $map, $log_path = '')
    {
        $title_val = ($map['title'] !== false && isset($data[$map['title']])) ? trim((string)$data[$map['title']]) : '';
        $sku_val   = ($map['sku'] !== false && isset($data[$map['sku']])) ? trim((string)$data[$map['sku']]) : '';

        if (empty($title_val) && empty($sku_val)) return 'skipped';

        $sku         = $this->normalize_sku($sku_val);
        $title       = sanitize_text_field($title_val ? $title_val : $sku);
        $price       = ($map['price'] !== false && isset($data[$map['price']])) ? sanitize_text_field((string)$data[$map['price']]) : '';
        $category    = ($map['category'] !== false && isset($data[$map['category']])) ? sanitize_text_field((string)$data[$map['category']]) : '';
        $description = ($map['desc'] !== false && isset($data[$map['desc']])) ? wp_kses_post((string)$data[$map['desc']]) : '';
        $material    = ($map['material'] !== false && isset($data[$map['material']])) ? sanitize_text_field((string)$data[$map['material']]) : '';
        $moq         = ($map['moq'] !== false && isset($data[$map['moq']])) ? sanitize_text_field((string)$data[$map['moq']]) : '';
        $loading     = ($map['loading'] !== false && isset($data[$map['loading']])) ? sanitize_text_field((string)$data[$map['loading']]) : '';
        $lead_time   = ($map['lead_time'] !== false && isset($data[$map['lead_time']])) ? sanitize_text_field((string)$data[$map['lead_time']]) : '';
        $images_raw  = ($map['images'] !== false && isset($data[$map['images']])) ? (string)$data[$map['images']] : '';
        $variants_raw = ($map['variants'] !== false && isset($data[$map['variants']])) ? (string)$data[$map['variants']] : '';
        $custom_fields_raw = ($map['custom'] !== false && isset($data[$map['custom']])) ? (string)$data[$map['custom']] : '';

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
            $existing_id = !empty($existing_ids) ? (int) $existing_ids[0] : 0;

            if (count($existing_ids) > 1 && $log_path) {
                error_log(sprintf("[%s] !!! SKU=%s already has %d products, updating the first match only.\n", date('H:i:s'), $sku, count($existing_ids)), 3, $log_path);
            }

            $post_data = [
                'post_title' => $title,
                'post_content' => $description,
                'post_status' => 'publish',
                'post_type' => 'ps_item',
                'post_date' => current_time('mysql'), // Force to top of the list
                'post_date_gmt' => current_time('mysql', 1)
            ];

            if ($existing_id) {
                $post_data['ID'] = $existing_id;
                $post_id = wp_update_post($post_data);
            } else {
                $post_id = wp_insert_post($post_data);
            }

            if (!$post_id || is_wp_error($post_id)) return 'error';

            // Update Metadata
            update_post_meta($post_id, '_ps_model', $sku);
            update_post_meta($post_id, '_ps_list_price', $price);
            update_post_meta($post_id, '_ps_material', $material);
            update_post_meta($post_id, '_ps_moq', $moq);
            update_post_meta($post_id, '_ps_loading', $loading);
            update_post_meta($post_id, '_ps_lead_time', $lead_time);

            // Visibility Toggles
            update_post_meta($post_id, '_ps_show_model', !empty($sku) ? '1' : '0');
            update_post_meta($post_id, '_ps_show_list_price', !empty($price) ? '1' : '0');
            update_post_meta($post_id, '_ps_show_material', !empty($material) ? '1' : '0');
            update_post_meta($post_id, '_ps_show_moq', !empty($moq) ? '1' : '0');
            update_post_meta($post_id, '_ps_show_loading', !empty($loading) ? '1' : '0');
            update_post_meta($post_id, '_ps_show_lead_time', !empty($lead_time) ? '1' : '0');
            update_post_meta($post_id, '_ps_show_sizes', !empty($variants_raw) ? '1' : '0');
            update_post_meta($post_id, '_ps_show_custom_fields', !empty($custom_fields_raw) ? '1' : '0');

            // Variants
            if (!empty($variants_raw)) {
                $variants_array = [];
                $variant_items = explode('|', $variants_raw);
                foreach ($variant_items as $v_item) {
                    $parts = explode(':', trim($v_item));
                    if (count($parts) >= 2) {
                        $variants_array[] = ['label' => trim($parts[0]), 'value' => trim($parts[1])];
                    }
                }
                update_post_meta($post_id, '_ps_size_variants', $variants_array);
            }

            // Category
            if ($category) {
                $categories = array_map('trim', explode(',', $category));
                wp_set_object_terms($post_id, $categories, 'ps_category', false);
            }

            // Custom Fields
            if (!empty($custom_fields_raw)) {
                $specs_array = [];
                $spec_items = explode('|', $custom_fields_raw);
                foreach ($spec_items as $s_item) {
                    $parts = explode(':', trim($s_item), 2);
                    if (count($parts) >= 2) {
                        $specs_array[] = ['key' => trim($parts[0]), 'val' => trim($parts[1])];
                    }
                }
                update_post_meta($post_id, '_ps_dynamic_specs', $specs_array);
            }

            // Images
            if (!empty($images_raw)) {
                $urls = array_map('trim', explode(',', $images_raw));
                $gallery_ids = [];
                $is_first = true;
                $img_index = 0;
                foreach ($urls as $url) {
                    if (empty($url)) continue;
                    $att_id = $this->upload_image_from_url(esc_url_raw($url), (int)$post_id, $is_first, $sku, ++$img_index, $log_path);
                    if ($att_id) $gallery_ids[] = $att_id;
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
            'post_type' => 'ps_item',
            'post_status' => ['publish', 'draft', 'pending', 'future', 'private'],
            'meta_query' => [
                'relation' => 'OR',
                [
                    'key' => '_ps_model',
                    'value' => $sku,
                ],
                [
                    'key' => '_bfs_sku',
                    'value' => $sku,
                ],
            ],
            'fields' => 'ids',
            'posts_per_page' => $limit,
            'orderby' => 'ID',
            'order' => 'ASC',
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

    private function upload_image_from_url($url, $post_id, $is_featured = false, $sku = '', $img_index = 0, $log_path = '')
    {
        if (empty($url) || !str_contains($url, 'http')) {
            if ($log_path) error_log(sprintf("[%s]   IMG-%02d | INVALID URL: %s\n", date('H:i:s'), $img_index, $url), 3, $log_path);
            return false;
        }

        require_once(ABSPATH . 'wp-admin/includes/image.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/media.php');

        $short_url = strlen($url) > 80 ? substr($url, 0, 77) . '...' : $url;

        // --- STEP 1: JSON Mapping File Lookup ---
        $map = $this->get_image_map();
        if (isset($map[$url])) {
            $cached_id = (int)$map[$url]['attachment_id'];
            if (get_post($cached_id)) {
                if ($is_featured) set_post_thumbnail($post_id, $cached_id);
                if ($log_path) error_log(sprintf("[%s]   IMG-%02d | CACHE HIT | attachment_id=%d | url=%s\n", date('H:i:s'), $img_index, $cached_id, $short_url), 3, $log_path);
                return $cached_id;
            }
            if ($log_path) error_log(sprintf("[%s]   IMG-%02d | STALE ENTRY (id=%d deleted), re-downloading...\n", date('H:i:s'), $img_index, $cached_id), 3, $log_path);
            unset($map[$url]);
        }

        if ($log_path) error_log(sprintf("[%s]   IMG-%02d | DOWNLOADING | %s\n", date('H:i:s'), $img_index, $short_url), 3, $log_path);

        // --- STEP 2: Download ---
        $start_download = microtime(true);
        $tmp = download_url($url);
        $download_time = round((microtime(true) - $start_download) * 1000);

        if (is_wp_error($tmp)) {
            if ($log_path) error_log(sprintf("[%s]   IMG-%02d | DOWNLOAD FAILED (%dms) | error=%s | url=%s\n", date('H:i:s'), $img_index, $download_time, $tmp->get_error_message(), $short_url), 3, $log_path);
            return false;
        }

        $file_size = filesize($tmp);
        if ($log_path) error_log(sprintf("[%s]   IMG-%02d | DOWNLOADED (%dms, %s) | uploading to media library...\n", date('H:i:s'), $img_index, $download_time, size_format($file_size)), 3, $log_path);

        // --- STEP 3: Rename & Upload to Media Library ---
        $orig_ext = pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'jpg';
        $new_filename = ($sku ?: 'product') . '-' . str_pad((string)$img_index, 2, '0', STR_PAD_LEFT) . '.' . strtolower($orig_ext);

        $file_array = ['name' => $new_filename, 'tmp_name' => $tmp];
        $id = media_handle_sideload($file_array, (int)$post_id);

        if (is_wp_error($id)) {
            @unlink($file_array['tmp_name']);
            if ($log_path) error_log(sprintf("[%s]   IMG-%02d | UPLOAD FAILED | error=%s | filename=%s\n", date('H:i:s'), $img_index, $id->get_error_message(), $new_filename), 3, $log_path);
            return false;
        }

        $local_url = wp_get_attachment_url($id);
        $this->save_image_mapping($url, (int)$id, $local_url);

        if ($is_featured) set_post_thumbnail($post_id, (int)$id);
        $featured_tag = $is_featured ? ' [FEATURED]' : '';
        if ($log_path) error_log(sprintf("[%s]   IMG-%02d | OK%s | id=%d | filename=%s | local=%s\n", date('H:i:s'), $img_index, $featured_tag, (int)$id, $new_filename, $local_url), 3, $log_path);

        return (int)$id;
    }

    private function get_image_map_file_path()
    {
        $upload_dir = wp_upload_dir();
        return $upload_dir['basedir'] . '/ps-imports/image-url-map.json';
    }

    private function get_image_map()
    {
        $path = $this->get_image_map_file_path();
        if (file_exists($path)) {
            $json = file_get_contents($path);
            $data = json_decode($json, true);
            return is_array($data) ? $data : [];
        }
        return [];
    }

    private function save_image_mapping($original_url, $attachment_id, $local_url)
    {
        $map = $this->get_image_map();
        $map[$original_url] = [
            'attachment_id' => $attachment_id,
            'local_url'     => $local_url,
            'imported_at'   => current_time('mysql')
        ];
        $path = $this->get_image_map_file_path();
        $dir = dirname($path);
        if (!is_dir($dir)) wp_mkdir_p($dir);
        file_put_contents($path, json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /**
     * Export Login
     */
    public function process_csv_export()
    {
        check_admin_referer('ps_csv_export', 'ps_export_nonce');
        if (!current_user_can('manage_options')) return;

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=pocket-showroom-' . date('Y-m-d') . '.csv');
        header('Pragma: no-cache');
        header('Expires: 0');

        $output = fopen('php://output', 'w');
        fwrite($output, "\xEF\xBB\xBF"); // UTF-8 BOM

        fputcsv($output, ['Name', 'Model', 'Price', 'Category', 'Description', 'Material', 'MOQ', 'Loading', 'Lead Time', 'Images', 'Variants', 'Specs']);

        $query = new WP_Query([
            'post_type' => 'ps_item',
            'posts_per_page' => -1,
            'post_status' => 'publish'
        ]);

        if ($query->have_posts()) {
            while ($query->have_posts()) {
                $query->the_post();
                $id = get_the_ID();
                $sku = get_post_meta($id, '_ps_model', true);
                $price = get_post_meta($id, '_ps_list_price', true);
                
                $terms = get_the_terms($id, 'ps_category');
                $cat = $terms && !is_wp_error($terms) ? implode(', ', wp_list_pluck($terms, 'name')) : '';
                
                // Images
                $imgs = [];
                if (has_post_thumbnail($id)) $imgs[] = wp_get_attachment_url(get_post_thumbnail_id($id));
                $gallery = get_post_meta($id, '_ps_gallery_images', true);
                if ($gallery) {
                    foreach (explode(',', $gallery) as $gid) {
                        $url = wp_get_attachment_url($gid);
                        if ($url && !in_array($url, $imgs)) $imgs[] = $url;
                    }
                }

                fputcsv($output, [
                    get_the_title(),
                    $sku,
                    $price,
                    $cat,
                    get_the_content(),
                    get_post_meta($id, '_ps_material', true),
                    get_post_meta($id, '_ps_moq', true),
                    get_post_meta($id, '_ps_loading', true),
                    get_post_meta($id, '_ps_lead_time', true),
                    implode(',', $imgs),
                    '', // Simplify rewrite for now
                    ''
                ]);
            }
        }
        fclose($output);
        exit;
    }

    public function handle_template_download()
    {
        check_admin_referer('ps_download_template');
        // Security (v3.6.7): capability check
        if (!current_user_can('manage_options')) {
            wp_die(__('Permission denied.', 'pocket-showroom'));
        }
        $file = PS_CORE_PATH . 'assets/sample-import.csv';
        if (!file_exists($file)) wp_die('Template not found');

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename=showroom-template.csv');
        readfile($file);
        exit;
    }

    public function handle_cancel_import()
    {
        // Security (v3.6.7): nonce + capability check (was a no-op open to any logged-in user)
        check_ajax_referer('ps_batch_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied.'], 403);
        }
        wp_send_json_success();
    }
}
