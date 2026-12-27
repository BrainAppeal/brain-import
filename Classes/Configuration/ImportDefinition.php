<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Configuration;

final readonly class ImportDefinition
{
    /**
     * @param string $id Unique name of the import
     * @param ?string $tcaKey Key of the mapping in the TCA. Only null if another mapping provider is used.
     * @param non-empty-list<string> $groups Import groups using the two storage tables
     * @param ImportMappingProviderInterface $mappingProvider Source of the mapping, the TCA by default
     * @param list<string> $customOptions Additional mapping options that are read by the code of your extension
     */
    public function __construct(
        public string $id,
        public ?string $tcaKey,
        public string $entryTable,
        public string $rowTable,
        public array $groups,
        public ImportMappingProviderInterface $mappingProvider = new TcaImportMappingProvider(),
        public array $customOptions = [],
    ) {
        if ($tcaKey === null && $mappingProvider instanceof TcaImportMappingProvider) {
            throw new \InvalidArgumentException('A TCA key is required for the import definition ' . $id);
        }
        foreach ([$id, $tcaKey ?? $id, $entryTable, $rowTable] as $key) {
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key)) {
                throw new \InvalidArgumentException('Invalid import definition identifier: ' . $key);
            }
        }
        if ($entryTable === $rowTable || !$groups) {
            throw new \InvalidArgumentException('An import requires two distinct tables and at least one group.');
        }
        foreach ($groups as $group) {
            if (!is_string($group) || trim($group) === '' || mb_strlen($group) > 64) {
                throw new \InvalidArgumentException('Invalid import group for ' . $id);
            }
        }
    }
}
