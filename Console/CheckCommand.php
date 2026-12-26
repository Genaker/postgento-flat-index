<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Console;

use Genaker\PgFlatIndex\Model\Attributes;
use Genaker\PgFlatIndex\Model\Storage;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class CheckCommand extends Command
{
    public function __construct(private readonly Storage $storage, private readonly Attributes $attributes)
    {
        parent::__construct('postgento:flat-index:check');
    }

    protected function configure(): void
    {
        $this->setDescription('Compares the JSON documents of products with the attribute tables');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->storage->hasTriggers()) {
            $output->writeln('The JSON index is switched off: lists of products read the attribute tables.');
            return Command::SUCCESS;
        }
        $codes = $this->attributes->codes();
        $output->writeln(count($codes) . ' attributes are in the documents: ' . implode(', ', $codes));
        $different = $this->storage->countDifferent();
        $output->writeln(
            $different === 0
                ? '<info>All documents are as the attribute tables.</info>'
                : "<error>$different documents differ.</error> Repair them: bin/magento indexer:reindex catalog_product_json"
        );
        return $different === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
