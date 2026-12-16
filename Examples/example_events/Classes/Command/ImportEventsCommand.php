<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Events\Command;

use BrainAppeal\BrainImport\Command\AbstractImportCommand;
use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Examples\Events\DataCollection\EventApiCollection;
use BrainAppeal\BrainImport\Examples\Events\Model\EventImportOptions;
use BrainAppeal\BrainImport\Importer;
use BrainAppeal\BrainImport\Model\AbstractImportOptions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * vendor/bin/typo3 example-events:import <pid> [--complete] [--force-update] [--limit=N] [--max-api-calls=N]
 *
 * Can also be scheduled with the "Execute console commands" scheduler task.
 */
#[AsCommand(name: 'example-events:import', description: 'Import events from the example event API')]
final class ImportEventsCommand extends AbstractImportCommand
{
    public function __construct(
        EventApiCollection $dataCollection,
        Importer $importer,
        ExtensionConfiguration $extensionConfiguration,
        DataTransformerFactory $dataTransformerFactory,
    ) {
        parent::__construct($dataCollection, $importer, $extensionConfiguration, $dataTransformerFactory);
    }

    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of rows processed in this run')
            ->addOption('complete', 'c', InputOption::VALUE_NONE, 'Import all records in one run and remove records missing in the API')
            ->addOption('max-api-calls', null, InputOption::VALUE_REQUIRED, 'Maximum number of API requests in this run');
    }

    protected function initializeImportOptions(InputInterface $input): AbstractImportOptions
    {
        return new EventImportOptions($this->extensionConfiguration->get('example_events'), $input);
    }
}
