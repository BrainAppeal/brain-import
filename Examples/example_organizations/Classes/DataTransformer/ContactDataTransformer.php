<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Organizations\DataTransformer;

use BrainAppeal\BrainImport\DataTransformer\AbstractDataTransformer;

/**
 * Prepares the raw data of a contact point before the import row is created.
 *
 * Override preProcessRawData() to derive values that do not exist in the source data. Return null to drop a
 * record. The result is stored in the raw row and its hash decides whether the record has changed.
 */
final class ContactDataTransformer extends AbstractDataTransformer
{
    public const PARENT_FIELD = self::INTERNAL_KEY_PREFIX . 'parent_tx_exampleorganizations_unit_id';

    protected function preProcessRawData(array $importData): ?array
    {
        $unitId = (string)($importData[self::PARENT_FIELD] ?? '');
        $code = (string)($importData['code'] ?? '');
        if ($unitId === '' || $code === '') {
            return null;
        }
        // Stable as long as the contact point keeps its code within the unit
        $importData['id'] = $unitId . ':' . $code;
        return parent::preProcessRawData($importData);
    }
}
