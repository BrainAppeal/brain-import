# Example: publications from a discovery API

Imports the documents of a saved search from a (fictional) library discovery API. The documents are deeply
nested:

```json
{"pnx": {"control": {"recordid": ["ex-1001"], "suppressed": ["false"]},
         "display": {"title": ["…"], "type": ["book"], "creationdate": ["c2019"], "publisher": ["…"]},
         "links": {"linktorsrc": ["$$Uhttps://…$$DOnline access"]}},
 "delivery": {"cover": "ex-1001.png"},
 "lastModified": "2026-10-01T08:00:00+00:00"}
```

What it shows:

* **Offset pagination** that detects incomplete results:
  [DiscoveryApiConnector](Classes/DataCollection/DiscoveryApiConnector.php)
* **Nested source paths** in the TCA: `'field' => ['pnx', 'display', 'title', 0]`
* **Custom data transformer** for values that need code (year from free text, URL from a link string) and for
  dropping suppressed records: [PublicationDataTransformer](Classes/DataTransformer/PublicationDataTransformer.php)
* **Skipping by modification date** with `HasLastUpdateFieldDataTransformerInterface`
* **Value map** for the resource type
* **Files:** local cover images are copied into FAL and referenced from the record; the title becomes the
  alternative text

Tests: [PublicationImportTest](../../Tests/Functional/Examples/PublicationImportTest.php) with the API responses in
[Tests/Functional/Fixtures/DiscoveryApi](../../Tests/Functional/Fixtures/DiscoveryApi)
