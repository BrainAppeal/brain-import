<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Finisher;

use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Event\RecordDeletedEvent;
use BrainAppeal\BrainImport\Finisher\ObsoleteImportedRecordRemover;
use BrainAppeal\BrainImport\Model\AbstractImportOptions;
use BrainAppeal\BrainImport\Model\ImportEntry;
use BrainAppeal\BrainImport\Repository\ImportRecordReader;
use BrainAppeal\BrainImport\Workflow\ImportContextRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ObsoleteImportedRecordRemoverTest extends FunctionalTestCase
{
    private const EVENT = 'tx_exampleevents_event';
    private const EVENT_CATEGORY = 'tx_exampleevents_event_category_mm';
    private const UNIT = 'tx_exampleorganizations_unit';
    private const CONTACT = 'tx_exampleorganizations_contact';

    protected array $testExtensionsToLoad = [
        IMPORT_PACKAGE_PATH,
        IMPORT_PACKAGE_PATH . '/Examples/example_events',
        IMPORT_PACKAGE_PATH . '/Examples/example_organizations',
    ];

    /** @var int[][] */
    private array $dispatchedUids = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Event 2 (with translation 3) and unit 11 (with contact 21) are not part of the current import
        $this->insert(self::EVENT, ['uid' => 1, 'external_id' => 101]);
        $this->insert(self::EVENT, ['uid' => 2, 'external_id' => 102]);
        $this->insert(self::EVENT, ['uid' => 3, 'external_id' => 102, 'sys_language_uid' => 1, 'l10n_parent' => 2]);
        // Added manually
        $this->insert(self::EVENT, ['uid' => 4, 'external_id' => 0, 'sys_language_uid' => 1, 'l10n_parent' => 1]);
        $this->insert(self::EVENT, ['uid' => 5, 'external_id' => 0]);
        $this->insertImportRow('tx_exampleevents_import_row', self::EVENT, 1);
        $this->insert(self::UNIT, ['uid' => 10, 'external_id' => 'U-10']);
        $this->insert(self::UNIT, ['uid' => 11, 'external_id' => 'U-11']);
        $this->insert(self::CONTACT, ['uid' => 20, 'external_id' => 'C-20', 'unit' => 10]);
        $this->insert(self::CONTACT, ['uid' => 21, 'external_id' => 'C-21', 'unit' => 11]);
        $this->insertImportRow('tx_exampleorganizations_import_row', self::UNIT, 10);
    }

    public function testTranslationsAndRelationsOfDeletedRecordsAreDeleted(): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable(self::EVENT_CATEGORY);
        foreach ([1, 2, 3] as $eventUid) {
            $connection->insert(self::EVENT_CATEGORY, ['uid_local' => $eventUid, 'uid_foreign' => 10]);
        }

        self::assertSame(2, $this->remove('events'));

        self::assertSame([1, 4, 5], $this->findUids(self::EVENT));
        self::assertSame([self::EVENT => [2, 3]], $this->dispatchedUids);
        self::assertEquals([1], $connection->select(['uid_local'], self::EVENT_CATEGORY)->fetchFirstColumn());
    }

    #[DataProvider('runsThatAreNoSnapshot')]
    public function testNothingIsDeletedIfTheRunIsNoCompleteSnapshot(int $skippedRowCount, bool $isCompleteUpdate): void
    {
        self::assertSame(0, $this->remove('events', $skippedRowCount, $isCompleteUpdate));
        self::assertSame([1, 2, 3, 4, 5], $this->findUids(self::EVENT));
    }

    public static function runsThatAreNoSnapshot(): iterable
    {
        yield 'skipped rows' => [1, true];
        yield 'regular import' => [0, false];
    }

    public function testCompleteListIsComparedAlsoIfRowsWereSkipped(): void
    {
        $GLOBALS['TCA'][self::UNIT]['organization_import']['completeList'] = true;

        // Contact 20 is missing in the raw rows, because the details of the unchanged unit were not fetched
        self::assertSame(2, $this->remove('organizations', 1, false));

        self::assertSame([10], $this->findUids(self::UNIT));
        self::assertSame([20], $this->findUids(self::CONTACT));
        self::assertSame([self::UNIT => [11], self::CONTACT => [21]], $this->dispatchedUids);
    }

    public function testCompleteListIsNotComparedIfARowHasNoTargetRecord(): void
    {
        $GLOBALS['TCA'][self::UNIT]['organization_import']['completeList'] = true;
        $this->insertImportRow('tx_exampleorganizations_import_row', self::UNIT, 0);

        self::assertSame(0, $this->remove('organizations', 1, false));
    }

    public function testCompleteListIsNotComparedAfterErrors(): void
    {
        $GLOBALS['TCA'][self::UNIT]['organization_import']['completeList'] = true;

        self::assertSame(0, $this->remove('organizations', 1, false, 'Failed'));
    }

    public function testChildRecordsOfTheRunAreKept(): void
    {
        $this->insertImportRow('tx_exampleorganizations_import_row', self::CONTACT, 20);
        $this->insertImportRow('tx_exampleorganizations_import_row', self::CONTACT, 21);

        self::assertSame(1, $this->remove('organizations'));

        self::assertSame([10], $this->findUids(self::UNIT));
        self::assertSame([20, 21], $this->findUids(self::CONTACT));
    }

    public function testChildRecordsAreKeptIfTheirTableDoesNotAllowDeletion(): void
    {
        $GLOBALS['TCA'][self::CONTACT]['organization_import']['deleteMissing'] = false;

        self::assertSame(1, $this->remove('organizations'));

        self::assertSame([20, 21], $this->findUids(self::CONTACT));
    }

    private function remove(string $group, int $skippedRowCount = 0, bool $isCompleteUpdate = true, ?string $error = null): int
    {
        $options = self::createStub(AbstractImportOptions::class);
        $options->method('getImportSource')->willReturn($group);
        $options->method('getPid')->willReturn(1);
        $options->method('isCompleteUpdate')->willReturn($isCompleteUpdate);
        $context = $this->get(ImportContextRegistry::class)->create($options);
        $entry = new ImportEntry();
        $entry->setUid(1);
        $entry->setTotalRowCount(2);
        $entry->setFullLoadedRowCount(2);
        $entry->setImportedRowCount(2);
        $entry->setSkippedRowCount($skippedRowCount);
        $entry->markAsFinished();
        $context->setImportEntry($entry);
        if ($error !== null) {
            $context->addTableError(self::UNIT, $error);
        }
        $this->get(DataTransformerFactory::class)->startRun($group);
        return $this->createSubject()->run($context);
    }

    private function createSubject(): ObsoleteImportedRecordRemover
    {
        $dispatcher = self::createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            self::assertInstanceOf(RecordDeletedEvent::class, $event);
            $this->dispatchedUids[$event->getTable()][] = $event->getUid();
            return $event;
        });
        return new ObsoleteImportedRecordRemover(
            $this->get(DataTransformerFactory::class),
            $dispatcher,
            $this->get(ConnectionPool::class),
            $this->get(ImportRecordReader::class),
            new NullLogger(),
        );
    }

    /**
     * @param array<string, int|string> $data
     */
    private function insert(string $table, array $data): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable($table)->insert($table, ['pid' => 1] + $data);
    }

    private function insertImportRow(string $rowTable, string $table, int $targetUid): void
    {
        $this->insert($rowTable, ['import_id' => 1, 'source_type' => $table, 'target_record_uid' => $targetUid, 'data_processed' => 1, 'files_processed' => 1]);
    }

    /**
     * @return int[]
     */
    private function findUids(string $table): array
    {
        $uids = $this->get(ConnectionPool::class)->getConnectionForTable($table)
            ->select(['uid'], $table, [], [], ['uid' => 'ASC'])
            ->fetchFirstColumn();
        return array_map(intval(...), $uids);
    }
}
