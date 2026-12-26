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
    public function __construct(private readonly Storage $storage)
    {
    }

    public function executeFull()
    {
        if ($this->storage->isSupported()) {
            $this->storage->install();
            $this->storage->rebuild();
        }
    }

    public function executeList(array $ids)
    {
        if ($ids && $this->storage->isSupported()) {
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
