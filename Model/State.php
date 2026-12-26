<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * Whether lists may be read from the documents, as with Magento's flat catalog: the setting is on and the indexer is
 * valid. Otherwise Magento reads its attribute tables.
 */
class State implements ResetAfterRequestInterface
{
    public const INDEXER = 'catalog_product_json';
    public const PATH = 'catalog/frontend/product_json';

    /** Consumers and cron run for hours, and the index can be switched off meanwhile */
    public const SECONDS = 1;

    private bool $available = false;
    private float $until = 0;
    /** @var array<string, int> Codes as keys */
    private array $attributes = [];

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly Storage $storage,
        private readonly Attributes $choice
    ) {
    }

    public function isAvailable(): bool
    {
        if (microtime(true) >= $this->until) {
            $this->available = $this->storage->isSupported() && $this->isEnabled() && $this->storage->isCurrent(self::INDEXER);
            $this->attributes = $this->available ? array_flip($this->choice->codes()) : [];
            $this->until = microtime(true) + self::SECONDS;
        }
        return $this->available;
    }

    /**
     * @return array<string, int> Attributes that are in the documents, their codes as keys
     */
    public function attributes(): array
    {
        return $this->isAvailable() ? $this->attributes : [];
    }

    public function isEnabled(): bool
    {
        return $this->config->isSetFlag(self::PATH);
    }

    public function forget(): void
    {
        $this->available = false;
        $this->attributes = [];
        $this->until = 0;
    }

    /**
     * Magento's application server answers many requests in one process, and each has to start without old answers
     */
    public function _resetState(): void
    {
        $this->forget();
    }
}
