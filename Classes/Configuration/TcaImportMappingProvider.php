<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Configuration;

/**
 * Reads the import mapping from the TCA key of the import definition (default)
 */
final readonly class TcaImportMappingProvider implements ImportMappingProviderInterface
{
    public function getTableOptions(ImportDefinition $definition, string $table): array
    {
        return ($GLOBALS['TCA'][$table][$definition->tcaKey] ?? []) ?: [];
    }

    public function getFieldMappings(ImportDefinition $definition, string $table): array
    {
        $mappings = [];
        foreach ($GLOBALS['TCA'][$table]['columns'] ?? [] as $column => $configuration) {
            if (!empty($configuration[$definition->tcaKey])) {
                $mappings[$column] = $configuration[$definition->tcaKey];
            }
        }
        return $mappings;
    }
}
