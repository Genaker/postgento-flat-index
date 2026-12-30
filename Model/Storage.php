<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model;

use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Morozov\PgCompat\DB\Adapter\Pdo\Postgres;

/**
 * The table with one JSON document for a product and a store view, and the triggers that keep it current.
 *
 * The attribute tables of Magento stay the storage. A document has what they have for that store view, of the attributes
 * that are chosen (see Attributes): the document of store 0 has the default values, and a store view has a document only
 * when it has values of its own. A value that is saved as NULL is null in the document, and an attribute without a row is
 * not in it.
 *
 * A trigger runs once for a statement, not once for a row: Magento saves many values with one statement, and the
 * document of a product is then written once. It is a part of the transaction that saves the value, so a document is
 * never late, and values written by other programs reach it too.
 */
class Storage
{
    public const TABLE = 'catalog_product_json';

    /** Value tables: ending of the name => type that a value has in SQL */
    public const TYPES = [
        'int' => 'integer',
        'decimal' => 'numeric',
        'varchar' => 'text',
        'text' => 'text',
        'datetime' => 'timestamp',
    ];

    /**
     * Attributes that lists are filtered and sorted by most. As columns they have statistics for the planner, and
     * an index on one of them is not touched when another attribute changes.
     */
    public const COLUMNS = ['name' => 'text', 'price' => 'numeric', 'status' => 'integer', 'visibility' => 'integer'];

    private const BATCH = 5000;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Attributes $attributes,
        private readonly Filters $filters
    ) {
    }

    public function isSupported(): bool
    {
        return $this->connection() instanceof Postgres;
    }

    public function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    /**
     * Makes what is missing: the table, its indexes and the triggers. Safe to repeat.
     *
     * @return bool Whether the triggers were missing or other attributes are chosen, so that the documents may be old
     */
    public function install(): bool
    {
        $wasFollowing = $this->hasTriggers();
        $table = $this->table();
        $product = $this->resource->getTableName('catalog_product_entity');
        $columns = '';
        foreach (self::COLUMNS as $code => $type) {
            $columns .= sprintf(
                ', "%1$s" %2$s GENERATED ALWAYS AS (%3$s) STORED',
                $code,
                $type,
                $type === 'text' ? "doc->>'$code'" : "(doc->>'$code')::$type"
            );
        }
        $this->run(
            "CREATE TABLE IF NOT EXISTS \"$table\" ("
            . 'entity_id bigint NOT NULL REFERENCES "' . $product . '" (entity_id) ON DELETE CASCADE,'
            . ' store_id smallint NOT NULL REFERENCES "' . $this->resource->getTableName('store') . '" (store_id) ON DELETE CASCADE,'
            . " doc jsonb NOT NULL DEFAULT '{}'$columns, PRIMARY KEY (entity_id, store_id)) WITH (fillfactor = 80)"
        );
        // Magento sorts empty values first, and equal ones by id. The store view is a column and not a condition of the
        // index, because statements are prepared once for all store views
        foreach (['name', 'price'] as $code) {
            $this->run(
                "CREATE INDEX IF NOT EXISTS \"{$table}_$code\" ON \"$table\" (store_id, \"$code\" NULLS FIRST, entity_id)"
            );
        }
        // One index for the values of all attributes: it finds the documents with color 49, or with a given URL key
        $this->run("CREATE INDEX IF NOT EXISTS \"{$table}_doc\" ON \"$table\" USING gin (doc jsonb_path_ops)");
        // A part of the name is what an admin looks for most. Without the pg_trgm extension all names are read
        if ($this->hasNameParts()) {
            $this->run(
                "CREATE INDEX IF NOT EXISTS \"{$table}_name_parts\" ON \"$table\" USING gin (\"name\" gin_trgm_ops)"
            );
        }
        // Making a trigger waits for everybody who is writing to its table. So when all are made, nobody is left who
        // began to write with the old choice of attributes
        $isOtherChoice = $this->attributes->choose();
        $this->installTriggers($table);
        $needsFilters = $this->filters->install();
        return !$wasFollowing || $isOtherChoice || $needsFilters;
    }

    /**
     * Without the triggers nothing keeps the documents current, whatever the status of the index says
     */
    public function hasTriggers(): bool
    {
        return (bool)$this->connection()->fetchOne('SELECT 1 WHERE ' . $this->triggerSql());
    }

    /**
     * All of them have to be there: without one, the documents miss the values of a whole table
     */
    private function triggerSql(): string
    {
        $triggers = [];
        foreach ($this->triggers() as $name => [$table]) {
            $triggers[] = "(to_regclass('\"$table\"'), '$name')";
        }
        return "(SELECT count(*) FROM pg_trigger WHERE tgenabled <> 'D' AND (tgrelid, tgname) IN ("
            . implode(', ', $triggers) . ')) = ' . count($triggers);
    }

    /**
     * Magento takes the name of a trigger for unique in the whole database, and drops triggers by the name alone
     *
     * @return array<string, array{string, string, string}> Table, event and function of each trigger, by its name
     */
    private function triggers(): array
    {
        $function = $this->table();
        $product = $this->resource->getTableName('catalog_product_entity');
        $triggers = [];
        foreach (array_keys(self::TYPES) as $type) {
            foreach (['insert' => '_write', 'update' => '_write', 'delete' => '_delete'] as $event => $action) {
                $triggers["pgflatindex_{$type}_$event"] = [$product . '_' . $type, $event, $function . $action];
            }
        }
        $triggers['pgflatindex_product_insert'] = [$product, 'insert', $function . '_product'];
        $triggers['pgflatindex_attribute_delete'] = [$this->resource->getTableName('eav_attribute'), 'delete', $function . '_attribute'];
        return $triggers;
    }

    /**
     * Whether the indexer is valid and the triggers are there, asked in one small query
     */
    public function isCurrent(string $indexer): bool
    {
        return (bool)$this->connection()->fetchOne(
            'SELECT 1 FROM "' . $this->resource->getTableName('indexer_state') . "\" WHERE indexer_id = '$indexer'"
            . " AND status = 'valid' AND to_regclass('\"{$this->attributes->table()}\"') IS NOT NULL"
            . ' AND ' . $this->triggerSql()
        );
    }

    public function removeTriggers(): void
    {
        $this->filters->removeTriggers();
        foreach (['write', 'delete', 'product', 'attribute'] as $function) {
            $this->run("DROP FUNCTION IF EXISTS \"{$this->table()}_$function\"() CASCADE");
        }
    }

    /**
     * Whether pg_trgm is there. It is added when the user of the shop may add it: it comes with PostgreSQL itself
     */
    private function hasNameParts(): bool
    {
        $connection = $this->connection();
        $installed = "SELECT 1 FROM pg_extension WHERE extname = 'pg_trgm'";
        if ($connection->fetchOne($installed)) {
            return true;
        }
        $allowed = "SELECT 1 FROM pg_available_extension_versions v WHERE v.name = 'pg_trgm'"
            . " AND ((v.trusted AND has_database_privilege(current_database(), 'CREATE'))"
            . ' OR (SELECT rolsuper FROM pg_roles WHERE rolname = current_user)) LIMIT 1';
        if (!$connection->fetchOne($allowed)) {
            return false;
        }
        $this->run('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        return (bool)$connection->fetchOne($installed);
    }

    private function installTriggers(string $table): void
    {
        $chosen = $this->attributes->table();
        // Rows are locked in the order of their ids, so that two processes that save the same products wait for each
        // other instead of a deadlock
        $write = <<<SQL
            INSERT INTO "$table" (entity_id, store_id)
            SELECT DISTINCT n.entity_id, n.store_id FROM n JOIN "$chosen" a ON a.attribute_id = n.attribute_id
            WHERE n.store_id <> 0 ORDER BY 1, 2
            ON CONFLICT DO NOTHING;
            WITH c AS MATERIALIZED (
                SELECT n.entity_id, n.store_id, jsonb_object_agg(a.attribute_code, n.value::text) AS doc
                FROM n JOIN "$chosen" a ON a.attribute_id = n.attribute_id GROUP BY 1, 2
            ), l AS MATERIALIZED (
                SELECT d.entity_id, d.store_id FROM "$table" d JOIN c USING (entity_id, store_id)
                WHERE NOT d.doc @> c.doc ORDER BY 1, 2 FOR UPDATE OF d
            )
            UPDATE "$table" d SET doc = d.doc || c.doc FROM c JOIN l USING (entity_id, store_id)
            WHERE d.entity_id = c.entity_id AND d.store_id = c.store_id;
            RETURN NULL;
            SQL;
        $delete = <<<SQL
            WITH c AS MATERIALIZED (
                SELECT o.entity_id, o.store_id, array_agg(a.attribute_code) AS codes
                FROM o JOIN "$chosen" a ON a.attribute_id = o.attribute_id GROUP BY 1, 2
            ), l AS MATERIALIZED (
                SELECT d.entity_id, d.store_id FROM "$table" d JOIN c USING (entity_id, store_id)
                WHERE jsonb_exists_any(d.doc, c.codes) ORDER BY 1, 2 FOR UPDATE OF d
            )
            UPDATE "$table" d SET doc = d.doc - c.codes FROM c JOIN l USING (entity_id, store_id)
            WHERE d.entity_id = c.entity_id AND d.store_id = c.store_id;
            DELETE FROM "$table" d USING (SELECT DISTINCT entity_id, store_id FROM o WHERE store_id <> 0) c
            WHERE d.entity_id = c.entity_id AND d.store_id = c.store_id AND d.doc = '{}';
            RETURN NULL;
            SQL;
        $this->createFunction($table . '_write', $write);
        $this->createFunction($table . '_delete', $delete);
        $this->createFunction(
            $table . '_product',
            "INSERT INTO \"$table\" (entity_id, store_id) SELECT entity_id, 0 FROM n ORDER BY 1 ON CONFLICT DO NOTHING; RETURN NULL;"
        );
        // The values of a deleted attribute are deleted after the attribute itself, when its code is no longer known.
        // Customers and categories have attributes with the same codes
        $type = $this->resource->getTableName('eav_entity_type');
        $this->createFunction(
            $table . '_attribute',
            "UPDATE \"$table\" d SET doc = d.doc - o.codes FROM (SELECT array_agg(attribute_code::text) AS codes FROM o"
            . " JOIN \"$type\" t USING (entity_type_id) WHERE t.entity_type_code = '" . Product::ENTITY . "') o"
            . ' WHERE jsonb_exists_any(d.doc, o.codes); RETURN NULL;'
        );
        foreach ($this->triggers() as $name => [$on, $event, $function]) {
            $rows = $event === 'delete' ? 'OLD TABLE AS o' : 'NEW TABLE AS n';
            $this->run(
                "CREATE OR REPLACE TRIGGER \"$name\" AFTER $event ON \"$on\""
                . " REFERENCING $rows FOR EACH STATEMENT EXECUTE FUNCTION \"$function\"()"
            );
            // Its name until version 0.3.0, the same on every table
            $this->run("DROP TRIGGER IF EXISTS \"pgflatindex_$event\" ON \"$on\"");
        }
    }

    /**
     * Removes the documents, and the functions with all their triggers
     */
    public function uninstall(): void
    {
        $this->removeTriggers();
        $this->filters->uninstall();
        $this->run("DROP TABLE IF EXISTS \"{$this->table()}\", \"{$this->attributes->table()}\"");
    }

    private function createFunction(string $name, string $body): void
    {
        $this->run("CREATE OR REPLACE FUNCTION \"$name\"() RETURNS trigger LANGUAGE plpgsql AS \$body\$ BEGIN $body END \$body\$");
    }

    /**
     * Compares the documents with the attribute tables and writes those that differ. Products can be saved meanwhile.
     *
     * @param int[]|null $ids Products, null for all of them
     * @return int Number of documents that were not as they should be
     */
    public function rebuild(?array $ids = null): int
    {
        $fixed = 0;
        foreach ($this->batches($ids) as $batch) {
            $list = implode(',', $batch);
            $connection = $this->connection();
            $connection->beginTransaction();
            try {
                $fixed += $this->rebuildBatch($list);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                throw $e;
            }
        }
        if ($ids === null) {
            $this->run(sprintf('ANALYZE "%s"', $this->table()));
            if ($this->filters->hasTriggers()) {
                $this->run(sprintf('ANALYZE "%s"', $this->filters->table()));
            }
        }
        return $fixed;
    }

    private function rebuildBatch(string $list): int
    {
        $table = $this->table();
        $right = $this->documentsSql($list);
        $this->run(
            "INSERT INTO \"$table\" (entity_id, store_id) SELECT entity_id, 0 FROM \""
            . $this->resource->getTableName('catalog_product_entity') . "\" WHERE entity_id IN ($list) ORDER BY 1 ON CONFLICT DO NOTHING"
        );
        // Locked first and read by the next statement, which then sees everything that was saved before the lock
        $this->run("SELECT 1 FROM \"$table\" WHERE entity_id IN ($list) ORDER BY entity_id, store_id FOR UPDATE");
        $deleted = $this->run(
            "DELETE FROM \"$table\" d WHERE d.entity_id IN ($list) AND d.store_id <> 0"
            . " AND NOT EXISTS (SELECT 1 FROM ($right) r WHERE r.entity_id = d.entity_id AND r.store_id = d.store_id)"
        );
        $written = $this->run(
            "INSERT INTO \"$table\" AS d (entity_id, store_id, doc) SELECT entity_id, store_id, doc FROM ($right) r"
            . ' ORDER BY 1, 2 ON CONFLICT (entity_id, store_id) DO UPDATE SET doc = EXCLUDED.doc WHERE d.doc <> EXCLUDED.doc'
        );
        return $deleted + $written + $this->filters->rebuild($list);
    }

    /**
     * @return int Number of documents that differ from the attribute tables
     */
    public function countDifferent(): int
    {
        $count = 0;
        foreach ($this->batches(null) as $batch) {
            $list = implode(',', $batch);
            $count += (int)$this->connection()->fetchOne(
                'SELECT COUNT(*) FROM (' . $this->documentsSql($list) . ') r'
                . " FULL JOIN (SELECT * FROM \"{$this->table()}\" WHERE entity_id IN ($list)) d USING (entity_id, store_id)"
                . ' WHERE d.doc IS DISTINCT FROM r.doc'
            ) + $this->filters->countDifferent($list);
        }
        return $count;
    }

    /**
     * What the documents have to be, read from the attribute tables
     */
    private function documentsSql(string $list): string
    {
        $product = $this->resource->getTableName('catalog_product_entity');
        $values = [];
        foreach (array_keys(self::TYPES) as $type) {
            $values[] = "SELECT v.entity_id, v.store_id, a.attribute_code, v.value::text FROM \"{$product}_$type\" v"
                . " JOIN \"{$this->attributes->table()}\" a ON a.attribute_id = v.attribute_id WHERE v.entity_id IN ($list)";
        }
        // Every product has a document of store 0, also one without values
        $values[] = "SELECT entity_id, 0, NULL, NULL FROM \"$product\" WHERE entity_id IN ($list)";
        return "SELECT entity_id, store_id, COALESCE(jsonb_object_agg(code, value) FILTER (WHERE code IS NOT NULL), '{}') AS doc"
            . ' FROM (' . implode(' UNION ALL ', $values) . ') v(entity_id, store_id, code, value) GROUP BY 1, 2';
    }

    /**
     * @return iterable<int[]>
     */
    private function batches(?array $ids): iterable
    {
        if ($ids !== null) {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            sort($ids);
            yield from array_chunk($ids, self::BATCH);
            return;
        }
        $last = 0;
        $product = $this->resource->getTableName('catalog_product_entity');
        while ($batch = $this->connection()->fetchCol(
            sprintf('SELECT entity_id FROM "%s" WHERE entity_id > %d ORDER BY entity_id LIMIT %d', $product, $last, self::BATCH)
        )) {
            $batch = array_map('intval', $batch);
            $last = end($batch);
            yield $batch;
        }
    }

    /**
     * @return int Number of rows
     */
    private function run(string $sql): int
    {
        return $this->connection()->query($sql)->rowCount();
    }

    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
