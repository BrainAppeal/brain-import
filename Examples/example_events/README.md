# Example: events from a paginated REST API

Imports events with translations and categories from a (fictional) JSON API.

```
GET /api/categories?page=1          → {"items": [{"id": 1, "title": "Workshop"}], "next": null}
GET /api/events?page=1   (en, de)   → {"items": [{"id": 101, "title": "…", "modified": "…"}], "next": "/api/events?page=2"}
GET /api/events/101      (en, de)   → {"id": 101, "title": "…", "teaser": "…", "description": "…", "startDate": "…", "categories": [1]}
```

What it shows:

* **API connector** with API key header and TYPO3's Guzzle client:
  [EventApiConnector](Classes/DataCollection/EventApiConnector.php)
* **Pagination** with `next` links that fails on invalid pages instead of returning a shortened list
* **Detail requests only for changed records:** list items are stored first, unchanged ones are skipped by their
  hash, then details are loaded for the rest: [EventApiCollection](Classes/DataCollection/EventApiCollection.php)
* **Request budget:** `maxApiCalls` stops loading details; the next run continues
* **Translations:** one list request per language, `sys_language_uid` mapped from `_language_id`, `l10n_parent`
  set by the importer
* **MM relation** to categories, resolved by their external ID
* **Tables and endpoints from the TCA:** `apiEndpoint` and `apiListItemContainsAllData`
* **Console command** based on `AbstractImportCommand`: [ImportEventsCommand](Classes/Command/ImportEventsCommand.php)
* **Event listener** filtered by the import definition:
  [RememberLastImportListener](Classes/EventListener/RememberLastImportListener.php)
* **Extension configuration** for URL, key and limits: [ext_conf_template.txt](ext_conf_template.txt)

```bash
vendor/bin/typo3 example-events:import <storage pid> [--complete] [--force-update] [--limit=N] [--max-api-calls=N]
```

Tests: [EventApiImportTest](../../Tests/Functional/Examples/EventApiImportTest.php) with the API responses in
[Tests/Functional/Fixtures/EventApi](../../Tests/Functional/Fixtures/EventApi)
