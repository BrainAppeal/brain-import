# Operations

* [Scheduling](#scheduling)
* [Runs, limits and locking](#runs-limits-and-locking)
* [Change detection](#change-detection)
* [Deleting records missing in the source](#deleting-records-missing-in-the-source)
* [Retention of runs and raw rows](#retention-of-runs-and-raw-rows)
* [Files](#files)
* [Caches and reference index](#caches-and-reference-index)
* [Development caches](#development-caches)
* [Troubleshooting](#troubleshooting)
* [Known limitations](#known-limitations)

## Scheduling

Run the import command of your extension from cron or with the scheduler task "Execute console commands":

```bash
vendor/bin/typo3 example-events:import 12                     # one chunk, continue an unfinished run
vendor/bin/typo3 example-events:import 12 --complete          # everything in one run
vendor/bin/typo3 example-events:import 12 --complete --force-update   # full synchronisation including deletion
vendor/bin/typo3 example-events:import 12 --stop-previous     # after a crashed run
vendor/bin/typo3 example-events:import 12 -v                  # with statistics
```

A typical setup runs a resumable import every few minutes and a complete, forced synchronisation at night.

## Runs, limits and locking

Every call of `Importer::run()` belongs to a run, stored in the run table of the definition per storage page and
import group.

* **New or continued run.** If `supportsContinuedImport()` returns `true` and an unfinished run exists, the call
  continues it. Otherwise, or with `forceUpdate`, a new run is started.
* **Chunk size.** `chunkSize` limits the rows per call; collected rows count against it. `completeUpdate` removes
  the limit. A run needs as many calls as necessary to process all rows.
* **Request budget.** Collections can limit their API requests. An incomplete collection is continued by the next
  call before anything is written.
* **Locking.** A run is marked as running while a call works on it. A second call for the same storage page and
  group fails with `ImportAlreadyRunningException`. A lock older than one day is ignored. After a crash, start the
  next call with `stopPrevious` (`--stop-previous`), but check the run first.
* **Nested runs.** Starting an import from inside another import (e.g. in an event listener) is rejected.
* **Changed source.** If `getDataSourceLastModified()` reports a newer source than the one of the unfinished run, the
  run is closed and a new one starts.

## Change detection

When raw rows are stored, each row is compared with its target record (same storage page, external ID, language
and source value):

* Equal `data_hash` → the row is skipped.
* With `HasLastUpdateFieldDataTransformerInterface`: a modification time that is not newer than the stored one →
  the row is skipped.
* Otherwise the record is transformed. Only columns whose value has changed are updated. If only the hash differs,
  only the hash is written.

The hash covers the raw data as stored, including internal fields added by your collection. Keep these fields
stable (e.g. relative paths, no timestamps of the import itself). `forceUpdate` disables change detection.

## Deleting records missing in the source

A missing record is only a deletion signal if the source delivered a **complete** data set. Brain Import deletes
records of a table only if all of these conditions are met:

* The TCA of the table sets `deleteMissing => true`. The table has no language field and uses its own external ID
  column (`referenceUid` is not `uid`).
* The run uses `completeUpdate`, is finished and has neither skipped rows nor errors. In practice this means a
  complete run with `forceUpdate`.
* The run has raw rows for this table, and all of them were processed and mapped to a record.

Only records on the storage page of the run with a non-empty external ID are deleted, so manual records (external
ID empty or `0`) survive. With `targetImportSourceField`, only records of the current source are deleted. The
records are removed with an SQL `DELETE`; `RecordDeletedEvent` is dispatched for each.

Do **not** enable `deleteMissing` for delta APIs, for tables that mix sources without a source field, for tables
with manually assigned external IDs, or if the collection cannot detect an incomplete source (see
[Paginated lists](DataCollection.md#paginated-lists)). MM rows and file references of deleted records are not
removed, and relation counts of inline parents are not updated.

## Retention of runs and raw rows

After a finished run, the raw rows of all older finished runs of the same group and storage page are deleted.
The run table keeps the five most recent older runs. Raw data of finished rows is cleared unless the run uses
`debug`.

## Files

* Set `importTargetResourceIdentifier` (e.g. `1:/imports/events/`). The folder is created if it does not exist.
* File references are written with the DataHandler and need a backend user. The console command initializes the
  CLI user; in your own code call `Bootstrap::initializeBackendUser(CommandLineUserAuthentication::class)` first.
* The same URI or local path is stored only once per run.
* A failed download keeps an existing file unless the source answered 404. HTTP 429 is retried up to three times.
* Before each run, the file references of tables with files are checked. Inconsistencies force a full update.

## Caches and reference index

After records have been written, the cache tag returned by `getCachePrefix()` and the record cache tags of the
written records are flushed in the `pages` cache group. Record tags are `<table>_<uid>` with `_domain_model`
removed from the table name. Add these tags to your
frontend output to invalidate it.

The storage tables and all tables with an import configuration are excluded from the reference index.

## Development caches

In the `Development` context, API responses and media files can be stored locally to avoid repeated requests:

* **API responses:** enable the cache of your connector, for example in `canProvide()`:

  ```php
  $this->connector->configureDevelopmentCache(
      $options->getDevelopmentLocalCacheAgeInDays(),
      $options->getRelativeLocalCachePath(), // e.g. 'my-extension-api'
  );
  ```

  Responses are stored in `var/transient/<path>/` and reused until they are older than the given number of days.
  Pass `true` as third argument to only replay stored responses and fail on a cache miss. Return the path from
  `getRelativeLocalCachePath()` in your options to show it in the command summary.
* **Media files:** set the environment variable `BRAIN_IMPORT_MEDIA_CACHE_MODE=record` to store downloaded files
  in `var/transient/brain-import/media/`, or `replay` to use only stored files and fail on a cache miss.

Both caches are inactive outside the `Development` context.

## Troubleshooting

| Symptom | Cause and solution |
|---|---|
| `The import source … either does not exist, is not readable or is not configured correctly` | `canProvide()` returned `false`. Check the configuration of the source. |
| `ImportAlreadyRunningException` | Another call works on the same run, or a previous call crashed. Check the run table, then use `--stop-previous`. |
| `UnchangedRowDetectionFailedException` | The comparison of raw rows and target records failed, often because of different collations of `data_hash`. Align the column definitions. |
| `Duplicate import group` / `Mismatched import definition` | A group is used in two definitions, or the `importGroupKey` of a table is not part of its definition. |
| Nothing is written, the run stays open | The collection is incomplete (request budget) or the chunk size was used up by collecting. Run the import again. |
| Records are written again on every run | The hash changes, e.g. because a collected field contains a timestamp or a random value. |
| References are `0` | The referenced record does not exist or has a different external ID. See the log, and `brain-import:show-configuration <table> <field>`. |

Brain Import logs with the PSR-3 logger of TYPO3 (channel: class name). Configure a log writer for
`BrainAppeal\BrainImport` to see warnings about references and cropped values.

## Known limitations

* MySQL or MariaDB is required for change detection, reference updates and deletion.
* Automatic deletion is not available for translated tables.
* Deletion requires a complete run without skipped rows.
* MM rows and file references of deleted records are not removed. Relation counts of inline parents are not
  updated after deletion.
* File downloads do not use the HTTP settings of the TYPO3 installation (proxy, custom handlers).
* `iso_date_to_datetime` converts to the time zone `Europe/Berlin`.
