<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Examples;

use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Examples\Books\BookCollection;
use BrainAppeal\BrainImport\Examples\Books\BookImportOptions;
use BrainAppeal\BrainImport\Importer;
use BrainAppeal\BrainImport\Repository\ImportRecordWriter;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class BookImportTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        IMPORT_PACKAGE_PATH,
        IMPORT_PACKAGE_PATH . '/Examples/example_books',
    ];

    protected array $configurationToUseInTestInstance = [
        'SYS' => ['caching' => ['cacheConfigurations' => ['pages' => [
            'backend' => TransientMemoryBackend::class,
            'options' => ['compression' => '__UNSET'],
        ]]]],
    ];

    public function testSecondImportSkipsUnchangedBooksAndKeepsTheirUids(): void
    {
        self::assertSame(2, $this->importBooks());
        $original = $this->books();
        self::assertSame(['The Metamorphosis', 'The Trial'], array_column($original, 'title'));
        self::assertSame([41, 42], array_map('intval', array_column($original, 'external_id')));
        self::assertNotEmpty($original[0]['data_hash']);

        self::assertSame(0, $this->importBooks());
        self::assertSame($original, $this->books());
        $entry = $this->latestEntry();
        self::assertSame(2, (int)$entry['skipped_row_count']);
        self::assertGreaterThan(0, (int)$entry['import_end']);
    }

    public function testCompleteSnapshotUpdatesOneBookAndRemovesTheMissingBook(): void
    {
        self::assertSame(2, $this->importBooks());
        $original = $this->books();
        self::assertSame(1, $this->importBooks(file: 'books-revised.json', complete: true));
        $remaining = $this->books();
        self::assertCount(1, $remaining);
        self::assertSame(42, (int)$remaining[0]['external_id']);
        self::assertSame($original[1]['uid'], $remaining[0]['uid']);
        self::assertNotSame($original[1]['data_hash'], $remaining[0]['data_hash']);
        self::assertSame('The Trial (revised edition)', $remaining[0]['title']);
    }

    public function testPagesAreRemovedFromCacheIfRecordsWereDeleted(): void
    {
        $GLOBALS['TCA'][BookCollection::TABLE]['book_import']['completeList'] = true;
        $this->importBooks();
        $prefix = (new BookImportOptions('books', ['importStoragePid' => 1]))->getCachePrefix();
        $cache = $this->get(CacheManager::class)->getCache('pages');
        $cache->set('books', ['content'], [$prefix]);
        $cache->set('other', ['content'], ['pageId_1']);
        $this->connection(BookCollection::TABLE)->insert(BookCollection::TABLE, ['pid' => 1, 'catalog' => 'primary', 'external_id' => 99, 'title' => 'Obsolete']);

        // The unchanged books are skipped
        self::assertSame(0, $this->importBooks());

        self::assertSame([41, 42], array_map(intval(...), array_column($this->books(), 'external_id')));
        self::assertFalse($cache->has('books'));
        self::assertTrue($cache->has('other'));
    }

    public function testResumeProcessesExistingRowsWithoutStartingAnotherImport(): void
    {
        // Collecting two records exhausts the first run's budget before transformation.
        self::assertSame(0, $this->importBooks(2));
        $partial = $this->latestEntry();
        self::assertSame(2, (int)$partial['total_row_count']);
        self::assertSame(0, (int)$partial['import_end']);
        self::assertSame(0, (int)$partial['running']);
        self::assertSame([], $this->books());

        self::assertSame(2, $this->importBooks(2));
        $finished = $this->latestEntry();
        self::assertSame($partial['uid'], $finished['uid']);
        self::assertGreaterThan(0, (int)$finished['import_end']);
        self::assertSame(2, (int)$finished['imported_row_count']);
        self::assertCount(2, $this->books());
    }

    public function testSecondDefinitionCannotChangeAPendingRunWithTheSamePidAndIdentifiers(): void
    {
        self::assertSame(0, $this->importBooks(2));
        $pending = $this->latestEntry();
        self::assertSame(1, $this->importBooks(file: 'books-revised.json', complete: true, group: 'archive'));
        self::assertSame($pending, $this->latestEntry());
        self::assertSame([], $this->books());
        self::assertSame(2, $this->importBooks(2));
        self::assertSame($pending['uid'], $this->latestEntry()['uid']);
        self::assertSame('The Trial', $this->books()[1]['title']);
        $archived = $this->connection('tx_examplebooks_archive_book')
            ->select(['title'], 'tx_examplebooks_archive_book', ['external_id' => 42])->fetchOne();
        self::assertSame('The Trial (revised edition)', $archived);
    }

    public function testManualAndForeignPageRecordsSurviveACompleteSnapshot(): void
    {
        $table = BookCollection::TABLE;
        $db = $this->connection($table);
        $db->insert($table, ['pid' => 1, 'external_id' => 0, 'title' => 'Manual']);
        $db->insert($table, ['pid' => 2, 'catalog' => 'primary', 'external_id' => 42, 'title' => 'Foreign']);
        $db->insert($table, ['pid' => 1, 'catalog' => 'other', 'external_id' => 42, 'title' => 'Other catalog']);
        self::assertSame(2, $this->importBooks());
        self::assertSame(1, $this->importBooks(file: 'books-revised.json', complete: true));
        self::assertSame('Manual', $db->select(['title'], $table, ['external_id' => 0])->fetchOne());
        self::assertSame('Foreign', $db->select(['title'], $table, ['pid' => 2])->fetchOne());
        self::assertSame('Other catalog', $db->select(['title'], $table, ['catalog' => 'other'])->fetchOne());
        self::assertSame(4, (int)$db->count('*', $table, []));
    }

    public function testInvalidSourceReleasesTheContextForTheNextRun(): void
    {
        try {
            $this->importBooks(file: 'missing.json');
            self::fail('An unavailable source must fail before data collection.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('books', $exception->getMessage());
        }
        self::assertSame([], $this->books());
        self::assertSame(2, $this->importBooks());
    }

    private function importBooks(int $limit = 10, string $file = 'books.json', bool $complete = false, string $group = 'books'): int
    {
        $collection = new BookCollection(
            $this->get(ImportRecordWriter::class),
            $this->get(DataTransformerFactory::class),
            dirname(__DIR__, 3) . '/Examples/example_books/Resources/Private/Data/' . $file,
            $group === 'books' ? BookCollection::TABLE : 'tx_examplebooks_archive_book',
        );
        $options = new BookImportOptions($group, [
            'importStoragePid' => 1,
            'chunkSize' => $limit,
            'completeUpdate' => $complete,
            'targetImportSource' => 'primary',
        ]);
        return $this->get(Importer::class)->run($collection, $options);
    }

    private function books(): array
    {
        return $this->connection(BookCollection::TABLE)
            ->select(['uid', 'external_id', 'title', 'data_hash'], BookCollection::TABLE, [], [], ['external_id' => 'ASC'])
            ->fetchAllAssociative();
    }

    private function latestEntry(): array
    {
        $table = 'tx_examplebooks_import';
        $entry = $this->connection($table)
            ->select(['*'], $table, ['import_source' => 'books'], [], ['uid' => 'DESC'], 1)
            ->fetchAssociative();
        self::assertIsArray($entry);
        return $entry;
    }

    private function connection(string $table): Connection
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable($table);
    }
}
