<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Test\Integration;

use Genaker\PgFlatIndex\Model\Config\Excluded;
use Genaker\PgFlatIndex\Model\Config\ProductAttributes;
use Genaker\PgFlatIndex\Model\Switcher;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Genaker\PgFlatIndex\Model\Attributes;
use Genaker\PgFlatIndex\Model\State;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Customer\Model\Customer;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Setup\EavSetup;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The admin chooses by the properties of an attribute what the documents have in them
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class AttributesTest extends ProductsTestCase
{
    private const CODE = 'chosen_test';
    private const NONE = ['used_in_product_listing' => 0, 'used_for_sort_by' => 0, 'is_filterable' => 0,
        'is_used_for_promo_rules' => 0, 'is_filterable_in_grid' => 0, 'is_visible_on_front' => 0, 'is_html_allowed_on_front' => 0];

    public function testOnlyChosenAttributesAreInADocument(): void
    {
        $long = str_repeat('A long text. ', 100);
        $this->get(Action::class)->updateAttributes($this->ids, ['description' => $long, 'short_description' => 'Short'], 0);
        $document = $this->document($this->ids[0]);
        $this->assertSame('Short', $document['short_description']);
        $this->assertArrayNotHasKey('description', $document);
        $this->assertSame([], array_diff(array_keys($document), $this->codes()));
        $this->assertSame(0, $this->storage->countDifferent());

        // It is found all the same, together with an attribute that is in the documents
        $found = $this->products()->addAttributeToFilter('description', $long)->addAttributeToFilter('status', 1);
        $this->assertSame(3, $found->getSize());
        $this->assertStringContainsString('catalog_product_entity_text', (string)$found->getSelect());
        $this->assertStringContainsString($this->storage->table(), (string)$found->getSelect());
    }

    /**
     * A store view gets no document for a value that is not in the documents
     */
    public function testValueOfAStoreViewThatIsNotChosen(): void
    {
        $this->get(Action::class)->updateAttributes($this->ids, ['description' => 'Own'], 1);
        $this->connection->delete(
            $this->storage->table(),
            ['entity_id = ?' => $this->ids[0], 'store_id = ?' => 1]
        );
        $value = ['attribute_id' => $this->attribute('description')->getId(), 'entity_id' => $this->ids[0], 'store_id' => 1];
        $this->connection->insertOnDuplicate('catalog_product_entity_text', $value + ['value' => 'Another'], ['value']);
        $this->assertNull($this->document($this->ids[0], 1));
    }

    #[DataProvider('properties')]
    public function testEachPropertyChooses(string $property): void
    {
        $this->newAttribute([$property => 1] + self::NONE);
        $this->assertContains(self::CODE, $this->codes());
    }

    public static function properties(): array
    {
        return array_map(static fn (string $property) => [$property], array_combine(array_keys(self::NONE), array_keys(self::NONE)));
    }

    /**
     * There is nothing to build for an attribute without values, so lists go on reading the documents
     */
    public function testNewAttributeIsThereAtOnce(): void
    {
        $this->newAttribute(['used_in_product_listing' => 1] + self::NONE);
        $this->assertTrue($this->indexer()->isValid());
        $this->write('hello');
        $this->assertSame('hello', $this->document($this->ids[0])[self::CODE]);
        $this->assertSame(0, $this->storage->countDifferent());
        $this->readFromJson();
        $found = $this->products()->addAttributeToFilter(self::CODE, 'hello');
        $this->assertStringContainsString('"' . self::CODE . '":"hello"', (string)$found->getSelect());
        $this->assertSame(3, $found->getSize());
    }

    public function testChangedPropertyCountsFromTheNextReindex(): void
    {
        $attribute = $this->newAttribute(self::NONE);
        $this->assertTrue($this->indexer()->isValid());
        $this->write('before');
        $this->assertArrayNotHasKey(self::CODE, $this->document($this->ids[0]));

        // Another property says nothing about the documents
        $attribute->setData('is_comparable', 1)->save();
        $this->assertTrue($this->indexer()->isValid());

        $attribute->setData('is_filterable_in_grid', 1)->save();
        $this->assertFalse($this->indexer()->isValid(), 'The documents do not have the attribute yet');
        $this->assertNotContains(self::CODE, $this->codes());
        $this->indexer()->reindexAll();
        $this->assertSame('before', $this->document($this->ids[0])[self::CODE]);

        $attribute->setData('is_filterable_in_grid', 0)->save();
        $this->assertFalse($this->indexer()->isValid());
        $this->write('after');
        $this->assertSame('after', $this->document($this->ids[0])[self::CODE], 'Current until the reindex');
        $this->indexer()->reindexAll();
        $this->assertArrayNotHasKey(self::CODE, $this->document($this->ids[0]));
        $this->assertSame(0, $this->storage->countDifferent());
        $this->assertTrue($this->indexer()->isValid());
    }

    /**
     * The documents have columns for the name, the price, the status and the visibility
     */
    public function testNameCannotBeTakenOut(): void
    {
        $this->attribute('name')->addData(self::NONE)->save();
        $this->assertTrue($this->indexer()->isValid());
        $this->storage->install();
        $this->assertContains('name', $this->codes());
    }

    /**
     * The description is allowed to have HTML in the storefront, and only the setting keeps it out
     */
    public function testExcludedAttributes(): void
    {
        $this->get(Action::class)->updateAttributes($this->ids, ['description' => 'Long', 'short_description' => 'Short'], 0);
        $this->assertNotContains('description', $this->codes());

        $this->exclude(['description']);
        $this->assertTrue($this->indexer()->isValid(), 'Nothing has changed');
        $this->exclude(['short_description', 'name', "it's"]);
        $this->assertFalse($this->indexer()->isValid());
        $this->assertSame('Short', $this->document($this->ids[0])['short_description'], 'As it was until the reindex');
        $this->indexer()->reindexAll();
        $document = $this->document($this->ids[0]);
        $this->assertSame('Long', $document['description']);
        $this->assertArrayNotHasKey('short_description', $document);
        $this->assertArrayHasKey('name', $document, 'The documents have a column for the name');
        $this->assertSame(0, $this->storage->countDifferent());

        $this->exclude([]);
        $this->indexer()->reindexAll();
        $this->assertSame(['Long', 'Short'], [
            $this->document($this->ids[0])['description'], $this->document($this->ids[0])['short_description'],
        ]);
    }

    public function testAttributesToExcludeInTheAdmin(): void
    {
        $codes = array_column($this->get(ProductAttributes::class)->toOptionArray(), 'value');
        $this->assertContains('description', $codes);
        $this->assertSame([], array_intersect(['name', 'price', 'status', 'visibility', 'sku'], $codes));
    }

    /**
     * As the form of the settings saves it. The transaction of the test is never committed, so its callback is called here
     */
    private function exclude(array $codes): void
    {
        $value = Bootstrap::getObjectManager()->create(Excluded::class)
            ->setPath(Attributes::EXCLUDED)->setScope('default')->setScopeId(0)->setValue($codes);
        $value->beforeSave();
        $this->config()->setValue(Attributes::EXCLUDED, $value->getValue());
        $this->get(MutableScopeConfigInterface::class)->setValue(Attributes::EXCLUDED, $value->getValue());
        $this->get(Switcher::class)->exclude($value->getValue());
    }

    public function testDeletedAttributeOfACustomerWithTheSameCode(): void
    {
        $setup = Bootstrap::getObjectManager()->create(EavSetup::class);
        $setup->addAttribute(Customer::ENTITY, self::CODE, ['type' => 'varchar', 'label' => 'x', 'required' => false]);
        $this->newAttribute(['used_in_product_listing' => 1] + self::NONE);
        $this->write('mine');
        $setup->removeAttribute(Customer::ENTITY, self::CODE);
        $this->assertSame('mine', $this->document($this->ids[0])[self::CODE]);
        $this->assertSame(0, $this->storage->countDifferent());
    }

    private function newAttribute(array $properties): Attribute
    {
        $attribute = Bootstrap::getObjectManager()->create(Attribute::class);
        $attribute->setData($properties + [
            'attribute_code' => self::CODE, 'entity_type_id' => 4, 'is_global' => 1, 'is_user_defined' => 1,
            'frontend_input' => 'text', 'backend_type' => 'varchar', 'is_required' => 0, 'frontend_label' => ['Test'],
        ])->save();
        $this->get(EavConfig::class)->clear();
        return Bootstrap::getObjectManager()->create(Attribute::class)->load($attribute->getId());
    }

    private function attribute(string $code): Attribute
    {
        return Bootstrap::getObjectManager()->create(Attribute::class)->loadByCode('catalog_product', $code);
    }

    private function write(string $value): void
    {
        Bootstrap::getObjectManager()->create(Action::class)->updateAttributes($this->ids, [self::CODE => $value], 0);
    }

    private function indexer(): IndexerInterface
    {
        return $this->get(IndexerRegistry::class)->get(State::INDEXER)->load(State::INDEXER);
    }

    /**
     * @return string[]
     */
    private function codes(): array
    {
        return $this->get(Attributes::class)->codes();
    }
}
