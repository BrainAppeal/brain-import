# Brain Import

TCA-driven batch imports for TYPO3.

Brain Import moves data from external systems (REST APIs, exports, files) into TYPO3 tables. Your extension
provides the source and the mapping. Brain Import handles everything in between: it stores the raw data, detects
unchanged records, writes new and changed rows, resolves relations, copies files into FAL, continues
interrupted runs and dispatches events for your own post-processing.

```
 Source (API, file, …)        Your extension                    Brain Import
 ───────────────────────      ──────────────────────────────    ─────────────────────────────────────────────
 GET /api/events?page=1  ──▶  DataCollection  ──▶ raw rows  ──▶  skip unchanged rows (hash or modification date)
                              TCA mapping                       transform + normalize values
                              Options / Command                 write records, resolve references and MM
                                                                copy files to FAL, generate slugs
                                                                remove records missing in a complete export
                                                                events: before start … record inserted … finished
```

> **Status: alpha.** Brain Import is extracted from importers that run in production in several TYPO3
> extensions. The public API may still change before 1.0. It is tested with TYPO3 13.4 and 14.3, PHP 8.4,
> MariaDB 10.11 and Doctrine DBAL 4. The SQL used for change detection and cleanup currently requires
> MySQL or MariaDB.

## Features

* **Configuration in the TCA:** map source fields to columns, including nested paths, value maps,
  normalizers, references, MM relations, inline child records, translations and files.
* **Checked configuration:** invalid options and unknown normalizers stop the import before anything is written.
* **Incremental imports:** a hash of every source record (or its modification date) is compared with the
  target record. Unchanged records are skipped, expensive detail requests are only made for changed records.
* **Resumable runs:** limit the number of processed rows or API requests per run. The next run continues
  where the previous one stopped.
* **Safe deletion:** records missing in a complete export can be removed. Manual records, other storage pages
  and other sources are protected.
* **Several imports per installation:** every import has its own pair of run and raw row tables. One import
  can feed several import groups.
* **Integration points:** PSR-14 events for every step, an abstract console command, an API connector base
  class with request budget, error mapping and a development response cache.

## Requirements

* TYPO3 13.4 or 14.3
* PHP 8.2 or newer
* MySQL or MariaDB

## Installation

```bash
composer require brainappeal/brain-import
```

Installing the extension alone does not import anything. You need an extension that defines an import.

## Quick start

1. **Create two storage tables** for import runs and raw rows. Copy them from any example's
   `ext_tables.sql` and rename them.
2. **Register an import definition** in your `Configuration/Services.yaml`:

   ```yaml
   services:
     my_extension.import_definition:
       class: BrainAppeal\BrainImport\Configuration\ImportDefinition
       arguments:
         $id: books
         $tcaKey: book_import
         $entryTable: tx_myextension_import
         $rowTable: tx_myextension_import_row
         $groups: [books]
       tags: [brain_import.definition]
   ```

3. **Map the target table** in its TCA with the `tcaKey` of the definition:

   ```php
   'book_import' => [
       'importGroupKey' => 'books',
       'referenceUid' => 'external_id',
   ],
   'columns' => [
       'external_id' => [/* … */ 'book_import' => ['field' => 'id']],
       'title' => [/* … */ 'book_import' => ['field' => 'name']],
   ],
   ```

   The target table needs a column for the external ID and a `data_hash varchar(128)` column.

4. **Collect the data** in a class extending `AbstractDataCollection` and **run the import**:

   ```php
   $options = new BookImportOptions('books', ['importStoragePid' => 12]);
   $importer->run($bookCollection, $options);
   ```

The [getting started guide](Documentation/GettingStarted.md) explains each step with the book example.

## Examples

Four example extensions live in [`Examples/`](Examples). Each of them is covered by functional tests.

| Example | Source | Shows |
|---|---|---|
| [example_books](Examples/example_books) | Local JSON file | Minimal setup, resumable runs, two independent imports, deletion |
| [example_events](Examples/example_events) | Paginated REST API | Translations, MM categories, detail requests only for changed records, request budget, console command, event listener |
| [example_organizations](Examples/example_organizations) | Nested JSON export | Tree with self references, inline child records, string IDs, value maps, slugs, deletion |
| [example_publications](Examples/example_publications) | Search API with offsets | Nested source paths, custom data transformer, skipping by modification date, files in FAL |

See [Documentation/Examples.md](Documentation/Examples.md) for a feature overview.

## Documentation

* [Getting started](Documentation/GettingStarted.md): the first import, step by step
* [Configuration reference](Documentation/Configuration.md): import definitions, TCA options, normalizers, import options
* [Data collections](Documentation/DataCollection.md): files, APIs, pagination, detail requests, child records, transformers
* [Events](Documentation/Events.md): the run lifecycle, built-in listeners and your own listeners
* [Operations](Documentation/Operations.md): scheduling, locking, deletion, files, caches, troubleshooting
* [Migration](Documentation/Migration.md): replacing an embedded copy of the importer

## Running the tests

The tests run inside a TYPO3 13.4 or 14.3 project that contains this package (for example as
`packages/brain_import`) and has `typo3/testing-framework` installed. They use their own databases with the given
name as prefix.

```bash
TYPO3_CONTEXT=Testing typo3DatabaseDriver=mysqli typo3DatabaseHost=db \
  typo3DatabaseUsername=root typo3DatabasePassword=root typo3DatabaseName=t3brain \
  vendor/bin/phpunit --no-configuration --globals-backup \
  --bootstrap packages/brain_import/Tests/Functional/Bootstrap.php packages/brain_import/Tests
```

In a DDEV project, prefix the command with `ddev exec env`. No test sends real HTTP requests.

## License

GPL-2.0-only, see [LICENCE](LICENCE). All example data is synthetic.
