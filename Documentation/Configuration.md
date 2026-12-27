# Configuration reference

* [Import definition](#import-definition)
* [Mapping outside of the TCA](#mapping-outside-of-the-tca)
* [Storage tables](#storage-tables)
* [Target tables](#target-tables)
* [TCA: table options](#tca-table-options)
* [TCA: field options](#tca-field-options)
* [Normalizers](#normalizers)
* [References, MM relations and child records](#references-mm-relations-and-child-records)
* [Translations](#translations)
* [Files](#files)
* [Import options](#import-options)
* [Console command](#console-command)
* [Inspecting and checking the configuration](#inspecting-and-checking-the-configuration)

## Import definition

An import definition connects import groups with two storage tables and a TCA key. Register it as a tagged service:

```yaml
services:
  my_extension.import_definition:
    class: BrainAppeal\BrainImport\Configuration\ImportDefinition
    arguments:
      $id: events            # unique name of the import
      $tcaKey: event_import  # key of the import configuration in the TCA
      $entryTable: tx_myextension_import
      $rowTable: tx_myextension_import_row
      $groups: [events]      # import groups using these tables
    tags: [brain_import.definition]
```

* `id`, `tcaKey` and the table names must match `^[a-z][a-z0-9_]{0,63}$`.
* The two tables must be different. At least one group is required.
* A group may only belong to one definition. Each target table belongs to the group named in its TCA.
* Use one definition per extension. Several groups of one extension may share the storage tables; each group gets
  its own runs.
* `customOptions` (optional) lists additional mapping options that are read by your own code, e.g.
  `$customOptions: [mySizeField]`. Other unknown options are [reported](#inspecting-and-checking-the-configuration).

## Mapping outside of the TCA

The mapping is read from the TCA by default. This is the recommended place: the TCA already describes relations,
languages and field types, and other extensions can change the mapping in `Configuration/TCA/Overrides`.

To keep the mapping elsewhere, implement `ImportMappingProviderInterface` and pass the service to the definition.
`$tcaKey` is `null` in this case:

```yaml
services:
  my_extension.import_definition:
    class: BrainAppeal\BrainImport\Configuration\ImportDefinition
    arguments:
      $id: events
      $tcaKey: null
      $entryTable: tx_myextension_import
      $rowTable: tx_myextension_import_row
      $groups: [events]
      $mappingProvider: '@Vendor\MyExtension\Import\EventMappingProvider'
    tags: [brain_import.definition]
```

```php
final readonly class EventMappingProvider implements ImportMappingProviderInterface
{
    public function getTableOptions(ImportDefinition $definition, string $table): array
    {
        return match ($table) {
            'tx_myextension_event' => ['importGroupKey' => 'events', 'referenceUid' => 'external_id'],
            default => [], // not a target of this import
        };
    }

    public function getFieldMappings(ImportDefinition $definition, string $table): array
    {
        return match ($table) {
            'tx_myextension_event' => ['external_id' => ['field' => 'id'], 'title' => ['field' => 'title']],
            default => [],
        };
    }
}
```

* The options are the same as in the TCA, see [table options](#tca-table-options) and
  [field options](#tca-field-options).
* The target table still needs a TCA. Relations (`foreign_table`, `MM`), languages and field types are read from it.
* Both methods are called often, also outside of imports. Return static or cached data.
* A target table can only belong to one definition, regardless of where the mapping is stored.

## Storage tables

Copy `tx_…_import` and `tx_…_import_row` from any example's `ext_tables.sql` and rename them. Keep the columns and
indexes. The run table stores one row per import run, the raw row table one row per source record, language and
run. Raw rows of finished runs are removed after the next successful run (see [Operations](Operations.md)).

## Target tables

A target table needs:

| Column | Purpose |
|---|---|
| External ID (e.g. `external_id`) | Stable ID of the source record, configured with `referenceUid`. Integer or string column. |
| `data_hash varchar(128)` | Hash of the raw data of the last import. Used to skip unchanged records. |
| `pid`, `crdate`, `tstamp` | Written by the importer. |
| `deleted` | Optional. Reset to `0` when an imported record is written. |

Add a unique or normal index on `pid`, the external ID and, if used, the source and language field. The importer
writes the records with plain SQL, not with the DataHandler. TYPO3 hooks for record changes are not triggered;
use the [events](Events.md) instead.

## TCA: table options

Set these options in the TCA of the target table, under the `tcaKey` of the definition:

```php
return [
    'ctrl' => [/* … */],
    'event_import' => [
        'importGroupKey' => 'events',
        'referenceUid' => 'external_id',
    ],
    'columns' => [/* … */],
];
```

| Option | Default | Description |
|---|---|---|
| `importGroupKey` | First part of the table name after `tx_` | Import group of the table. Must be one of the `groups` of the definition. |
| `referenceUid` | `uid` | Column of the external ID. Always set a separate column; `uid` writes the source ID into the TYPO3 UID. |
| `dataTransformerClass` | `DefaultDataTransformer` | Class implementing `ImportDataTransformerInterface`, usually extending `AbstractDataTransformer`. See [Data collections](DataCollection.md#data-transformers). |
| `priority` | `100` | Processing order (higher first). Tables referenced by other tables automatically get a higher priority. |
| `targetImportSourceField` | – | Column that stores the option `targetImportSource`. Allows several sources in one table. Change detection, mapping and deletion are limited to the current source. |
| `deleteMissing` | `false` | Remove records missing in a complete export. See [Operations](Operations.md#deleting-records-missing-in-the-source). |
| `completeList` | `false` | The collection adds a raw row for **every** source record of this table in every run, also for unchanged records. `deleteMissing` then also works in regular runs with skipped rows. See [Operations](Operations.md#deleting-records-missing-in-the-source). |
| `excludeFromUpdateFields` | `[]` | Columns that are written when a record is created, but never compared or updated afterwards, e.g. fields that editors may change. |
| `childRecordTypes` | – | Records nested in the source data that are imported into other tables. See [child records](#child-records). |
| `apiEndpoint` | – | Free value for your data collection, e.g. the API path of the table. Read it with `getImportConfiguration()->getApiEndpoint()`. |
| `apiListItemContainsAllData` | `false` | Free flag for your data collection: whether list items are complete records. Read it with `isApiListItemContainsAllData()`. |
| `importField` | – | Field that contains the record in a wrapped source record, used by `extractRecordFromImportData()`. |
| `listImportField` | – | Field that contains a list of records, used by `extractRecordListFromImportData()`. |

Custom options are allowed if they are listed in the `customOptions` of the definition. Read them in your code with `$transformer->getImportConfiguration()->get('myOption')`.

## TCA: field options

Every column with an entry under the TCA key is imported:

```php
'title' => [
    'label' => 'Title',
    'config' => ['type' => 'input', 'max' => 255],
    'event_import' => ['field' => 'title'],
],
```

| Option | Description |
|---|---|
| `field` | Source field. A string for a top-level field, or an array for a path into nested data: `['pnx', 'display', 'title', 0]`. Fields starting with `_` are internal fields added by your code. |
| `fallback_field` | Previous name of a renamed source field. Used if `field` (a string) does not exist in the record. |
| `is_optional` | Do not report a missing source field. The column is then not written. |
| `normalizer` | Normalizer for the value, see [normalizers](#normalizers). Default: derived from the database column type (`bool_as_int` for checkboxes). |
| `collection_normalizer` | Normalizer applied to the raw value before the raw row is stored (and hashed). The field must exist in every record. |
| `mapValues` | Map of source values to target values, e.g. `['UNI' => 1, 'FAC' => 2]`. Unknown values are kept. |
| `precision` | Number of decimals for the `decimal` normalizer. Default: `2`. |
| `strict_length` | Throw a `ValidationException` instead of cropping values that are longer than the column. |
| `foreign_match_field` | For references: column of the referenced table that contains the source value. Default: its `referenceUid`. |
| `reference_table` | For references: referenced table if it is not the `foreign_table` of the column. |
| `on_reference_not_found` | `set_empty_value` writes `0`/`null` instead of retrying the reference after the run. |
| `exclude_values` | For references: source values that mean "no reference", e.g. `['0', 'none']`. |
| `custom_process` | `files` imports the column as file reference, see [files](#files). |

Every value is trimmed. Strings longer than the column are cropped and logged. Four-byte UTF-8 characters are
removed from columns that do not use `utf8mb4`.

## Normalizers

| Key | Result |
|---|---|
| `int`, `integer` | Integer |
| `bigint` | Integer for big numbers |
| `bool`, `boolean`, `bool_as_int` | Boolean / `0` or `1` |
| `float`, `decimal` | Number; `decimal` uses `precision` |
| `string`, `varchar`, `text` | String |
| `datetime_to_tstamp` | Date string (ISO 8601 or anything `date_create()` accepts) to Unix timestamp |
| `iso_date_to_datetime` | ISO 8601 date to `Y-m-d H:i:s` (for `DATETIME` columns) |
| `html_for_rte` | Prepares HTML for the rich text editor: removes images and line breaks around block elements. It does **not** sanitize the HTML; render it with TYPO3's HTML sanitizer as usual. |
| `api_reference_to_id` | `"/api/events/42"` or `{"@id": "/api/events/42"}` to `42` |

The normalizers are fixed. Implement other conversions in a [data transformer](DataCollection.md#data-transformers).

## References, MM relations and child records

### References

A column with a `foreign_table` (select or group) is a reference. The source contains the external ID of the
referenced record. Brain Import looks it up in the `referenceUid` column of the referenced table:

```php
'organizer' => [
    'config' => ['type' => 'select', 'renderType' => 'selectSingle', 'foreign_table' => 'tx_myextension_organizer'],
    'event_import' => ['field' => 'organizerId'],
],
```

Referenced tables are processed first. References to records that are written later in the same run (for example
a parent unit in the same table) are resolved after all records have been written. Unresolved references are
logged.

### MM relations

Add `MM` to the column configuration. The source field contains a list of external IDs. The column itself stores
the number of relations. See the categories in the [event example](../Examples/example_events).

### Child records

Records nested in a parent record can be imported into their own table with `childRecordTypes`:

```php
'unit_import' => [
    'childRecordTypes' => [
        'tx_myextension_contact' => [
            'identifier' => 'contacts', // field with the nested records
            'isListType' => true,       // a list of records (false: a single record)
        ],
    ],
],
```

Each child record gets the field `_parent_<parent table>_id` with the external ID of the parent. Map it to the
reference column of the child table. If the parent table has an inline column pointing to this reference column,
the importer updates its relation count. Child records need their own stable external ID; derive it in a data
transformer if the source has none. See the [organization example](../Examples/example_organizations).

For list types, `isManyToMany: true` imports the nested records and stores the list of their IDs in the parent
record in the field `referenceFieldName` (and in `_mm_<identifier>_id`), ready for an MM column.

## Translations

Translated records are supported if the target table defines `languageField` and `transOrigPointerField`:

* Map the language column to the language UID in the source data, typically an internal field set by your
  collection: `'sys_language_uid' => [… 'event_import' => ['field' => '_language_id']]`.
* Translations use the same external ID as the default language record. The importer sets `l10n_parent`.
* Default language records are processed first.

If a default language record is [deleted](Operations.md#deleting-records-missing-in-the-source), its translations
are deleted as well. A translation that is only missing in one language is kept. See the [event example](../Examples/example_events).

## Files

File columns are imported after the records have been written:

```php
'cover' => [
    'config' => ['type' => 'file', 'maxitems' => 1, 'allowed' => 'common-image-types'],
    'publication_import' => [
        'field' => '_cover',
        'custom_process' => 'files',
        'is_local' => true,
        'alt_text_source_field' => 'title',
    ],
],
```

| Option | Description |
|---|---|
| `custom_process` | Must be `files`. |
| `field` | Source field with the URL or the local path of the file. |
| `is_local` | Copy local files (absolute path or relative to the project root) instead of downloading them. |
| `name_import_field` | Source field with the file name. |
| `timestamp_import_field`, `timestamp_normalizer` | Source field with the modification date of the file. A newer date replaces the file. |
| `alt_text_source_field` | Source field for the `alternative` text in the file metadata (translated records: in the file reference). |
| `file_meta_data_fields` | Map of `sys_file_metadata` columns to source fields. |
| `additional_fields` | Further source fields with files for the same column. |
| `force_processing` | Process the column even if the source field is empty (e.g. to remove an existing file). |

Set the option `importTargetResourceIdentifier` to the target folder, e.g. `1:/imports/events/`. File references
are written with the DataHandler and require a backend user (the console command initializes the CLI user).
Downloads use the HTTP settings of `$GLOBALS['TYPO3_CONF_VARS']['HTTP']`, e.g. the proxy.

Files are only downloaded from the server of the API and from servers with a public IP address. This prevents that a
URL in the source data is used to read from servers in the internal network. Add other internal file servers to the
extension setting `allowed_file_hosts` of `brain_import` (comma-separated host names):

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['brain_import']['allowed_file_hosts'] = 'media.intranet.example';
```

## Import options

Options describe a single run. Extend `AbstractImportOptions`:

```php
final class EventImportOptions extends AbstractImportOptions
{
    public function getCachePrefix(): string
    {
        return 'my_extension';
    }

    public function supportsContinuedImport(): bool
    {
        return true;
    }
}

$options = new EventImportOptions('events', ['importStoragePid' => 12, 'chunkSize' => 200]);
```

The first constructor argument is the import group. The configuration array is usually the extension
configuration. Every key with an empty value that is not listed in `$optionalExtensionConfigurationFields` is
rejected with an `ImportOptionsConfigurationException`.

| Key | Default | Description |
|---|---|---|
| `importStoragePid` | – | Storage page of the records. A console argument `pid` takes precedence. |
| `chunkSize` | `500` | Maximum number of rows per run. Collected rows count against the limit. `0` means unlimited. |
| `completeUpdate` | `false` | Process everything in one run (no limit). Required for deletion, except for tables with `completeList`. |
| `forceUpdate` | `false` | Ignore hashes and modification dates and write every record again. Always starts a new run. |
| `stopPrevious` | `false` | Reset the running flag of runs marked as running, e.g. after a crash. Does not stop a running process. |
| `targetImportSource` | – | Value for the `targetImportSourceField` of the target tables. |
| `importTargetResourceIdentifier` | – | FAL folder for imported files, e.g. `1:/imports/`. |
| `debug` | `false` | Keep the raw data of finished rows. |
| `enableStatistics` | `false` | Log memory usage and duration of every batch. Enabled by the command with `-v`. |
| `developmentLocalCacheAgeInDays` | `28` | Value for the development response cache of your connector, see [Operations](Operations.md#development-caches). |

Methods to override:

| Method | Default | Description |
|---|---|---|
| `getCachePrefix()` | abstract | Cache tag that is flushed after records have been written. |
| `supportsContinuedImport()` | `false` | Continue an unfinished run with the next call. Otherwise every call starts a new run. |
| `useDataHandlerForSlugUpdates()` | `true` | Write generated slugs with the DataHandler (requires a backend user) or directly. |
| `getRelativeLocalCachePath()` | `null` | Directory below `var/transient/` for the development response cache of your connector. |

## Console command

`AbstractImportCommand` provides the argument `pid` and the options `--force-update`, `--stop-previous` and
`--debug`. It checks the storage page, initializes the CLI backend user, runs the import and prints a summary.
Add further options (e.g. `--limit`, `--complete`) in `configure()` and create the options in
`initializeImportOptions()`:

```php
#[AsCommand(name: 'my-extension:import', description: 'Import events')]
final class ImportEventsCommand extends AbstractImportCommand
{
    public function __construct(EventApiCollection $dataCollection, Importer $importer, ExtensionConfiguration $extensionConfiguration, DataTransformerFactory $dataTransformerFactory)
    {
        parent::__construct($dataCollection, $importer, $extensionConfiguration, $dataTransformerFactory);
    }

    protected function configure(): void
    {
        parent::configure();
        $this->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of rows in this run')
            ->addOption('complete', 'c', InputOption::VALUE_NONE, 'Import everything in one run');
    }

    protected function initializeImportOptions(InputInterface $input): AbstractImportOptions
    {
        return new EventImportOptions($this->extensionConfiguration->get('my_extension'), $input);
    }
}
```

## Inspecting and checking the configuration

```bash
vendor/bin/typo3 brain-import:show-configuration                      # all groups and tables
vendor/bin/typo3 brain-import:show-configuration events               # one group or table
vendor/bin/typo3 brain-import:show-configuration tx_my_event title    # resolved configuration of one field
```

The command also checks the options of the selected tables. The same check runs at the start of every import:

| Level | Examples | Command | Import |
|---|---|---|---|
| Error | Unknown normalizer, missing `referenceUid` column, invalid `dataTransformerClass`, `deleteMissing => 1` | Shows all errors and returns `1` | Stops with an `ImportTcaConfigurationException` before anything is written |
| Warning | Unknown option (with a suggestion for typos), column missing in the database, unknown `custom_process` | Shows the warnings | Logs the warnings and continues |

Options set to `null` are treated as not set.
