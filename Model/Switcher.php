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
}
