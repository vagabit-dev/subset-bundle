# Include tables without Doctrine entities

Doctrine entities cover the tables used by your application's object model. A database may also contain tables with no entity, such as migration history, integration metadata, or old application tables. These are called **unmapped tables**. Choose them explicitly when you need their rows in an export.

## Choose rows from one table

Add table selections under `tables`. A plain table name selects every row:

```yaml
dumps:
    support_data:
        tables:
            - doctrine_migration_versions
```

Use a mapping to select by primary-key `ids`, `ids_file`, raw SQL `where`, a row `limit`, or foreign-key `linked` matching. You can combine these options:

```yaml
dumps:
    support_data:
        tables:
            - table: settings
              ids: [{ scope: shop, name: locale }]
              ids_file: '%kernel.project_dir%/var/setting-ids.csv'
            - table: audit_trail
              where: "created_at > '2024-01-01'"
              limit: 1000
            - table: legacy_order_flags
              linked: [purchase_orders]
```

Table IDs are scalar values for a single-column primary key, or maps for a composite key. ID values from `ids` and `ids_file` are combined. A `where`, `limit`, or `linked` option then narrows those IDs; without IDs, those options select from the table. An entry with no selection options selects the entire table.

`where` is a raw SQL condition for the selected table. Use only a fixed, trusted condition in application configuration—never insert user input. `linked: true` checks all foreign keys on the table; a list checks only foreign keys pointing to the named tables. A row is included when one of the chosen foreign-key values points to a record already in the subset. Linked selection does not recursively add the row's other referenced records.

## Include every unmapped table

To automatically include all database tables that have no Doctrine mapping, enable `include_unmapped_tables`. Empty tables contribute no rows.

```yaml
vagabit_subset:
    options:
        include_unmapped_tables: true
        unmapped_tables_exclude:
            - messenger_messages
```

Set these options globally or under one dump. The exclusion list applies only to automatic inclusion; an explicitly listed table is included even if its name appears in the exclusion list. The database schema filter is respected, and entity and many-to-many join tables are not treated as unmapped.

## Important behavior

- Table names must exist and must not be mapped by Doctrine. A `linked` filter must match a foreign key, and IDs require a primary key.
- Unmapped rows are exported as-is. Entity anonymization rules do not change them, and a linked row does not cause its other foreign-key targets to be added.
- Rows selected by whole-table or `where` rules can point outside the subset. The bundle reports this in graph warnings; linked selection only includes rows connected to records already selected.
- Rows from tables without primary keys are identified by their values. Identical duplicate rows are treated as one record.
- `max_records` also counts these rows. Large table selections use memory while the graph is collected; use a limit or an exclusion where possible.

For unmapped columns on a table that *does* have an entity, see `dump_unmapped_columns` in the [configuration reference](reference.md#global-configuration).