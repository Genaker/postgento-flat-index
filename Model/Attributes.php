<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model;

use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;

/**
 * The attributes that are in the documents.
 *
 * They are chosen by the properties of an attribute in the admin, as for Magento's own flat catalog: used in product
 * listing, for sorting, in layered navigation or in promo rules. The admin has a grid of products, so what filters the
 * grid is chosen too. A long description, for example, is in no list and stays only in its attribute table.
 *
 * The choice is kept in a table of its own. The triggers and the lists follow that table and not the properties, so both
 * always mean the same attributes, and a property that is changed counts from the next reindex.
 */
class Attributes
{
    public const TABLE = 'catalog_product_json_attribute';
    /** Codes of attributes that stay out of the documents, although their properties choose them */
    public const EXCLUDED = 'catalog/frontend/product_json_exclude';

    private const PROPERTIES = 'c.used_in_product_listing = 1 OR c.used_for_sort_by = 1 OR c.is_filterable > 0'
        . ' OR c.is_used_for_promo_rules = 1 OR c.is_filterable_in_grid = 1'
        . ' OR c.is_visible_on_front = 1 OR c.is_html_allowed_on_front = 1';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    /**
     * Makes the table and writes the present choice in it
     *
     * @return bool Whether it is another choice than before, so that the documents are old
     */
    public function choose(): bool
    {
        $this->run(
            "CREATE TABLE IF NOT EXISTS \"{$this->table()}\" (attribute_id bigint PRIMARY KEY REFERENCES \""
            . $this->resource->getTableName('eav_attribute') . '" (attribute_id) ON DELETE CASCADE, attribute_code text NOT NULL)'
        );
        $this->run("ALTER TABLE \"{$this->table()}\" ADD COLUMN IF NOT EXISTS is_filter boolean NOT NULL DEFAULT false");
        $removed = $this->run(
            "DELETE FROM \"{$this->table()}\" WHERE attribute_id NOT IN (SELECT attribute_id FROM ({$this->chosenSql()}) s)"
        );
        $changed = $this->run(
            "UPDATE \"{$this->table()}\" a SET is_filter = s.is_filter FROM ({$this->chosenSql()}) s"
            . ' WHERE s.attribute_id = a.attribute_id AND s.is_filter <> a.is_filter'
        );
        return $this->add() + $removed + $changed > 0;
    }

    /**
     * After an attribute was saved. A new attribute has no values yet, so it is added at once and no document is old
     *
     * @return bool Whether the documents need a reindex
     */
    public function follow(int $id, bool $isNew): bool
    {
        if ($isNew) {
            $this->add($id);
            return false;
        }
        return (bool)$this->resource->getConnection()->fetchOne(
            "SELECT 1 WHERE (SELECT is_filter FROM ({$this->chosenSql($id)}) s)"
            . " IS DISTINCT FROM (SELECT is_filter FROM \"{$this->table()}\" WHERE attribute_id = $id)"
        );
    }

    /**
     * Whether another choice than that of the documents follows from a list of excluded attributes
     */
    public function isOther(string $excluded): bool
    {
        $chosen = "SELECT attribute_id FROM ({$this->chosenSql(null, $excluded)}) s";
        $kept = "SELECT attribute_id FROM \"{$this->table()}\"";
        return (bool)$this->resource->getConnection()->fetchOne(
            "SELECT 1 WHERE EXISTS ($chosen EXCEPT $kept) OR EXISTS ($kept EXCEPT $chosen)"
        );
    }

    /**
     * @return string[]
     */
    public function codes(): array
    {
        return $this->resource->getConnection()->fetchCol("SELECT attribute_code FROM \"{$this->table()}\" ORDER BY 1");
    }

    private function add(?int $id = null): int
    {
        return $this->run(
            "INSERT INTO \"{$this->table()}\" (attribute_id, attribute_code, is_filter) {$this->chosenSql($id)} ON CONFLICT DO NOTHING"
        );
    }

    private function chosenSql(?int $id = null, ?string $excluded = null): string
    {
        $excluded = array_filter(array_map('trim', explode(',', $excluded ?? (string)$this->config->getValue(self::EXCLUDED))));
        $without = $excluded ? ' AND a.attribute_code NOT IN (' . $this->resource->getConnection()->quote($excluded) . ')' : '';
        // What the filters of a category count, only when somebody reads it. The status says which variants are on sale,
        // the visibility which of them have a row of their own
        $isFilter = $this->config->isSetFlag(Filters::PATH)
            ? "a.attribute_code IN ('status', 'visibility') OR (c.is_filterable > 0 AND a.backend_type IN ('int', 'varchar', 'text')"
                . " AND a.frontend_input IN ('select', 'multiselect', 'boolean'))"
            : 'false';
        return "SELECT a.attribute_id, a.attribute_code, COALESCE($isFilter, false) AS is_filter"
            . ' FROM "' . $this->resource->getTableName('eav_attribute') . '" a'
            . ' JOIN "' . $this->resource->getTableName('catalog_eav_attribute') . '" c ON c.attribute_id = a.attribute_id'
            . ' JOIN "' . $this->resource->getTableName('eav_entity_type') . '" t ON t.entity_type_id = a.entity_type_id'
            . " WHERE t.entity_type_code = '" . Product::ENTITY . "'"
            . " AND a.backend_type IN ('" . implode("','", array_keys(Storage::TYPES)) . "')"
            . " AND (a.attribute_code IN ('" . implode("','", array_keys(Storage::COLUMNS)) . "') OR (" . self::PROPERTIES . ')' . $without . ')'
            . ($id === null ? '' : " AND a.attribute_id = $id");
    }

    /**
     * @return int Number of rows
     */
    private function run(string $sql): int
    {
        return $this->resource->getConnection()->query($sql)->rowCount();
    }
}
