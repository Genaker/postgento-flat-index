<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Test\Unit\Model;

use Genaker\PgFlatIndex\Model\Rewriter;
use Genaker\PgFlatIndex\Model\Storage;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RewriterTest extends TestCase
{
    private const ATTRIBUTES = [
        73 => ['name', 'varchar'], 77 => ['price', 'decimal'], 78 => ['special_price', 'decimal'],
        93 => ['color', 'int'], 97 => ['status', 'int'], 121 => ['url_key', 'varchar'],
    ];

    private const CHOSEN = ['name' => 0, 'price' => 1, 'special_price' => 2, 'color' => 3, 'status' => 4, 'url_key' => 5];

    private Rewriter $rewriter;
    /** @var array<string, array> */
    private array $parts;

    protected function setUp(): void
    {
        $config = $this->createStub(EavConfig::class);
        $config->method('getAttribute')->willReturnCallback(function (string $entity, int $id) {
            [$code, $type] = self::ATTRIBUTES[$id];
            $attribute = $this->createStub(AbstractAttribute::class);
            $attribute->method('getAttributeCode')->willReturn($code);
            $attribute->method('getBackendType')->willReturn($type);
            return $attribute;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturnArgument(0);
        $storage = $this->createStub(Storage::class);
        $storage->method('table')->willReturn('catalog_product_json');
        $this->rewriter = new Rewriter($config, $resource, $storage);
    }

    #[DataProvider('conditions')]
    public function testCondition(int $attribute, string $condition, string $expected): void
    {
        [$code, $type] = self::ATTRIBUTES[$attribute];
        $select = $this->select([$this->join($code, $type, $attribute)], [Select::WHERE => [$condition]]);
        $this->rewriter->rewrite($select, self::CHOSEN);
        $this->assertSame($expected, $this->parts[Select::WHERE][0]);
    }

    public static function conditions(): array
    {
        $doc = '"e_json_0".doc';
        return [
            'number' => [93, '(at_color.value = 49)', "($doc @> '{\"color\":\"49\"}')"],
            'number in quotes' => [93, "(`at_color`.`value` = '49')", "($doc @> '{\"color\":\"49\"}')"],
            'list' => [93, '(at_color.value IN(49, 50))', "(($doc @> '{\"color\":\"49\"}' OR $doc @> '{\"color\":\"50\"}'))"],
            'written in another way' => [93, "(at_color.value = '049')", "(($doc->>'color')::integer = '049')"],
            'not equal' => [93, '(at_color.value != 49)', "(($doc->>'color')::integer != 49)"],
            'not in' => [93, '(at_color.value NOT IN(49))', "(($doc->>'color')::integer NOT IN(49))"],
            'a sum' => [93, '(at_color.value = 49 + 1)', "(($doc->>'color')::integer = 49 + 1)"],
            'greater' => [93, '(at_color.value >= 49)', "(($doc->>'color')::integer >= 49)"],
            'decimals are written in many ways' => [
                78, "(at_special_price.value = '5')", "(($doc->>'special_price')::numeric = '5')",
            ],
            'a column of its own' => [77, "(at_price.value = '5')", "(\"e_json_0\".\"price\" = '5')"],
            'text' => [121, "(at_url_key.value = 'a-b')", "($doc @> '{\"url_key\":\"a-b\"}')"],
            'NOT inside a text' => [121, "(at_url_key.value = 'NOT IS')", "($doc @> '{\"url_key\":\"NOT IS\"}')"],
            'quotes' => [121, "(at_url_key.value = 'it''s \"a\" \\')", "($doc @> '{\"url_key\":\"it''s \\\"a\\\" \\\\\"}')"],
            'the name of the column inside a text' => [
                121, "(at_url_key.value LIKE 'at_url_key.value')", "(($doc->>'url_key') LIKE 'at_url_key.value')",
            ],
        ];
    }

    public function testOneJoinForAllAttributesOfAStoreView(): void
    {
        $select = $this->select([
            $this->join('name', 'varchar', 73),
            $this->join('status', 'int', 97),
            $this->join('name_1', 'varchar', 73, 1, Select::LEFT_JOIN),
        ], []);
        $this->rewriter->rewrite($select, self::CHOSEN);
        $joins = $this->parts[Select::FROM];
        $this->assertSame(['e', 'e_json_0', 'e_json_1'], array_keys($joins));
        $this->assertSame(Select::INNER_JOIN, $joins['e_json_0']['joinType']);
        $this->assertSame(Select::LEFT_JOIN, $joins['e_json_1']['joinType']);
    }

    #[DataProvider('leftAlone')]
    public function testLeftAlone(array $joins, array $parts): void
    {
        $select = $this->select($joins, $parts);
        $this->assertSame($select, $this->rewriter->rewrite($select, self::CHOSEN));
    }

    public static function leftAlone(): array
    {
        $join = static fn (...$arguments) => self::join(...$arguments);
        $indexer = $join('color', 'int', 93);
        $other = ['other' => ['joinType' => Select::LEFT_JOIN, 'schema' => null, 'tableName' => 'other',
            'joinCondition' => 'other.attribute_id = at_color.attribute_id']];
        return [
            'an indexer' => [[['cpsd' => str_replace('at_color', 'cpsd', $indexer['at_color'])]], []],
            'a join that needs the table' => [[$indexer, $other], []],
            'a column that needs the table' => [[$indexer], [Select::COLUMNS => [['at_color', 'attribute_id', null]]]],
            'all columns of the table' => [[$indexer], [Select::COLUMNS => [['at_color', '*', null]]]],
            'sorted by an attribute without a column' => [
                [$join('special_price', 'decimal', 78)], [Select::ORDER => [['at_special_price.value', 'DESC']]],
            ],
            'sorted by the name of such a column' => [
                [$join('special_price', 'decimal', 78)],
                [Select::ORDER => [['special_price', 'DESC']],
                    Select::COLUMNS => [['at_special_price', 'value', 'special_price']]],
            ],
            'another type' => [[$join('color', 'varchar', 93)], []],
        ];
    }

    /**
     * A price and a description: only the price is in the documents, so the other keeps its table
     */
    public function testAttributeThatIsNotInTheDocuments(): void
    {
        $select = $this->select([$this->join('price', 'decimal', 77), $this->join('url_key', 'varchar', 121)], []);
        $this->rewriter->rewrite($select, ['price' => 0]);
        $this->assertSame(['e', 'e_json_0', 'at_url_key'], array_keys($this->parts[Select::FROM]));
    }

    private static function join(string $alias, string $type, int $id, int $store = 0, string $kind = Select::INNER_JOIN): array
    {
        $alias = 'at_' . $alias;
        return [$alias => ['joinType' => $kind, 'schema' => null, 'tableName' => 'catalog_product_entity_' . $type,
            'joinCondition' => "(`$alias`.`entity_id` = `e`.`entity_id`) AND (`$alias`.`attribute_id` = '$id')"
                . " AND (`$alias`.`store_id` = $store)"]];
    }

    private function select(array $joins, array $parts): Select
    {
        $from = ['e' => ['joinType' => Select::FROM, 'schema' => null, 'tableName' => 'catalog_product_entity',
            'joinCondition' => null]];
        $this->parts = $parts + [Select::COLUMNS => [['e', '*', null]], Select::WHERE => [], Select::GROUP => [],
            Select::HAVING => [], Select::ORDER => [], Select::FROM => array_merge($from, ...$joins)];
        $select = $this->createStub(Select::class);
        $select->method('getPart')->willReturnCallback(fn (string $part) => $this->parts[$part]);
        $select->method('setPart')->willReturnCallback(function (string $part, mixed $value) use ($select) {
            $this->parts[$part] = $value;
            return $select;
        });
        $select->method('where')->willReturnSelf();
        return $select;
    }
}
