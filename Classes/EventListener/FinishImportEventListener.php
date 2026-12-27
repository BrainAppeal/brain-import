<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\EventListener;

use BrainAppeal\BrainImport\Event\ImportFinishEvent;
use BrainAppeal\BrainImport\Finisher\CleanupService;
use BrainAppeal\BrainImport\Finisher\ObsoleteImportedRecordRemover;
use BrainAppeal\BrainImport\Utility\Cache;
use BrainAppeal\BrainImport\Writer\FileWriter;
use TYPO3\CMS\Core\Attribute\AsEventListener;

#[AsEventListener(
    identifier: 'brain-import/import/finish'
)]
readonly class FinishImportEventListener
{
    public function __construct(
        protected CleanupService $cleanupService,
        protected ObsoleteImportedRecordRemover $obsoleteImportedRecordRemover,
        protected FileWriter $fileImport,
    ) {}

    public function __invoke(ImportFinishEvent $event): void
    {
        $context = $event->getContext();
        $deletedRowCount = $this->obsoleteImportedRecordRemover->run($context);
        $event->setDeletedRowCount($deletedRowCount);
        if ($deletedRowCount > 0) {
            Cache::clearDefaultCacheTag($context->options->getCachePrefix());
        }
        $this->cleanupService->discardOlderSnapshots($context);

        // The files are deleted afterwards, if they are not referenced anymore
        $this->cleanupService->deleteFileReferencesOfMissingRecords($context->getImportSource());
        $fileTargetResourceIdentifier = $context->options->getFileTargetResourceIdentifier();
        if ($fileTargetResourceIdentifier) {
            $this->fileImport->onImportFinish($fileTargetResourceIdentifier);
        }
    }
}
