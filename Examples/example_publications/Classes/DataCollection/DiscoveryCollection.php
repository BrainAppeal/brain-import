<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Publications\DataCollection;

use BrainAppeal\BrainImport\DataCollection\AbstractDataCollection;
use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Examples\Publications\Model\PublicationImportOptions;
use BrainAppeal\BrainImport\Model\ImportRecordModel;
use BrainAppeal\BrainImport\Repository\ImportRecordWriter;
use BrainAppeal\BrainImport\Workflow\ImportContext;

/**
 * Imports the documents of a saved search. The search result contains complete records.
 */
class DiscoveryCollection extends AbstractDataCollection
{
    public const TABLE = 'tx_examplepublications_publication';

    public function __construct(
        ImportRecordWriter $importRecordWriter,
        DataTransformerFactory $dataTransformerFactory,
        private readonly DiscoveryApiConnector $connector,
    ) {
        parent::__construct($importRecordWriter, $dataTransformerFactory);
    }

    public function canProvide(ImportContext $context): bool
    {
        $options = $context->options;
        if (!$options instanceof PublicationImportOptions || $options->getQuery() === '') {
            return false;
        }
        $this->connector->setBaseUrl($options->getApiBaseUrl());
        return $this->connector->isConfigured();
    }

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
        if (!$context->isStartOfNewImport()) {
            return 0;
        }
        /** @var PublicationImportOptions $options */
        $options = $context->options;
        $transformer = $this->dataTransformerFactory->getDataTransformerByContextAndTable($context, self::TABLE);
        $rows = [];
        foreach ($this->connector->search($options->getQuery(), $options->getPageSize()) as $document) {
            $document['_cover'] = $this->resolveCover($document, $options->getCoverDirectory());
            $this->addImportRecordModel($context, $document, $transformer, true, $rows);
        }
        $this->importRecordWriter->addRows($context, $rows);
        return $this->totalRowsToImport;
    }

    /**
     * In this example the covers are delivered separately and stored in a local directory.
     * The path is part of the raw data and therefore of the data hash: keep it stable between runs.
     */
    private function resolveCover(array $document, string $coverDirectory): string
    {
        $fileName = basename((string)($document['delivery']['cover'] ?? ''));
        return $fileName !== '' && is_file($coverDirectory . '/' . $fileName) ? $coverDirectory . '/' . $fileName : '';
    }

    protected function tryFetchRemainingDataForModel(ImportContext $context, ImportRecordModel $model, array &$newRows): bool
    {
        return true;
    }
}
