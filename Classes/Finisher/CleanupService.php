<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Finisher;

use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Repository\FileReferenceRepository;
use BrainAppeal\BrainImport\Workflow\ImportContext;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

final readonly class CleanupService
{
    public function __construct(
        private ConnectionPool $pool,
        private DataTransformerFactory $transformers,
        private FileReferenceRepository $fileReferences,
    ) {}

    /**
     * Deletes the file references of imported records that were deleted
     */
    public function deleteFileReferencesOfMissingRecords(string $importSource): void
    {
        $tables = [];
        foreach ($this->transformers->getDataTransformersForImportGroup($importSource) as $transformer) {
            if ($transformer->hasFileTransformations()) {
                $tables[] = $transformer->getTable();
            }
        }
        $this->fileReferences->deleteReferencesOfMissingRecords($tables);
    }

    public function closePreviousEntries(ImportContext $context): void
    {
        $table = $context->definition->entryTable;
        $this->pool->getConnectionForTable($table)->update($table, [
            'running' => 0,
            'hidden' => 1,
            'import_end' => time(),
        ], [
            'import_source' => $context->getImportSource(),
            'pid' => $context->options->getPid(),
            'hidden' => 0,
            'deleted' => 0,
        ]);
    }

    public function discardOlderSnapshots(ImportContext $context): void
    {
        $table = $context->definition->entryTable;
        $query = $this->pool->getQueryBuilderForTable($table);
        $query->getRestrictions()->removeAll();
        $ids = $query->select('uid')->from($table)->where(
            $query->expr()->eq('pid', $query->createNamedParameter($context->options->getPid(), Connection::PARAM_INT)),
            $query->expr()->eq('import_source', $query->createNamedParameter($context->getImportSource())),
            $query->expr()->eq('running', 0),
            $query->expr()->gt('import_end', 0),
            $query->expr()->lt('uid', $query->createNamedParameter($context->getImportId(), Connection::PARAM_INT)),
        )->orderBy('uid', 'DESC')->executeQuery()->fetchFirstColumn();
        $this->deleteImportRows($context, $ids);
        $this->deleteByIds($table, 'uid', array_slice($ids, 5));
    }

    public function deleteImportRows(ImportContext $context, array $ids): void
    {
        $this->deleteByIds($context->definition->rowTable, 'import_id', $ids);
    }

    private function deleteByIds(string $table, string $field, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $query = $this->pool->getQueryBuilderForTable($table);
            $query->delete($table)->where(
                $query->expr()->in($field, $query->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY))
            )->executeStatement();
        }
    }
}
