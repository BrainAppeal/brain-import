<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Configuration;

/**
 * Source of the import mapping: which tables an import writes to, and which source field fills which column.
 *
 * The default implementation reads the TCA. Implement this interface to keep the mapping elsewhere and pass the
 * service as $mappingProvider to the import definition. The options are the same as in the TCA.
 *
 * Both methods are called often (also outside of imports, e.g. for the reference index). Return static or cached
 * data and avoid database or API requests.
 */
interface ImportMappingProviderInterface
{
    /**
     * Table options, e.g. ['importGroupKey' => 'events', 'referenceUid' => 'external_id'].
     *
     * @return array<string, mixed> An empty array if the definition does not import into this table
     */
    public function getTableOptions(ImportDefinition $definition, string $table): array;

    /**
     * Field options by target column, e.g. ['title' => ['field' => 'name']].
     *
     * @return array<string, array<string, mixed>>
     */
    public function getFieldMappings(ImportDefinition $definition, string $table): array;
}
