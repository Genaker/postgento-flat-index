<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model\Config;

use Genaker\PgFlatIndex\Model\Switcher;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * The setting that says who writes the short documents for filters: the save itself or the cron job
 */
class FiltersByCron extends Value
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly Switcher $switcher,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public function afterSave()
    {
        $this->_getResource()->addCommitCallback(fn () => $this->switcher->filtersByCron((bool)$this->getValue()));
        return parent::afterSave();
    }
}
