<?php
/**
 * Tests for PS_CSV_Importer — covers auto_map_headers, normalize_sku,
 * SKU / batch lock keys, lock acquire / release lifecycle, and the AJAX
 * batch handler main path (handle_batch_process): lock gating with timeout
 * release, cursor-based resume, duplicate-SKU idempotency and per-row
 * failure recovery.
 *
 * Stub boundaries (see tests/bootstrap.php):
 * - wp_send_json_*() stubs throw PS_Json_Response to emulate wp_die().
 * - get_posts / wp_insert_post / wp_update_post are driven through
 *   $_ps_test_*_handler hooks; no real database is involved.
 * - wp_upload_dir() points at sys_get_temp_dir() . '/ps-test-uploads'.
 * - Image download paths (download_url / media_handle_sideload) are never
 *   exercised because test CSVs carry no image URLs.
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
               $_ps_test_updated_posts, $_ps_test_next_post_id, $_ps_test_post_meta;
        $_ps_test_get_posts_handler  = null;
        $_ps_test_insert_post_handler = null;
        $_ps_test_update_post_handler = null;
        $_ps_test_inserted_posts     = [];
        $_ps_test_updated_posts      = [];
        $_ps_test_next_post_id       = 1000;
        $_ps_test_post_meta          = [];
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
        // "Item No" matches SKU; "Name" matches title.
        // If both "Name" and "Product Name" appear, the first column wins.
        $mapping = $this->callPrivate('auto_map_headers', [
            ['Product Name', 'Name', 'SKU'],
        ]);

        $this->assertSame(0, $mapping['title']); // First match at index 0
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
        // Tabs and multiple spaces collapsed to single space
        $this->assertSame('A B', $this->callPrivate('normalize_sku', ["A\t\tB"]));
    }

    // ── Lock keys ─────────────────────────────────────────────────────────

    public function test_batch_lock_key_is_deterministic(): void
    {
        $key1 = $this->callPrivate('get_batch_lock_key', ['import.csv', 0]);
        $key2 = $this->callPrivate('get_batch_lock_key', ['import.csv', 0]);

        $this->assertSame($key1, $key2);
        $this->assertStringStartsWith('ps_batch_lock_', $key1);
    }

    public function test_batch_lock_key_differs_by_position(): void
    {
        $key1 = $this->callPrivate('get_batch_lock_key', ['import.csv', 0]);
        $key2 = $this->callPrivate('get_batch_lock_key', ['import.csv', 100]);

        $this->assertNotSame($key1, $key2);
    }

    public function test_sku_lock_key_format(): void
    {
        $key = $this->callPrivate('get_sku_lock_key', ['ABC-123']);

        $this->assertStringStartsWith('ps_sku_lock_', $key);
    }

    public function test_sku_lock_key_normalizes_before_hashing(): void
    {
        // Same SKU with different whitespace should produce the same lock key.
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
        $_wp_options['test_lock'] = (string) time(); // locked right now

        $result = $this->callPrivate('acquire_lock', ['test_lock', 120]);
        $this->assertFalse($result);
    }

    public function test_acquire_lock_succeeds_when_expired(): void
    {
        global $_wp_options;
        // Locked 200 seconds ago, TTL is 120 → expired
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

    // ── Batch handler: lock gating and timeout release ────────────────────

    public function test_batch_returns_retry_when_lock_is_held(): void
    {
        global $_wp_options;
        $filename = 'locked.csv';
        $this->writeCsv($filename, $this->buildCsv(['SKU-1']));
        $lock_key = $this->callPrivate('get_batch_lock_key', [$filename, 0]);

        // Simulate another request holding the position lock right now.
        $_wp_options[$lock_key] = (string) time();

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertTrue($response->data['retry']);
        $this->assertSame(0, $response->data['position']);
        // No rows may be processed while the lock is held.
        $this->assertSame(0, $response->data['total_stats']['created']);
        $this->assertArrayHasKey($lock_key, $_wp_options);
    }

    public function test_batch_expired_lock_is_released_and_processing_continues(): void
    {
        global $_wp_options;
        $filename = 'expired-lock.csv';
        $this->writeCsv($filename, $this->buildCsv(['SKU-1', 'SKU-2']));
        $lock_key = $this->callPrivate('get_batch_lock_key', [$filename, 0]);

        // Stale lock from 200s ago, TTL is 120s → must be taken over.
        $_wp_options[$lock_key] = (string) (time() - 200);

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertArrayNotHasKey('retry', $response->data);
        $this->assertSame(2, $response->data['total_stats']['created']);
        $this->assertSame('done', $response->data['position']);
        // Lock must be released after the batch finishes.
        $this->assertArrayNotHasKey($lock_key, $_wp_options);
    }

    public function test_batch_releases_lock_when_file_open_fails(): void
    {
        global $_wp_options;
        $filename = 'empty.csv';
        // Zero-byte file passes file_exists() but fails to produce a header.
        file_put_contents($this->import_dir . '/' . $filename, '');
        $lock_key = $this->callPrivate('get_batch_lock_key', [$filename, 0]);

        $response = $this->runBatch($filename, 0);
        $this->assertFalse($response->success);

        // finally{} must have released the lock even on the error path.
        $this->assertArrayNotHasKey($lock_key, $_wp_options);
    }

    // ── Batch handler: cursor resume ──────────────────────────────────────

    public function test_batch_cursor_advances_and_resumes_until_done(): void
    {
        $filename = 'resume.csv';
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
    }

    public function test_batch_replay_of_same_position_is_idempotent(): void
    {
        global $_ps_test_inserted_posts;
        $filename = 'replay.csv';
        $skus = [];
        for ($i = 1; $i <= 25; $i++) {
            $skus[] = 'RP-' . $i;
        }
        $this->writeCsv($filename, $this->buildCsv($skus));

        // Batch 1 → cursor P1, batch 2 → cursor P2.
        $first  = $this->runBatch($filename, 0);
        $second = $this->runBatch($filename, $first->data['position']);
        $this->assertSame(20, $second->data['total_stats']['created']);
        $this->assertCount(20, $_ps_test_inserted_posts);

        // An AJAX retry replaying position P1 must return the recorded result
        // without re-processing rows (no double counting).
        $replay = $this->runBatch($filename, $first->data['position']);
        $this->assertTrue($replay->success);
        $this->assertSame($second->data['position'], $replay->data['position']);
        $this->assertSame(20, $replay->data['total_stats']['created']);
        $this->assertCount(20, $_ps_test_inserted_posts);
    }

    // ── Batch handler: duplicate SKU idempotency ──────────────────────────

    public function test_batch_duplicate_sku_updates_instead_of_duplicating(): void
    {
        global $_ps_test_get_posts_handler, $_ps_test_inserted_posts, $_ps_test_updated_posts;

        $filename = 'dup-sku.csv';
        // Two rows carrying the same SKU within one batch.
        $this->writeCsv($filename, "Name,SKU,Price\nChair A,SKU-1,10\nChair A rev2,SKU-1,12\n");

        // SKU-1 already exists as post 555.
        $_ps_test_get_posts_handler = function (array $args): array {
            $sku = $args['meta_query'][1]['value'] ?? ($args['meta_query'][2]['value'] ?? '');
            return $sku === 'SKU-1' ? [555] : [];
        };

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertSame(0, $response->data['total_stats']['created']);
        $this->assertSame(2, $response->data['total_stats']['updated']);
        $this->assertSame(0, $response->data['total_stats']['errors']);
        // No new product is created; both rows land on the existing post.
        $this->assertCount(0, $_ps_test_inserted_posts);
        $this->assertCount(2, $_ps_test_updated_posts);
        $this->assertSame(555, $_ps_test_updated_posts[0]['ID']);
        $this->assertSame(555, $_ps_test_updated_posts[1]['ID']);
    }

    // ── Batch handler: single-row failure recovery ────────────────────────

    public function test_batch_recovers_from_failed_row_and_continues(): void
    {
        $filename = 'recover.csv';
        // Row 2 has a title but no SKU → per-row 'error'; rows 1 and 3 are fine.
        $csv = "Name,SKU,Price\nGood One,SKU-1,10\nNo Sku Row,,5\nGood Two,SKU-2,20\n";
        $this->writeCsv($filename, $csv);

        $response = $this->runBatch($filename, 0);

        $this->assertTrue($response->success);
        $this->assertSame(2, $response->data['total_stats']['created']);
        $this->assertSame(1, $response->data['total_stats']['errors']);
        $this->assertSame('done', $response->data['position']);

        // The diagnostic log must record the failure without stopping the run.
        $log = (string) file_get_contents($this->import_dir . '/import.log');
        $this->assertStringContainsString('Missing SKU', $log);
    }

    public function test_batch_continues_after_insert_post_failure(): void
    {
        global $_ps_test_insert_post_handler, $_ps_test_inserted_posts;

        $filename = 'insert-fail.csv';
        $this->writeCsv($filename, $this->buildCsv(['SKU-1', 'BAD-SKU', 'SKU-3']));

        // wp_insert_post fails only for the BAD-SKU row.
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
        // All three rows reached the write layer; one of them failed there.
        $this->assertCount(3, $_ps_test_inserted_posts);
    }

    public function test_batch_reports_error_when_file_is_lost(): void
    {
        $response = $this->runBatch('missing.csv', 0);

        $this->assertFalse($response->success);
        $this->assertSame('File lost', $response->data['message']);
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
