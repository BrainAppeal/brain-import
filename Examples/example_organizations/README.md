# Example: organization tree from a nested export

Imports organization units and their contact points from one nested JSON file:

```json
{"id": "U-1", "name": "Example University", "kind": "UNI",
 "contacts": [{"code": "info", "title": "Information desk", "room": "…", "email": "…"}],
 "children": [{"id": "U-10", "name": "Faculty of Science", "kind": "FAC", "contacts": [], "children": []}]}
```

What it shows:

* **Flattening a tree:** [UnitTreeCollection](Classes/DataCollection/UnitTreeCollection.php) stores one raw row per
  unit with the ID of its parent and removes the children from the parent's data
* **Reference to the same table:** `parent` is resolved after all units have been written
* **Inline child records** with `childRecordTypes`: contact points become rows of their own table, linked to their
  unit, and the relation count of the unit is updated
* **Derived IDs** for child records without an ID:
  [ContactDataTransformer](Classes/DataTransformer/ContactDataTransformer.php)
* **String IDs** such as `U-10`
* **Value map:** `mapValues` translates the unit codes of the source system
* **Optional fields:** `is_optional`
* **Slugs** generated after the import
* **Changed source:** `getDataSourceLastModified()` returns the modification time of the export
* **Deletion** of units and contact points missing in a complete, forced run

Tests: [OrganizationTreeImportTest](../../Tests/Functional/Examples/OrganizationTreeImportTest.php)
