<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Test\Integration;

use Genaker\PgFlatIndex\Model\State;
use Magento\Catalog\Model\Indexer\Category\Product as CategoryProducts;
use Magento\Catalog\Model\Product\Action;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A list of products has the same products in the same order, whether it is read from the documents or the tables
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class ListTest extends ProductsTestCase
{
    /**
     * @param array $steps Method and arguments of the collection
     * @param string|null $sql What the select from the documents has to have in it, null when it reads the tables
     */
    #[DataProvider('lists')]
    public function testSameProducts(array $steps, ?string $sql, int $store = 0): void
    {
        $this->get(Action::class)->updateAttributes([$this->ids[1]], ['tax_class_id' => 0, 'special_price' => 5], 0);
        $result = [];
        foreach ([true, false] as $json) {
            $this->readFromJson($json);
            $products = $this->products($store)->addAttributeToSelect(['name', 'price', 'special_price']);
            foreach ($steps as [$method, $arguments]) {
                $products->$method(...$arguments);
            }
            // Some orders are added when the products are loaded
            $products->setPageSize(2)->load();
            $select = (string)$products->getSelect();
            if ($json && $sql !== null) {
                $this->assertStringContainsString($sql, $select);
            } else {
                $this->assertStringNotContainsString($this->storage->table(), $select);
            }
            $rows = array_map(static function ($product) {
                $data = $product->getData();
                ksort($data);
                return $data;
            }, array_values($products->getItems()));
            $result[] = [$products->getSize(), $rows];
        }
        $this->assertEquals($result[1], $result[0]);
        $this->assertNotEmpty($result[0][1], 'An empty list proves nothing');
    }

    public static function lists(): array
    {
        $filter = static fn (mixed ...$arguments) => ['addAttributeToFilter', $arguments];
        $order = static fn (string $by, string $way = 'ASC') => ['setOrder', [$by, $way]];
        return [
            'by name' => [[$order('name')], '"e_json_0"."name"'],
            'by price, downwards' => [[$order('price', 'DESC')], '"e_json_0"."price"'],
            'price range' => [[$filter('price', ['from' => 15, 'to' => 40]), $order('name')], '"e_json_0"."price"'],
            'part of the name' => [[$filter('name', ['like' => '%jacket%'])], '"e_json_0"."name" LIKE'],
            'name with quotes' => [[$filter('name', "It's a \\ blue bag")], '"e_json_0"."name"'],
            'a whole number' => [[$filter('tax_class_id', 2)], '@> \'{"tax_class_id":"2"}\''],
            'one of the numbers' => [[$filter('tax_class_id', ['in' => [0, 7]])], '@> \'{"tax_class_id":"0"}\' OR'],
            'another number' => [[$filter('tax_class_id', ['neq' => 2])], "doc->>'tax_class_id'"],
            'no value' => [[$filter('special_price', ['null' => true], 'left')], "doc->>'special_price'"],
            'one or the other' => [
                [$filter([['attribute' => 'tax_class_id', 'eq' => 0], ['attribute' => 'name', 'like' => 'Red%']])],
                '"e_json_0"',
            ],
            // Its own table is narrower than the documents
            'by an attribute without a column' => [[$order('special_price', 'DESC')], null],
            'store view' => [[$filter('status', 1), $filter('visibility', ['in' => [2, 4]]), $order('name')], '"e_json_1"', 1],
        ];
    }

    public function testValueWithSpecialCharacters(): void
    {
        $this->get(Action::class)->updateAttributes([$this->ids[1]], ['meta_title' => "It's 50% \\ \"é\" / {a}"], 0);
        $products = $this->products()->addAttributeToFilter('meta_title', "It's 50% \\ \"é\" / {a}");
        $this->assertStringContainsString('@>', (string)$products->getSelect());
        $this->assertSame([$this->ids[1]], array_map('intval', $products->getAllIds()));
    }

    /**
     * The indexers link attribute tables with each other, which the documents cannot replace
     */
    public function testIndexersReadTheTables(): void
    {
        $this->get(IndexerRegistry::class)->get(CategoryProducts::INDEXER_ID)->reindexAll();
        $this->get(IndexerRegistry::class)->get('catalog_product_price')->reindexAll();
        $this->assertSame('3', (string)$this->connection->fetchOne(
            'SELECT COUNT(DISTINCT entity_id) FROM catalog_product_index_price WHERE entity_id IN ('
            . implode(',', $this->ids) . ')'
        ));
    }

    public function testReadsTheTablesUntilTheIndexIsValid(): void
    {
        $state = $this->state();
        $indexer = $this->get(IndexerRegistry::class)->get(State::INDEXER);
        $isUsed = fn () => str_contains(
            (string)$this->products()->addAttributeToFilter('name', ['like' => 'Red%'])->getSelect(),
            $this->storage->table()
        );
        $indexer->invalidate();
        $state->forget();
        $this->assertFalse($isUsed(), 'The index is invalid');

        $indexer->reindexAll();
        $state->forget();
        $this->assertTrue($isUsed(), 'The index is valid');

        $config = $this->get(MutableScopeConfigInterface::class);
        $config->setValue(State::PATH, '0');
        $state->forget();
        $this->assertFalse($isUsed(), 'The setting is off');
        $config->clean();
    }
}
