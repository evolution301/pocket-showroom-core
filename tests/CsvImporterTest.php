<?php
/**
 * Tests for PS_CSV_Importer — covers auto_map_headers (two-pass no-dual-map),
 * normalize_sku, SKU / batch lock keys, lock acquire / release lifecycle,
 * AJAX batch handler main path (lock gating, cursor resume, Batch 0 replay
 * idempotency, path traversal / capability guards, duplicate SKU, row recovery),
 * partial-update preservation, CSV export formula-injection neutralization,
 * cancel-import cleanup, and upload_image_from_url pathless URL safety.
 *
 * @package PocketShowroom\Tests
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class CsvImporterTest extends TestCase
{
    private PS_CSV_Importer $importer;

    private string $import_dir;

    protected function setUp(): void
    {
        global $_wp_options, $_wp_transients;
        $_wp_options    = [];
        $_wp_transients = [];
        $this->resetStubState();

        $uploads          = wp_upload_dir();
        $this->import_dir = $uploads['basedir'] . '/ps-imports';
        if (!is_dir($this->import_dir)) {
            mkdir($this->import_dir, 0755, true);
        }

        $ref = new ReflectionClass(PS_CSV_Importer::class);
        $this->importer = $ref->newInstanceWithoutConstructor();
    }

    protected function tearDown(): void
    {
        $this->resetStubState();
        $this->cleanImportDir();
        $_GET  = [];
        $_POST = [];
    }

    private function resetStubState(): void
    {
        global $_ps_test_get_posts_handler, $_ps_test_insert_post_handler,
               $_ps_test_update_post_handler, $_ps_test_inserted_posts,
               $_ps_test_updated_posts, $_ps_test_next_post_id, $_ps_test_post_meta,
               $_ps_test_current_user_can, $_ps_test_posts, $_ps_test_post_terms,
               $_ps_test_thumbnails, $_ps_test_attachment_urls,
               $_ps_test_download_url_handler, $_ps_test_sideload_handler;

        $_ps_test_get_posts_handler    = null;
        $_ps_test_insert_post_handler  = null;
        $_ps_test_update_post_handler  = null;
        $_ps_test_inserted_posts       = [];
        $_ps_test_updated_posts        = [];
        $_ps_test_next_post_id         = 1000;
        $_ps_test_post_meta            = [];
        $_ps_test_current_user_can     = true;
        $_ps_test_posts                = [];
        $_ps_test_post_terms           = [];
        $_ps_test_thumbnails           = [];
        $_ps_test_attachment_urls      = [];
        $_ps_test_download_url_handler = null;
        $_ps_test_sideload_handler     = null;
    }

    // ── auto_map_headers ──────────────────────────────────────────────────

    public function test_auto_map_detects_standard_english_headers(): void
    {
        $mapping = $this->callPrivate('auto_map_headers', [
            ['Name', 'SKU', 'Price', 'Category', 'Description'],
        ]);

        $this->assertSame(0, $mapping['title']);
        $this->assertSame(1, $mapping['sku']);
        $this->assertSame(2, $mapping['price']);
        $this->assertSame(3, $mapping['category']);
        $this->assertSame(4, $mapping['desc']);
    }

    public function test_auto_map_detects_chinese_headers(): void
    {
        $mapping = $this->callPrivate('auto_map_headers', [
            ['标题', '型号', '价格', '分类', '详情'],
        ]);

        $this->assertSame(0, $mapping['title']);
        $this->assertSame(1, $mapping['sku']);
        $this->assertSame(2, $mapping['price']);
        $this->assertSame(3, $mapping['category']);
        $this->assertSame(4, $mapping['desc']);
    }

    public function test_auto_map_case_insensitive(): void
    {
        $mapping = $this->callPrivate('auto_map_headers', [
            ['PRODUCT NAME', 'MODEL NO', 'LIST PRICE'],
        ]);

        $this->assertSame(0, $mapping['title']);
        $this->assertSame(1, $mapping['sku']);
        $this->assertSame(2, $mapping['price']);
    }

    public function test_auto_map_returns_false_for_unknown_headers(): void
    {
        $mapping = $this->callPrivate('auto_map_headers', [
            ['Foo', 'Bar', 'Baz'],
        ]);

        $this->assertFalse($mapping['title']);
        $this->assertFalse($mapping['sku']);
        $this->assertFalse($mapping['price']);
    }

    public function test_auto_map_handles_empty_headers(): void
    {
        $mapping = $this->callPrivate('auto_map_headers', [
            ['', '', ''],
        ]);

        foreach ($mapping as $value) {
            $this->assertFalse($value);
        }
    }

    public function test_auto_map_detects_all_extended_fields(): void
    {
        $mapping = $this->callPrivate('auto_map_headers', [
            ['Name', 'SKU', 'Price', 'Category', 'Description', 'Material', 'MOQ', 'Loading', 'Lead Time', 'Image', 'Variant', 'Custom'],
        ]);

        $this->assertSame(0,  $mapping['title']);
        $this->assertSame(1,  $mapping['sku']);
        $this->assertSame(2,  $mapping['price']);
        $this->assertSame(3,  $mapping['category']);
        $this->assertSame(4,  $mapping['desc']);
        $this->assertSame(5,  $mapping['material']);
        $this->assertSame(6,  $mapping['moq']);
        $this->assertSame(7,  $mapping['loading']);
        $this->assertSame(8,  $mapping['lead_time']);
        $this->assertSame(9,  $mapping['images']);
        $this->assertSame(10, $mapping['variants']);
        $this->assertSame(11, $mapping['custom']);
    }

    public function test_auto_map_first_match_wins(): void
    {
        $mapping = $this->callPrivate('auto_map_headers', [
            ['Product Name', 'Name', 'SKU'],
        ]);

        $this->assertSame(0, $mapping['title']); // First match at index 0
        $this->assertSame(2, $mapping['sku']);
    }

    public function test_auto_map_category_name_and_product_title_no_collision(): void
    {
        $mapping = $this->callPrivate('auto_map_headers', [
            ['SKU', 'Category Name', 'Product Title'],
        ]);

        $this->assertSame(0, $mapping['sku']);
        $this->assertSame(1, $mapping['category']);
        $this->assertSame(2, $mapping['title']);

        // Every assigned column index must be strictly unique (no dual-mapping).
        $assigned = array_values(array_filter($mapping, static fn($v) => $v !== false));
        $this->assertSame(count($assigned), count(array_unique($assigned)));
    }

    public function test_auto_map_size_info_never_dual_maps_two_fields(): void
    {
        $mapping = $this->callPrivate('auto_map_headers', [
            ['SKU', 'Size Info'],
        ]);

        $this->assertSame(0, $mapping['sku']);
        $this->assertSame(1, $mapping['variants']);
        $this->assertFalse($mapping['desc']);

        // Verify column 1 is assigned to at most one field across the entire map.
        $cols_mapped_to_1 = array_keys(array_filter($mapping, static fn($v) => $v === 1));
        $this->assertCount(1, $cols_mapped_to_1);
    }

    // ── normalize_sku ─────────────────────────────────────────────────────

    public function test_normalize_sku_trims_whitespace(): void
    {
        $this->assertSame('ABC-123', $this->callPrivate('normalize_sku', ['  ABC-123  ']));
    }

    public function test_normalize_sku_collapses_internal_spaces(): void
    {
        $this->assertSame('ABC 123', $this->callPrivate('normalize_sku', ['ABC   123']));
    }

    public function test_normalize_sku_empty_string(): void
    {
        $this->assertSame('', $this->callPrivate('normalize_sku', ['']));
    }

    public function test_normalize_sku_preserves_chinese(): void
    {
        $this->assertSame('型号A1', $this->callPrivate('normalize_sku', ['  型号A1  ']));
    }

    public function test_normalize_sku_collapses_mixed_whitespace(): void
    {
        $this->assertSame('A B', $this->callPrivate('normalize_sku', ["A\t\tB"]));
    }

    // ── Lock keys ─────────────────────────────────────────────────────────

    public function test_batch_lock_key_is_deterministic(): void
    {
        $key1 = $this->callPrivate('get_batch_lock_key', ['import-abc12345.csv', 0]);
        $key2 = $this->callPrivate('get_batch_lock_key', ['import-abc12345.csv', 0]);

        $this->assertSame($key1, $key2);
        $this->assertStringStartsWith('ps_batch_lock_', $key1);
    }

    public function test_batch_lock_key_differs_by_position(): void
    {
        $key1 = $this->callPrivate('get_batch_lock_key', ['import-abc12345.csv', 0]);
        $key2 = $this->callPrivate('get_batch_lock_key', ['import-abc12345.csv', 100]);

        $this->assertNotSame($key1, $key2);
    }

    public function test_sku_lock_key_format(): void
    {
        $key = $this->callPrivate('get_sku_lock_key', ['ABC-123']);

        $this->assertStringStartsWith('ps_sku_lock_', $key);
    }

    public function test_sku_lock_key_normalizes_before_hashing(): void
    {
        $key1 = $this->callPrivate('get_sku_lock_key', ['ABC-123']);
        $key2 = $this->callPrivate('get_sku_lock_key', ['  ABC-123  ']);

        $this->assertSame($key1, $key2);
    }

    // ── Lock acquire / release ────────────────────────────────────────────

    public function test_acquire_lock_succeeds_when_free(): void
    {
        $result = $this->callPrivate('acquire_lock', ['test_lock_key', 120]);
        $this->assertTrue($result);
    }

    public function test_acquire_lock_fails_when_held(): void
    {
        global $_wp_options;
        $_wp_options['test_lock'] = (string) time();

        $result = $this->callPrivate('acquire_lock', ['test_lock', 120]);
        $this->assertFalse($result);
    }

    public function test_acquire_lock_succeeds_when_expired(): void
    {
        global $_wp_options;
        $_wp_options['test_lock'] = (string) (time() - 200);

        $result = $this->callPrivate('acquire_lock', ['test_lock', 120]);
        $this->assertTrue($result);
    }

    public function test_release_lock_removes_option(): void
    {
        global $_wp_options;
        $_wp_options['test_lock'] = (string) time();

        $this->callPrivate('release_lock', ['test_lock']);
        $this->assertArrayNotHasKey('test_lock', $_wp_options);
    }

    // ── Singleton ─────────────────────────────────────────────────────────

    public function test_singleton_returns_same_instance(): void
    {
        $a = PS_CSV_Importer::get_instance();
        $b = PS_CSV_Importer::get_instance();

        $this->assertSame($a, $b);
    }

    // ── Batch handler: security guards (400 / 403) ────────────────────────

    public function test_batch_rejects_path_traversal_and_invalid_filenames_with_400(): void
    {
        foreach (['../wp-config.php', 'missing.csv', 'import-bad_name.csv', 'import-.csv', ''] as $bad) {
            $response = $this->runBatch($bad, 0);
            $this->assertFalse($response->success, "Expected rejection for filename: {$bad}");
            $this->assertSame(400, $response->status_code);
            $this->assertSame('Invalid file reference.', $response->data['message']);
        }
    }

    public function test_batch_rejects_non_admin_user_with_403(): void
    {
        global $_ps_test_current_user_can;
        $_ps_test_current_user_can = false;

        $filename = 'import-nonadmin01.csv';
        $this->writeCsv($filename, $this->buildCsv(['SKU-1']));

        $response = $this->runBatch($filename, 0);

        $this->assertFalse($response->success);
        $this->assertSame(403, $response->status_code);
        $this->assertSame('Permission denied.', $response->data['message']);
    }

    // ── Batch handler: lock gating and timeout release ────────────────────

    public function test_batch_returns_retry_when_lock_is_held(): void
    {
        global $_wp_options;
        $filename = 'import-locked01.csv';
        $this->writeCsv($filename, $this->buildCsv(['SKU-1']));
        $lock_key = $this->callPrivate('get_batch_lock_key', [$filename, 0]);

        $_wp_options[$lock_key] = (string) time();

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertTrue($response->data['retry']);
        $this->assertSame(0, $response->data['position']);
        $this->assertSame(0, $response->data['total_stats']['created']);
        $this->assertArrayHasKey($lock_key, $_wp_options);
    }

    public function test_batch_expired_lock_is_released_and_processing_continues(): void
    {
        global $_wp_options;
        $filename = 'import-expired01.csv';
        $this->writeCsv($filename, $this->buildCsv(['SKU-1', 'SKU-2']));
        $lock_key = $this->callPrivate('get_batch_lock_key', [$filename, 0]);

        $_wp_options[$lock_key] = (string) (time() - 200);

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertArrayNotHasKey('retry', $response->data);
        $this->assertSame(2, $response->data['total_stats']['created']);
        $this->assertSame('done', $response->data['position']);
        $this->assertArrayNotHasKey($lock_key, $_wp_options);
    }

    public function test_batch_releases_lock_when_file_open_fails(): void
    {
        global $_wp_options;
        $filename = 'import-empty01.csv';
        file_put_contents($this->import_dir . '/' . $filename, '');
        $lock_key = $this->callPrivate('get_batch_lock_key', [$filename, 0]);

        $response = $this->runBatch($filename, 0);
        $this->assertFalse($response->success);
        $this->assertSame('Empty CSV header.', $response->data['message']);
        $this->assertArrayNotHasKey($lock_key, $_wp_options);
    }

    // ── Batch handler: cursor resume & replay idempotency ─────────────────

    public function test_batch_cursor_advances_and_resumes_until_done(): void
    {
        $filename = 'import-resume01.csv';
        $skus = [];
        for ($i = 1; $i <= 15; $i++) {
            $skus[] = 'RS-' . $i;
        }
        $this->writeCsv($filename, $this->buildCsv($skus));

        // First batch: header + 10 rows (batch_size = 10).
        $first = $this->runBatch($filename, 0);
        $this->assertTrue($first->success);
        $this->assertIsInt($first->data['position']);
        $this->assertGreaterThan(0, $first->data['position']);
        $this->assertSame(10, $first->data['total_stats']['created']);

        // Resume from the returned cursor: remaining 5 rows, then done.
        $second = $this->runBatch($filename, $first->data['position']);
        $this->assertTrue($second->success);
        $this->assertSame('done', $second->data['position']);
        $this->assertSame(100, $second->data['percentage']);
        $this->assertSame(15, $second->data['total_stats']['created']);

        // Completion must clean up the working file and the stats transient.
        $this->assertFileDoesNotExist($this->import_dir . '/' . $filename);
        $this->assertFalse(get_transient('ps_import_' . md5($filename)));

        // Log must record actual CSV row numbers (Row 2..Row 16), NOT byte offsets.
        $log = (string) file_get_contents($this->import_dir . '/import.log');
        $this->assertStringContainsString('Row 2 | SKU=RS-1', $log);
        $this->assertStringContainsString('Row 12 | SKU=RS-11', $log);
        $this->assertStringContainsString('Row 16 | SKU=RS-15', $log);
    }

    public function test_batch_zero_replay_is_idempotent_no_double_import(): void
    {
        global $_ps_test_inserted_posts;
        $filename = 'import-replay00.csv';
        $skus = [];
        for ($i = 1; $i <= 15; $i++) {
            $skus[] = 'B0-' . $i;
        }
        $this->writeCsv($filename, $this->buildCsv($skus));

        // First call at position 0 processes rows 1..10 and returns cursor P1.
        $first = $this->runBatch($filename, 0);
        $this->assertTrue($first->success);
        $this->assertIsInt($first->data['position']);
        $this->assertSame(10, $first->data['total_stats']['created']);
        $this->assertCount(10, $_ps_test_inserted_posts);

        // Network timeout replay of position 0 MUST NOT reset stats or re-import!
        $replay0 = $this->runBatch($filename, 0);
        $this->assertTrue($replay0->success);
        $this->assertSame($first->data['position'], $replay0->data['position']);
        $this->assertSame(10, $replay0->data['total_stats']['created']);
        $this->assertCount(10, $_ps_test_inserted_posts);

        // Resuming from returned cursor completes remaining 5 rows cleanly.
        $second = $this->runBatch($filename, $replay0->data['position']);
        $this->assertTrue($second->success);
        $this->assertSame('done', $second->data['position']);
        $this->assertSame(15, $second->data['total_stats']['created']);
        $this->assertCount(15, $_ps_test_inserted_posts);
    }

    public function test_batch_replay_of_same_position_is_idempotent(): void
    {
        global $_ps_test_inserted_posts;
        $filename = 'import-replay01.csv';
        $skus = [];
        for ($i = 1; $i <= 25; $i++) {
            $skus[] = 'RP-' . $i;
        }
        $this->writeCsv($filename, $this->buildCsv($skus));

        $first  = $this->runBatch($filename, 0);
        $second = $this->runBatch($filename, $first->data['position']);
        $this->assertSame(20, $second->data['total_stats']['created']);
        $this->assertCount(20, $_ps_test_inserted_posts);

        $replay = $this->runBatch($filename, $first->data['position']);
        $this->assertTrue($replay->success);
        $this->assertSame($second->data['position'], $replay->data['position']);
        $this->assertSame(20, $replay->data['total_stats']['created']);
        $this->assertCount(20, $_ps_test_inserted_posts);
    }

    // ── Batch handler: duplicate SKU & partial update preservation ────────

    public function test_batch_duplicate_sku_updates_instead_of_duplicating(): void
    {
        global $_ps_test_get_posts_handler, $_ps_test_inserted_posts, $_ps_test_updated_posts;

        $filename = 'import-dupsku01.csv';
        $this->writeCsv($filename, "Name,SKU,Price\nChair A,SKU-1,10\nChair A rev2,SKU-1,12\n");

        $_ps_test_get_posts_handler = function (array $args): array {
            $sku = $args['meta_query'][1]['value'] ?? ($args['meta_query'][2]['value'] ?? '');
            return $sku === 'SKU-1' ? [555] : [];
        };

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertSame(0, $response->data['total_stats']['created']);
        $this->assertSame(2, $response->data['total_stats']['updated']);
        $this->assertSame(0, $response->data['total_stats']['errors']);
        $this->assertCount(0, $_ps_test_inserted_posts);
        $this->assertCount(2, $_ps_test_updated_posts);
        $this->assertSame(555, $_ps_test_updated_posts[0]['ID']);
        $this->assertSame(555, $_ps_test_updated_posts[1]['ID']);
    }

    public function test_partial_update_preserves_existing_fields_and_toggles(): void
    {
        global $_ps_test_get_posts_handler, $_ps_test_updated_posts, $_ps_test_post_meta;

        // Seed existing product #777 with rich metadata and active visibility toggles.
        $_ps_test_post_meta[777] = [
            '_ps_model'              => 'SOFA-777',
            '_ps_list_price'         => '299.00',
            '_ps_material'           => 'Italian Leather',
            '_ps_moq'                => '5 Sets',
            '_ps_loading'            => '12 Sets / 40HQ',
            '_ps_lead_time'          => '35 Days',
            '_ps_size_variants'      => [['label' => '3-Seater', 'value' => '220x90cm', 'show' => '1']],
            '_ps_dynamic_specs'      => [['key' => 'Weight', 'val' => '68kg', 'show' => '1']],
            '_ps_show_model'         => '1',
            '_ps_show_list_price'    => '1',
            '_ps_show_material'      => '1',
            '_ps_show_moq'           => '1',
            '_ps_show_loading'       => '1',
            '_ps_show_lead_time'     => '1',
            '_ps_show_sizes'         => '1',
            '_ps_show_custom_fields' => '1',
        ];

        $_ps_test_get_posts_handler = static function (array $args): array {
            $sku = $args['meta_query'][1]['value'] ?? ($args['meta_query'][2]['value'] ?? '');
            return $sku === 'SOFA-777' ? [777] : [];
        };

        // Partial CSV only updates Price by Model.
        $filename = 'import-partial01.csv';
        $this->writeCsv($filename, "Model,Price\nSOFA-777,349.00\n");

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertSame(0, $response->data['total_stats']['created']);
        $this->assertSame(1, $response->data['total_stats']['updated']);

        // wp_update_post must NOT overwrite post_title or post_content when omitted from CSV.
        $this->assertCount(1, $_ps_test_updated_posts);
        $this->assertArrayNotHasKey('post_title', $_ps_test_updated_posts[0]);
        $this->assertArrayNotHasKey('post_content', $_ps_test_updated_posts[0]);

        // Price updated; all omitted fields & visibility toggles remain untouched!
        $this->assertSame('349.00', $_ps_test_post_meta[777]['_ps_list_price']);
        $this->assertSame('1', $_ps_test_post_meta[777]['_ps_show_list_price']);
        $this->assertSame('Italian Leather', $_ps_test_post_meta[777]['_ps_material']);
        $this->assertSame('5 Sets', $_ps_test_post_meta[777]['_ps_moq']);
        $this->assertSame('12 Sets / 40HQ', $_ps_test_post_meta[777]['_ps_loading']);
        $this->assertSame('35 Days', $_ps_test_post_meta[777]['_ps_lead_time']);
        $this->assertSame('1', $_ps_test_post_meta[777]['_ps_show_material']);
        $this->assertSame('1', $_ps_test_post_meta[777]['_ps_show_moq']);
        $this->assertSame('1', $_ps_test_post_meta[777]['_ps_show_loading']);
        $this->assertSame('1', $_ps_test_post_meta[777]['_ps_show_lead_time']);
        $this->assertSame('1', $_ps_test_post_meta[777]['_ps_show_sizes']);
        $this->assertSame('1', $_ps_test_post_meta[777]['_ps_show_custom_fields']);
        $this->assertCount(1, $_ps_test_post_meta[777]['_ps_size_variants']);
    }

    public function test_variant_parsing_preserves_colons_and_sets_show_flag(): void
    {
        global $_ps_test_post_meta;

        $filename = 'import-variants01.csv';
        $csv = "Name,SKU,Variants,Specs\n"
            . "Dining Table,DT-900,\"Standard:180x90:Oak | Large:220x100:Walnut\",\"Ratio:16:9 | Weight:45kg\"\n";
        $this->writeCsv($filename, $csv);

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertSame(1, $response->data['total_stats']['created']);
        $this->assertSame([
            ['label' => 'Standard', 'value' => '180x90:Oak', 'show' => '1'],
            ['label' => 'Large', 'value' => '220x100:Walnut', 'show' => '1'],
        ], $_ps_test_post_meta[1000]['_ps_size_variants']);
        $this->assertSame([
            ['key' => 'Ratio', 'val' => '16:9', 'show' => '1'],
            ['key' => 'Weight', 'val' => '45kg', 'show' => '1'],
        ], $_ps_test_post_meta[1000]['_ps_dynamic_specs']);
    }

    // ── Batch handler: single-row failure recovery ────────────────────────

    public function test_batch_recovers_from_failed_row_and_continues(): void
    {
        $filename = 'import-recover01.csv';
        $csv = "Name,SKU,Price\nGood One,SKU-1,10\nNo Sku Row,,5\nGood Two,SKU-2,20\n";
        $this->writeCsv($filename, $csv);

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertSame(2, $response->data['total_stats']['created']);
        $this->assertSame(1, $response->data['total_stats']['errors']);
        $this->assertSame('done', $response->data['position']);

        $log = (string) file_get_contents($this->import_dir . '/import.log');
        $this->assertStringContainsString('Missing SKU', $log);
    }

    public function test_batch_continues_after_insert_post_failure(): void
    {
        global $_ps_test_insert_post_handler, $_ps_test_inserted_posts;

        $filename = 'import-insertfail01.csv';
        $this->writeCsv($filename, $this->buildCsv(['SKU-1', 'BAD-SKU', 'SKU-3']));

        $_ps_test_insert_post_handler = function (array $postarr) {
            if (strpos((string) $postarr['post_title'], 'BAD-SKU') !== false) {
                return new WP_Error('db_error', 'simulated insert failure');
            }
            global $_ps_test_next_post_id;
            return $_ps_test_next_post_id++;
        };

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertSame(2, $response->data['total_stats']['created']);
        $this->assertSame(1, $response->data['total_stats']['errors']);
        $this->assertSame('done', $response->data['position']);
        $this->assertCount(3, $_ps_test_inserted_posts);
    }

    public function test_batch_reports_error_when_file_is_lost(): void
    {
        $response = $this->runBatch('import-missing01.csv', 0);

        $this->assertFalse($response->success);
        $this->assertSame('File lost', $response->data['message']);
    }

    // ── Cancel import cleanup ─────────────────────────────────────────────

    public function test_cancel_import_cleans_staged_file_transient_and_locks(): void
    {
        global $_wp_options;
        $filename = 'import-cancel01.csv';
        $this->writeCsv($filename, $this->buildCsv(['SKU-1']));

        $stats_key = 'ps_import_' . md5($filename);
        set_transient($stats_key, ['created' => 1, 'processed_positions' => [0]], HOUR_IN_SECONDS);
        $lock_key = $this->callPrivate('get_batch_lock_key', [$filename, 0]);
        $_wp_options[$lock_key] = (string) time();

        $_POST['file']     = $filename;
        $_POST['position'] = '0';
        $_POST['nonce']    = 'test';

        $response = null;
        try {
            $this->importer->handle_cancel_import();
        } catch (PS_Json_Response $e) {
            $response = $e;
        }

        $this->assertInstanceOf(PS_Json_Response::class, $response);
        $this->assertTrue($response->success);
        $this->assertFileDoesNotExist($this->import_dir . '/' . $filename);
        $this->assertFalse(get_transient($stats_key));
        $this->assertArrayNotHasKey($lock_key, $_wp_options);
    }

    // ── CSV export formula injection & row formatting ─────────────────────

    public function test_escape_csv_cell_neutralizes_formula_injection(): void
    {
        $this->assertSame("'=SUM(A1:A2)", $this->callPrivate('escape_csv_cell', ['=SUM(A1:A2)']));
        $this->assertSame("'+CMD|' /C calc'!A0", $this->callPrivate('escape_csv_cell', ["+CMD|' /C calc'!A0"]));
        $this->assertSame("'-2+3", $this->callPrivate('escape_csv_cell', ['-2+3']));
        $this->assertSame("'@SUM(1,2)", $this->callPrivate('escape_csv_cell', ['@SUM(1,2)']));
        $this->assertSame("'\t1+1", $this->callPrivate('escape_csv_cell', ["\t1+1"]));
        $this->assertSame("'\r=1+1", $this->callPrivate('escape_csv_cell', ["\r=1+1"]));

        // Normal values remain untouched.
        $this->assertSame('Modern Sofa & Ottoman', $this->callPrivate('escape_csv_cell', ['Modern Sofa & Ottoman']));
        $this->assertSame('199.00', $this->callPrivate('escape_csv_cell', ['199.00']));
        $this->assertSame('', $this->callPrivate('escape_csv_cell', ['']));
    }

    public function test_build_export_row_exports_raw_fields_variants_specs_and_escapes_formulas(): void
    {
        global $_ps_test_posts, $_ps_test_post_meta, $_ps_test_thumbnails, $_ps_test_attachment_urls;

        $_ps_test_posts[42] = [
            'post_title'   => '=Evil & Chair',
            'post_content' => 'Solid oak & linen upholstery',
        ];
        $_ps_test_post_meta[42] = [
            '_ps_model'          => 'CH-042',
            '_ps_list_price'     => '85.00',
            '_ps_material'       => '+FormulaWood',
            '_ps_moq'            => '10',
            '_ps_loading'        => '80',
            '_ps_lead_time'      => '30 Days',
            '_ps_gallery_images' => ' 101 , 102 ',
            '_ps_size_variants'  => [
                ['label' => 'Standard', 'value' => '50x50x80cm', 'show' => '1'],
                ['label' => 'Tall', 'value' => '50x50x95cm', 'show' => '1'],
            ],
            '_ps_dynamic_specs'  => [
                ['key' => 'Weight', 'val' => '6kg', 'show' => '1'],
                ['key' => 'Color', 'val' => 'Natural', 'show' => '1'],
            ],
        ];
        $_ps_test_thumbnails[42] = 101;
        $_ps_test_attachment_urls = [
            101 => 'https://example.com/img1.jpg',
            102 => 'https://example.com/img2.jpg',
        ];

        $row = $this->callPrivate('build_export_row', [42]);

        $this->assertSame("'=Evil & Chair", $row[0]);
        $this->assertSame('CH-042', $row[1]);
        $this->assertSame('85.00', $row[2]);
        $this->assertSame('Solid oak & linen upholstery', $row[4]);
        $this->assertSame("'+FormulaWood", $row[5]);
        $this->assertSame('https://example.com/img1.jpg,https://example.com/img2.jpg', $row[9]);
        $this->assertSame('Standard:50x50x80cm | Tall:50x50x95cm', $row[10]);
        $this->assertSame('Weight:6kg | Color:Natural', $row[11]);
    }

    // ── upload_image_from_url: pathless URL & sanitization ────────────────

    public function test_upload_image_from_url_handles_pathless_url_without_type_error(): void
    {
        global $_ps_test_download_url_handler, $_ps_test_sideload_handler, $_ps_test_attachment_urls;

        $tmp_file = tempnam(sys_get_temp_dir(), 'ps_img_');
        file_put_contents($tmp_file, 'fake-image-bytes');

        $captured_file_array = null;
        $_ps_test_download_url_handler = static fn(string $url) => $tmp_file;
        $_ps_test_sideload_handler = static function (array $file_array, int $post_id) use (&$captured_file_array) {
            $captured_file_array = $file_array;
            return 888;
        };
        $_ps_test_attachment_urls[888] = 'http://example.com/wp-content/uploads/sku-01.jpg';

        try {
            // Pathless URL: parse_url('https://example.com', PHP_URL_PATH) === null.
            // Must NOT throw PHP 8.4 TypeError in pathinfo(), must sanitize SKU and fall back to .jpg.
            $att_id = $this->callPrivate('upload_image_from_url', [
                'https://example.com',
                100,
                false,
                '../BAD SKU/01',
                1,
            ]);

            $this->assertSame(888, $att_id);
            $this->assertIsArray($captured_file_array);
            $this->assertSame('BAD-SKU-01-01.jpg', $captured_file_array['name']);
        } finally {
            @unlink($tmp_file);
        }
    }

    public function test_upload_image_from_url_enforces_scheme_and_extension_allowlist(): void
    {
        global $_ps_test_download_url_handler, $_ps_test_sideload_handler, $_ps_test_attachment_urls;

        // Disallowed schemes must be rejected immediately.
        $this->assertFalse($this->callPrivate('upload_image_from_url', ['ftp://example.com/a.jpg', 100]));
        $this->assertFalse($this->callPrivate('upload_image_from_url', ['javascript:alert(1)', 100]));
        $this->assertFalse($this->callPrivate('upload_image_from_url', ['not-a-url', 100]));

        // Disallowed extension (.php) must be coerced to safe .jpg fallback.
        $tmp_file = tempnam(sys_get_temp_dir(), 'ps_img_');
        file_put_contents($tmp_file, 'fake-image-bytes');
        $captured_name = '';
        $_ps_test_download_url_handler = static fn(string $url) => $tmp_file;
        $_ps_test_sideload_handler = static function (array $file_array) use (&$captured_name) {
            $captured_name = $file_array['name'];
            return 889;
        };
        $_ps_test_attachment_urls[889] = 'http://example.com/wp-content/uploads/safe.jpg';

        try {
            $att_id = $this->callPrivate('upload_image_from_url', [
                'https://example.com/assets/payload.php',
                100,
                false,
                'SOFA-1',
                2,
            ]);
            $this->assertSame(889, $att_id);
            $this->assertSame('SOFA-1-02.jpg', $captured_name);
        } finally {
            @unlink($tmp_file);
        }
    }

    // ── Batch test helpers ────────────────────────────────────────────────

    /**
     * Invoke handle_batch_process() with the given $_POST state and return
     * the captured JSON payload.
     */
    private function runBatch(string $filename, int $position): PS_Json_Response
    {
        $_POST['file']     = $filename;
        $_POST['position'] = (string) $position;
        $_POST['nonce']    = 'test';

        try {
            $this->importer->handle_batch_process();
        } catch (PS_Json_Response $response) {
            return $response;
        }

        $this->fail('handle_batch_process() did not emit a JSON response.');
    }

    /**
     * Build a CSV string with standard headers and one product row per SKU.
     */
    private function buildCsv(array $skus): string
    {
        $csv = "Name,SKU,Price\n";
        foreach ($skus as $sku) {
            $csv .= sprintf("Product %s,%s,9.99\n", $sku, $sku);
        }
        return $csv;
    }

    private function writeCsv(string $filename, string $content): void
    {
        file_put_contents($this->import_dir . '/' . $filename, $content);
    }

    private function cleanImportDir(): void
    {
        if (!is_dir($this->import_dir)) {
            return;
        }
        foreach ((array) glob($this->import_dir . '/*') as $file) {
            @unlink($file);
        }
    }

    // ── Helper ────────────────────────────────────────────────────────────

    /**
     * Invoke a private / protected method via Reflection.
     */
    private function callPrivate(string $method, array $args = []): mixed
    {
        $ref = new ReflectionMethod(PS_CSV_Importer::class, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($this->importer, $args);
    }
}
