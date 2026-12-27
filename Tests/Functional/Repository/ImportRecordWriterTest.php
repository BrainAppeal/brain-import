<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Repository;

use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Exception\UnchangedRowDetectionFailedException;
use BrainAppeal\BrainImport\Model\AbstractImportOptions;
use BrainAppeal\BrainImport\Model\ImportEntry;
use BrainAppeal\BrainImport\Model\ImportRecordModel;
use BrainAppeal\BrainImport\Repository\ImportRecordWriter;
use BrainAppeal\BrainImport\Workflow\ImportContext;
use BrainAppeal\BrainImport\Workflow\ImportContextRegistry;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ImportRecordWriterTest extends FunctionalTestCase
{
    private const EVENT = 'tx_exampleevents_event';
    private const IMPORT_ROW = 'tx_exampleevents_import_row';
    private const IMPORT_ID = 1;
    private const EVENT_SOURCE_ID = 42;

    protected array $testExtensionsToLoad = [IMPORT_PACKAGE_PATH, IMPORT_PACKAGE_PATH . '/Examples/example_events'];

    public function testUnchangedRecordIsMarkedAsSkipped(): void
    {
        $model = $this->createEventImportRow();
        $this->insertImportedEvent($model->getDataHash());

        $this->createWriter()->addRows($this->createContext(), [$model]);

        $row = $this->fetchImportRow();
        self::assertSame(1, (int)$row['import_skipped']);
        self::assertSame(7, (int)$row['target_record_uid']);
    }

    public function testChangedRecordIsNotMarkedAsSkipped(): void
    {
        $model = $this->createEventImportRow();
        $this->insertImportedEvent('outdated-hash');

        $this->createWriter()->addRows($this->createContext(), [$model]);

        self::assertSame(0, (int)$this->fetchImportRow()['import_skipped']);
    }

    public function testImportStopsIfRecordsCannotBeComparedDueToDifferentCollations(): void
    {
        $table = self::IMPORT_ROW;
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable($table);
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('Mixed collations only fail on MySQL and MariaDB.');
        }
        $collation = $this->fetchDataHashCollation($connection, self::EVENT);
        $charset = explode('_', $collation, 2)[0];
        $otherCollation = $charset . (str_ends_with($collation, '_general_ci') ? '_unicode_ci' : '_general_ci');
        $model = $this->createEventImportRow();
        $this->insertImportedEvent($model->getDataHash());
        $this->changeDataHashCollation($connection, $table, $charset, $otherCollation);

        try {
            $this->createWriter()->addRows($this->createContext(), [$model]);
            self::fail('The import must stop if unchanged records cannot be detected.');
        } catch (UnchangedRowDetectionFailedException $exception) {
            self::assertStringContainsString(self::EVENT, $exception->getMessage());
            self::assertStringContainsString('defaultTableOptions', $exception->getMessage());
            self::assertNotNull($exception->getPrevious());
        } finally {
            // The schema is reused by the other tests of this class
            $this->changeDataHashCollation($connection, $table, $charset, $collation);
        }
    }

    private function createEventImportRow(): ImportRecordModel
    {
        return new ImportRecordModel(['id' => self::EVENT_SOURCE_ID, 'name' => 'Event'], self::EVENT, self::EVENT_SOURCE_ID);
    }

    private function insertImportedEvent(string $dataHash): void
    {
        $table = self::EVENT;
        $this->get(ConnectionPool::class)->getConnectionForTable($table)->insert($table, [
            'uid' => 7,
            'pid' => 1,
            'external_id' => self::EVENT_SOURCE_ID,
            'data_hash' => $dataHash,
        ]);
    }

    private function createWriter(): ImportRecordWriter
    {
        return new ImportRecordWriter(
            $this->get(DataTransformerFactory::class),
            new NullLogger(),
            $this->get(ConnectionPool::class),
            $this->get(ImportContextRegistry::class),
        );
    }

    private function createContext(): ImportContext
    {
        $options = self::createStub(AbstractImportOptions::class);
        $options->method('getPid')->willReturn(1);
        $options->method('getImportSource')->willReturn('events');
        $context = $this->get(ImportContextRegistry::class)->create($options);
        $entry = new ImportEntry();
        $entry->setUid(self::IMPORT_ID);
        $context->setImportEntry($entry);
        return $context;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchImportRow(): array
    {
        $table = self::IMPORT_ROW;
        $row = $this->get(ConnectionPool::class)->getConnectionForTable($table)
            ->select(['*'], $table, ['import_id' => self::IMPORT_ID, 'source_type' => self::EVENT])
            ->fetchAssociative();
        self::assertIsArray($row);
        return $row;
    }

    private function fetchDataHashCollation(Connection $connection, string $table): string
    {
        return (string)$connection->fetchOne(
            "SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'data_hash'",
            [$table]
        );
    }

    private function changeDataHashCollation(Connection $connection, string $table, string $charset, string $collation): void
    {
        $connection->executeStatement(sprintf(
            "ALTER TABLE %s MODIFY data_hash varchar(128) CHARACTER SET %s COLLATE %s NOT NULL DEFAULT ''",
            $connection->quoteIdentifier($table),
            $charset,
            $collation
        ));
    }
}
