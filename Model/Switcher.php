<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model;

use Magento\Framework\Indexer\IndexerRegistry;

/**
 * Switched off, the module costs nothing: no triggers. Switched on, lists wait for a reindex: products may have changed
 */
class Switcher
{
    public function __construct(
        private readonly Storage $storage,
        private readonly State $state,
        private readonly Attributes $attributes,
        private readonly Filters $filters,
        private readonly IndexerRegistry $indexers
    ) {
    }

    public function apply(bool $isEnabled): void
    {
        if (!$this->storage->isSupported()) {
            return;
        }
        if (!$isEnabled) {
            $this->storage->removeTriggers();
        } elseif ($this->storage->install()) {
            $this->indexers->get(State::INDEXER)->invalidate();
        }
        $this->state->forget();
    }

    /**
     * The short documents for filters. The reindex makes them; switched off, they are gone at once
     */
    public function filters(bool $isEnabled): void
    {
        if (!$this->storage->isSupported() || !$this->storage->hasTriggers()) {
            return;
        }
        if (!$isEnabled) {
            $this->filters->uninstall();
        } elseif (!$this->filters->hasTriggers()) {
            $this->indexers->get(State::INDEXER)->invalidate();
            $this->state->forget();
        }
    }

    /**
     * Who writes the rows for filters from now on. Without the cron job what waits is written at once
     */
    public function filtersByCron(bool $byCron): void
    {
        if (!$this->storage->isSupported() || !$this->filters->hasTriggers()) {
            return;
        }
        $this->filters->installTriggerFunctions($byCron);
        if (!$byCron) {
            $this->filters->flush();
        }
    }

    /**
     * The documents keep the attributes that they have until a reindex
     *
     * @param string $codes Attributes that have to stay out of the documents, with commas
     */
    public function exclude(string $codes): void
    {
        if ($this->storage->isSupported() && $this->storage->hasTriggers() && $this->attributes->isOther($codes)) {
            $this->indexers->get(State::INDEXER)->invalidate();
            $this->state->forget();
        }
    }
}
