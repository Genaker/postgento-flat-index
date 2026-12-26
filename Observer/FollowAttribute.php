<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Observer;

use Genaker\PgFlatIndex\Model\Attributes;
use Genaker\PgFlatIndex\Model\State;
use Genaker\PgFlatIndex\Model\Storage;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Indexer\IndexerRegistry;

/**
 * A product attribute was saved: when its properties now say something else than the index has, the index needs a reindex
 */
class FollowAttribute implements ObserverInterface
{
    public function __construct(
        private readonly Attributes $attributes,
        private readonly Storage $storage,
        private readonly IndexerRegistry $indexers
    ) {
    }

    public function execute(Observer $observer)
    {
        $attribute = $observer->getEvent()->getData('attribute');
        if ($this->storage->isSupported() && $this->storage->hasTriggers()
            && $this->attributes->follow((int)$attribute->getId(), $attribute->isObjectNew())
        ) {
            $this->indexers->get(State::INDEXER)->invalidate();
        }
    }
}
