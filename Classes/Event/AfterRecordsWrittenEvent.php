<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Event;

use BrainAppeal\BrainImport\TargetResolution\ImportTargetRecordMapping;

/**
 * Represents an event that occurs when the data transformation process is completed
 */
class AfterRecordsWrittenEvent extends AbstractImportEvent
{
    public function getTargetUidMapping(): ImportTargetRecordMapping
    {
        return $this->context->getTargetRecordMapping();
    }
}
