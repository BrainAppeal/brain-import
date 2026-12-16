<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Finisher;

use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Event\RecordDeletedEvent;
use BrainAppeal\BrainImport\Workflow\ImportContext;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;

final readonly class ObsoleteImportedRecordRemover
{
    public function __construct(
        private DataTransformerFactory $transformers,
        private EventDispatcherInterface $events,
        private ConnectionPool $pool,
    ) {}

    /** Only explicitly declared, complete snapshots of non-localized targets may remove records. */
    public function run(ImportContext $context): int
    {
        $entry = $context->getImportEntry();
        if (!$entry->isImportFinished() || !$entry->getTotalRowCount() || $entry->getSkippedRowCount()
            || $context->getErrorsByTable() || !$context->options->isCompleteUpdate()) {
            return 0;
        }
        $count = 0;
        foreach ($this->transformers->getDataTransformersByContext($context) as $transformer) {
            $config = $transformer->getImportConfiguration();
            $identifier = $config->getSourceIdentifierField();
            if ($config->get('deleteMissing') !== true || $config->getLanguageField() || $identifier === 'uid') {
                continue;
            }
            $table = $config->getTableName();
            $db = $this->pool->getConnectionForTable($table);
            $rows = $db->quoteIdentifier($context->definition->rowTable);
            $params = ['run' => $context->getImportId(), 'target' => $table];
            // A missing table cannot prove that its source was empty.
            $currentRows = "FROM $rows WHERE import_id = :run AND source_type = :target";
            if (!$db->fetchOne("SELECT COUNT(*) $currentRows", $params)
                || $db->fetchOne("SELECT COUNT(*) $currentRows AND (target_record_uid = 0 OR data_processed = 0 OR files_processed = 0)", $params)) {
                continue;
            }
            $id = $db->quoteIdentifier($identifier);
            $predicate = "pid = :pid AND $id IS NOT NULL AND $id <> '' AND $id <> '0'
                AND uid NOT IN (SELECT target_record_uid $currentRows)";
            $params['pid'] = $context->options->getPid();
            $source = $context->options->getTargetImportSource();
            $sourceField = $config->getTargetImportSourceField();
            if ($sourceField || $source) {
                if (!$sourceField || !$source) {
                    continue;
                }
                $predicate .= ' AND ' . $db->quoteIdentifier($sourceField) . ' = :source';
                $params['source'] = $source;
            }
            $quotedTable = $db->quoteIdentifier($table);
            foreach ($db->fetchFirstColumn("SELECT uid FROM $quotedTable WHERE $predicate", $params) as $uid) {
                $deleted = $db->executeStatement("DELETE FROM $quotedTable WHERE uid = :uid AND $predicate", ['uid' => $uid] + $params);
                if ($deleted) {
                    ++$count;
                    $this->events->dispatch(new RecordDeletedEvent((int)$uid, $table, $context));
                }
            }
        }
        return $count;
    }
}
