<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Setup;

use Genaker\PgFlatIndex\Model\Storage;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * Runs with bin/magento module:uninstall --remove-data
 */
class Uninstall implements UninstallInterface
{
    public function __construct(private readonly Storage $storage)
    {
    }

    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        if ($this->storage->isSupported()) {
            $this->storage->uninstall();
        }
    }
}
