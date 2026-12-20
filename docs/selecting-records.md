# Select records

Every dump starts with records you choose directly. These starting records are called **seeds**. The bundle can then include records connected to them; see [related records](related-records.md).

## Choose an entity

An entity is a PHP class Doctrine maps to a database table. Add the class name under `entities`. With no other selection rule, the bundle starts from all records of that class:

```yaml
vagabit_subset:
    output_dir: '%kernel.project_dir%/var/subsets'
    dumps:
        countries:
            entities:
                - App\Entity\Country
```

## Select by ID

Use `ids` when you know exactly which records you need. A single-column identifier takes a scalar value:

```yaml
entities:
    - class: App\Entity\PurchaseOrder
      ids: [42, 43]
```

For a **composite identifier** (a record identified by more than one field), use a map for each record:

```yaml
entities:
    - class: App\Entity\LocalizedMessage
      ids:
          - { locale: en, messageKey: welcome }
```

The field names must be the entity's identifier fields. `ids` can be combined with `ids_file` and a selector; their IDs are joined together.

## Read IDs from a file

Use `ids_file` for a list that is too long to keep in configuration. Supported files are plain text (one ID per line), JSON with a top-level array, or CSV with a header row. A one-column CSV gives scalar IDs; multiple columns can describe a composite ID. Blank lines and `#` comments are ignored.

```yaml
entities:
    - class: App\Entity\PurchaseOrder
      ids_file: '%kernel.project_dir%/var/orders.txt'
```

Example `orders.txt`:

```text
# Orders selected by the support team
1001 # first order
1002
```

The trailing comment is removed only when it follows whitespace, so a `#` inside an ID remains part of the ID.

## Filter or limit records

`where` uses Doctrine repository criteria: use mapped entity field names and values, not SQL. `limit` sets the maximum number of matching seed records. When a limit is used, the seed query is ordered by identifier so repeated runs choose the same records.

```yaml
entities:
    - class: App\Entity\PurchaseOrder
      where:
          status: paid
      limit: 25
```

These filters choose seed records only. A record included because another selected record refers to it is not filtered by this `where` or `limit`.

## Use an application-specific selector

For selection rules that do not fit IDs or repository criteria, implement `Vagabit\SubsetBundle\Selection\IdSelectorInterface`. Its `selectIds()` method receives the entity manager, class name, and `selector_options`; it returns scalar IDs or composite identifier maps. Register it as a service, or use a selector class with a no-argument constructor.

```yaml
entities:
    - class: App\Entity\PurchaseOrder
      selector: App\Dump\RecentOrderSelector
      selector_options:
          status: paid
```

IDs returned by the selector are combined with IDs from `ids` and `ids_file`.

## Make a one-time selection from the command line

Use `--entity` and `--ids` to export without adding a named dump. IDs are separated by commas:

```bash
bin/console vagabit:subset:dump --entity='App\Entity\User' --ids=42,43
```

For composite IDs, separate identifier fields with semicolons and records with commas:

```bash
bin/console vagabit:subset:dump --entity='App\Entity\OrderLine' --ids='order=1;line=2,order=1;line=3'
```

With no dump name, these options create a one-time `adhoc` dump using global settings. With one named dump, they replace that dump's entity selections for the command while keeping its other settings. `--ids` requires `--entity`; `--entity` cannot be used with multiple dump names.

Next: [include records connected to your selection](related-records.md).