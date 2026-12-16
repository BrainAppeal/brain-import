<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Event;

use BrainAppeal\BrainImport\Model\ImportEntry;

/**
 * Represents an event that occurs when an import process is stopped
 */
class ImportRunCompletedEvent extends AbstractImportEvent
{
    public function getImportEntry(): ImportEntry
    {
        return $this->context->getImportEntry();
    }

    public function isImportFinished(): bool
    {
        return $this->getImportEntry()->isImportFinished();
    }

    public function getTotalRowCount(): int
    {
        return $this->getImportEntry()->getTotalRowCount();
    }

    public function getFullLoadedRowCount(): int
    {
        return $this->getImportEntry()->getFullLoadedRowCount();
    }

    public function getImportedRowCount(): int
    {
        return $this->getImportEntry()->getImportedRowCount();
    }

    public function getSkippedRowCount(): int
    {
        return $this->getImportEntry()->getSkippedRowCount();
    }
}
