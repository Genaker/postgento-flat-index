<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Model\Config;

use Genaker\PgFlatIndex\Model\Storage;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Attributes that may be kept out of the documents: all but those that the documents have columns for
 */
class ProductAttributes implements OptionSourceInterface
{
    public function __construct(private readonly CollectionFactory $attributes)
    {
    }

    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->attributes->create()->setOrder('attribute_code', 'ASC') as $attribute) {
            $code = (string)$attribute->getAttributeCode();
            if (isset(Storage::TYPES[$attribute->getBackendType()]) && !isset(Storage::COLUMNS[$code])) {
                $label = (string)$attribute->getDefaultFrontendLabel();
                $options[] = ['value' => $code, 'label' => $label === '' ? $code : "$code ($label)"];
            }
        }
        return $options;
    }
}
