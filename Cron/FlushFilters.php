<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Cron;

use Genaker\PgFlatIndex\Model\Filters;
use Genaker\PgFlatIndex\Model\Storage;

/**
 * Writes the rows for filters that wait in the queue. It runs also when the save writes them itself: something can still
 * wait from the time before the setting was switched
 */
class FlushFilters
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Filters $filters
    ) {
    }

    public function execute(): void
    {
        if ($this->storage->isSupported()) {
            $this->filters->flush();
        }
    }
}
