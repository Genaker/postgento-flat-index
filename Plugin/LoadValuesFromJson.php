<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Plugin;

use Genaker\PgFlatIndex\Model\State;
use Genaker\PgFlatIndex\Model\Storage;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\CatalogImportExport\Model\ResourceModel\Product\ExportCollection;
use Magento\Eav\Model\Entity\Collection\AbstractCollection;

/**
 * After Magento has found the products of a list, it reads their values from the attribute tables: names, prices,
 * images. Here they come from the documents, and only the attributes that the documents do not have, such as the
 * description, are left for Magento, when the list asks for them.
 */
class LoadValuesFromJson
{
    public function __construct(private readonly State $state, private readonly Storage $storage)
    {
    }

    public function around_loadAttributes(
        Collection $products,
        callable $proceed,
        $printQuery = false,
        $logQuery = false
    ): Collection {
        // An export reads its values row by row to save memory, and the flat catalog of Magento has them already
        if ($products instanceof ExportCollection || $products->isEnabledFlat() || !$this->state->isAvailable()) {
            return $proceed($printQuery, $logQuery);
        }
        $known = $this->state->attributes();
        // The attributes to load are known to the collection only
        $all = $this->inside($products, fn () => $this->_itemsById ? $this->_selectAttributes : []);
        $wanted = array_intersect_key(array_filter($all), $known);
        if (!$wanted) {
            return $proceed($printQuery, $logQuery);
        }
        $values = $this->values($products, $wanted);
        if ($values === null) {
            return $proceed($printQuery, $logQuery);
        }
        $this->inside($products, function () use ($all, $wanted, $values) {
            $this->_setItemAttributeValues($values);
            $this->_selectAttributes = array_diff_key($all, $wanted);
        });
        try {
            return $proceed($printQuery, $logQuery);
        } finally {
            $this->inside($products, function () use ($all) {
                $this->_selectAttributes = $all;
            });
        }
    }

    /**
     * @param array<string, int|string> $wanted Codes as keys
     * @return array<int, array<string, string|null>>|null Product id => values by code, null when a product has no
     * document: that never happens while the triggers are there, and a product without a name would be worse than a slow one
     */
    private function values(Collection $products, array $wanted): ?array
    {
        $storeId = (int)$products->getStoreId();
        $ids = array_map('intval', $this->inside($products, fn () => array_keys($this->_itemsById)));
        $rows = $products->getConnection()->fetchAll(sprintf(
            'SELECT entity_id, store_id, doc FROM "%s" WHERE entity_id IN (%s) AND store_id IN (%s) ORDER BY store_id',
            $this->storage->table(),
            implode(',', $ids),
            $storeId ? "0,$storeId" : '0'
        ));
        $global = $storeId ? $this->withoutStoreView($products, $wanted) : [];
        $values = [];
        foreach ($rows as ['entity_id' => $id, 'store_id' => $store, 'doc' => $document]) {
            if ($store && !isset($values[$id])) {
                return null;
            }
            $own = array_intersect_key(json_decode($document, true), $wanted);
            // An empty value of the store view counts as well: it hides the default one
            $values[$id] = $store ? array_diff_key($own, $global) + $values[$id] : $own;
        }
        return count($values) === count($ids) ? array_filter($values) : null;
    }

    /**
     * While prices are the same in all websites, Magento reads all attributes that are kept with the price without the
     * values of the store view
     *
     * @return array<string, int|string>
     */
    private function withoutStoreView(Collection $products, array $wanted): array
    {
        $entity = $products->getEntity();
        if (!isset($wanted['price']) || !$entity->getAttribute('price')->isScopeGlobal()) {
            return [];
        }
        $table = $entity->getAttribute('price')->getBackendTable();
        return array_filter(
            $wanted,
            static fn (string $code) => $entity->getAttribute($code)->getBackendTable() === $table,
            ARRAY_FILTER_USE_KEY
        );
    }

    private function inside(Collection $products, \Closure $do): mixed
    {
        return $do->bindTo($products, AbstractCollection::class)();
    }
}
