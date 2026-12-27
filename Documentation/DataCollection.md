# Data collections

A data collection reads the source and stores raw rows. Brain Import takes over as soon as the rows are stored.
This chapter describes the contract, common source patterns and data transformers. Each pattern refers to a
tested example.

* [The contract](#the-contract)
* [How a run uses the collection](#how-a-run-uses-the-collection)
* [Local files](#local-files)
* [REST APIs](#rest-apis)
* [Paginated lists](#paginated-lists)
* [Loading details only for changed records](#loading-details-only-for-changed-records)
* [Request budget and continued runs](#request-budget-and-continued-runs)
* [Languages](#languages)
* [Trees and child records](#trees-and-child-records)
* [Data transformers](#data-transformers)
* [Service configuration](#service-configuration)

## The contract

```php
abstract class AbstractDataCollection
{
    // Is the source available and configured? Called first. false stops the run with an exception.
    abstract public function canProvide(ImportContext $context): bool;

    // Modification time of the whole source, if known. A newer source ends an unfinished run.
    abstract public function getDataSourceLastModified(): ?int;

    // Store the raw rows. Returns the number of collected rows; they count against the chunk size.
    abstract public function collectRawData(ImportContext $context): int;

    // Complete a row that was added with $dataFullyLoaded = false.
    abstract protected function tryFetchRemainingDataForModel(ImportContext $context, ImportRecordModel $model, array &$newRows): bool;

    // Number of API requests, shown in the command summary.
    abstract public function getNumberOfApiCallsMade(): int;
}
```

Helpers of the base class:

| Member | Purpose |
|---|---|
| `addImportRecordModel($context, $record, $transformer, $dataFullyLoaded, &$rows)` | Creates a raw row from a source record, adds its child records and stores `$rows` in batches of 500. Returns `null` for records without an ID, duplicates and records dropped by the transformer. |
| `postProcessAfterModelAdded($context, $model, &$rows)` | Call it after you completed a row in `tryFetchRemainingDataForModel()`. Adds child records and file state. |
| `$this->importRecordWriter` | `addRows()`, `findRowsMissingDetails()`, `persistAdditionalImportData()`, `registerExistingIdentifiers()` |
| `$this->dataTransformerFactory` | `getDataTransformerByContextAndTable()`, `getDataTransformersByContext()` |
| `isComplete($context)` | `true` if no raw row of the run is missing details. Only complete runs are processed. |

## How a run uses the collection

```
Importer::run($collection, $options)
 ├─ canProvide()                         → false: InvalidArgumentException
 ├─ BeforeImportStartedEvent
 ├─ find or start the run                 (continue an unfinished run if supportsContinuedImport())
 ├─ collectRawData()                      isStartOfNewImport() is true in the first run only
 ├─ isComplete()?                         → no: stop here, the next run continues
 │   ├─ AfterDataCollectionCompletedEvent
 │   ├─ transform and write up to "chunk size − collected rows" rows
 │   └─ AfterRecordsWrittenEvent
 ├─ ImportRunCompletedEvent
 └─ all rows processed? → ImportFinishEvent (deletion, cleanup)
```

See [Events](Events.md) for details.

## Local files

[BookCollection](../Examples/example_books/Classes/BookCollection.php) and
[UnitTreeCollection](../Examples/example_organizations/Classes/DataCollection/UnitTreeCollection.php) read JSON
files. Return the file's modification time from `getDataSourceLastModified()`: if a newer export arrives while an
older run is unfinished, the old run is closed and a new one starts.

```php
public function getDataSourceLastModified(): ?int
{
    clearstatcache(true, $this->exportFile);
    return filemtime($this->exportFile) ?: null;
}
```

## REST APIs

Extend `AbstractApiConnector` for HTTP access. It provides

* the API key header (`$apiKeyHeaderName`, set to `''` for APIs without key),
* `getApiResponseForPath($path, $headers)` returning decoded JSON,
* mapping of failures: HTTP 404 → `ApiRecordNotFoundException`, other failures → `ApiUnreachableException`,
* time limits: 10 seconds for the connection and 120 seconds per request (constants `CONNECT_TIMEOUT` and
  `REQUEST_TIMEOUT`),
* protection of the API key: redirects are only followed on the same server, and credentials in URLs are removed from
  messages and logs,
* a request budget: `setMaxApiCallsPerRun()` → `ApiLimitReachedException`,
* request counters and durations,
* a [development response cache](Operations.md#development-caches).

The HTTP settings of the installation (proxy, TLS) are applied automatically. Pass a `GuzzleHttp\ClientInterface` to
the parent constructor if you want to replace the transport, e.g. in tests:

```php
class EventApiConnector extends AbstractApiConnector
{
    protected string $apiKeyHeaderName = 'X-Api-Key';

    public function __construct(LoggerInterface $logger, ClientInterface $httpClient)
    {
        parent::__construct($logger, httpClient: $httpClient);
    }
}
```

Configure base URL and key in `canProvide()` from the import options, so that they are not part of the container
configuration:

```php
public function canProvide(ImportContext $context): bool
{
    $options = $context->options;
    if (!$options instanceof EventImportOptions) {
        return false;
    }
    $this->connector->setBaseUrl($options->getApiBaseUrl())->setApiKey($options->getApiKey());
    $this->connector->setMaxApiCallsPerRun($options->getMaxApiCalls());
    return $this->connector->isConfigured();
}
```

The base URL must use HTTPS or HTTP; HTTP logs a warning. A missing scheme is replaced by `https://`.

Collections that keep state should reset it in `startNewRun()` and call the parent method: the scheduler runs several
imports in one process with the same service instances.

## Paginated lists

Never treat an invalid page as the end of a list. If a complete import misses records because a page failed, the
missing records would be deleted. Throw an `ApiUnreachableException` instead:

* [EventApiConnector::fetchList()](../Examples/example_events/Classes/DataCollection/EventApiConnector.php)
  follows `next` links, accepts only links to the same endpoint and stops after a maximum number of pages.
* [DiscoveryApiConnector::search()](../Examples/example_publications/Classes/DataCollection/DiscoveryApiConnector.php)
  uses `offset` and `limit` and fails if a page is empty before the announced total is reached.

## Loading details only for changed records

Many APIs return a short list and require one request per record for the details. The
[event example](../Examples/example_events/Classes/DataCollection/EventApiCollection.php) avoids detail requests for
unchanged records:

1. Add every list item with `$dataFullyLoaded = false`. Return `false` from `tryFetchRemainingDataForModel()`
   during this phase.
2. `addRows()` compares the hash of each list item with the `data_hash` of its target record and marks unchanged
   rows as skipped. The list item should therefore contain a modification date or version.
3. Load the details for the remaining rows:

   ```php
   foreach ($this->importRecordWriter->findRowsMissingDetails($context) as $model) {
       if (!$this->tryFetchRemainingDataForModel($context, $model, $newRows)) {
           break;
       }
       $loadedRows[] = $model;
   }
   $this->importRecordWriter->persistAdditionalImportData($context, $loadedRows, $newRows);
   ```

4. In `tryFetchRemainingDataForModel()` merge the details into the row. `updateImportRecord()` keeps the hash of
   the list item, so an unchanged list item skips the detail request in the next run:

   ```php
   $transformer->updateImportRecord($model, array_merge($listItem, $details));
   $model->setDataFullyLoaded(true);
   $this->postProcessAfterModelAdded($context, $model, $newRows);
   ```

If a detail request returns 404, the record was removed in the meantime. Finish the row without importing it:

```php
$model->setDataFullyLoaded(true);
$model->setDataProcessed(true);
$model->setFilesProcessed(true);
$model->setIsInvalidated(true);
```

Tables whose list items are complete set `apiListItemContainsAllData` in the TCA and are added with
`$dataFullyLoaded = true`.

## Request budget and continued runs

Set a request budget with `setMaxApiCallsPerRun()`. When it is used up, the connector throws
`ApiLimitReachedException`. Catch it, stop loading details and return. The run is not complete, so nothing is
written yet. With `supportsContinuedImport() === true`, the next run continues: `collectRawData()` is called with
`isStartOfNewImport() === false` and loads the details of the remaining rows. Once all rows are complete, the run
processes them. The [test](../Tests/Functional/Examples/EventApiImportTest.php) verifies that every detail is
requested exactly once.

## Languages

Request translated tables once per language and add the language UID as an internal field:

```php
foreach (['en' => 0, 'de' => 1] as $languageCode => $languageUid) {
    foreach ($this->connector->fetchList('events', $languageCode) as $item) {
        $item['_language_id'] = $languageUid;
        $item['_language_code'] = $languageCode;
        $this->addImportRecordModel($context, $item, $transformer, false, $rows);
    }
}
```

The default language must come first. Map `_language_id` to the language column (see
[Translations](Configuration.md#translations)).

## Trees and child records

[UnitTreeCollection](../Examples/example_organizations/Classes/DataCollection/UnitTreeCollection.php) walks a
nested export recursively:

* Each node becomes a raw row. The collection stores the ID of the parent in `parentId` and removes the children
  from the node, so that a change further down does not change the parent's hash.
* `parentId` is mapped to a reference column of the same table. Root nodes are processed first.
* Contact points nested in a unit are split off with `childRecordTypes` and imported into their own table.

## Data transformers

A data transformer turns a source record into a raw row. It is created per run and table by the
`DataTransformerFactory`; configure the class in the TCA option `dataTransformerClass`. Extend
`AbstractDataTransformer` and override:

| Method | Use it to |
|---|---|
| `preProcessRawData(array $importData): ?array` | Derive fields, flatten structures, create IDs, drop records (`return null`). Runs before the row is hashed. Call the parent at the end. |
| `postProcessConvertedData(ImportRecordModel $model, array $data): array` | Change the final column values before they are written. |
| `getPriority(?array $importData): int` | Change the processing order of single records. |
| `postProcessAfterModelAdded(ImportRecordModel $model)` | React after the row has been created. |

Examples:

* [ContactDataTransformer](../Examples/example_organizations/Classes/DataTransformer/ContactDataTransformer.php)
  derives an ID for child records without one.
* [PublicationDataTransformer](../Examples/example_publications/Classes/DataTransformer/PublicationDataTransformer.php)
  derives a year and a link from free text, drops suppressed records and implements
  `HasLastUpdateFieldDataTransformerInterface`.

### Skipping by modification date

Implement `HasLastUpdateFieldDataTransformerInterface` and return a column that stores the modification time of
the source record as Unix timestamp. A row is then skipped if its hash is unchanged **or** its modification time is
not newer than the stored one. Map the column to an internal field that contains the timestamp:

```php
$importData['_modified'] = (int)strtotime((string)($importData['lastModified'] ?? ''));
```

```php
'source_modified' => [
    'config' => ['type' => 'datetime'],
    'publication_import' => ['field' => '_modified'],
],
```

## Service configuration

Collections and connectors hold state of one run (counters, flags). Do not share them between runs:

```yaml
services:
  Vendor\MyExtension\DataCollection\EventApiConnector:
    shared: false

  Vendor\MyExtension\DataCollection\EventApiCollection:
    shared: false
    public: true
```

Exclude your options classes (they are created with `new`) and data transformers (created by the factory) from
autowiring.
