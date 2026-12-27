<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Finisher;

use BrainAppeal\BrainImport\Configuration\ImportTableConfigurationModel;
use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Event\RecordDeletedEvent;
use BrainAppeal\BrainImport\Repository\ImportRecordReader;
use BrainAppeal\BrainImport\Workflow\ImportContext;
use Doctrine\DBAL\Exception;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Deletes records that are missing in the source. Only tables with the option "deleteMissing" are changed.
 */
final readonly class ObsoleteImportedRecordRemover
{
    private const DELETE_BATCH_SIZE = 500;

    public function __construct(
        private DataTransformerFactory $transformers,
        private EventDispatcherInterface $events,
        private ConnectionPool $pool,
        private ImportRecordReader $importRecordReader,
        private LoggerInterface $logger,
    ) {}

    /**
     * If rows were skipped, their details were not fetched. Records that are only part of the details are missing in the
     * raw rows then, so only tables with the option "completeList" can be compared.
     *
     * @return int The number of deleted records
     */
    public function run(ImportContext $context): int
    {
        $entry = $context->getImportEntry();
        if (!$entry->isImportFinished() || !$entry->getTotalRowCount() || $context->getErrorsByTable()) {
            return 0;
        }
        $isSnapshot = $context->options->isCompleteUpdate() && !$entry->getSkippedRowCount();
        $configurations = [];
        foreach ($this->transformers->getDataTransformersByContext($context) as $transformer) {
            $configuration = $transformer->getImportConfiguration();
            if ($configuration->get('deleteMissing') === true) {
                $configurations[$configuration->getTableName()] = $configuration;
            }
        }
        $deletedRowCount = 0;
        foreach ($configurations as $table => $configuration) {
            if (!$isSnapshot && $configuration->get('completeList') !== true) {
                continue;
            }
            try {
                if (!$this->isTableImportedCompletely($context, $table)) {
                    continue;
                }
                $uids = $this->importRecordReader->findObsoleteTargetRecordUids($context, $configuration);
            } catch (Exception $e) {
                $this->logger->error(sprintf('Selecting obsolete records failed for import entry %d (table %s): %s', $context->getImportId(), $table, $e->getMessage()));
                continue;
            }
            $deletedRowCount += $this->deleteRecords($context, $configuration, $uids, $configurations);
        }
        return $deletedRowCount;
    }

    /**
     * A table without raw rows cannot prove that its source was empty, and rows without a target record may belong to one
     * of the records that seem to be missing.
     */
    private function isTableImportedCompletely(ImportContext $context, string $table): bool
    {
        $connection = $this->pool->getConnectionForTable($context->definition->rowTable);
        $counts = $connection->fetchAssociative(
            sprintf(
                'SELECT COUNT(*) AS total, COALESCE(SUM(target_record_uid = 0 OR data_processed = 0 OR files_processed = 0), 0) AS incomplete
                FROM %s WHERE import_id = :importId AND source_type = :targetTable',
                $connection->quoteIdentifier($context->definition->rowTable)
            ),
            ['importId' => $context->getImportId(), 'targetTable' => $table]
        );
        return $counts !== false && (int)$counts['total'] > 0 && (int)$counts['incomplete'] === 0;
    }

    /**
     * Deletes the records with their translations and the inline child records belonging to them. Child records that are
     * part of the run are kept, e.g. if they were moved to another parent that could not be resolved.
     *
     * @param int[] $uids
     * @param array<string, ImportTableConfigurationModel> $configurations The tables with the option "deleteMissing"
     * @return int The number of deleted records
     */
    private function deleteRecords(ImportContext $context, ImportTableConfigurationModel $configuration, array $uids, array $configurations): int
    {
        $table = $configuration->getTableName();
        $deletedUids = $this->deleteRows($context, $configuration, $uids);
        $transOrigPointerField = $configuration->getTransOrigPointerField();
        if ($deletedUids !== [] && $transOrigPointerField) {
            $translationUids = $this->findUidsByFieldValues($table, $transOrigPointerField, $deletedUids);
            array_push($deletedUids, ...$this->deleteRows($context, $configuration, $translationUids));
        }
        $deletedRowCount = count($deletedUids);
        if ($deletedUids === []) {
            return 0;
        }
        foreach ($configurations as $childTable => $childConfiguration) {
            foreach ($childConfiguration->getImportFieldMap() as $mapEntry) {
                // Records that only refer to the deleted record (e.g. to its category) must be kept
                if ($mapEntry->getReferenceTable() !== $table || ($mapEntry->get('inverse')['type'] ?? '') !== 'inline') {
                    continue;
                }
                $childUids = array_diff(
                    $this->findUidsByFieldValues($childTable, $mapEntry->getTargetField(), $deletedUids),
                    $this->findUidsOfCurrentRun($context, $childTable)
                );
                $deletedRowCount += $this->deleteRecords($context, $childConfiguration, $childUids, $configurations);
            }
        }
        return $deletedRowCount;
    }

    /**
     * @return int[]
     */
    private function findUidsOfCurrentRun(ImportContext $context, string $table): array
    {
        $rowTable = $context->definition->rowTable;
        $uids = $this->pool->getConnectionForTable($rowTable)
            ->select(['target_record_uid'], $rowTable, ['import_id' => $context->getImportId(), 'source_type' => $table])
            ->fetchFirstColumn();
        return array_map(intval(...), $uids);
    }

    /**
     * @param int[] $values
     * @return int[]
     */
    private function findUidsByFieldValues(string $table, string $field, array $values): array
    {
        $uids = [];
        foreach (array_chunk($values, self::DELETE_BATCH_SIZE) as $valueBatch) {
            $queryBuilder = $this->pool->getQueryBuilderForTable($table);
            $queryBuilder->getRestrictions()->removeAll();
            $rows = $queryBuilder->select('uid')
                ->from($table)
                ->where($queryBuilder->expr()->in($field, $queryBuilder->createNamedParameter($valueBatch, Connection::PARAM_INT_ARRAY)))
                ->executeQuery()
                ->fetchFirstColumn();
            array_push($uids, ...array_map(intval(...), $rows));
        }
        return $uids;
    }

    /**
     * Deletes the given records via SQL, because deleting a large number of records with the data handler is too slow
     *
     * @param int[] $uids
     * @return int[] The uids of the deleted records
     */
    private function deleteRows(ImportContext $context, ImportTableConfigurationModel $configuration, array $uids): array
    {
        $table = $configuration->getTableName();
        $deletedUids = [];
        foreach (array_chunk($uids, self::DELETE_BATCH_SIZE) as $uidBatch) {
            $queryBuilder = $this->pool->getQueryBuilderForTable($table);
            try {
                $queryBuilder->delete($table)
                    ->where($queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($uidBatch, Connection::PARAM_INT_ARRAY)))
                    ->executeStatement();
            } catch (Exception $e) {
                $this->logger->error(sprintf('Deleting obsolete records failed for import entry %d (table %s): %s', $context->getImportId(), $table, $e->getMessage()));
                continue;
            }
            $this->deleteManyToManyRelations($configuration, $uidBatch);
            foreach ($uidBatch as $uid) {
                // Allows listeners to remove the record from other places, e.g. the search index
                $this->events->dispatch(new RecordDeletedEvent($uid, $table, $context));
            }
            array_push($deletedUids, ...$uidBatch);
        }
        return $deletedUids;
    }

    /**
     * Deletes the many-to-many relations that are stored for the given records by the import (@see ReferenceWriter)
     *
     * @param int[] $uids
     */
    private function deleteManyToManyRelations(ImportTableConfigurationModel $configuration, array $uids): void
    {
        $columns = $GLOBALS['TCA'][$configuration->getTableName()]['columns'] ?? [];
        foreach ($configuration->getImportFieldMap() as $column => $mapEntry) {
            $mmTable = $mapEntry->getManyToManyTable();
            $columnConfiguration = $columns[$column]['config'] ?? [];
            // "uid_local" is not the imported record, or the table also contains the relations of other tables
            if (!$mmTable || !empty($columnConfiguration['MM_opposite_field']) || !empty($columnConfiguration['MM_match_fields'])) {
                continue;
            }
            $queryBuilder = $this->pool->getQueryBuilderForTable($mmTable);
            try {
                $queryBuilder->delete($mmTable)
                    ->where($queryBuilder->expr()->in('uid_local', $queryBuilder->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)))
                    ->executeStatement();
            } catch (Exception $e) {
                $this->logger->error(sprintf('Deleting the relations of obsolete records failed (table %s): %s', $mmTable, $e->getMessage()));
            }
        }
    }
}
