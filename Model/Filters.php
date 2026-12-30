<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model;

use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;

/**
 * What the filters of a category count, as one short document of a product: {"color": [49, 50], "size": [166, 167]}
 *
 * The options are those of the attributes in layered navigation. A configurable product has the options of its enabled
 * variants too, so a category with 1,500 of them is counted from 1,500 rows and not from 20,000. The document of store 0
 * is for all store views, and a store view has a whole document of its own when the product or a variant has values there.
 * The column "variants" has the enabled variants in the order of their links, so a list knows them without one more query.
 *
 * A variant that is not visible individually has no row: no list shows it, and its options are in the row of its main
 * product. So a save of a variant writes one row, and the table has about as many rows as the catalog shows products.
 *
 * Magento itself does not read these documents, they are for a storefront that counts filters in the database. So they are
 * off until the setting is on. Neither stock nor websites are in them: a reader has to look at those itself.
 *
 * By default a row is written by the transaction that changes the value. With "by cron" the same triggers only put the ID of
 * the product into a queue, and the cron job writes each row once: many changes of one product, as in an import, cost little,
 * and the rows are old for up to a minute. The setting changes the trigger functions, the triggers themselves stay, so no
 * change is lost while it is switched.
 *
 * Triggers follow the long documents (see Storage) and the links of variants. The row of store 0 is locked before the options
 * are read, so two processes that save two variants of one product wait for each other, and no option is lost.
 */
class Filters
{
    public const TABLE = 'catalog_product_json_filter';
    public const PATH = 'catalog/frontend/product_json_filters';
    public const BY_CRON = 'catalog/frontend/product_json_filters_by_cron';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly Attributes $attributes
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->config->isSetFlag(self::PATH);
    }

    public function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    /**
     * Makes or removes the table and its triggers, as the setting says. Safe to repeat.
     *
     * @return bool Whether the documents have to be built
     */
    public function install(): bool
    {
        if (!$this->isEnabled()) {
            $this->uninstall();
            return false;
        }
        $wasFollowing = $this->hasTriggers();
        $table = $this->table();
        $this->run(
            "CREATE TABLE IF NOT EXISTS \"$table\" ("
            . 'entity_id bigint NOT NULL REFERENCES "' . $this->resource->getTableName('catalog_product_entity') . '" (entity_id) ON DELETE CASCADE,'
            . ' store_id smallint NOT NULL REFERENCES "' . $this->resource->getTableName('store') . '" (store_id) ON DELETE CASCADE,'
            . " doc jsonb NOT NULL DEFAULT '{}', variants bigint[] NOT NULL DEFAULT '{}',"
            . ' PRIMARY KEY (entity_id, store_id)) WITH (fillfactor = 90)'
        );
        // A table that was made before the variants were kept
        $this->run("ALTER TABLE \"$table\" ADD COLUMN IF NOT EXISTS variants bigint[] NOT NULL DEFAULT '{}'");
        $isOlder = !$this->hasVariants();
        $this->installFunctions($table, $isOlder);
        $this->installTriggerFunctions($this->config->isSetFlag(self::BY_CRON));
        foreach ($this->triggers() as $name => [$on, $event, $function, $rows]) {
            $this->run(
                "CREATE OR REPLACE TRIGGER \"$name\" AFTER $event ON \"$on\" REFERENCING $rows"
                . " FOR EACH STATEMENT EXECUTE FUNCTION \"$function\"()"
            );
        }
        return !$wasFollowing || $isOlder;
    }

    /**
     * Whether the function that says what the rows have to be knows the variants
     */
    private function hasVariants(): bool
    {
        return (bool)$this->resource->getConnection()->fetchOne(
            "SELECT 1 FROM pg_proc WHERE proname = '{$this->table()}_right' AND 'variants' = ANY(proargnames)"
        );
    }

    /**
     * All of them have to be there, or the documents get old
     */
    public function hasTriggers(): bool
    {
        $names = [];
        foreach ($this->triggers() as $name => [$on]) {
            $names[] = "(to_regclass('\"$on\"'), '$name')";
        }
        return (int)$this->resource->getConnection()->fetchOne(
            "SELECT count(*) FROM pg_trigger WHERE tgenabled <> 'D' AND (tgrelid, tgname) IN (" . implode(', ', $names) . ')'
        ) === count($names);
    }

    /**
     * Writes the rows of the products that wait in the queue
     *
     * @return int Number of products
     */
    public function flush(): int
    {
        if (!$this->hasTriggers()) {
            return 0;
        }
        $count = 0;
        // in parts, each in a transaction of its own
        do {
            $done = (int)$this->resource->getConnection()->fetchOne("SELECT \"{$this->table()}_flush\"(1000)");
            $count += $done;
        } while ($done === 1000);
        return $count;
    }

    public function removeTriggers(): void
    {
        foreach (['_insert', '_update', '_delete', '_link', '_link_update', '_attribute'] as $function) {
            $this->run("DROP FUNCTION IF EXISTS \"{$this->table()}$function\"() CASCADE");
        }
    }

    public function uninstall(): void
    {
        $this->removeTriggers();
        $this->run("DROP FUNCTION IF EXISTS \"{$this->table()}_refresh\"(bigint[])");
        $this->run("DROP FUNCTION IF EXISTS \"{$this->table()}_right\"(bigint[])");
        $this->run("DROP FUNCTION IF EXISTS \"{$this->table()}_flush\"(int)");
        $this->run("DROP TABLE IF EXISTS \"{$this->table()}\", \"{$this->table()}_queue\"");
    }

    /**
     * @param string $list IDs of products with commas
     * @return int Number of documents that were not as they should be
     */
    public function rebuild(string $list): int
    {
        return $this->hasTriggers()
            ? (int)$this->resource->getConnection()->fetchOne("SELECT \"{$this->table()}_refresh\"('{{$list}}')") : 0;
    }

    /**
     * @param string $list IDs of products with commas
     */
    public function countDifferent(string $list): int
    {
        // what waits for the cron job is old on purpose
        return $this->hasTriggers() ? (int)$this->resource->getConnection()->fetchOne(
            "SELECT count(*) FROM \"{$this->table()}_right\"('{{$list}}') r"
            . " FULL JOIN (SELECT * FROM \"{$this->table()}\" WHERE entity_id IN ($list)) d USING (entity_id, store_id)"
            . ' WHERE (d.doc, d.variants) IS DISTINCT FROM (r.doc, r.variants)'
            . " AND entity_id NOT IN (SELECT entity_id FROM \"{$this->table()}_queue\")"
        ) : 0;
    }

    /**
     * Magento takes the name of a trigger for unique in the whole database
     *
     * @return array<string, array{string, string, string, string}> Table, event, function and rows of each trigger, by its name
     */
    private function triggers(): array
    {
        $table = $this->table();
        $source = $this->resource->getTableName(Storage::TABLE);
        $link = $this->resource->getTableName('catalog_product_super_link');
        return [
            'pgflatindex_filter_insert' => [$source, 'insert', $table . '_insert', 'NEW TABLE AS n'],
            'pgflatindex_filter_update' => [$source, 'update', $table . '_update', 'OLD TABLE AS o NEW TABLE AS n'],
            'pgflatindex_filter_delete' => [$source, 'delete', $table . '_delete', 'OLD TABLE AS n'],
            'pgflatindex_link_insert' => [$link, 'insert', $table . '_link', 'NEW TABLE AS n'],
            'pgflatindex_link_update' => [$link, 'update', $table . '_link_update', 'OLD TABLE AS o NEW TABLE AS n'],
            'pgflatindex_link_delete' => [$link, 'delete', $table . '_link', 'OLD TABLE AS n'],
            'pgflatindex_filter_attribute' => [
                $this->resource->getTableName('eav_attribute'), 'delete', $table . '_attribute', 'OLD TABLE AS o'
            ],
        ];
    }

    private function installFunctions(string $table, bool $isOlder): void
    {
        $source = $this->resource->getTableName(Storage::TABLE);
        $link = $this->resource->getTableName('catalog_product_super_link');
        $chosen = $this->attributes->table();
        // What the rows of these products have to be. A variant that no list shows has none
        // Only a function with other columns has to be dropped: while it is gone, a save would fail
        if ($isOlder) {
            $this->run("DROP FUNCTION IF EXISTS \"{$table}_right\"(bigint[])");
        }
        $this->run(<<<SQL
            CREATE OR REPLACE FUNCTION "{$table}_right"(ids bigint[])
            RETURNS TABLE (entity_id bigint, store_id smallint, doc jsonb, variants bigint[])
            LANGUAGE sql STABLE AS \$body\$
            WITH a AS MATERIALIZED (SELECT attribute_code AS code FROM "$chosen" WHERE is_filter),
            k AS MATERIALIZED (
                SELECT DISTINCT i FROM unnest(ids) i JOIN "$source" d ON d.entity_id = i AND d.store_id = 0
                WHERE NOT (d.doc->>'visibility' = '1' AND EXISTS (SELECT 1 FROM "$link" l WHERE l.product_id = i))
            ), m AS MATERIALIZED (
                SELECT i AS main, i AS id, true AS is_own, 0::bigint AS place FROM k
                UNION ALL SELECT l.parent_id, l.product_id, false, l.link_id FROM "$link" l JOIN k ON k.i = l.parent_id
            ), s AS MATERIALIZED (
                SELECT m.main, d.store_id FROM m JOIN "$source" d ON d.entity_id = m.id AND d.store_id = 0 WHERE m.is_own
                UNION SELECT m.main, d.store_id FROM m JOIN "$source" d ON d.entity_id = m.id AND d.store_id <> 0
                WHERE EXISTS (SELECT 1 FROM a WHERE jsonb_exists(d.doc, a.code))
            ), e AS MATERIALIZED (
                SELECT s.main, s.store_id, m.is_own, m.id, m.place, CASE WHEN o.doc IS NULL THEN d.doc ELSE d.doc || o.doc END AS doc
                FROM s JOIN m ON m.main = s.main JOIN "$source" d ON d.entity_id = m.id AND d.store_id = 0
                LEFT JOIN "$source" o ON o.entity_id = m.id AND o.store_id = s.store_id AND s.store_id <> 0
            ), v AS (
                SELECT DISTINCT e.main, e.store_id, a.code, btrim(x)::bigint AS option
                FROM e CROSS JOIN a CROSS JOIN LATERAL unnest(string_to_array(e.doc->>a.code, ',')) x
                WHERE a.code NOT IN ('status', 'visibility') AND (e.is_own OR e.doc->>'status' = '1') AND btrim(x) ~ '^[0-9]{1,18}\$'
            ), c AS (SELECT main, store_id, code, jsonb_agg(option ORDER BY option) AS options FROM v GROUP BY 1, 2, 3),
            r AS (SELECT main, store_id, jsonb_object_agg(code, options) AS doc FROM c GROUP BY 1, 2),
            t AS (
                SELECT main, store_id, array_agg(id ORDER BY place) AS variants FROM e
                WHERE NOT is_own AND doc->>'status' = '1' GROUP BY 1, 2
            )
            SELECT s.main, s.store_id, COALESCE(r.doc, '{}'), COALESCE(t.variants, '{}')
            FROM s LEFT JOIN r USING (main, store_id) LEFT JOIN t USING (main, store_id)
            \$body\$
            SQL);
        // Each statement sees what was saved before the lock was given
        $this->run(<<<SQL
            CREATE OR REPLACE FUNCTION "{$table}_refresh"(ids bigint[]) RETURNS bigint LANGUAGE plpgsql AS \$body\$
            DECLARE changed bigint;
            BEGIN
                IF ids IS NULL OR cardinality(ids) = 0 THEN RETURN 0; END IF;
                INSERT INTO "$table" (entity_id, store_id)
                SELECT d.entity_id, 0 FROM "$source" d WHERE d.entity_id = ANY(ids) AND d.store_id = 0
                AND NOT (d.doc->>'visibility' = '1' AND EXISTS (SELECT 1 FROM "$link" l WHERE l.product_id = d.entity_id))
                AND NOT EXISTS (SELECT 1 FROM "$table" f WHERE f.entity_id = d.entity_id AND f.store_id = 0) ORDER BY 1 ON CONFLICT DO NOTHING;
                PERFORM 1 FROM "$table" f WHERE f.entity_id = ANY(ids) AND f.store_id = 0 ORDER BY f.entity_id FOR UPDATE;
                WITH r AS MATERIALIZED (SELECT * FROM "{$table}_right"(ids)),
                w AS (
                    INSERT INTO "$table" AS f (entity_id, store_id, doc, variants)
                    SELECT r.entity_id, r.store_id, r.doc, r.variants FROM r
                    LEFT JOIN "$table" d ON d.entity_id = r.entity_id AND d.store_id = r.store_id
                    WHERE (d.doc, d.variants) IS DISTINCT FROM (r.doc, r.variants) ORDER BY 1, 2
                    ON CONFLICT (entity_id, store_id) DO UPDATE SET doc = EXCLUDED.doc, variants = EXCLUDED.variants RETURNING 1
                ), x AS (
                    DELETE FROM "$table" f WHERE f.entity_id = ANY(ids)
                    AND NOT EXISTS (SELECT 1 FROM r WHERE r.entity_id = f.entity_id AND r.store_id = f.store_id) RETURNING 1
                )
                SELECT (SELECT count(*) FROM w) + (SELECT count(*) FROM x) INTO changed;
                RETURN changed;
            END \$body\$
            SQL);
        // No unique key: a save must not wait for another one, nor lose its ID to a row that the cron job is taking
        $this->run("CREATE TABLE IF NOT EXISTS \"{$table}_queue\" (entity_id bigint NOT NULL)");
        $this->run("CREATE INDEX IF NOT EXISTS \"{$table}_queue_id\" ON \"{$table}_queue\" (entity_id)");
        $this->run(<<<SQL
            CREATE OR REPLACE FUNCTION "{$table}_flush"(many int) RETURNS bigint LANGUAGE plpgsql AS \$body\$
            DECLARE ids bigint[];
            BEGIN
                WITH d AS (
                    DELETE FROM "{$table}_queue" WHERE entity_id IN
                    (SELECT DISTINCT entity_id FROM "{$table}_queue" ORDER BY 1 LIMIT many) RETURNING entity_id
                )
                SELECT array_agg(DISTINCT entity_id) INTO ids FROM d;
                PERFORM "{$table}_refresh"(ids);
                RETURN COALESCE(cardinality(ids), 0);
            END \$body\$
            SQL);
        // The attribute is no longer among the chosen ones then, so the update of the long documents says nothing
        $type = $this->resource->getTableName('eav_entity_type');
        $this->run(
            "CREATE OR REPLACE FUNCTION \"{$table}_attribute\"() RETURNS trigger LANGUAGE plpgsql AS \$body\$ BEGIN"
            . " UPDATE \"$table\" f SET doc = f.doc - o.codes FROM (SELECT array_agg(attribute_code::text) AS codes FROM o"
            . " JOIN \"$type\" t USING (entity_type_id) WHERE t.entity_type_code = '" . Product::ENTITY . "') o"
            . ' WHERE jsonb_exists_any(f.doc, o.codes); RETURN NULL; END $body$'
        );
    }

    /**
     * What the triggers do with the products that changed: write their rows, or leave them to the cron job
     */
    public function installTriggerFunctions(bool $byCron): void
    {
        $table = $this->table();
        $source = $this->resource->getTableName(Storage::TABLE);
        $link = $this->resource->getTableName('catalog_product_super_link');
        $chosen = $this->attributes->table();
        $then = $byCron ? "INSERT INTO \"{$table}_queue\" (entity_id) SELECT unnest(ids);" : "PERFORM \"{$table}_refresh\"(ids);";
        $withMain = "ARRAY(SELECT id FROM c UNION SELECT l.parent_id FROM \"$link\" l JOIN c ON l.product_id = c.id)";
        $this->createTrigger($then, $table . '_insert', "WITH c AS (SELECT DISTINCT entity_id AS id FROM n) SELECT $withMain INTO ids;");
        $this->createTrigger($then, $table . '_delete', "WITH c AS (SELECT DISTINCT entity_id AS id FROM n) SELECT $withMain INTO ids;");
        // Most saves change no option: a price, for example
        $this->createTrigger(
            $then,
            $table . '_update',
            'WITH c AS MATERIALIZED (SELECT DISTINCT n.entity_id AS id FROM n JOIN o ON o.entity_id = n.entity_id AND o.store_id = n.store_id'
            . " WHERE EXISTS (SELECT 1 FROM \"$chosen\" a WHERE a.is_filter AND (n.doc->a.attribute_code) IS DISTINCT FROM (o.doc->a.attribute_code)))"
            . " SELECT $withMain INTO ids;"
        );
        // The variant too: it has a row of its own only without a main product
        $this->createTrigger($then, $table . '_link', 'ids := ARRAY(SELECT parent_id FROM n UNION SELECT product_id FROM n);');
        $this->createTrigger(
            $then,
            $table . '_link_update',
            'ids := ARRAY(SELECT parent_id FROM n UNION SELECT product_id FROM n UNION SELECT parent_id FROM o UNION SELECT product_id FROM o);'
        );
    }

    private function createTrigger(string $then, string $function, string $findIds): void
    {
        $this->run(
            "CREATE OR REPLACE FUNCTION \"$function\"() RETURNS trigger LANGUAGE plpgsql AS \$body\$ DECLARE ids bigint[]; BEGIN "
            . $findIds . " $then RETURN NULL; END \$body\$"
        );
    }

    /**
     * @return int Number of rows
     */
    private function run(string $sql): int
    {
        return $this->resource->getConnection()->query($sql)->rowCount();
    }
}
