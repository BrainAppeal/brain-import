<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Configuration;

use BrainAppeal\BrainImport\Command\ShowConfigurationCommand;
use BrainAppeal\BrainImport\Configuration\ImportConfigurationProblem;
use BrainAppeal\BrainImport\Configuration\ImportConfigurationValidator;
use BrainAppeal\BrainImport\Configuration\ImportDefinition;
use BrainAppeal\BrainImport\Configuration\ImportDefinitionRegistry;
use BrainAppeal\BrainImport\Configuration\ImportTableConfigurationProvider;
use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Examples\Books\BookCollection;
use BrainAppeal\BrainImport\Examples\Books\BookImportOptions;
use BrainAppeal\BrainImport\Exception\ImportTcaConfigurationException;
use BrainAppeal\BrainImport\Importer;
use BrainAppeal\BrainImport\Repository\ImportRecordWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ImportConfigurationValidatorTest extends FunctionalTestCase
{
    private const TABLE = BookCollection::TABLE;

    protected array $testExtensionsToLoad = [
        IMPORT_PACKAGE_PATH,
        IMPORT_PACKAGE_PATH . '/Examples/example_books',
        IMPORT_PACKAGE_PATH . '/Examples/example_events',
        IMPORT_PACKAGE_PATH . '/Examples/example_organizations',
        IMPORT_PACKAGE_PATH . '/Examples/example_publications',
    ];

    public function testAllExamplesAreValid(): void
    {
        $factory = $this->get(DataTransformerFactory::class);
        $groups = $factory->getRegisteredGroupKeys();
        self::assertCount(5, $groups);
        foreach ($groups as $group) {
            foreach ($factory->getTableNamesForImportGroup($group) as $table) {
                self::assertSame([], $this->validate($table));
            }
        }
    }

    public static function invalidFieldOptions(): iterable
    {
        yield 'normalizer' => [['normalizer' => 'datetime_to_timestamp'], 'Unknown normalizer "datetime_to_timestamp" in the option "normalizer".'];
        yield 'collection normalizer' => [['collection_normalizer' => 'integr'], 'Unknown normalizer "integr" in the option "collection_normalizer".'];
        yield 'timestamp normalizer' => [['timestamp_normalizer' => 'date'], 'Unknown normalizer "date" in the option "timestamp_normalizer".'];
        yield 'field' => [['field' => []], 'The option "field" must be a field name or a list of field names.'];
        yield 'value map' => [['mapValues' => 'UNI'], 'The option "mapValues" must be an array.'];
        yield 'missing reference' => [['on_reference_not_found' => 'ignore'], 'The option "on_reference_not_found" only supports "set_empty_value".'];
    }

    #[DataProvider('invalidFieldOptions')]
    public function testInvalidFieldOptionIsAnError(array $options, string $message): void
    {
        $this->setFieldOptions($options);
        self::assertSame(['error: ' . self::TABLE . '.title: ' . $message], $this->validate());
    }

    public static function invalidTableOptions(): iterable
    {
        yield 'identifier column' => [['referenceUid' => 'externalid'], 'The column "externalid" of the option "referenceUid" does not exist.'];
        yield 'source column' => [['targetImportSourceField' => 'origin'], 'The column "origin" of the option "targetImportSourceField" does not exist.'];
        yield 'deletion' => [['deleteMissing' => 1], 'The option "deleteMissing" must be true or false.'];
        yield 'excluded fields' => [['excludeFromUpdateFields' => 'title'], 'The option "excludeFromUpdateFields" must be an array.'];
        yield 'transformer' => [['dataTransformerClass' => 'Missing\Transformer'], 'The class "Missing\Transformer" of the option "dataTransformerClass" does not exist or does not implement BrainAppeal\BrainImport\DataTransformer\ImportDataTransformerInterface.'];
        yield 'foreign child table' => [
            ['childRecordTypes' => ['tx_exampleevents_event' => ['identifier' => 'events', 'isListType' => true]]],
            'The table "tx_exampleevents_event" in "childRecordTypes" is not part of the import "books".',
        ];
        yield 'incomplete child table' => [
            ['childRecordTypes' => [self::TABLE => ['identifier' => 'parts']]],
            'The options "identifier" and "isListType" are required for "' . self::TABLE . '" in "childRecordTypes".',
        ];
    }

    #[DataProvider('invalidTableOptions')]
    public function testInvalidTableOptionIsAnError(array $options, string $message): void
    {
        $GLOBALS['TCA'][self::TABLE]['book_import'] = $options + $GLOBALS['TCA'][self::TABLE]['book_import'];
        self::assertSame(['error: ' . self::TABLE . ': ' . $message], $this->validate());
    }

    public function testUnknownOptionsAreWarningsWithASuggestion(): void
    {
        $GLOBALS['TCA'][self::TABLE]['book_import']['deleteMising'] = true;
        $this->setFieldOptions(['size_field' => 'subtitle', 'custom_process' => 'covers']);
        self::assertSame([
            'warning: ' . self::TABLE . ': Unknown option "deleteMising". Did you mean "deleteMissing"?',
            'warning: ' . self::TABLE . '.title: Unknown option "size_field".',
            'warning: ' . self::TABLE . '.title: The process "covers" is not handled by Brain Import. The column is only imported if your own code processes it.',
        ], $this->validate());
    }

    public function testOptionsSetToNullAreIgnored(): void
    {
        $GLOBALS['TCA'][self::TABLE]['book_import']['targetImportSourceField'] = null;
        $this->setFieldOptions(['normalizer' => null]);
        self::assertSame([], $this->validate());
    }

    public function testCustomOptionsOfTheDefinitionAreAccepted(): void
    {
        $this->setFieldOptions(['size_field' => 'subtitle']);
        $registry = new ImportDefinitionRegistry([
            new ImportDefinition('books', 'book_import', 'book_runs', 'book_rows', ['books'], customOptions: ['size_field']),
        ]);
        $validator = new ImportConfigurationValidator(
            $registry,
            new ImportTableConfigurationProvider($this->get(ConnectionPool::class), $registry),
        );
        self::assertSame([], $validator->validate(self::TABLE));
    }

    public function testImportStopsBeforeWritingAndReportsAllErrors(): void
    {
        $GLOBALS['TCA'][self::TABLE]['book_import']['deleteMissing'] = 'yes';
        $this->setFieldOptions(['normalizer' => 'strng']);
        try {
            $this->importBooks();
            self::fail('An invalid configuration must stop the import.');
        } catch (ImportTcaConfigurationException $exception) {
            self::assertStringContainsString('"deleteMissing"', $exception->getMessage());
            self::assertStringContainsString('"strng"', $exception->getMessage());
        }
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        self::assertSame(0, $connection->count('*', 'tx_examplebooks_import', []));
        self::assertSame(0, $connection->count('*', self::TABLE, []));

        // The failed run must not block the next one
        $GLOBALS['TCA'][self::TABLE]['book_import']['deleteMissing'] = true;
        $this->setFieldOptions(['normalizer' => 'string']);
        self::assertSame(2, $this->importBooks());
    }

    public function testWarningsDoNotStopTheImport(): void
    {
        $this->setFieldOptions(['size_field' => 'subtitle']);
        self::assertSame(2, $this->importBooks());
    }

    public function testCommandReportsProblems(): void
    {
        $tester = new CommandTester($this->get(ShowConfigurationCommand::class));
        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $this->setFieldOptions(['size_field' => 'subtitle']);
        self::assertSame(Command::SUCCESS, $tester->execute(['import-group-or-table' => 'books']));
        self::assertStringContainsString('Unknown option "size_field"', $tester->getDisplay());

        $this->setFieldOptions(['normalizer' => 'strng']);
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Unknown normalizer "strng"', $tester->getDisplay());
        self::assertSame(Command::FAILURE, $tester->execute(['import-group-or-table' => self::TABLE]));
        // Other imports are not affected
        self::assertSame(Command::SUCCESS, $tester->execute(['import-group-or-table' => 'archive']));
    }

    private function setFieldOptions(array $options): void
    {
        $GLOBALS['TCA'][self::TABLE]['columns']['title']['book_import'] = $options + ['field' => 'name'];
    }

    /**
     * @return list<string>
     */
    private function validate(string $table = self::TABLE): array
    {
        return array_map(
            static fn(ImportConfigurationProblem $problem): string => ($problem->isError ? 'error: ' : 'warning: ') . $problem,
            $this->get(ImportConfigurationValidator::class)->validate($table)
        );
    }

    private function importBooks(): int
    {
        $collection = new BookCollection(
            $this->get(ImportRecordWriter::class),
            $this->get(DataTransformerFactory::class),
            dirname(__DIR__, 3) . '/Examples/example_books/Resources/Private/Data/books.json',
            self::TABLE,
        );
        return $this->get(Importer::class)->run($collection, new BookImportOptions('books', [
            'importStoragePid' => 1,
            'targetImportSource' => 'primary',
        ]));
    }
}
