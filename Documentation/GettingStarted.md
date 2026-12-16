# Getting started

This guide builds the [book example](../Examples/example_books) step by step. The source is a JSON file with
two books. Each book has an integer ID and a name. TYPO3 stores the name as title and keeps its own UID.

```json
[
    {"id": 41, "name": "The Metamorphosis"},
    {"id": 42, "name": "The Trial"}
]
```

An import always consists of five parts:

| Part | Purpose | Book example |
|---|---|---|
| Import definition | Connects an import group with its storage tables and TCA key | [Services.yaml](../Examples/example_books/Configuration/Services.yaml) |
| Storage tables | Import runs and raw rows | [ext_tables.sql](../Examples/example_books/ext_tables.sql) |
| Target table and TCA | Where the data ends up and how fields are mapped | [tx_examplebooks_book.php](../Examples/example_books/Configuration/TCA/tx_examplebooks_book.php) |
| Data collection | Reads the source and stores raw rows | [BookCollection](../Examples/example_books/Classes/BookCollection.php) |
| Import options | Storage page, limits and flags of a single run | [BookImportOptions](../Examples/example_books/Classes/BookImportOptions.php) |

## 1. Register an import definition

Register one `ImportDefinition` service per pair of storage tables and tag it with `brain_import.definition`:

```yaml
services:
  example_books.books:
    class: BrainAppeal\BrainImport\Configuration\ImportDefinition
    arguments:
      $id: books
      $tcaKey: book_import
      $entryTable: tx_examplebooks_import
      $rowTable: tx_examplebooks_import_row
      $groups: [books]
    tags: [brain_import.definition]
```

| Argument | Meaning |
|---|---|
| `id` | Unique technical name of the import. Event listeners use it to ignore other imports. |
| `tcaKey` | Key of the import configuration in the TCA of every target table. |
| `entryTable` | Stores the import runs: storage page, group, counters, timestamps and state. |
| `rowTable` | Stores the raw data of every record with its processing state. |
| `groups` | Import groups that use these tables. A group is the `import_source` of a run and must be unique across all definitions. |

The registry validates the names when the container is built and rejects a group that is used by two
definitions. Every target table belongs to exactly one import group.

The example registers a second definition `archive` with its own tables and TCA key. Both imports use the same
external IDs and the same storage page without affecting each other.

## 2. Create the tables

Copy the run and raw row tables from [ext_tables.sql](../Examples/example_books/ext_tables.sql) unchanged and
rename them. Then create the target table. It needs

* a column for the stable external ID (`external_id`),
* a `data_hash varchar(128)` column, used to detect unchanged records,
* `tstamp` and `crdate` (added by TYPO3 if they are declared in the TCA `ctrl` section, see below).

```sql
CREATE TABLE tx_examplebooks_book (
    catalog varchar(64) DEFAULT '' NOT NULL,
    external_id int unsigned DEFAULT 0 NOT NULL,
    title varchar(255) DEFAULT '' NOT NULL,
    data_hash varchar(128) DEFAULT '' NOT NULL,
    UNIQUE KEY book_id (pid,catalog,external_id)
);
```

> Before the first run, check that `data_hash` has the same character set and collation in the raw row table and
> in the target tables. Brain Import compares both columns in SQL and stops the run if the comparison fails.

## 3. Configure the TCA

The import configuration lives in the TCA of the target table under the `tcaKey` of the definition:

```php
$key = 'book_import';
return [
    'ctrl' => [
        'title' => 'Book',
        'label' => 'title',
        'crdate' => 'crdate',
        'tstamp' => 'tstamp',
    ],
    $key => [
        'importGroupKey' => 'books',
        'referenceUid' => 'external_id',
        'targetImportSourceField' => 'catalog',
        'deleteMissing' => true,
    ],
    'columns' => [
        'external_id' => [
            'label' => 'External ID',
            'config' => ['type' => 'number'],
            $key => ['field' => 'id'],
        ],
        'title' => [
            'label' => 'Title',
            'config' => ['type' => 'input'],
            $key => ['field' => 'name'],
        ],
    ],
];
```

* `importGroupKey` assigns the table to the `books` group.
* `referenceUid` names the column with the external ID. Without it, the external ID is written to `uid`.
  Always use a separate column.
* `targetImportSourceField` and the option `targetImportSource` mark the records of this source. Several sources
  can then share one table.
* `deleteMissing` allows the removal of records that are missing in a complete export (see
  [Operations](Operations.md#deleting-records-missing-in-the-source)).
* Every column with an entry under the TCA key is imported. `field` names the source field.

The value is normalized according to the database column type (integer, string, text, …). See the
[configuration reference](Configuration.md) for all options.

## 4. Collect the data

A data collection reads the source and stores one raw row per record. The
[BookCollection](../Examples/example_books/Classes/BookCollection.php) shows the complete contract of
`AbstractDataCollection`:

```php
public function collectRawData(ImportContext $context): int
{
    if (!$context->isStartOfNewImport()) {
        return 0;
    }
    $books = json_decode(file_get_contents($this->file), true, flags: JSON_THROW_ON_ERROR);
    $transformer = $this->dataTransformerFactory->getDataTransformerByContextAndTable($context, $this->table);
    $rows = [];
    foreach ($books as $book) {
        $this->addImportRecordModel($context, $book, $transformer, true, $rows);
    }
    $this->importRecordWriter->addRows($context, $rows);
    return count($rows);
}
```

* `canProvide()` is called first. Return `false` if the source is not available; the run stops with an exception.
* `collectRawData()` is called in every run. `isStartOfNewImport()` is only `true` in the first run of an import;
  a continued run already has its raw rows.
* `addImportRecordModel()` creates the raw row. The fourth argument tells whether the record is complete. For
  incomplete records the collection loads the rest in `tryFetchRemainingDataForModel()` (see
  [Data collections](DataCollection.md)).
* `addRows()` stores the rows and marks every row whose hash equals the `data_hash` of its target record as
  skipped.

## 5. Define the options and start the import

The options class extends `AbstractImportOptions`. It defines the cache tag prefix and whether an unfinished run
can be continued:

```php
final class BookImportOptions extends AbstractImportOptions
{
    public function getCachePrefix(): string
    {
        return $this->getImportSource();
    }

    public function supportsContinuedImport(): bool
    {
        return true;
    }
}
```

Get `Importer` and `ImportRecordWriter`/`DataTransformerFactory` from dependency injection and start the run:

```php
$collection = new BookCollection($importRecordWriter, $dataTransformerFactory, $file, 'tx_examplebooks_book');
$options = new BookImportOptions('books', [
    'importStoragePid' => 1,
    'chunkSize' => 500,
]);
$processedRows = $importer->run($collection, $options);
```

In a real extension, wrap this in a console command. The
[event example](../Examples/example_events/Classes/Command/ImportEventsCommand.php) extends
`AbstractImportCommand`, which adds the storage page argument, common options and a summary.

## 6. What happens in the runs

The [functional test](../Tests/Functional/Examples/BookImportTest.php) runs these scenarios:

| Run | Result |
|---|---|
| First run with `books.json` | Two records with the external IDs 41 and 42, their own UIDs and data hashes. |
| Same file again | No row is processed, two rows are skipped, the UIDs stay the same. |
| First run with `chunkSize = 2` | Collecting the two rows uses up the limit. The raw rows exist, the target table is still empty. |
| Next run | The same run continues, writes both records and is marked as finished. |
| Complete update with `books-revised.json` | Book 42 keeps its UID and gets a new title and hash. Book 41 is removed from this catalog. |
| `books` → `archive` → `books` | The archive import does not touch the unfinished book import. |

Try it yourself: change a title in `books.json`, adjust the expectation in the test and run it. Then add a field
to the JSON file and map it to a new column.

## Next steps

* Fetch data from a paginated API: [example_events](../Examples/example_events) and
  [Data collections](DataCollection.md)
* React to imported records: [Events](Events.md)
* Schedule imports and remove obsolete records: [Operations](Operations.md)
