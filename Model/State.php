<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Indexer\IndexerRegistry;

/**
 * Whether lists may be read from the documents, as with Magento's flat catalog: the setting is on and the indexer is
 * valid. Otherwise Magento reads its attribute tables.
 */
class State
{
    public const INDEXER = 'catalog_product_json';
    public const PATH = 'catalog/frontend/product_json';

    private ?bool $available = null;

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly IndexerRegistry $indexers,
        private readonly Storage $storage
    ) {
    }

    public function isAvailable(): bool
    {
        if ($this->available === null) {
            // The questions below are selects too, and come back here
            $this->available = false;
            $this->available = $this->storage->isSupported()
                && $this->config->isSetFlag(self::PATH)
                && $this->indexers->get(self::INDEXER)->isValid();
        }
        return $this->available;
    }

    public function forget(): void
    {
        $this->available = null;
    }
}
