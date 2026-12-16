<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Event;

use BrainAppeal\BrainImport\Model\ImportEntry;
use BrainAppeal\BrainImport\Model\ProcessingResult;
use BrainAppeal\BrainImport\Workflow\ImportContext;

/**
 * Represents an event that occurs during the processing of import rows.
 * This class provides access to the date of the processing operation.
 */
abstract class AbstractProcessEvent extends AbstractImportEvent
{
    public function __construct(
        protected ImportContext $context,
        protected ProcessingResult $processingResult
    ) {
        parent::__construct($context);
    }

    public function getProcessingResult(): ProcessingResult
    {
        return $this->processingResult;
    }

    public function getImportEntry(): ImportEntry
    {
        return $this->context->getImportEntry();
    }

}
