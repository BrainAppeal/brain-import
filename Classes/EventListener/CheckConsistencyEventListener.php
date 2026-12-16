<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\EventListener;

use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Event\BeforeImportStartedEvent;
use BrainAppeal\BrainImport\Writer\FileWriter;
use TYPO3\CMS\Core\Attribute\AsEventListener;

/**
 * A readonly event listener that checks the consistency of data transformations
 * before an import process starts. It ensures that the target file resource
 * used during the import process is consistent with the specifications of the
 * available data transformers. If inconsistencies are detected, the import
 * process is updated to run in force update mode.
 */
#[AsEventListener(
    identifier: 'brain-import/before-start/check-consistency'
)]
readonly class CheckConsistencyEventListener
{
    public function __construct(
        protected DataTransformerFactory $dataTransformerFactory,
        protected FileWriter $fileImport,
    ) {}

    public function __invoke(BeforeImportStartedEvent $event): void
    {
        $importOptions = $event->getImportOptions();
        $fileTargetResourceIdentifier = $importOptions->getFileTargetResourceIdentifier();
        if ($fileTargetResourceIdentifier) {
            $isConsistent = true;
            $refreshStorageIndex = true;
            foreach ($this->dataTransformerFactory->getDataTransformersByContext($event->getContext()) as $dataTransformer) {
                if (!$dataTransformer->hasFileTransformations()) {
                    continue;
                }
                if (!$this->fileImport->checkConsistency($dataTransformer->getTable(), $fileTargetResourceIdentifier, $refreshStorageIndex)) {
                    $isConsistent = false;
                }
                $refreshStorageIndex = false;
            }
            if (!$isConsistent) {
                $importOptions->enableForceUpdate();
            }
        }
    }
}
