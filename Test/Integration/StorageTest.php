<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Test\Integration;

use Genaker\PgFlatIndex\Model\State;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action;
use Magento\Config\Model\Config\Factory as ConfigFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Setup\EavSetup;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Mview\TriggerCleaner;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;

/**
 * Whatever Magento writes, the documents are as the attribute tables, at once
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class StorageTest extends ProductsTestCase
{
    public function testSavedProduct(): void
    {
        [$id] = $this->ids;
        $this->assertSame('Red "big" jacket', $this->document($id)['name']);
        $repository = $this->get(ProductRepositoryInterface::class);
        $product = $repository->getById($id, true, 0, true)->setName('Renamed')->setPrice(77.5)->setData('special_price', 55);
        $repository->save($product);
        $this->assertSame('Renamed', $this->document($id)['name']);
        $this->assertEquals(77.5, $this->document($id)['price']);
        $repository->save($repository->getById($id, true, 0, true)->setData('special_price', null));
        $this->assertEmpty($this->document($id)['special_price'] ?? null);
        $this->assertSame(0, $this->storage->countDifferent());
    }

    public function testMassAction(): void
    {
        $this->get(Action::class)->updateAttributes($this->ids, ['status' => 2, 'tax_class_id' => 0], 0);
        foreach ($this->ids as $id) {
            $this->assertSame('2', $this->document($id)['status']);
        }
        $this->assertSame(3, $this->products()->addAttributeToFilter('status', 2)->getSize());
        $this->assertSame(0, $this->storage->countDifferent());
    }

    public function testDeletedProduct(): void
    {
        $id = array_pop($this->ids);
        $registry = $this->get(Registry::class);
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);
        $repository = $this->get(ProductRepositoryInterface::class);
        $repository->delete($repository->getById($id));
        $registry->unregister('isSecureArea');
        $this->assertNull($this->document($id));
        $this->assertSame(0, $this->storage->countDifferent());
    }

    public function testNewAttributeAndDeletedAttribute(): void
    {
        $setup = Bootstrap::getObjectManager()->create(EavSetup::class);
        $setup->addAttribute('catalog_product', 'json_test', [
            'type' => 'varchar', 'label' => 'Test', 'input' => 'text', 'required' => false, 'global' => 1,
        ]);
        $this->get(EavConfig::class)->clear();
        Bootstrap::getObjectManager()->create(Action::class)->updateAttributes($this->ids, ['json_test' => 'hello'], 0);
        // Nobody asked for it in a list yet
        $this->assertArrayNotHasKey('json_test', $this->document($this->ids[1]));
        $setup->updateAttribute('catalog_product', 'json_test', 'used_in_product_listing', 1);
        $this->assertTrue($this->storage->install(), 'A setup:upgrade or a reindex sees another choice');
        $this->storage->rebuild($this->ids);
        $this->readFromJson();
        $this->assertSame('hello', $this->document($this->ids[1])['json_test']);
        $found = $this->products()->addAttributeToFilter('json_test', 'hello');
        $this->assertSame(3, $found->getSize());
        $this->assertStringContainsString('"json_test":"hello"', (string)$found->getSelect());

        $setup->removeAttribute('catalog_product', 'json_test');
        $this->get(EavConfig::class)->clear();
        $this->assertArrayNotHasKey('json_test', $this->document($this->ids[1]));
        $this->assertSame(0, $this->storage->countDifferent());
    }

    /**
     * @magentoDbIsolation disabled
     * @magentoDataFixture Magento/Store/_files/second_store.php
     */
    public function testValueOfAStoreView(): void
    {
        $store = (int)$this->get(StoreManagerInterface::class)->getStore('fixture_second_store')->getId();
        try {
            [$id] = $this->ids;
            $this->get(Action::class)->updateAttributes([$id], ['name' => 'Own name'], $store);
            $this->assertSame(['name' => 'Own name'], $this->document($id, $store));
            $this->assertSame(1, $this->products($store)->addAttributeToFilter('name', 'Own name')->getSize());
            $this->assertSame(0, $this->products($store)->addAttributeToFilter('name', 'Red "big" jacket')->getSize());
            $this->assertSame(1, $this->products(1)->addAttributeToFilter('name', 'Red "big" jacket')->getSize());

            // "Use Default Value"
            $this->connection->delete(
                'catalog_product_entity_varchar',
                ['entity_id = ?' => $id, 'store_id = ?' => $store]
            );
            $this->assertNull($this->document($id, $store));
            $this->assertSame(1, $this->products($store)->addAttributeToFilter('name', 'Red "big" jacket')->getSize());
            $this->assertSame(0, $this->storage->countDifferent());
        } finally {
            $this->connection->delete('catalog_product_entity', ['entity_id IN (?)' => $this->ids]);
        }
    }

    public function testRebuildRepairsDocuments(): void
    {
        [$id, $gone] = $this->ids;
        $table = $this->storage->table();
        $this->connection->query("UPDATE $table SET doc = '{\"name\":\"wrong\"}' WHERE entity_id = $id AND store_id = 0");
        $this->connection->delete($table, ['entity_id = ?' => $gone]);
        $this->assertSame(2, $this->storage->countDifferent());
        $this->storage->rebuild([$id, $gone]);
        $this->assertSame(0, $this->storage->countDifferent());
        $this->assertSame('Red "big" jacket', $this->document($id)['name']);
    }

    /**
     * setup:upgrade installs again, and Magento then removes the triggers it does not know
     */
    public function testUpgradeKeepsTheTriggers(): void
    {
        $this->storage->install();
        $this->get(TriggerCleaner::class)->removeTriggers();
        $this->connection->update(
            'catalog_product_entity_varchar',
            ['value' => 'After the upgrade'],
            ['entity_id = ?' => $this->ids[0], 'attribute_id = ?' => $this->nameId()]
        );
        $this->assertSame('After the upgrade', $this->document($this->ids[0])['name']);
    }

    /**
     * Magento and other modules drop a trigger by its name alone. The documents then miss the values of that table
     */
    public function testReadsTheAttributeTablesWhenOneTriggerIsGone(): void
    {
        $names = $this->connection->fetchCol("SELECT tgname FROM pg_trigger WHERE tgname LIKE 'pgflatindex%'");
        $this->assertCount(17, $names);
        $this->assertSame($names, array_unique($names));
        foreach (['pgflatindex_int_insert', 'pgflatindex_product_insert', 'pgflatindex_attribute_delete'] as $name) {
            $this->connection->dropTrigger($name);
            $this->assertFalse($this->storage->hasTriggers(), $name);
            $this->assertFalse($this->storage->isCurrent(State::INDEXER), $name);
            $this->assertTrue($this->storage->install(), 'The documents have to be checked');
            $this->assertTrue($this->storage->hasTriggers(), $name);
        }
    }

    public function testUpdateReplacesTheTriggersOfOlderVersions(): void
    {
        $this->connection->query(
            'CREATE TRIGGER pgflatindex_insert AFTER INSERT ON catalog_product_entity_int REFERENCING NEW TABLE AS n'
            . ' FOR EACH STATEMENT EXECUTE FUNCTION catalog_product_json_write()'
        );
        $this->storage->install();
        $this->assertSame(17, (int)$this->connection->fetchOne("SELECT COUNT(*) FROM pg_trigger WHERE tgname LIKE 'pgflatindex%'"));
        $this->assertTrue($this->storage->hasTriggers());
    }

    /**
     * The setting is saved as the admin and bin/magento config:set do. The triggers follow after the commit
     *
     * @magentoDbIsolation disabled
     */
    public function testSwitchedOffAndOn(): void
    {
        [$id] = $this->ids;
        $indexer = $this->get(IndexerRegistry::class)->get(State::INDEXER);
        $switch = function (string $value): void {
            $config = $this->get(ConfigFactory::class)->create(['data' => ['scope' => 'default', 'scope_code' => null]]);
            $config->setDataByPath(State::PATH, $value);
            $config->save();
        };
        $isUsed = function (): bool {
            $this->state()->forget();
            $found = $this->products()->addAttributeToFilter('name', 'Changed meanwhile');
            $this->assertSame(1, $found->getSize());
            return str_contains((string)$found->getSelect(), $this->storage->table());
        };
        $config = $this->config();
        try {
            $config->setValue(State::PATH, '0');
            $switch('0');
            $this->assertFalse($this->storage->hasTriggers());
            $this->get(Action::class)->updateAttributes([$id], ['name' => 'Changed meanwhile'], 0);
            $this->assertSame('Red "big" jacket', $this->document($id)['name'], 'Nothing is written when it is off');
            $this->assertFalse($isUsed());

            // A reindex does not switch it on, and a value from env.php alone does not either
            $indexer->reindexAll();
            $this->assertFalse($this->storage->hasTriggers());
            $config->setValue(State::PATH, '1');
            $this->assertFalse($isUsed());

            $switch('1');
            $this->assertTrue($this->storage->hasTriggers());
            $this->assertFalse($isUsed(), 'The documents are old until the reindex');
            $indexer->load(State::INDEXER)->reindexAll();
            $this->assertTrue($isUsed());
            $this->assertSame(0, $this->storage->countDifferent());
        } finally {
            $this->storage->install();
            $this->connection->delete('core_config_data', ['path = ?' => State::PATH]);
            $this->connection->delete('catalog_product_entity', ['entity_id IN (?)' => $this->ids]);
            $config->clean();
        }
    }

    public function testUninstallLeavesNothing(): void
    {
        $left = "SELECT (SELECT COUNT(*) FROM pg_trigger WHERE tgname LIKE 'pgflatindex%')"
            . " + (SELECT COUNT(*) FROM pg_proc WHERE proname LIKE 'catalog\\_product\\_json%')"
            . " + (SELECT COUNT(*) FROM pg_tables WHERE tablename LIKE 'catalog\\_product\\_json%')";
        $this->assertGreaterThan(0, (int)$this->connection->fetchOne($left));
        $this->storage->uninstall();
        $this->assertSame(0, (int)$this->connection->fetchOne($left));
        // Products are saved as without the module
        $this->readFromJson(false);
        $this->get(Action::class)->updateAttributes($this->ids, ['status' => 2], 0);
        $this->assertSame(3, $this->products()->addAttributeToFilter('status', 2)->getSize());

        $this->storage->install();
        $this->storage->rebuild();
        $this->assertSame(0, $this->storage->countDifferent());
    }

    private function nameId(): int
    {
        return (int)$this->get(EavConfig::class)->getAttribute('catalog_product', 'name')->getId();
    }
}
