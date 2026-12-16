<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Books;

use BrainAppeal\BrainImport\DataCollection\AbstractDataCollection;
use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Model\ImportRecordModel;
use BrainAppeal\BrainImport\Repository\ImportRecordWriter;
use BrainAppeal\BrainImport\Workflow\ImportContext;

/**
 * Reads books from a local JSON file:
 *
 *     [{"id": 41, "name": "The Metamorphosis"}, {"id": 42, "name": "The Trial"}]
 *
 * The same class serves the "books" and the "archive" import, each with its own target table.
 */
final class BookCollection extends AbstractDataCollection
{
    public const TABLE = 'tx_examplebooks_book';

    public function __construct(ImportRecordWriter $writer, DataTransformerFactory $factory, private readonly string $file, private readonly string $table)
    {
        parent::__construct($writer, $factory);
    }

    /**
     * Called before anything else. An unavailable source stops the run with an exception.
     */
    public function canProvide(ImportContext $context): bool
    {
        return is_readable($this->file);
    }

    /**
     * Return the modification time of the source if it is known. A newer source ends an unfinished run.
     */
    public function getDataSourceLastModified(): ?int
    {
        return null;
    }

    /**
     * Stores one raw row per book. Returns the number of collected rows; they count against the chunk size.
     */
    public function collectRawData(ImportContext $context): int
    {
        if (!$context->isStartOfNewImport()) {
            // A continued run processes the rows collected by the first run
            return 0;
        }
        $books = json_decode(file_get_contents($this->file), true, flags: JSON_THROW_ON_ERROR);
        $transformer = $this->dataTransformerFactory->getDataTransformerByContextAndTable($context, $this->table);
        $rows = [];
        foreach ($books as $book) {
            // true: the record is complete, no further requests are needed
            $this->addImportRecordModel($context, $book, $transformer, true, $rows);
        }
        // Stores the rows and marks rows whose hash matches the target record as skipped
        $this->importRecordWriter->addRows($context, $rows);
        return count($rows);
    }

    protected function tryFetchRemainingDataForModel(ImportContext $context, ImportRecordModel $model, array &$newRows): bool
    {
        throw new \LogicException('The JSON file contains complete records.');
    }

    public function getNumberOfApiCallsMade(): int
    {
        return 0;
    }
}
