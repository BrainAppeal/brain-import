<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Configuration;

final readonly class ImportDefinition
{
    /** @param non-empty-list<string> $groups */
    public function __construct(
        public string $id,
        public string $tcaKey,
        public string $entryTable,
        public string $rowTable,
        public array $groups,
    ) {
        foreach ([$id, $tcaKey, $entryTable, $rowTable] as $key) {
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
