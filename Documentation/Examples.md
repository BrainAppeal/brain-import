# Examples

The directory [`Examples/`](../Examples) contains four small TYPO3 extensions. They are loaded by the functional
tests in [`Tests/Functional/Examples/`](../Tests/Functional/Examples), which also show how to run them. The tests
replace HTTP requests with local JSON files ([JsonFixtureApi](../Tests/Functional/Support/JsonFixtureApi.php)).
All data is synthetic.

| | [books](../Examples/example_books) | [events](../Examples/example_events) | [organizations](../Examples/example_organizations) | [publications](../Examples/example_publications) |
|---|:---:|:---:|:---:|:---:|
| Source | JSON file | REST API | JSON export | Search API |
| Pagination | | `next` links | | offset |
| Integer / string IDs | integer | integer | string | string |
| Several imports in one installation | ✓ | | | |
| Several sources in one table (`targetImportSourceField`) | ✓ | | | |
| Resumable run (chunk size) | ✓ | | | |
| Resumable run (request budget) | | ✓ | | |
| Detail requests only for changed records | | ✓ | | |
| Translations | | ✓ | | |
| MM relation | | ✓ | | |
| Reference to the same table (tree) | | | ✓ | |
| Inline child records (`childRecordTypes`) | | | ✓ | |
| Value map (`mapValues`) | | | ✓ | ✓ |
| Nested source paths | | | | ✓ |
| Custom data transformer | | | ✓ | ✓ |
| Skip by modification date | | | | ✓ |
| Normalizers | | `datetime_to_tstamp`, `html_for_rte` | | |
| Slugs | | | ✓ | |
| Files (FAL) | | | | ✓ |
| Deletion of missing records | ✓ | | ✓ | |
| Console command | | ✓ | | |
| Event listener | | ✓ | | |

## Where the examples come from

The patterns are taken from production importers that use the same core:

* **events** follows an event management connector: a paginated JSON-LD API, one request per language, detail
  requests only for changed list items and an API request budget.
* **organizations** follows a university directory: a nested organization tree delivered in one export, with
  contact points nested in each unit.
* **publications** follows a library discovery connector: deeply nested search documents that are flattened
  before they are mapped.

## Adapting an example

1. Copy the example directory into your project and rename the extension key, namespace, table names, TCA key
   and import definition.
2. Replace the source access in the data collection (and connector).
3. Adapt the target table and the field mapping in the TCA.
4. Copy the matching test, replace the fixtures with anonymized samples of your source and adapt the
   expectations.
