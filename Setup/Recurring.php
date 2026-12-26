<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Setup;

use Genaker\PgFlatIndex\Model\Storage;
use Magento\Framework\Setup\InstallSchemaInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

/**
 * Magento's declarative schema knows neither jsonb nor triggers for a statement, so the table is made here
 */
class Recurring implements InstallSchemaInterface
{
    public function __construct(private readonly Storage $storage)
    {
    }

    public function install(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        if ($this->storage->isSupported()) {
            $this->storage->install();
        }
    }
}
