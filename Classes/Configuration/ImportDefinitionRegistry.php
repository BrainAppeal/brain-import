<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Configuration;

use BrainAppeal\BrainImport\Exception\ImportTcaConfigurationException;

final class ImportDefinitionRegistry
{
    /** @var array<string, ImportDefinition> */
    private array $byGroup = [];
    /** @var array<string, ImportDefinition> */
    private array $byKey = [];
    /** @var array<string, true> */
    private array $storage = [];

    /** @param iterable<ImportDefinition> $definitions */
    public function __construct(iterable $definitions)
    {
        $ids = [];
        foreach ($definitions as $definition) {
            if (isset($ids[$definition->id]) || isset($this->byKey[$definition->tcaKey])
                || isset($this->storage[$definition->entryTable]) || isset($this->storage[$definition->rowTable])) {
                throw new ImportTcaConfigurationException('Conflicting import definition: ' . $definition->id);
            }
            $ids[$definition->id] = true;
            $this->byKey[$definition->tcaKey] = $definition;
            $this->storage[$definition->entryTable] = $this->storage[$definition->rowTable] = true;
            foreach ($definition->groups as $group) {
                if (isset($this->byGroup[$group])) {
                    throw new ImportTcaConfigurationException('Duplicate import group: ' . $group);
                }
                $this->byGroup[$group] = $definition;
            }
        }
    }

    public function forGroup(string $group): ImportDefinition
    {
        return $this->byGroup[$group] ?? throw new ImportTcaConfigurationException('Unknown import group: ' . $group);
    }

    public function forTable(string $table): ?ImportDefinition
    {
        $match = null;
        foreach ($this->byKey as $key => $definition) {
            if (empty($GLOBALS['TCA'][$table][$key])) {
                continue;
            }
            if ($match !== null || $this->isStorageTable($table)) {
                throw new ImportTcaConfigurationException('Ambiguous import target: ' . $table);
            }
            $match = $definition;
        }
        return $match;
    }

    public function isStorageTable(string $table): bool
    {
        return isset($this->storage[$table]);
    }
}
