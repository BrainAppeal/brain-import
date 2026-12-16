<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Event;

use BrainAppeal\BrainImport\Workflow\ImportContext;

/**
 * Abstract record event
 */
class AbstractRecordEvent
{
    /**
     * Record uid
     */
    protected int $uid;

    /**
     * Record table
     */
    protected string $table;

    /**
     * Constructor
     */
    public function __construct(int $uid, string $table, private readonly ImportContext $context)
    {
        $this->uid = $uid;
        $this->table = $table;
    }

    public function getContext(): ImportContext
    {
        return $this->context;
    }

    public function getUid(): int
    {
        return $this->uid;
    }

    public function getTable(): string
    {
        return $this->table;
    }

}
