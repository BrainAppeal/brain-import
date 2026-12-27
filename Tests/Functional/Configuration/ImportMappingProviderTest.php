<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Configuration;

use BrainAppeal\BrainImport\Configuration\ImportDefinition;
use BrainAppeal\BrainImport\Configuration\ImportDefinitionRegistry;
use BrainAppeal\BrainImport\Configuration\TcaImportMappingProvider;
use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Examples\Books\BookCollection;
use BrainAppeal\BrainImport\Examples\Books\BookImportOptions;
use BrainAppeal\BrainImport\Importer;
use BrainAppeal\BrainImport\Repository\ImportRecordWriter;
use BrainAppeal\BrainImport\Tests\Fixtures\MappedBooks\BookMappingProvider;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ImportMappingProviderTest extends FunctionalTestCase
{
    private const TABLE = 'tx_mappedbooks_book';

    protected array $testExtensionsToLoad = [
        IMPORT_PACKAGE_PATH,
        IMPORT_PACKAGE_PATH . '/Tests/Functional/Fixtures/Extensions/mapped_books',
    ];

    public function testImportRunsWithAMappingOutsideOfTheTca(): void
    {
        self::assertSame(2, $this->importBooks('books.json'));
        self::assertSame([41 => 'The Metamorphosis', 42 => 'The Trial'], $this->titles());
        self::assertSame(0, $this->importBooks('books.json'), 'Unchanged books must be skipped.');
        self::assertSame(1, $this->importBooks('books-revised.json', true));
        self::assertSame([42 => 'The Trial (revised edition)'], $this->titles());
    }

    public function testAutowiredDefinitionWithoutMappingProviderUsesTheTca(): void
    {
        $registry = $this->get(ImportDefinitionRegistry::class);
        self::assertInstanceOf(BookMappingProvider::class, $registry->forGroup('mapped')->mappingProvider);
        self::assertInstanceOf(TcaImportMappingProvider::class, $registry->forGroup('tca')->mappingProvider);
    }

    public function testTcaMappingRequiresATcaKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ImportDefinition('books', null, 'book_runs', 'book_rows', ['books']);
    }

    private function importBooks(string $file, bool $complete = false): int
    {
        $collection = new BookCollection(
            $this->get(ImportRecordWriter::class),
            $this->get(DataTransformerFactory::class),
            dirname(__DIR__, 3) . '/Examples/example_books/Resources/Private/Data/' . $file,
            self::TABLE,
        );
        return $this->get(Importer::class)->run($collection, new BookImportOptions('mapped', [
            'importStoragePid' => 1,
            'completeUpdate' => $complete,
            'targetImportSource' => 'primary',
        ]));
    }

    /**
     * @return array<int, string>
     */
    private function titles(): array
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE)
            ->select(['external_id', 'title'], self::TABLE, [], [], ['external_id' => 'ASC'])
            ->fetchAllKeyValue();
    }
}
