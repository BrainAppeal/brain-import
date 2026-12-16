<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Workflow;

use BrainAppeal\BrainImport\Configuration\ImportDefinitionRegistry;
use BrainAppeal\BrainImport\Model\AbstractImportOptions;

/**
 * Repositories share a run in the current PHP process. Reject re-entry rather
 * than letting a listener switch the storage of a running import.
 */
final class ImportContextRegistry
{
    private ?ImportContext $context = null;

    public function __construct(private readonly ImportDefinitionRegistry $definitions) {}

    public function create(AbstractImportOptions $options): ImportContext
    {
        if ($this->context !== null) {
            throw new \LogicException('An import is already active in this process.');
        }
        return $this->context = new ImportContext($options, $this->definitions->forGroup($options->getImportSource()));
    }

    public function current(): ImportContext
    {
        return $this->context ?? throw new \LogicException('No import in progress.');
    }

    public function destroy(): void
    {
        $this->context = null;
    }
}
