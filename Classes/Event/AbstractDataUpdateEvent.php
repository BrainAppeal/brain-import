<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Event;

use BrainAppeal\BrainImport\Workflow\ImportContext;

use BrainAppeal\BrainImport\Model\ImportRecordModel;

/**
 * Abstract data update event
 */
class AbstractDataUpdateEvent extends AbstractRecordEvent
{
    /**
     * The import record model contains the raw data from the source and the transformed data.
     *
     * @var ImportRecordModel
     */
    protected ImportRecordModel $importRecordModel;

    /**
     * Constructor
     */
    public function __construct(int $uid, string $table, ImportRecordModel $importRecordModel, ImportContext $context)
    {
        parent::__construct($uid, $table, $context);
        $this->importRecordModel = $importRecordModel;
    }

    public function getImportRecordModel(): ImportRecordModel
    {
        return $this->importRecordModel;
    }

}
