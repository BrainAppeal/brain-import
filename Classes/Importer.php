<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport;

use BrainAppeal\BrainImport\Configuration\ImportConfigurationValidator;
use BrainAppeal\BrainImport\DataCollection\AbstractDataCollection;
use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Event\AfterDataCollectionCompletedEvent;
use BrainAppeal\BrainImport\Event\AfterRecordsWrittenEvent;
use BrainAppeal\BrainImport\Event\BeforeImportStartedEvent;
use BrainAppeal\BrainImport\Event\ImportFinishEvent;
use BrainAppeal\BrainImport\Event\ImportRunCompletedEvent;
use BrainAppeal\BrainImport\Exception\ImportAlreadyRunningException;
use BrainAppeal\BrainImport\Exception\ImportTcaConfigurationException;
use BrainAppeal\BrainImport\Exception\StopImportException;
use BrainAppeal\BrainImport\Model\AbstractImportOptions;
use BrainAppeal\BrainImport\Repository\ImportEntryManager;
use BrainAppeal\BrainImport\Workflow\ImportContext;
use BrainAppeal\BrainImport\Workflow\ImportContextRegistry;
use BrainAppeal\BrainImport\Workflow\ImportRecordWorkflow;
use Doctrine\DBAL\Exception;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Locking\Exception\LockAcquireWouldBlockException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\Resource\Exception\FolderDoesNotExistException;

/**
 * Handles import operations such as stopping running import entries, processing data from import
 * providers, and managing output and logging for import processes.
 */
class Importer
{
    /**
     * @var ?OutputInterface
     */
    private ?OutputInterface $output = null;

    public function __construct(
        protected ImportContextRegistry $importContextRegistry,
        private readonly DataTransformerFactory $transformers,
        protected readonly ImportEntryManager $importEntryManager,
        protected readonly ImportRecordWorkflow $processing,
        protected readonly LoggerInterface $logger,
        protected EventDispatcherInterface $eventDispatcher,
        private readonly ImportConfigurationValidator $configurationValidator,
        protected readonly LockFactory $lockFactory,
    ) {}

    public function setOutput(OutputInterface $output): void
    {
        $this->output = $output;
    }

    /**
     * Run import for the given import source and options. Only one process at a time may import a source, because all
     * storage pages of a source use the same target tables and file folders. The lock is released by the system if the
     * process is aborted; the running flag of the import entry remains set in this case and is reset by the option
     * "stopPrevious".
     *
     * @param AbstractDataCollection $dataCollection
     * @param AbstractImportOptions $importOptions
     * @return int The number of processed records
     * @throws Exception
     * @throws FolderDoesNotExistException
     * @throws ImportAlreadyRunningException
     * @throws ImportTcaConfigurationException
     */
    public function run(AbstractDataCollection $dataCollection, AbstractImportOptions $importOptions): int
    {
        $lock = $this->acquireLock($importOptions->getImportSource());
        try {
            return $this->runLocked($dataCollection, $importOptions);
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws ImportAlreadyRunningException
     */
    private function acquireLock(string $importSource): LockingStrategyInterface
    {
        $capabilities = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK;
        $lock = $this->lockFactory->createLocker('brain_import_' . $importSource, $capabilities);
        try {
            $isAcquired = $lock->acquire($capabilities);
        } catch (LockAcquireWouldBlockException $exception) {
            throw ImportAlreadyRunningException::forImportSource($importSource, $exception);
        }
        if (!$isAcquired) {
            throw ImportAlreadyRunningException::forImportSource($importSource);
        }
        return $lock;
    }

    /**
     * @throws Exception
     * @throws FolderDoesNotExistException
     * @throws ImportAlreadyRunningException
     * @throws ImportTcaConfigurationException
     */
    private function runLocked(AbstractDataCollection $dataCollection, AbstractImportOptions $importOptions): int
    {
        $startTime = microtime(true);
        $importSource = $importOptions->getImportSource();
        $context = $this->importContextRegistry->create($importOptions);
        try {
            $this->transformers->startRun($importSource);
            $this->validateConfiguration($importSource);
            $event = new BeforeImportStartedEvent($context);
            $this->eventDispatcher->dispatch($event);
            $dataCollection->startNewRun($context);
            $this->checkImportSourceAvailability($dataCollection, $context);
            if ($importOptions->isStopPrevious()) {
                $this->importEntryManager->stopImportEntriesMarkedAsRunning();
            }
            if ($importOptions->isForceUpdate() || !$importOptions->supportsContinuedImport()) {
                $this->importEntryManager->forceStartOfNewImportEntry();
            }
            $forced = $importOptions->isForceUpdate() ? ' forced' : '';
            $this->writeOutput(sprintf('Starting%s import for source %s', $forced, $importSource));
            $dataSourceLastModified = $importOptions->isForceUpdate() ? time() : $dataCollection->getDataSourceLastModified();
            $importEntry = $this->importEntryManager->getCurrentImportEntry($importSource, $importOptions->getPid(), $dataSourceLastModified);
            $importEntry->setImportLimit($importOptions->getLimit());
            $context->setImportEntry($importEntry);
            $processedRecordCount = 0;
            try {
                $processedRecordCount = $this->executeDataImport($dataCollection, $context);
                $duration = round(microtime(true) - $startTime, 3);
                $infoMessage = sprintf('Loading duration: %s seconds', $duration);
                $this->writeOutput($infoMessage);
                $infoMessage = sprintf(
                    'Executed import for source %s. %d of %d records processed. API data fetched for %d records. %d records skipped.',
                    $importSource,
                    $importEntry->getImportedRowCount(),
                    $importEntry->getTotalRowCount(),
                    $importEntry->getFullLoadedRowCount(),
                    $importEntry->getSkippedRowCount(),
                );
                $this->writeOutput($infoMessage);
                $this->logger->info($infoMessage, ['importSource' => $importSource, 'duration' => $duration]);
                if ($importEntry->isImportFinished()) {
                    $this->writeOutput(sprintf(
                        'Completed import for source %s.',
                        $importSource
                    ));
                }
            } catch (StopImportException $exception) {
                if ($exception->isErrorCode()) {
                    $this->logger->error(sprintf('Error during import: %s', $exception->getMessage()), ['exception' => $exception]);
                    throw $exception;
                }
                $this->writeOutput('No data have been changed on the remote system. Import stopped.');
                $importEntry->setRunning(false);
                $importEntry->markAsFinished();
                $this->importEntryManager->updateActiveEntry($importEntry);
            } catch (\Exception $exception) {
                $this->logger->error(sprintf('Error during import: %s', $exception->getMessage()), ['exception' => $exception]);
                throw $exception;
            }
            return $processedRecordCount;
        } finally {
            $this->importContextRegistry->destroy();
            $this->output = null;
        }
    }

    /**
     * Stops the run before anything is written if the mapping contains errors. Warnings are logged.
     *
     * @throws ImportTcaConfigurationException
     */
    private function validateConfiguration(string $importSource): void
    {
        $errors = [];
        foreach ($this->transformers->getTableNamesForImportGroup($importSource) as $table) {
            foreach ($this->configurationValidator->validate($table) as $problem) {
                if ($problem->isError) {
                    $errors[] = (string)$problem;
                } else {
                    $this->logger->warning('Import configuration: ' . $problem, ['importSource' => $importSource]);
                }
            }
        }
        if ($errors) {
            throw new ImportTcaConfigurationException(
                sprintf("Invalid import configuration for source %s:\n%s", $importSource, implode("\n", $errors)),
                1798387200
            );
        }
    }

    /**
     * Output a message with given verbosity
     *
     * @param string $message The message
     * @param int $verbosity The verbosity controls which messages are displayed
     */
    protected function writeOutput(string $message, int $verbosity = OutputInterface::VERBOSITY_NORMAL): void
    {
        if ($this->output !== null) {
            $debug = date('Y-m-d H:i:s') . ': ' . $message;
            $this->output->writeln($debug, OutputInterface::OUTPUT_NORMAL | $verbosity);
        }
    }

    /**
     * Executes the data import process for a specified import entry. This method
     * determines if this is a new import or a continuation and processes the import source
     * accordingly. It also handles stopping the import and providing relevant status updates.
     *
     * @param AbstractDataCollection $dataCollection An instance responsible for processing the import source.
     * @param ImportContext $context
     * @return int Returns the total number of records processed during the import operation.
     */
    private function executeDataImport(AbstractDataCollection $dataCollection, ImportContext $context): int
    {
        $importEntry = $context->getImportEntry();
        if (!$importEntry->isFirstImportDone()) {
            $context->setIsStartOfNewImport(true);
            $importEntry->setFirstImportDone(true);
            $infoMessage = sprintf('Importing data for new import entry %d. This may take a while.', $importEntry->getUid());
        } else {
            $infoMessage = sprintf('Continuing import for previously started import entry %d. This may take a while.', $importEntry->getUid());
        }
        $this->writeOutput($infoMessage);
        $processedRecordCount = 0;
        $collectedRowCount = $dataCollection->collectRawData($context);
        $importOptions = $context->options;
        $configuredLimit = $importOptions->getLimit();
        $limit = $configuredLimit > 0 ? $configuredLimit - $collectedRowCount : null;
        if ($dataCollection->isComplete($context)) {
            $infoMessage = sprintf('Data collection of %d rows from data source %s finished', $collectedRowCount, $context->getImportSource());
            $this->writeOutput($infoMessage);
            $this->logger->info($infoMessage, ['importSource' => $context->getImportSource()]);
            $afterDataCollectionCompletedEvent = new AfterDataCollectionCompletedEvent($context);
            $this->eventDispatcher->dispatch($afterDataCollectionCompletedEvent);
            if ($limit === null || $limit > 0) {
                $processedRecordCount = $this->processing->transformCollectedData($context, $limit);
                $afterDataTransformationCompletedEvent = new AfterRecordsWrittenEvent($context);
                $this->eventDispatcher->dispatch($afterDataTransformationCompletedEvent);
                $this->writeCreateOrUpdatedMessage($context);
                $processingErrors = $context->getErrorsByTable();
                if (!empty($processingErrors)) {
                    $this->writeOutput('There were errors processing the collected data:');
                    foreach ($processingErrors as $table => $errorsForTable) {
                        foreach ($errorsForTable as $error) {
                            $this->writeOutput($table . ':' . $error);
                        }
                    }
                }
            }
        }
        $importEntry->setRunning(false);
        $this->importEntryManager->updateActiveEntry($importEntry);
        $this->eventDispatcher->dispatch(new ImportRunCompletedEvent($context));
        if ($importEntry->isImportFinished()) {
            $event = new ImportFinishEvent($context);
            $this->eventDispatcher->dispatch($event);
            if ($event->getDeletedRowCount() > 0) {
                $infoMessage = sprintf('Import workflow: %d rows were deleted.', $event->getDeletedRowCount());
                $this->writeOutput($infoMessage);
            } else {
                $this->writeOutput('Import workflow: No records were deleted.');
            }
            if ($importEntry->getTotalRowCount() > 0 && $importEntry->getTotalRowCount() - $importEntry->getSkippedRowCount() === 0) {
                $infoMessage = 'The import has been finished, because no new data were found.';
                $this->writeOutput($infoMessage);
            }
        }
        return $processedRecordCount;
    }

    /**
     * Generates and writes an informational message summarizing the number of records
     * created or updated, grouped by source type, based on the provided mapping object.
     * If no records were created or updated, appropriate messages are also written.
     *
     * @param ImportContext $context
     */
    private function writeCreateOrUpdatedMessage(ImportContext $context): void
    {
        $mapping = $context->getTargetRecordMapping();
        $groupTextsCreated = [];
        $groupTextsUpdated = [];
        $totalCreatedCount = 0;
        $totalUpdatedCount = 0;
        foreach ($mapping->getCountCreatedOrUpdatedByType() as $sourceType => $countValues) {
            $totalCreatedCount += $countValues['created'];
            $totalUpdatedCount += $countValues['updated'];
            $groupTextsCreated[] = sprintf('%s: %d', $sourceType, $countValues['created']);
            $groupTextsUpdated[] = sprintf('%s: %d', $sourceType, $countValues['updated']);
        }
        if ($totalCreatedCount > 0) {
            $infoMessage = sprintf('Import workflow: %d rows were created: %s', $totalCreatedCount, implode(', ', $groupTextsCreated));
            $this->writeOutput($infoMessage);
        } else {
            $this->writeOutput('Import workflow: No new records were created.');
        }
        if ($totalUpdatedCount > 0) {
            $infoMessage = sprintf('Import workflow: %d rows were updated: %s', $totalUpdatedCount, implode(', ', $groupTextsUpdated));
            $this->writeOutput($infoMessage);
        } else {
            $this->writeOutput('Import workflow: No records were updated.');
        }
    }

    /**
     * Checks if the import source is available and throws an exception if not.
     *
     * @param AbstractDataCollection $initialization
     * @param ImportContext $context
     */
    private function checkImportSourceAvailability(AbstractDataCollection $initialization, ImportContext $context): void
    {
        if (!$initialization->canProvide($context)) {
            $importSource = $context->getImportSource();
            $message = sprintf('The import source %s either does not exist, is not readable or is not configured correctly!', $importSource);
            $this->writeOutput($message);
            $this->logger->error($message, ['importSource' => $importSource]);
            throw new \InvalidArgumentException(sprintf($message, $importSource));
        }
    }

}
