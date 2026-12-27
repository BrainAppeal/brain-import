# Events

Brain Import dispatches PSR-14 events for every step of a run. All imports of an installation dispatch the same
events. **Always filter by the import definition first**, and by the group if your definition has several.

```php
use BrainAppeal\BrainImport\Event\ImportFinishEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;

#[AsEventListener(identifier: 'my-extension/events-imported', after: 'brain-import/import/finish')]
final class EventsImported
{
    public function __invoke(ImportFinishEvent $event): void
    {
        $context = $event->getContext();
        if ($context->definition->id !== 'events' || $context->getImportSource() !== 'events') {
            return;
        }
        // Your post-processing for this import
    }
}
```

The [event example](../Examples/example_events/Classes/EventListener/RememberLastImportListener.php) stores the
time of the last finished run in the TYPO3 registry.

## Lifecycle

| Event | When | Available data |
|---|---|---|
| `BeforeImportStartedEvent` | Before the run is looked up or created | Context with definition and options. The run (`getImportEntry()`) is not available yet. |
| `AfterDataCollectionCompletedEvent` | All raw rows of the run are complete | Context with run |
| `RecordInsertedEvent`, `RecordUpdatedEvent` | A target record was written | Table, UID, `getImportRecordModel()` with source and target data, context |
| `PostProcessBatchEvent` | After each batch of records | `getProcessingResult()`, e.g. the rows that need file processing |
| `AfterRecordsWrittenEvent` | All records of this call are written and references resolved | `getTargetUidMapping()` with created and updated UIDs per table, errors via the context |
| `ImportRunCompletedEvent` | End of every call, also of unfinished runs | Run counters, `isImportFinished()` |
| `ImportFinishEvent` | The run has processed all rows | Run counters, `getDeletedRowCount()` after the built-in listener |
| `RecordDeletedEvent` | A record missing in the source was deleted, or a translation or inline child record of it | Table, UID, context |

A call that stops at the chunk size or at the request budget dispatches `ImportRunCompletedEvent`, but no
`ImportFinishEvent`. A run stopped with `StopImportException` (e.g. "no data has changed") does not reach the
finish events at all.

Records are written with plain SQL. `RecordInsertedEvent` and `RecordUpdatedEvent` replace the DataHandler hooks
you might know from other extensions.

## Accessing the context

Every event provides `getContext()`:

| Member | Content |
|---|---|
| `$context->definition` | `ImportDefinition` with `id`, `tcaKey`, `entryTable`, `rowTable`, `groups` |
| `$context->options` | Your options object, e.g. `getPid()`, `isCompleteUpdate()`, `getTargetImportSource()` |
| `getImportSource()` | The import group of this run |
| `getImportEntry()`, `getImportId()` | The run (not available in `BeforeImportStartedEvent`) |
| `getTargetRecordMapping()` | Mapping of external IDs to UIDs, created and updated records |
| `getErrorsByTable()` | Errors while writing records |

## Built-in listeners

| Identifier | Event | Purpose |
|---|---|---|
| `brain-import/before-start/check-consistency` | `BeforeImportStartedEvent` | Checks the FAL target folder and the file references of tables with files. Inconsistencies enable `forceUpdate` for this run. |
| `brain-import/post-processing/files` | `PostProcessBatchEvent` | Copies or downloads files and writes file references. |
| `brain-import/post-transform/record-slugs` | `AfterRecordsWrittenEvent` | Fills `slug` columns of created and updated records (of all records with `forceUpdate`). |
| `brain-import/post-transform/clear-cache` | `AfterRecordsWrittenEvent` | Flushes the cache tag `getCachePrefix()` and the record cache tags of the written records. |
| `brain-import/post-transform/log-problems` | `AfterRecordsWrittenEvent` | Logs cropped values. |
| `brain-import/import/finish` | `ImportFinishEvent` | Deletes records missing in the source and their file references, removes old raw rows and cleans up files. |
| `brain-import/exclude-from-reference-index` | `IsTableExcludedFromReferenceIndexEvent` | Excludes the storage tables and all imported tables from the reference index. |

Use `before` and `after` with these identifiers to order your listeners. Example: run code after the obsolete
records have been deleted with `after: 'brain-import/import/finish'`.
