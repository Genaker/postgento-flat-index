<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Setup;

use Genaker\PgFlatIndex\Model\State;
use Genaker\PgFlatIndex\Model\Storage;
use Magento\Framework\Setup\InstallDataInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;

/**
 * Declarative schema has no computed columns and no statement triggers, so every setup:upgrade makes them. It comes after
 * the data patches of all modules: they make the attributes of products, and the choice is made among those.
 */
class RecurringData implements InstallDataInterface
{
    public function __construct(private readonly Storage $storage, private readonly State $state)
    {
    }

    public function install(ModuleDataSetupInterface $setup, ModuleContextInterface $context)
    {
        if (!$this->storage->isSupported()) {
            return;
        }
        if (!$this->state->isEnabled()) {
            $this->storage->removeTriggers();
        } elseif ($this->storage->install()) {
            // The indexer itself may not be registered yet
            $setup->getConnection()->update(
                $setup->getTable('indexer_state'),
                ['status' => 'invalid'],
                ['indexer_id = ?' => State::INDEXER]
            );
        }
    }
}
