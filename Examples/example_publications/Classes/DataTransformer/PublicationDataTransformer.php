<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Publications\DataTransformer;

use BrainAppeal\BrainImport\DataTransformer\AbstractDataTransformer;
use BrainAppeal\BrainImport\DataTransformer\HasLastUpdateFieldDataTransformerInterface;

/**
 * Prepares a search result document of the discovery API.
 *
 * Simple values are mapped with array paths in the TCA. This transformer only adds values that need code:
 *
 * - "_publication_year": the first four-digit year of the free text date ("c2019", "[2021?]", "2018-2020")
 * - "_link": the URL of the first full text link ("$$Uhttps://…$$DOnline access")
 * - "_modified": the modification date of the source record as Unix timestamp
 *
 * Suppressed records are dropped. Implementing HasLastUpdateFieldDataTransformerInterface skips every row whose
 * modification date is not newer than the value stored in the target record, even if its data hash differs.
 */
final class PublicationDataTransformer extends AbstractDataTransformer implements HasLastUpdateFieldDataTransformerInterface
{
    protected function preProcessRawData(array $importData): ?array
    {
        $pnx = $importData['pnx'] ?? [];
        if (($pnx['control']['suppressed'][0] ?? 'false') === 'true') {
            return null;
        }
        $importData['_publication_year'] = preg_match('/(?<!\d)(1[5-9]\d\d|20\d\d)(?!\d)/', (string)($pnx['display']['creationdate'][0] ?? ''), $match)
            ? (int)$match[1]
            : 0;
        $importData['_link'] = preg_match('/\$\$U(\S+?)(\$\$|$)/', (string)($pnx['links']['linktorsrc'][0] ?? ''), $match)
            ? $match[1]
            : '';
        $importData['_modified'] = (int)strtotime((string)($importData['lastModified'] ?? ''));
        return parent::preProcessRawData($importData);
    }

    public function getLastUpdateTargetTcaField(): string
    {
        return 'source_modified';
    }
}
