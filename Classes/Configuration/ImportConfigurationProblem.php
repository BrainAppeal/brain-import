<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Configuration;

/**
 * A problem found in the import mapping of a table. Errors prevent the import, warnings are only reported.
 */
final readonly class ImportConfigurationProblem implements \Stringable
{
    public function __construct(
        public string $table,
        public ?string $column,
        public string $message,
        public bool $isError,
    ) {}

    public function __toString(): string
    {
        return $this->table . ($this->column !== null ? '.' . $this->column : '') . ': ' . $this->message;
    }
}
