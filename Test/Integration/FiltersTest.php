<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Test\Integration;

use Genaker\PgFlatIndex\Cron\FlushFilters;
use Genaker\PgFlatIndex\Model\Filters;
use Genaker\PgFlatIndex\Model\Switcher;
use Magento\Eav\Model\Config as EavConfig;

/**
 * The first product is made the main one, the other two are its variants
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class FiltersTest extends ProductsTestCase
{
    private Filters $filters;
    private int $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        // An attribute that every shop has: a new one would stay in the cache of Magento after the rollback
        $this->attribute = (int)$this->get(EavConfig::class)->getAttribute('catalog_product', 'color')->getId();
        $this->connection->update('catalog_eav_attribute', ['is_filterable' => 1], ['attribute_id = ?' => $this->attribute]);
        $this->config()->setValue(Filters::PATH, '1');
        $this->filters = (new \ReflectionProperty($this->storage, 'filters'))->getValue($this->storage);
        (new \ReflectionProperty(Filters::class, 'config'))->getValue($this->filters)->setValue(Filters::PATH, '1');
        $this->assertTrue($this->storage->install(), 'The documents have to be built');
        $this->storage->rebuild();
        [$main, $first, $second] = $this->ids;
        $this->color($first, 11);
        $this->color($second, 12);
        foreach ([$first, $second] as $variant) {
            $this->connection->insert('catalog_product_super_link', ['product_id' => $variant, 'parent_id' => $main]);
        }
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Filters::class, 'config'))->getValue($this->filters)->setValue(Filters::PATH, '0');
        $this->config()->setValue(Filters::PATH, '0');
        parent::tearDown();
    }

    public function testMainProductHasTheOptionsOfItsEnabledVariants(): void
    {
        [$main, $first, $second] = $this->ids;
        $this->assertSame([11, 12], $this->options($main));
        $this->assertSame([11], $this->options($first));
        $this->color($first, 13);
        $this->assertSame([12, 13], $this->options($main));
        $this->enable($second, 2);
        $this->assertSame([13], $this->options($main));
        $this->assertSame([12], $this->options($second), 'Its own option stays');
        $this->enable($second, 1);
        $this->connection->delete('catalog_product_super_link', ['product_id = ?' => $first]);
        $this->assertSame([12], $this->options($main));
        $this->connection->delete('catalog_product_entity', ['entity_id = ?' => $second]);
        $this->assertSame([], $this->options($main));
        $this->assertSame(0, $this->storage->countDifferent());
    }

    public function testHiddenVariantHasNoRowAndMainProductKnowsItsVariants(): void
    {
        [$main, $first, $second] = $this->ids;
        $this->assertSame([$first, $second], $this->variants($main));
        $this->assertSame([], $this->variants($first));
        $this->show($first, 1);
        $this->assertNull($this->options($first), 'No list shows it');
        $this->assertSame([11, 12], $this->options($main));
        $this->color($first, 13);
        $this->assertSame([12, 13], $this->options($main));
        $this->enable($first, 2);
        $this->assertSame([$second], $this->variants($main));
        $this->enable($first, 1);
        $this->assertSame([$first, $second], $this->variants($main));
        $this->connection->delete('catalog_product_super_link', ['product_id = ?' => $first]);
        $this->assertSame([13], $this->options($first), 'It is a product of its own again');
        $this->assertSame([$second], $this->variants($main));
        $this->connection->insert('catalog_product_super_link', ['product_id' => $first, 'parent_id' => $main]);
        $this->assertNull($this->options($first));
        $this->assertSame([$second, $first], $this->variants($main), 'In the order of the links');
        $this->show($first, 4);
        $this->assertSame([13], $this->options($first));
        $this->assertSame(0, $this->storage->countDifferent());
    }

    public function testStoreViewHasAWholeDocument(): void
    {
        [$main, $first, $second] = $this->ids;
        $this->assertNull($this->options($main, 1));
        $this->enable($first, 2, 1);
        $this->assertSame([12], $this->options($main, 1));
        $this->assertSame([11, 12], $this->options($main));
        $this->color($second, null, 1);
        $this->assertSame([], $this->options($main, 1), 'An empty value of the store hides the default one');
        $this->connection->delete('catalog_product_entity_int', ['store_id = ?' => 1, 'entity_id IN (?)' => $this->ids]);
        $this->assertNull($this->options($main, 1));
        $this->assertSame(0, $this->storage->countDifferent());
    }

    public function testByCronTheRowIsWrittenOnceFromTheQueue(): void
    {
        [$main, $first, $second] = $this->ids;
        $queue = "SELECT COUNT(*) FROM {$this->filters->table()}_queue";
        $this->filters->installTriggerFunctions(true);
        $this->color($first, 13);
        $this->color($first, 14);
        $this->enable($second, 2);
        $this->assertSame([11, 12], $this->options($main), 'The save does not write the row');
        $this->assertGreaterThan(0, (int)$this->connection->fetchOne($queue));
        $this->assertSame(0, $this->storage->countDifferent(), 'What waits is not an error');
        $this->get(FlushFilters::class)->execute();
        $this->assertSame([14], $this->options($main));
        $this->assertSame([$first], $this->variants($main));
        $this->assertSame(0, (int)$this->connection->fetchOne($queue));
        // Switched back, what waits is written and the save writes the row again
        $this->enable($second, 1);
        $this->get(Switcher::class)->filtersByCron(false);
        $this->assertSame([12, 14], $this->options($main));
        $this->color($first, 11);
        $this->assertSame([11, 12], $this->options($main));
        $this->assertSame(0, (int)$this->connection->fetchOne($queue));
        $this->assertSame(0, $this->storage->countDifferent());
    }

    public function testRebuildRepairsAndDeletedAttributeIsGone(): void
    {
        [$main] = $this->ids;
        $this->connection->query("UPDATE {$this->filters->table()} SET doc = '{\"color\": [99]}' WHERE entity_id = $main");
        $this->assertSame(1, $this->storage->countDifferent());
        $this->storage->rebuild([$main]);
        $this->assertSame([11, 12], $this->options($main));
        $this->connection->delete('eav_attribute', ['attribute_id = ?' => $this->attribute]);
        $this->assertSame([], $this->options($main));
        $this->assertSame(0, $this->storage->countDifferent());
    }

    public function testMissingTriggerNeedsARebuildAndSwitchedOffNothingIsLeft(): void
    {
        $this->assertFalse($this->storage->install());
        $this->connection->dropTrigger('pgflatindex_link_delete');
        $this->assertFalse($this->filters->hasTriggers());
        $this->assertTrue($this->storage->hasTriggers(), 'Lists of Magento do not need these documents');
        $this->assertTrue($this->storage->install());
        (new \ReflectionProperty(Filters::class, 'config'))->getValue($this->filters)->setValue(Filters::PATH, '0');
        $this->storage->install();
        $this->assertSame(0, (int)$this->connection->fetchOne(
            "SELECT (SELECT COUNT(*) FROM pg_proc WHERE proname LIKE 'catalog\\_product\\_json\\_filter%')"
            . " + (SELECT COUNT(*) FROM pg_tables WHERE tablename LIKE 'catalog\\_product\\_json\\_filter%')"
        ));
        $this->color($this->ids[1], 14);
        $this->assertSame('14', $this->document($this->ids[1])['color']);
    }

    /**
     * @return int[]|null null without a document
     */
    private function options(int $id, int $store = 0): ?array
    {
        $document = $this->connection->fetchOne(
            "SELECT doc FROM {$this->filters->table()} WHERE entity_id = $id AND store_id = $store"
        );
        return $document ? json_decode($document, true)['color'] ?? [] : null;
    }

    /**
     * @return int[]
     */
    private function variants(int $id, int $store = 0): array
    {
        return array_map('intval', json_decode($this->connection->fetchOne(
            "SELECT array_to_json(variants) FROM {$this->filters->table()} WHERE entity_id = $id AND store_id = $store"
        ), true));
    }

    private function show(int $id, int $visibility): void
    {
        $this->save((int)$this->get(EavConfig::class)->getAttribute('catalog_product', 'visibility')->getId(), $id, $visibility, 0);
    }

    private function color(int $id, ?int $option, int $store = 0): void
    {
        $this->save($this->attribute, $id, $option, $store);
    }

    private function enable(int $id, int $status, int $store = 0): void
    {
        $this->save((int)$this->get(EavConfig::class)->getAttribute('catalog_product', 'status')->getId(), $id, $status, $store);
    }

    private function save(int $attribute, int $id, ?int $value, int $store): void
    {
        $this->connection->insertOnDuplicate(
            'catalog_product_entity_int',
            ['attribute_id' => $attribute, 'entity_id' => $id, 'store_id' => $store, 'value' => $value],
            ['value']
        );
    }
}
