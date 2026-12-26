<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Plugin;

use Genaker\PgFlatIndex\Model\Rewriter;
use Genaker\PgFlatIndex\Model\State;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;

/**
 * Every select of Magento becomes SQL here, so lists of other modules read the documents too
 */
class ReadAttributesFromJson
{
    public function __construct(private readonly Rewriter $rewriter, private readonly State $state)
    {
    }

    public function beforeRender(SelectRenderer $renderer, Select $select, $sql = ''): array
    {
        if ($this->rewriter->isCandidate($select->getPart(Select::FROM)) && $attributes = $this->state->attributes()) {
            $select = $this->rewriter->rewrite($select, $attributes);
        }
        return [$select, $sql];
    }
}
