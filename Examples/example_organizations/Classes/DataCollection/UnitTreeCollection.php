<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Organizations\DataCollection;

use BrainAppeal\BrainImport\DataCollection\AbstractDataCollection;
use BrainAppeal\BrainImport\Examples\Organizations\Model\OrganizationImportOptions;
use BrainAppeal\BrainImport\Model\ImportRecordModel;
use BrainAppeal\BrainImport\Workflow\ImportContext;

/**
 * Reads a nested export of organization units:
 *
 *     {"id": "U-1", "name": "…", "kind": "UNI", "contacts": [{"code": "office", …}], "children": [{"id": "U-10", …}]}
 *
 * Every unit becomes one raw row. The collection flattens the tree and stores the ID of the parent unit in
 * "parentId". The nested contact points are split off by the importer, see "childRecordTypes" in the TCA.
 */
class UnitTreeCollection extends AbstractDataCollection
{
    public const TABLE_UNIT = 'tx_exampleorganizations_unit';

    private string $exportFile = '';

    public function canProvide(ImportContext $context): bool
    {
        $options = $context->options;
        if (!$options instanceof OrganizationImportOptions) {
            return false;
        }
        $this->exportFile = $options->getExportFile();
        return is_file($this->exportFile) && is_readable($this->exportFile);
    }

    /**
     * A newer export file ends an unfinished run and starts a new one.
     */
    public function getDataSourceLastModified(): ?int
    {
        clearstatcache(true, $this->exportFile);
        return filemtime($this->exportFile) ?: null;
    }

    public function getNumberOfApiCallsMade(): int
    {
        return 0;
    }

    public function collectRawData(ImportContext $context): int
    {
        if (!$context->isStartOfNewImport()) {
            // A continued run only processes the rows that were collected before
            return 0;
        }
        $root = json_decode((string)file_get_contents($this->exportFile), true, flags: JSON_THROW_ON_ERROR);
        $rows = [];
        $this->addUnit($context, $root, null, $rows);
        $this->importRecordWriter->addRows($context, $rows);
        return $this->totalRowsToImport;
    }

    /**
     * @param array<string, mixed> $unit
     * @param ImportRecordModel[] $rows
     */
    private function addUnit(ImportContext $context, array $unit, ?string $parentId, array &$rows): void
    {
        $children = $unit['children'] ?? [];
        // Keep the raw rows small and their hashes independent of changes further down the tree
        unset($unit['children']);
        $unit['parentId'] = $parentId;
        $transformer = $this->dataTransformerFactory->getDataTransformerByContextAndTable($context, self::TABLE_UNIT);
        // Also adds the contact points of the unit (childRecordTypes)
        $this->addImportRecordModel($context, $unit, $transformer, true, $rows);
        foreach ($children as $child) {
            $this->addUnit($context, $child, (string)$unit['id'], $rows);
        }
    }

    protected function tryFetchRemainingDataForModel(ImportContext $context, ImportRecordModel $model, array &$newRows): bool
    {
        // The export contains complete records
        return true;
    }
}
