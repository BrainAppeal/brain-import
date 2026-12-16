<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\EventListener;

use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Event\PostProcessBatchEvent;
use BrainAppeal\BrainImport\Exception\ImportOptionsConfigurationException;
use BrainAppeal\BrainImport\Model\ImportRecordModel;
use BrainAppeal\BrainImport\Workflow\ImportContext;
use BrainAppeal\BrainImport\Writer\FileWriter;
use Doctrine\DBAL\Exception;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Resource\Exception\FolderDoesNotExistException;

#[AsEventListener(
    identifier: 'brain-import/post-processing/files'
)]
readonly class PostProcessFilesEventListener
{
    public function __construct(
        protected DataTransformerFactory $dataTransformerFactory,
        protected FileWriter $fileImport,
    ) {}

    public function __invoke(PostProcessBatchEvent $event): void
    {
        $importOptions = $event->getImportOptions();
        $processingResult = $event->getProcessingResult();
        if (!empty($processFilesList = $processingResult->getProcessFilesList())) {
            $fileTargetResourceIdentifier = $importOptions->getFileTargetResourceIdentifier();
            if (empty($fileTargetResourceIdentifier)) {
                throw new ImportOptionsConfigurationException(sprintf('The fileTargetResourceIdentifier option is required for file processing in %s', $event->getContext()->getImportSource()));
            }
            $filesProcessedCount = $this->processFiles($event->getContext(), $processFilesList, $fileTargetResourceIdentifier);
            // Don't add the $filesProcessedCount to the total count if we are importing all data at once,
            // otherwise the records with files will be counted twice
            if ($filesProcessedCount > 0 && $importOptions->getLimit() > 0) {
                $processingResult->incrementProcessedRowCount($filesProcessedCount);
            }
        }
    }

    /**
     * Processes files for the given list of rows.
     *
     * @param ImportContext $context
     * @param array<string, array<ImportRecordModel>> $processFilesList Rows grouped by source type for which files need to be processed.
     * @param string $fileTargetResourceIdentifier
     * @return int
     * @throws Exception
     * @throws FolderDoesNotExistException
     */
    protected function processFiles(ImportContext $context, array $processFilesList, string $fileTargetResourceIdentifier): int
    {
        $updatedRowCount = 0;
        $fileImport = $this->fileImport;
        foreach ($processFilesList as $targetTable => $sourceRows) {
            $dataTransformer = $this->dataTransformerFactory->getDataTransformerByContextAndTable($context, $targetTable);
            if ($dataTransformer->hasFileTransformations()) {
                $fileImport->processImportModelList($dataTransformer, $sourceRows, $fileTargetResourceIdentifier);
                ++$updatedRowCount;
            }
        }
        return $updatedRowCount;
    }
}
