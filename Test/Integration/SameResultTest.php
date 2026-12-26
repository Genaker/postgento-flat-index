<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Test\Integration;

use Genaker\PgFlatIndex\Model\Attributes;
use Genaker\PgFlatIndex\Model\State;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Indexer\IndexerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every condition and every order on every type of attribute gives the same products with the index as without it, in the
 * default values and in a store view, on values that are easy to get wrong
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class SameResultTest extends ProductsTestCase
{
    private const EMPTY = 'NULL is written';

    /** Values of the products by attribute: in all store views, then in store view 1. Without a key there is no row */
    private const VALUES = [
        'name' => [['Same', 'same', 'Same', '', 'It\'s "so" \\ 50%', 'é', 'E', '10', '9'], [1 => 'Same', 4 => '', 6 => 'Z']],
        'meta_title' => [
            ['a', 'A', 'a ', '', self::EMPTY, '{"a":"b"}', 7 => 'a,b', 8 => 'null'],
            [0 => 'b', 1 => self::EMPTY, 6 => 'a'],
        ],
        'price' => [['1.500000', '10', '9', '0', self::EMPTY, '10.00', 7 => '9.99', 8 => '10'], [0 => '10', 3 => self::EMPTY, 6 => '3']],
        'special_price' => [[1 => '5', 3 => '5.0', 4 => self::EMPTY, 8 => '0'], [1 => self::EMPTY, 2 => '5']],
        'status' => [['1', '2', '1', '1', '2', '1', '1', '2', '1'], [0 => '2', 1 => '1']],
        'visibility' => [['1', '2', '3', '4', '4', '4', '1', '2', '4'], [0 => '4', 8 => '1']],
        'tax_class_id' => [['0', '2', self::EMPTY, '2', '0', '10', 7 => '2', 8 => '4'], [1 => '0', 6 => '2', 7 => self::EMPTY]],
        'description' => [["two\nlines", '<p>x</p>', '', self::EMPTY, 'x', 'X', 8 => 'x'], [4 => 'y', 6 => 'x']],
        'news_from_date' => [
            ['2026-01-01 00:00:00', '2026-01-01 00:00:00', '2025-12-31 23:59:59', self::EMPTY, 7 => '2030-06-01 10:00:00'],
            [0 => self::EMPTY, 4 => '2026-01-01 00:00:00'],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection->delete('catalog_product_entity', ['entity_id IN (?)' => $this->ids]);
        $this->ids = [];
        for ($i = 0; $i < 9; $i++) {
            $this->connection->insert(
                'catalog_product_entity',
                ['sku' => uniqid("same-$i-"), 'type_id' => 'simple', 'attribute_set_id' => 4]
            );
            $this->ids[] = (int)$this->connection->lastInsertId('catalog_product_entity');
        }
        foreach (self::VALUES as $code => $stores) {
            foreach ($stores as $store => $values) {
                $this->write($code, $store, $values);
            }
        }
    }

    #[DataProvider('attributes')]
    public function testConditions(string $code, int $store): void
    {
        $this->assertSameLists($this->conditions($code), $code, $store);
        $this->assertSame(0, $this->storage->countDifferent());
    }

    /**
     * The same after the products have changed, first with the documents that the triggers wrote, then after a reindex
     */
    #[DataProvider('attributes')]
    public function testConditionsAfterChanges(string $code, int $store): void
    {
        [$all, $own] = self::VALUES[$code];
        // Everybody gets the value of the next product; one loses its row, one its own value of the store view
        $this->write($code, 0, array_combine(array_keys($all), [...array_slice(array_values($all), 1), reset($all)]));
        $this->write($code, 1, [2 => $all[1]]);
        $this->remove($code, 0, $this->ids[1]);
        $this->remove($code, 1, $this->ids[array_key_first($own)]);
        $this->connection->delete('catalog_product_entity', ['entity_id = ?' => $this->ids[5]]);
        $this->assertSame(0, $this->storage->countDifferent());
        $this->assertSameLists($this->conditions($code), $code, $store);

        $this->get(IndexerRegistry::class)->get(State::INDEXER)->reindexAll();
        $this->assertSameLists($this->conditions($code), $code, $store);
    }

    /**
     * Pairs of conditions on different attributes, and the two of them as alternatives
     */
    #[DataProvider('stores')]
    public function testSeveralAttributes(int $store): void
    {
        $first = ['tax_class_id' => ['eq' => 2], 'name' => ['like' => '%a%'], 'price' => ['from' => 5, 'to' => 10]];
        $second = ['visibility' => ['in' => [2, 4]], 'meta_title' => ['neq' => 'a'], 'special_price' => ['null' => true],
            'description' => ['eq' => 'x'], 'news_from_date' => ['gteq' => '2026-01-01 00:00:00']];
        $lists = [];
        foreach ($first as $a => $x) {
            foreach ($second as $b => $y) {
                $lists["$a and $b"] = static fn (Collection $products) => $products
                    ->addAttributeToFilter($a, $x, 'left')->addAttributeToFilter($b, $y, 'left')->setOrder('name');
                $lists["$a or $b"] = static fn (Collection $products) => $products
                    ->addAttributeToFilter([['attribute' => $a] + $x, ['attribute' => $b] + $y], null, 'left');
            }
        }
        $this->assertSameLists($lists, null, $store);
    }

    public static function attributes(): iterable
    {
        foreach (array_keys(self::VALUES) as $code) {
            yield "$code, default values" => [$code, 0];
            yield "$code, store view" => [$code, 1];
        }
    }

    public static function stores(): array
    {
        return ['default values' => [0], 'store view' => [1]];
    }

    /**
     * @return array<string, \Closure> What to do with a collection, by a description of it
     */
    private function conditions(string $code): array
    {
        $values = array_unique(array_filter(
            array_merge(...self::VALUES[$code]),
            static fn (string $value) => $value !== self::EMPTY
        ));
        $type = $this->get(EavConfig::class)->getAttribute('catalog_product', $code)->getBackendType();
        $isText = in_array($type, ['varchar', 'text'], true);
        $conditions = ['empty' => ['null' => true], 'not empty' => ['notnull' => true],
            'one of all' => ['in' => array_values($values)], 'none of two' => ['nin' => array_slice(array_values($values), 0, 2)]];
        foreach ($isText ? [...$values, 'not there'] : ($type === 'datetime' ? $values : [...$values, '77']) as $value) {
            foreach (['eq', 'neq', ...($isText ? ['like', 'nlike'] : ['gt', 'lt', 'gteq', 'lteq'])] as $operator) {
                $conditions["$operator $value"] = [$operator => $value];
            }
            if ($isText) {
                $conditions["part $value"] = ['like' => "%$value%"];
            }
        }
        $lists = [];
        foreach ($conditions as $name => $condition) {
            foreach (['inner', 'left'] as $join) {
                $lists["$name, $join"] = static fn (Collection $products) => $products
                    ->addAttributeToFilter($code, $condition, $join);
            }
        }
        foreach (['ASC', 'DESC'] as $way) {
            $lists["by $code $way"] = static fn (Collection $products) => $products->addAttributeToSort($code, $way);
            $lists["by $code $way, second page"] = static fn (Collection $products) => $products
                ->addAttributeToSort($code, $way)->setPageSize(3)->setCurPage(2);
        }
        $lists['the values themselves'] = static fn (Collection $products) => $products->addAttributeToSelect('*');
        $lists['joined'] = static fn (Collection $products) => $products
            ->joinAttribute('joined', "catalog_product/$code", 'entity_id', null, 'left', 0);
        return $lists;
    }

    /**
     * @param array<string, \Closure> $lists
     */
    private function assertSameLists(array $lists, ?string $code, int $store): void
    {
        $used = 0;
        $result = [];
        foreach ([1 => true, 0 => false] as $json) {
            $this->readFromJson($json);
            foreach ($lists as $name => $prepare) {
                $products = $this->products($store);
                $prepare($products);
                $size = $products->getSize();
                $rows = [];
                foreach ($products->getItems() as $id => $product) {
                    $data = $product->getData();
                    ksort($data);
                    $rows[] = [$id, $data];
                }
                $all = array_map('intval', $products->getAllIds());
                sort($all);
                $result[(int)$json][$name] = [$size, $all, $rows];
                $isRead = str_contains((string)$products->getSelect(), $this->storage->table());
                $this->assertFalse($isRead && !$json, 'Without the index the documents are not read');
                $used += (int)$isRead;
            }
        }
        foreach ($lists as $name => $prepare) {
            $this->assertSame($result[0][$name], $result[1][$name], ($code ? "$code " : '') . "$name, store view $store");
        }
        if ($code !== null && !in_array($code, $this->get(Attributes::class)->codes(), true)) {
            $this->assertSame(0, $used, "$code is not in the documents, so its table has to be read");
            return;
        }
        $this->assertGreaterThan(count($lists) / 2, $used, 'Most of the lists have to be read from the documents');
    }

    /**
     * @param array<int, string> $values By the number of the product
     */
    private function write(string $code, int $store, array $values): void
    {
        $attribute = $this->get(EavConfig::class)->getAttribute('catalog_product', $code);
        $rows = [];
        foreach ($values as $number => $value) {
            $rows[] = ['attribute_id' => $attribute->getId(), 'store_id' => $store, 'entity_id' => $this->ids[$number],
                'value' => $value === self::EMPTY ? null : $value];
        }
        $this->connection->insertOnDuplicate($attribute->getBackendTable(), $rows, ['value']);
    }

    private function remove(string $code, int $store, int $id): void
    {
        $attribute = $this->get(EavConfig::class)->getAttribute('catalog_product', $code);
        $this->connection->delete(
            $attribute->getBackendTable(),
            ['attribute_id = ?' => $attribute->getId(), 'store_id = ?' => $store, 'entity_id = ?' => $id]
        );
    }
}
