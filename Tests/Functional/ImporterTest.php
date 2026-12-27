<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional;

use BrainAppeal\BrainImport\Configuration\ImportConfigurationValidator;
use BrainAppeal\BrainImport\Configuration\ImportDefinitionRegistry;
use BrainAppeal\BrainImport\DataCollection\AbstractDataCollection;
use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Event\BeforeImportStartedEvent;
use BrainAppeal\BrainImport\Exception\ImportAlreadyRunningException;
use BrainAppeal\BrainImport\Importer;
use BrainAppeal\BrainImport\Model\AbstractImportOptions;
use BrainAppeal\BrainImport\Repository\ImportEntryManager;
use BrainAppeal\BrainImport\Workflow\ImportContextRegistry;
use BrainAppeal\BrainImport\Workflow\ImportRecordWorkflow;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ImporterTest extends FunctionalTestCase
{
    private const TABLE = 'tx_examplebooks_import';

    protected array $testExtensionsToLoad = [IMPORT_PACKAGE_PATH, IMPORT_PACKAGE_PATH . '/Examples/example_books'];

    public function testSecondImportOfTheSameSourceIsRejectedAndDoesNotResetTheRunningFlags(): void
    {
        $this->insertRunningEntry();
        $dataCollection = self::createStub(AbstractDataCollection::class);
        $exceptions = [];
        $runningFlags = [];
        // The second import starts during the first one, on another page
        $importer = $this->createImporter(function () use ($dataCollection, &$exceptions, &$runningFlags): void {
            $this->insertRunningEntry(2);
            try {
                $this->createImporter(static fn() => self::fail('The second import was started.'))
                    ->run($dataCollection, $this->createOptions('books', 2));
            } catch (ImportAlreadyRunningException $exception) {
                $exceptions[] = $exception->getMessage();
            }
            $runningFlags = $this->findRunningFlags();
            throw new \RuntimeException('Aborted', 1766400001);
        });

        for ($i = 1; $i <= 2; $i++) {
            // The lock is released after a failed import, so the next one starts
            try {
                $importer->run($dataCollection, $this->createOptions('books', 1));
                self::fail('Expected the import to be aborted.');
            } catch (\RuntimeException $exception) {
                self::assertSame('Aborted', $exception->getMessage());
            }
            self::assertCount($i, $exceptions);
            self::assertSame([1 => 1, 2 => 1], $runningFlags);
        }
        self::assertStringContainsString('books is already running', $exceptions[0]);
    }

    public function testImportsOfDifferentSourcesDoNotBlockEachOther(): void
    {
        $started = false;
        $importer = $this->createImporter(function () use (&$started): void {
            $other = $this->createImporter(static function () use (&$started): void {
                $started = true;
                throw new \RuntimeException('Aborted', 1766400002);
            });
            $other->run($this->createStub(AbstractDataCollection::class), $this->createOptions('archive', 1));
        });

        try {
            $importer->run(self::createStub(AbstractDataCollection::class), $this->createOptions('books', 1));
        } catch (\RuntimeException) {
        }
        self::assertTrue($started);
    }

    private function createImporter(\Closure $onStart): Importer
    {
        $dispatcher = self::createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $event) use ($onStart): object {
            if ($event instanceof BeforeImportStartedEvent) {
                $onStart();
            }
            return $event;
        });
        return new Importer(
            new ImportContextRegistry($this->get(ImportDefinitionRegistry::class)),
            $this->get(DataTransformerFactory::class),
            $this->get(ImportEntryManager::class),
            self::createStub(ImportRecordWorkflow::class),
            new NullLogger(),
            $dispatcher,
            $this->get(ImportConfigurationValidator::class),
            $this->get(LockFactory::class),
        );
    }

    private function createOptions(string $importSource, int $pid): AbstractImportOptions
    {
        $options = self::createStub(AbstractImportOptions::class);
        $options->method('getImportSource')->willReturn($importSource);
        $options->method('getPid')->willReturn($pid);
        $options->method('isStopPrevious')->willReturn(true);
        return $options;
    }

    private function insertRunningEntry(int $pid = 1): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        $connection->delete(self::TABLE, ['pid' => $pid]);
        $connection->insert(self::TABLE, ['pid' => $pid, 'import_source' => 'books', 'running' => 1, 'imported_row_count' => 0, 'import_limit' => 0]);
    }

    /**
     * @return array<int, int> running flag by page
     */
    private function findRunningFlags(): array
    {
        $rows = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE)
            ->select(['pid', 'running'], self::TABLE, [], [], ['pid' => 'ASC'])->fetchAllAssociative();
        return array_map(intval(...), array_column($rows, 'running', 'pid'));
    }
}
