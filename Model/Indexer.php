<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model;

use Magento\Framework\Indexer\ActionInterface as IndexerAction;
use Magento\Framework\Mview\ActionInterface as ViewAction;

/**
 * The documents in the list of Magento's indexers. Triggers keep them current, so a reindex is needed only for the
 * first time and after somebody wrote to the attribute tables with the triggers switched off.
 */
class Indexer implements IndexerAction, ViewAction
{
    public function __construct(private readonly Storage $storage, private readonly State $state)
    {
    }

    public function executeFull()
    {
        if (!$this->storage->isSupported()) {
            return;
        }
        if ($this->state->isEnabled()) {
            if ($this->storage->install()) {
                // A process that has just asked may still read attributes that are taken out of the documents now
                sleep(State::SECONDS);
            }
            $this->storage->rebuild();
        } else {
            $this->storage->removeTriggers();
        }
    }

    public function executeList(array $ids)
    {
        if ($ids && $this->storage->isSupported() && $this->state->isEnabled()) {
            $this->storage->rebuild($ids);
        }
    }

    public function executeRow($id)
    {
        $this->executeList([$id]);
    }

    public function execute($ids)
    {
        $this->executeList((array)$ids);
    }
}
