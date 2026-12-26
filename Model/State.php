<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Whether lists may be read from the documents, as with Magento's flat catalog: the setting is on and the indexer is
 * valid. Otherwise Magento reads its attribute tables.
 */
class State
{
    public const INDEXER = 'catalog_product_json';
    public const PATH = 'catalog/frontend/product_json';

    /** Consumers and cron run for hours, and the index can be switched off meanwhile */
    private const SECONDS = 1.0;

    private bool $available = false;
    private float $until = 0;

    public function __construct(private readonly ScopeConfigInterface $config, private readonly Storage $storage)
    {
    }

    public function isAvailable(): bool
    {
        if (microtime(true) >= $this->until) {
            $this->available = $this->storage->isSupported() && $this->isEnabled() && $this->storage->isCurrent(self::INDEXER);
            $this->until = microtime(true) + self::SECONDS;
        }
        return $this->available;
    }

    public function isEnabled(): bool
    {
        return $this->config->isSetFlag(self::PATH);
    }

    public function forget(): void
    {
        $this->until = 0;
    }
}
