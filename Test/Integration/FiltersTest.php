<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Test\Integration;

use Genaker\PgFlatIndex\Model\Filters;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Setup\EavSetup;
use Magento\TestFramework\Helper\Bootstrap;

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
        $setup = Bootstrap::getObjectManager()->create(EavSetup::class);
        $setup->addAttribute('catalog_product', 'json_shade', [
            'type' => 'int', 'label' => 'Shade', 'input' => 'select', 'required' => false, 'filterable' => 1, 'global' => 0,
        ]);
        $this->get(EavConfig::class)->clear();
        $this->attribute = (int)$setup->getAttributeId('catalog_product', 'json_shade');
        $this->config()->setValue(Filters::PATH, '1');
        $this->filters = (new \ReflectionProperty($this->storage, 'filters'))->getValue($this->storage);
        (new \ReflectionProperty(Filters::class, 'config'))->getValue($this->filters)->setValue(Filters::PATH, '1');
        $this->assertTrue($this->storage->install(), 'The documents have to be built');
        $this->storage->rebuild();
        [$main, $first, $second] = $this->ids;
        $this->shade($first, 11);
        $this->shade($second, 12);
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
        $this->shade($first, 13);
        $this->assertSame([12, 13], $this->options($main));
        $this->status($second, 2);
        $this->assertSame([13], $this->options($main));
        $this->assertSame([12], $this->options($second), 'Its own option stays');
        $this->status($second, 1);
        $this->connection->delete('catalog_product_super_link', ['product_id = ?' => $first]);
        $this->assertSame([12], $this->options($main));
        $this->connection->delete('catalog_product_entity', ['entity_id = ?' => $second]);
        $this->assertSame([], $this->options($main));
        $this->assertSame(0, $this->storage->countDifferent());
    }

    public function testStoreViewHasAWholeDocument(): void
    {
        [$main, $first, $second] = $this->ids;
        $this->assertNull($this->options($main, 1));
        $this->status($first, 2, 1);
        $this->assertSame([12], $this->options($main, 1));
        $this->assertSame([11, 12], $this->options($main));
        $this->shade($second, null, 1);
        $this->assertSame([], $this->options($main, 1), 'An empty value of the store hides the default one');
        $this->connection->delete('catalog_product_entity_int', ['store_id = ?' => 1, 'entity_id IN (?)' => $this->ids]);
        $this->assertNull($this->options($main, 1));
        $this->assertSame(0, $this->storage->countDifferent());
    }

    public function testRebuildRepairsAndDeletedAttributeIsGone(): void
    {
        [$main] = $this->ids;
        $this->connection->query("UPDATE {$this->filters->table()} SET doc = '{\"json_shade\": [99]}' WHERE entity_id = $main");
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
            . " + (SELECT COUNT(*) FROM pg_tables WHERE tablename = 'catalog_product_json_filter')"
        ));
        $this->shade($this->ids[1], 14);
        $this->assertSame('14', $this->document($this->ids[1])['json_shade']);
    }

    /**
     * @return int[]|null null without a document
     */
    private function options(int $id, int $store = 0): ?array
    {
        $document = $this->connection->fetchOne(
            "SELECT doc FROM {$this->filters->table()} WHERE entity_id = $id AND store_id = $store"
        );
        return $document ? json_decode($document, true)['json_shade'] ?? [] : null;
    }

    private function shade(int $id, ?int $option, int $store = 0): void
    {
        $this->save($this->attribute, $id, $option, $store);
    }

    private function status(int $id, int $status, int $store = 0): void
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
