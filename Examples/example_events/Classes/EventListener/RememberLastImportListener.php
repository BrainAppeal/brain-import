<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Events\EventListener;

use BrainAppeal\BrainImport\Event\ImportFinishEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Registry;

/**
 * Stores the time of the last completed event import, e.g. for a status report.
 *
 * Every import of the installation dispatches the same event. Always filter by the import definition first.
 */
#[AsEventListener(identifier: 'example-events/remember-last-import', after: 'brain-import/import/finish')]
final readonly class RememberLastImportListener
{
    public function __construct(private Registry $registry) {}

    public function __invoke(ImportFinishEvent $event): void
    {
        $context = $event->getContext();
        if ($context->definition->id !== 'events') {
            return;
        }
        $this->registry->set('example_events', 'lastImport', [
            'importId' => $event->getImportId(),
            'pid' => $context->options->getPid(),
            'finishedAt' => time(),
            'totalRowCount' => $event->getTotalRowCount(),
            'skippedRowCount' => $event->getSkippedRowCount(),
        ]);
    }
}
