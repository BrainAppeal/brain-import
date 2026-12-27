<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\EventListener;

use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Event\AfterRecordsWrittenEvent;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;

#[AsEventListener(
    identifier: 'brain-import/post-transform/log-problems'
)]
readonly class LogImportProblemsEventListener
{
    public function __construct(
        protected DataTransformerFactory $dataTransformerFactory,
        protected LoggerInterface $logger
    ) {}

    public function __invoke(AfterRecordsWrittenEvent $event): void
    {
        foreach ($this->dataTransformerFactory->getDataTransformersByContext($event->getContext()) as $dataTransformer) {
            $croppedFieldInfo = $dataTransformer->getCroppedFieldInfo();
            foreach ($croppedFieldInfo as $field => $error) {
                $errorMessage = sprintf(
                    'Field "%s" in table "%s" is too long. The longest value was %d characters long, but only %d characters are allowed.',
                    $field,
                    $dataTransformer->getTable(),
                    $error['maxLength'],
                    $error['allowedLength']
                );
                // The value itself may contain personal data and must not be written to the log
                unset($error['valueBeforeCrop']);
                $this->logger->error($errorMessage, $error);
            }
        }
    }
}
