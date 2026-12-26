<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Test\Integration;

use Genaker\PgFlatIndex\Model\Attributes;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Model\Config as EavConfig;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The values of the products in a list come from the documents, and they are the values of the attribute tables
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class ValuesTest extends ProductsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->get(Action::class)->updateAttributes([$this->ids[1]], ['special_price' => 5, 'description' => 'For all'], 0);
        // Magento writes no values of a store view while the shop has only one
        $this->write(0, ['name' => 'Own name', 'description' => 'Own']);
        $this->write(1, ['special_price' => null, 'description' => null, 'tax_class_id' => 0]);
    }

    /**
     * Values of store view 1
     */
    private function write(int $number, array $values): void
    {
        foreach ($values as $code => $value) {
            $attribute = $this->get(EavConfig::class)->getAttribute('catalog_product', $code);
            $this->connection->insertOnDuplicate($attribute->getBackendTable(), [
                ['attribute_id' => $attribute->getId(), 'store_id' => 1, 'entity_id' => $this->ids[$number], 'value' => $value],
            ], ['value']);
        }
    }

    /**
     * @return array{0: array, 1: string} The data of the products, and all the SQL
     */
    private function load(array $attributes, int $store, bool $json): array
    {
        $this->readFromJson($json);
        $products = $this->products($store)->addAttributeToSelect($attributes)->setOrder('entity_id', 'ASC');
        $products->getSelect();
        $profiler = $this->connection->getProfiler();
        $wasEnabled = $profiler->getEnabled();
        $profiler->setEnabled(true);
        $before = count($profiler->getQueryProfiles() ?: []);
        $products->load();
        $sql = array_map(
            static fn ($query) => $query->getQuery(),
            array_slice($profiler->getQueryProfiles() ?: [], $before)
        );
        $profiler->setEnabled($wasEnabled);
        $data = array_map(static function ($product) {
            $data = $product->getData();
            ksort($data);
            return $data;
        }, array_values($products->getItems()));
        $this->assertCount(count($this->ids), $data);
        return [$data, implode("\n", $sql)];
    }

    #[DataProvider('stores')]
    public function testListOfTheCatalogDoesNotReadAttributeTables(int $store): void
    {
        $codes = $this->get(Attributes::class)->codes();
        [$data, $sql] = $this->load($codes, $store, true);
        $this->assertStringContainsString($this->storage->table(), $sql);
        $this->assertDoesNotMatchRegularExpression('/catalog_product_entity_(int|varchar|text|decimal|datetime)/', $sql);
        [$expected, $sql] = $this->load($codes, $store, false);
        $this->assertStringContainsString('catalog_product_entity_varchar', $sql);
        $this->assertStringNotContainsString($this->storage->table(), $sql);
        $this->assertSame($expected, $data);
        $this->assertSame($store ? 'Own name' : 'Red "big" jacket', $data[0]['name']);
    }

    #[DataProvider('stores')]
    public function testOnlyTheDescriptionIsReadFromItsTable(int $store): void
    {
        $this->assertNotContains('description', $this->get(Attributes::class)->codes());
        [$data, $sql] = $this->load(['name', 'price', 'description'], $store, true);
        $this->assertStringContainsString('catalog_product_entity_text', $sql);
        $this->assertDoesNotMatchRegularExpression('/catalog_product_entity_(int|varchar|decimal|datetime)/', $sql);
        $this->assertSame($this->load(['name', 'price', 'description'], $store, false)[0], $data);
        $this->assertSame($store ? null : 'For all', $data[1]['description']);
        $this->assertSame($store ? 'Own' : null, $data[0]['description'] ?? null);
    }

    /**
     * A price of the website is read only when the shop has such prices, and then the special price is as well
     */
    #[DataProvider('scopes')]
    public function testPriceOfAWebsite(int $scope): void
    {
        $price = $this->get(EavConfig::class)->getAttribute('catalog_product', 'price');
        $was = $price->getIsGlobal();
        $this->write(2, ['price' => 7, 'special_price' => 3]);
        $price->setIsGlobal($scope);
        try {
            foreach ([['price', 'special_price', 'name'], ['special_price']] as $attributes) {
                $expected = $this->load($attributes, 1, false)[0];
                $this->assertSame($expected, $this->load($attributes, 1, true)[0]);
            }
            $this->assertEquals(3, $expected[2]['special_price']);
        } finally {
            $price->setIsGlobal($was);
        }
    }

    #[DataProvider('stores')]
    public function testProductWithoutADocument(int $store): void
    {
        $this->connection->delete($this->storage->table(), ['entity_id = ?' => $this->ids[1], 'store_id = 0']);
        [$data] = $this->load(['name', 'price'], $store, true);
        $this->assertSame($this->load(['name', 'price'], $store, false)[0], $data);
        $this->assertSame("It's a \\ blue bag", $data[1]['name']);
    }

    public function testCollectionCanBeLoadedAgain(): void
    {
        $this->readFromJson();
        $products = $this->products()->addAttributeToSelect(['name', 'description']);
        $first = $products->load()->toArray();
        $this->assertSame($first, $products->clear()->load()->toArray(), 'The collection still knows what to load');
    }

    public static function stores(): array
    {
        return ['default values' => [0], 'store view' => [1]];
    }

    public static function scopes(): array
    {
        return ['the same everywhere' => [Attribute::SCOPE_GLOBAL], 'by website' => [Attribute::SCOPE_WEBSITE]];
    }
}
