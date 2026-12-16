<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\EventListener;

use BrainAppeal\BrainImport\Configuration\ImportTableConfigurationProvider;
use BrainAppeal\BrainImport\Configuration\ImportDefinitionRegistry;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\DataHandling\Event\IsTableExcludedFromReferenceIndexEvent;

/**
 * Event listener responsible for excluding tables related to the import from the reference index.
 */
#[AsEventListener(
    identifier: 'brain-import/exclude-from-reference-index'
)]
final readonly class ExcludeImportTablesFromReferenceIndexEventListener
{
    public function __construct(
        protected ImportTableConfigurationProvider $importTableConfigurationProvider,
        private ImportDefinitionRegistry $definitions,
    ) {}

    public function __invoke(IsTableExcludedFromReferenceIndexEvent $event): void
    {
        if ($this->definitions->isStorageTable($event->getTable())
            || $this->importTableConfigurationProvider->hasImportConfiguration($event->getTable())) {
            $event->markAsExcluded();
        }
    }
}
