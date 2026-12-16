# Example: books from a JSON file

The smallest possible import. Walk through it in the [getting started guide](../../Documentation/GettingStarted.md).

| File | Content |
|---|---|
| [Configuration/Services.yaml](Configuration/Services.yaml) | Two import definitions, `books` and `archive`, each with its own tables |
| [ext_tables.sql](ext_tables.sql) | Target tables, run tables and raw row tables |
| [Configuration/TCA](Configuration/TCA) | Field mapping with `referenceUid`, `targetImportSourceField` and `deleteMissing` |
| [Classes/BookCollection.php](Classes/BookCollection.php) | Reads the JSON file |
| [Classes/BookImportOptions.php](Classes/BookImportOptions.php) | Options with resumable runs |
| [Resources/Private/Data](Resources/Private/Data) | Source data |

Tests: [BookImportTest](../../Tests/Functional/Examples/BookImportTest.php)
