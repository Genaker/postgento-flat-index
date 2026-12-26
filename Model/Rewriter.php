<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;

/**
 * Magento joins an attribute table for every attribute that a list of products is filtered or sorted by, and two of
 * them in a store view. All these joins are alike:
 *
 *     JOIN catalog_product_entity_int AS at_status
 *         ON at_status.entity_id = e.entity_id AND at_status.attribute_id = 97 AND at_status.store_id = 0
 *
 * They are replaced by one join of the JSON document for all attributes of a store view, and "at_status.value" by the
 * value in the document. The rest of the select stays as it is. A join that is not exactly like this is left alone.
 *
 * Only lists of products are changed. Indexers read the attribute tables, which stay the place where values are kept.
 */
class Rewriter
{
    private const PRODUCT = 'catalog_product_entity';
    /** What a list of products calls its attributes. Indexers have other names: they read the attribute tables themselves */
    private const LIST_ALIAS = 'at_';
    /** A number or a text in quotes */
    private const LITERAL = "-?\\d+|'(?:[^']|'')*'";
    /** With these a missing value and a value that is not equal are told apart, and the index of values cannot be used */
    private const TELLS_MISSING_APART = '/\b(?:NOT|IS|CASE|COALESCE|NULLIF|IFNULL|IF)\b|<>|!=/i';
    private const MAX_LIST = 20;

    public function __construct(
        private readonly EavConfig $eavConfig,
        private readonly ResourceConnection $resource,
        private readonly Storage $storage
    ) {
    }

    /**
     * Whether the select joins a table of product attributes: a quick answer for all the other selects
     */
    public function isCandidate(array $from): bool
    {
        if (count($from) < 2) {
            return false;
        }
        foreach ($from as $join) {
            if (is_string($join['tableName'] ?? null) && str_contains($join['tableName'], self::PRODUCT . '_')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, int> $attributes Attributes that are in the documents, their codes as keys
     * @return Select The same select when there is nothing to replace
     */
    public function rewrite(Select $select, array $attributes): Select
    {
        $from = $select->getPart(Select::FROM);
        $products = array_filter($from, fn (array $join) => $join['joinType'] === Select::FROM
            && $join['tableName'] === $this->resource->getTableName(self::PRODUCT));
        if (count($products) !== 1) {
            return $select;
        }
        $product = (string)array_key_first($products);
        $values = $required = $joins = $indexed = [];
        $sorted = $this->sorted($select);
        foreach ($from as $alias => $join) {
            $found = $this->attribute((string)$alias, $join, $product);
            if ($found === null || !isset($attributes[$found[0]]) || $this->needsTable((string)$alias, $select)) {
                $joins[$alias] = $join;
                continue;
            }
            [$code, $type, $store] = $found;
            if ($sorted !== '' && !isset(Storage::COLUMNS[$code]) && preg_match('/(?<![\w.])["`]?' . preg_quote((string)$alias, '/') . '["`]?\./', $sorted)) {
                // To sort by an attribute without a column of its own all documents would be read: its own table is narrower
                $joins[$alias] = $join;
                continue;
            }
            $document = $product . '_json_' . $store;
            // Every product has a document of store 0, so it can be an inner join, and an index can give the order
            $joins[$document] ??= [
                'joinType' => $store === 0 ? Select::INNER_JOIN : Select::LEFT_JOIN,
                'schema' => null,
                'tableName' => $this->storage->table(),
                'joinCondition' => sprintf('"%1$s".entity_id = "%2$s".entity_id AND "%1$s".store_id = %3$d', $document, $product, $store),
            ];
            $exists = sprintf("jsonb_exists(\"%s\".doc, '%s')", $document, $code);
            $values[(string)$alias] = [
                'value' => $this->value($document, $code, $type),
                'value_id' => "(CASE WHEN $exists THEN 1 END)",
            ];
            if (!isset(Storage::COLUMNS[$code]) && in_array($type, ['int', 'varchar', 'text'], true)) {
                $indexed[(string)$alias] = [$document, $code, $type];
            }
            if ($join['joinType'] === Select::INNER_JOIN) {
                // Nearly always the value is there, and the document need not be opened
                $required[] = isset(Storage::COLUMNS[$code]) ? "(\"$document\".\"$code\" IS NOT NULL OR $exists)" : $exists;
            }
        }
        if (!$values) {
            return $select;
        }
        $pattern = $this->pattern(array_keys($values));
        $copy = clone $select;
        if ($indexed) {
            $copy->setPart(Select::WHERE, array_map(
                fn (mixed $condition) => is_string($condition) ? $this->contain($condition, $indexed) : $condition,
                $copy->getPart(Select::WHERE)
            ));
        }
        foreach ([Select::COLUMNS, Select::WHERE, Select::GROUP, Select::HAVING, Select::ORDER] as $part) {
            $copy->setPart($part, $this->replace($copy->getPart($part), $pattern, $values, $part !== Select::WHERE && $part !== Select::HAVING));
        }
        foreach ($joins as &$join) {
            $join['joinCondition'] = $this->replace($join['joinCondition'] ?? null, $pattern, $values);
        }
        unset($join);
        $copy->setPart(Select::FROM, $joins);
        foreach (array_unique($required) as $condition) {
            $copy->where($condition);
        }
        return $copy;
    }

    /**
     * Whether something in the select, outside the join itself, needs a column that the document does not give
     */
    private function needsTable(string $alias, Select $select): bool
    {
        $texts = [];
        foreach ($select->getPart(Select::FROM) as $name => $join) {
            if ((string)$name !== $alias) {
                $texts[] = (string)($join['joinCondition'] ?? '');
                $texts[] = $join['tableName'] instanceof \Zend_Db_Expr ? (string)$join['tableName'] : '';
            }
        }
        foreach ($select->getPart(Select::COLUMNS) as [$table, $column]) {
            $texts[] = $column instanceof \Zend_Db_Expr ? (string)$column : $table . '.' . $column;
        }
        foreach ([Select::WHERE, Select::GROUP, Select::HAVING, Select::ORDER] as $part) {
            foreach ($select->getPart($part) as $item) {
                $texts[] = (string)(is_array($item) ? $item[0] : $item);
            }
        }
        return (bool)preg_match(
            '/(?<![\w."])["`]?' . preg_quote($alias, '/') . '["`]?\.(?!["`]?(?:value|value_id)(?!\w))/',
            implode("\n", $texts)
        );
    }

    /**
     * What the select is sorted by, with the columns behind the names: "special_price" is "at_special_price.value"
     */
    private function sorted(Select $select): string
    {
        $sorted = [];
        foreach ($select->getPart(Select::ORDER) as $order) {
            $sorted[] = trim((string)(is_array($order) ? $order[0] : $order), '"`');
        }
        foreach ($select->getPart(Select::COLUMNS) as $column) {
            if (in_array((string)($column[2] ?? ''), $sorted, true)) {
                $sorted[] = $column[1] instanceof \Zend_Db_Expr ? (string)$column[1] : $column[0] . '.' . $column[1];
            }
        }
        return implode(' ', $sorted);
    }

    /**
     * @return array{0: string, 1: string, 2: int}|null Code, type and store view, null when it is another join
     */
    private function attribute(string $alias, array $join, string $product): ?array
    {
        $prefix = $this->resource->getTableName(self::PRODUCT) . '_';
        if (!str_starts_with($alias, self::LIST_ALIAS)
            || !in_array($join['joinType'], [Select::INNER_JOIN, Select::LEFT_JOIN], true)
            || !is_string($join['tableName'])
            || !str_starts_with($join['tableName'], $prefix)
            || !isset(Storage::TYPES[$type = substr($join['tableName'], strlen($prefix))])
        ) {
            return null;
        }
        $rest = str_replace(['"', '`', '(', ')', "'", ' '], '', (string)$join['joinCondition']);
        $id = $store = null;
        foreach (preg_split('/AND/', $rest) as $condition) {
            if (in_array($condition, ["$alias.entity_id=$product.entity_id", "$product.entity_id=$alias.entity_id"], true)) {
                $linked = true;
            } elseif (preg_match('/^' . preg_quote($alias, '/') . '\.(attribute_id|store_id)=(\d+)$/', $condition, $match)) {
                $match[1] === 'store_id' ? $store = (int)$match[2] : $id = (int)$match[2];
            } else {
                return null;
            }
        }
        if (!isset($linked, $id, $store)) {
            return null;
        }
        $attribute = $this->eavConfig->getAttribute(\Magento\Catalog\Model\Product::ENTITY, $id);
        $code = $attribute ? (string)$attribute->getAttributeCode() : '';
        // The code becomes a part of the statement
        return preg_match('/^\w+$/', $code) && $attribute->getBackendType() === $type ? [$code, $type, $store] : null;
    }

    /**
     * "at_color.value = 49" becomes "document contains color 49", which the index of all values answers.
     *
     * A document without the color does not contain it, where the comparison gives NULL. Among AND and OR that is the
     * same, so a condition with anything else in it is left alone.
     *
     * @param array<string, array{0: string, 1: string, 2: string}> $indexed Document, code and type by alias
     */
    private function contain(string $where, array $indexed): string
    {
        if (preg_match(self::TELLS_MISSING_APART, (string)preg_replace("/'(?:[^']|'')*'/", "''", $where))) {
            return $where;
        }
        $names = implode('|', array_map(static fn (string $alias) => preg_quote($alias, '/'), array_keys($indexed)));
        $pattern = '/\'(?:[^\']|\'\')*\'(*SKIP)(*F)|(?<![\w."])(["`]?)(' . $names . ')\1\.(["`]?)value\3\s*'
            . '(?:=\s*(?<one>' . self::LITERAL . ')|IN\s*\(\s*(?<list>(?:' . self::LITERAL . ')(?:\s*,\s*(?:'
            . self::LITERAL . '))*)\s*\))(?![.\w])(?!\s*(?:::|\|\||[-+*\/%]))/i';
        return (string)preg_replace_callback($pattern, function (array $match) use ($indexed, $where): string {
            // Only a comparison of its own: after a bracket, AND or OR
            $before = rtrim(substr($where, 0, $match[0][1]));
            if ($before !== '' && !preg_match('/(?:\(|\bAND|\bOR)$/i', $before)) {
                return $match[0][0];
            }
            [$document, $code, $type] = $indexed[$match[2][0]];
            $list = ($match['one'][0] ?? '') !== '' ? $match['one'][0] : $match['list'][0];
            preg_match_all('/' . self::LITERAL . '/', $list, $literals);
            $conditions = [];
            foreach (array_unique($literals[0]) as $literal) {
                $value = $this->exactValue($literal, $type);
                if ($value === null) {
                    return $match[0][0];
                }
                $conditions[] = sprintf('"%s".doc @> \'{"%s":%s}\'', $document, $code, str_replace("'", "''", $value));
            }
            if (count($conditions) > self::MAX_LIST) {
                return $match[0][0];
            }
            return count($conditions) === 1 ? $conditions[0] : '(' . implode(' OR ', $conditions) . ')';
        }, $where, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /**
     * @return string|null The value as JSON, the way the document has it; null when it may be written in another way
     */
    private function exactValue(string $literal, string $type): ?string
    {
        $quoted = $literal[0] === "'";
        $value = $quoted ? str_replace("''", "'", substr($literal, 1, -1)) : $literal;
        if ($type === 'int') {
            return preg_match('/^(?:0|-?[1-9]\d{0,8})$/', $value) ? '"' . $value . '"' : null;
        }
        if (!$quoted || str_contains($value, "\0")) {
            return null;
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
    }

    private function value(string $document, string $code, string $type): string
    {
        if (isset(Storage::COLUMNS[$code]) && Storage::COLUMNS[$code] === Storage::TYPES[$type]) {
            return sprintf('"%s"."%s"', $document, $code);
        }
        $value = sprintf("(\"%s\".doc->>'%s')", $document, $code);
        return Storage::TYPES[$type] === 'text' ? $value : $value . '::' . Storage::TYPES[$type];
    }

    /**
     * Finds alias.value and alias.value_id, quoted or not. Texts in quotes are found too, to pass over them.
     *
     * @param string[] $aliases
     */
    private function pattern(array $aliases): string
    {
        $names = implode('|', array_map(static fn (string $alias) => preg_quote($alias, '/'), $aliases));
        return '/\'(?:[^\']|\'\')*\'(*SKIP)(*F)|(?<![\w."])(["`]?)(' . $names . ')\1\.(["`]?)(value_id|value)\3(?!\w)/';
    }

    /**
     * @param bool $names Whether a string in this part is the name of a column, which the select puts in quotes
     */
    private function replace(mixed $part, string $pattern, array $values, bool $names = false): mixed
    {
        if (is_array($part)) {
            // A column is [alias of the table, column or expression, alias of the column]
            if (count($part) === 3 && isset($part[0], $part[1]) && is_string($part[0]) && isset($values[$part[0]])
                && is_string($part[1]) && isset($values[$part[0]][$part[1]])
            ) {
                return ['', new \Zend_Db_Expr($values[$part[0]][$part[1]]), $part[2] ?? $part[1]];
            }
            return array_map(fn (mixed $item) => $this->replace($item, $pattern, $values, $names), $part);
        }
        if ($part instanceof \Zend_Db_Expr && get_class($part) === \Zend_Db_Expr::class) {
            return new \Zend_Db_Expr($this->replace((string)$part, $pattern, $values));
        }
        if (!is_string($part)) {
            return $part;
        }
        $replaced = preg_replace_callback($pattern, static fn (array $match) => $values[$match[2]][$match[4]], $part);
        return $names && $replaced !== $part ? new \Zend_Db_Expr($replaced) : $replaced;
    }
}
