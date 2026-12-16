<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Events\DataCollection;

use BrainAppeal\BrainImport\DataCollection\AbstractDataCollection;
use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Examples\Events\Model\EventImportOptions;
use BrainAppeal\BrainImport\Exception\ApiLimitReachedException;
use BrainAppeal\BrainImport\Exception\ApiRecordNotFoundException;
use BrainAppeal\BrainImport\Model\ImportRecordModel;
use BrainAppeal\BrainImport\Repository\ImportRecordWriter;
use BrainAppeal\BrainImport\Workflow\ImportContext;

/**
 * Collects events and categories from a paginated REST API.
 *
 * The collection runs in two phases:
 *
 * 1. Fetch the list endpoints of all tables of the import group and store one raw row per item and language.
 *    The importer compares the hash of each row with the data_hash of the target record and marks unchanged
 *    rows as skipped.
 * 2. Fetch the detail endpoint only for the rows that are still incomplete, i.e. for new or changed records.
 *    If the API call budget runs out, the next run continues with the remaining rows.
 *
 * Tables, endpoints and the completeness of the list items are read from the TCA ("apiEndpoint",
 * "apiListItemContainsAllData"). Tables with a language field are requested once per language.
 */
class EventApiCollection extends AbstractDataCollection
{
    /**
     * API language code => sys_language_uid. The default language must come first.
     */
    private const LANGUAGES = ['en' => 0, 'de' => 1];

    /**
     * Internal fields are prefixed with "_" (ImportDataTransformerInterface::INTERNAL_KEY_PREFIX).
     */
    public const FIELD_LANGUAGE_ID = '_language_id';
    public const FIELD_LANGUAGE_CODE = '_language_code';

    /**
     * Details are loaded after the unchanged rows have been skipped (phase 2)
     */
    private bool $loadDetails = false;

    private bool $apiCallsAvailable = true;

    public function __construct(
        ImportRecordWriter $importRecordWriter,
        DataTransformerFactory $dataTransformerFactory,
        private readonly EventApiConnector $connector,
    ) {
        parent::__construct($importRecordWriter, $dataTransformerFactory);
    }

    /**
     * Called first by the importer. Configures the connector for this run.
     */
    public function canProvide(ImportContext $context): bool
    {
        $options = $context->options;
        if (!$options instanceof EventImportOptions || $options->getApiBaseUrl() === '') {
            return false;
        }
        $this->connector->setBaseUrl($options->getApiBaseUrl())->setApiKey($options->getApiKey());
        $this->connector->setMaxApiCallsPerRun($options->getMaxApiCalls());
        return $this->connector->isConfigured();
    }

    /**
     * The API does not offer a modification date for the whole data set.
     */
    public function getDataSourceLastModified(): ?int
    {
        return null;
    }

    public function getNumberOfApiCallsMade(): int
    {
        return $this->connector->getCountApiCalls();
    }

    public function collectRawData(ImportContext $context): int
    {
        if ($context->isStartOfNewImport()) {
            $this->collectListItems($context);
        }
        $loadedDetailCount = $this->loadMissingDetails($context);
        return $context->isStartOfNewImport() ? $this->totalRowsToImport : $loadedDetailCount;
    }

    /**
     * Phase 1: one raw row per list item and language
     */
    private function collectListItems(ImportContext $context): void
    {
        $rows = [];
        foreach ($this->dataTransformerFactory->getDataTransformersByContext($context) as $transformer) {
            $configuration = $transformer->getImportConfiguration();
            $endpoint = $configuration->getApiEndpoint();
            if ($endpoint === null) {
                continue;
            }
            // Tables without a language field are requested once, without a language header
            $languages = $configuration->hasLanguageField() ? self::LANGUAGES : ['' => 0];
            foreach ($languages as $languageCode => $languageUid) {
                $languageCode = $languageCode === '' ? null : $languageCode;
                foreach ($this->connector->fetchList($endpoint, $languageCode) as $item) {
                    if ($languageCode !== null) {
                        $item[self::FIELD_LANGUAGE_ID] = $languageUid;
                        $item[self::FIELD_LANGUAGE_CODE] = $languageCode;
                    }
                    // Adds the row to $rows (and stores the rows in batches of 500)
                    $this->addImportRecordModel($context, $item, $transformer, $configuration->isApiListItemContainsAllData(), $rows);
                }
            }
        }
        // Stores the remaining rows and marks rows with an unchanged hash as skipped
        $this->importRecordWriter->addRows($context, $rows);
    }

    /**
     * Phase 2: load the details of new or changed records until the API call budget is used up
     */
    private function loadMissingDetails(ImportContext $context): int
    {
        $this->loadDetails = true;
        $loadedRows = [];
        $newRows = [];
        foreach ($this->importRecordWriter->findRowsMissingDetails($context) as $model) {
            if (!$this->tryFetchRemainingDataForModel($context, $model, $newRows)) {
                break;
            }
            $loadedRows[] = $model;
        }
        $this->importRecordWriter->persistAdditionalImportData($context, $loadedRows, $newRows);
        return count($loadedRows);
    }

    /**
     * Called by addImportRecordModel() for every incomplete row and by loadMissingDetails().
     */
    protected function tryFetchRemainingDataForModel(ImportContext $context, ImportRecordModel $model, array &$newRows): bool
    {
        if (!$this->loadDetails || !$this->apiCallsAvailable) {
            return false;
        }
        $transformer = $this->dataTransformerFactory->getDataTransformerByContextAndTable($context, $model->getTargetTable());
        $endpoint = (string)$transformer->getImportConfiguration()->getApiEndpoint();
        $listItem = $model->getImportData();
        try {
            $details = $this->connector->fetchDetail($endpoint, (int)$listItem['id'], $listItem[self::FIELD_LANGUAGE_CODE] ?? null);
        } catch (ApiRecordNotFoundException) {
            // Removed between the list and the detail request: finish the row without importing it
            $model->setDataFullyLoaded(true);
            $model->setDataProcessed(true);
            $model->setFilesProcessed(true);
            $model->setIsInvalidated(true);
            return true;
        } catch (ApiLimitReachedException) {
            // The next run continues with the remaining rows
            $this->apiCallsAvailable = false;
            return false;
        }
        // Keeps the hash of the list item: an unchanged list item skips the detail request in the next run
        $transformer->updateImportRecord($model, array_merge($listItem, $details));
        $model->setDataFullyLoaded(true);
        $this->postProcessAfterModelAdded($context, $model, $newRows);
        return true;
    }
}
