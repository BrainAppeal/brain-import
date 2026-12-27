# Migrating from an embedded copy

Brain Import was extracted from importers that were copied into several extensions (`Classes/Import` with the
extension's own namespace). This guide replaces such a copy with the shared package. Plan the migration per
extension and test it with a copy of the production database and file storage.

## What changes

| Before | After |
|---|---|
| Classes under `Vendor\MyExtension\Import\…` | `BrainAppeal\BrainImport\…`, same class names below the namespace |
| Fixed table names `TABLE_IMPORT`, `TABLE_IMPORT_ROW` | Tables from the `ImportDefinition` of the extension |
| TCA key constant `ImportTableConfigurationModel::TCA_IMPORT_KEY` | `tcaKey` of the definition; keep the old value |
| Static `ImportTableConfigurationProvider::getImportGroupKeyForTable()` | Same method on the injected provider |
| `$importer->stopImportEntriesMarkedAsRunning($pid)` before `run()` | Option `stopPrevious`, handled by `run()` |
| Data collection methods without context (older copies) | `canProvide(ImportContext $context)`, `collectRawData(ImportContext $context)`, `tryFetchRemainingDataForModel(ImportContext $context, …)` |
| Extension specific listener identifiers | `brain-import/…` identifiers, see [Events](Events.md) |
| Events without import information | All events provide `getContext()` with the definition |
| Environment variable for the media cache | `BRAIN_IMPORT_MEDIA_CACHE_MODE`, directory `var/transient/brain-import/media` |
| Setting `allowed_file_hosts` of the extension | Same setting of `brain_import`; copy the value |
| Lock per import source of the extension | Same lock, handled by `run()` with its own name. The old and the new importer do not lock each other. |
| Logging a failed change detection | `UnchangedRowDetectionFailedException` stops the run |

## Steps

1. **Require the package** and keep the existing tables. Run and raw row tables, TCA key and import group stay the
   same, so running and finished runs, raw rows and target records remain valid.
2. **Register the definition** with the existing table names, TCA key and group(s).
3. **Replace the namespace** of the embedded classes in your code, `Configuration/Services.yaml` and TCA
   (`dataTransformerClass`). Remove the embedded copy only after the tests pass.
4. **Adapt the data collection** to the methods with `ImportContext`. Read options from `$context->options`.
5. **Adapt event listeners** to the new event classes. Filter every listener by `$context->definition->id`. Update
   `before`/`after` references to the new listener identifiers.
6. **Check the collations** of `data_hash` in the raw row table and in all target tables. A failing comparison now
   stops the run.
7. **Keep your command names and scheduler tasks.** Only the implementation behind them changes.
8. **Test** a first run, an unchanged run, a resumed run, a complete run with deletion, translations, MM relations,
   files and all listeners on a copy of the production data. Verify that listeners of other imports are not
   triggered.

## Behaviour to verify

* Deletion of missing records now requires `deleteMissing => true` in the TCA and a complete run without skipped
  rows. Tables without the option keep their records. If the embedded copy also deleted records in regular runs, add
  `completeList => true` to the main table and `deleteMissing => true` to its child tables.
* Mapping errors such as unknown normalizers were ignored before and now stop the import. Run
  `brain-import:show-configuration` first. List options that only your own code reads in `customOptions`.
* Several imports can run one after another in one PHP process. A nested run is rejected.
* Raw rows of older finished runs are deleted after each finished run; the run table keeps five older runs.
