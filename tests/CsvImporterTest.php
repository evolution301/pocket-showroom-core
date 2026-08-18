<?php
/**
 * Tests for PS_CSV_Importer — covers auto_map_headers, normalize_sku,
 * SKU / batch lock keys, and lock acquire / release lifecycle.
 *
 * @package PocketShowroom\Tests
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class CsvImporterTest extends TestCase
{
    private PS_CSV_Importer $importer;

    protected function setUp(): void
    {
        global $_wp_options;
        $_wp_options = [];

        $ref = new ReflectionClass(PS_CSV_Importer::class);
        $this->importer = $ref->newInstanceWithoutConstructor();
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
