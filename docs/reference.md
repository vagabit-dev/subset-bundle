# Configuration and command reference

This page lists the main YAML settings and console options. For explanations and examples, start with the [user guide](documentation.md) and follow its topic links.

## Global configuration

The root YAML key is `vagabit_subset`.

| Setting | Default | Purpose |
| --- | --- | --- |
| `output_dir` | none | Default directory for export files. Set this or a destination on each dump. |
| `config_dir` | `null` | Optional directory for profile and dump YAML files. Directory loading is disabled unless set. |
| `format` | `[sql]` | One format or a list of formats. Built in: `sql`, `csv`. |
| `csv_null_value` | `''` | Text to write for database `NULL` in CSV. |
| `options` | see below | Shared defaults, which an individual dump can override. |
| `anonymization` | empty | Global field rules and optional default strategy. |
| `anonymization_profiles` | empty | Named profiles for review and validation. |
| `incremental.enabled` | `true` | Enable the incremental feature. Ordinary dumps remain full unless a mode is requested. |
| `incremental.manifest_dir` | `%kernel.project_dir%/var/subset` | Directory for incremental manifest files. |
| `dumps` | empty | Named dump definitions. A configured dump needs entities, tables, automatic unmapped-table inclusion, or full mode. |

### Shared `options`

The following values can be set under the global `options` key and overridden under a dump's `options` key.

| Option | Default | Values and effect |
| --- | --- | --- |
| `header` | `simple` | SQL comment header: `none`, `simple`, or `rich`. |
| `deterministic_order` | `true` | Sort records by table and identifier for repeatable output. |
| `strict` | `false` | Refuse a profile-based export when profile validation reports issues. |
| `full` | `false` | Use a full-database workflow rather than a subset graph. |
| `disable_foreign_keys` | `true` | Ask the platform to disable foreign-key checks during SQL import. |
| `follow_many_to_many` | `both` | Follow many-to-many links from `both` sides, only the `owning` side, or `none`. Boolean aliases `true` and `false` mean `both` and `none`. |
| `max_records` | `null` | Optional positive maximum number of collected records, including join and unmapped rows. Collection fails if exceeded. |
| `reset_sequences` | `false` | Add supported sequence reset statements to SQL output. |
| `transaction` | `false` | Include transaction statements in the SQL dump. |
| `dump_unmapped_columns` | `true` | Include columns not mapped by Doctrine on mapped entity tables. These columns may have no anonymization rule. |
| `insert_batch_size` | `1` | Number of compatible rows grouped in a SQL insert. Oracle stays at one row; SQL Server batches are capped at 1000. |
| `autodiscovery` | `false` | Discover rows that point to selected rows through owning to-one relationships. |
| `autodiscovery_depth` | `1` | Maximum reverse-discovery depth; `null` means unlimited. |
| `autodiscovery_exclude` | `[]` | Entity classes not discovered in reverse, including their subclasses. |
| `include_unmapped_tables` | `false` | Add every eligible table without Doctrine mapping. |
| `unmapped_tables_exclude` | `[]` | Table names skipped during automatic unmapped-table inclusion. Explicit table selections still take precedence. |

### Named dumps

```yaml
vagabit_subset:
    output_dir: '%kernel.project_dir%/var/subsets'
    dumps:
        order_example:
            entity_manager: default
            format: [sql, csv]
            output_dir: '%kernel.project_dir%/var/order-export'
            entities:
                - class: App\Entity\PurchaseOrder
                  ids: [42]
                  ids_file: '%kernel.project_dir%/var/order-ids.txt'
                  where: { status: paid }
                  limit: 25
                  selector: App\Dump\RecentOrderSelector
                  selector_options: { status: paid }
                  referencing:
                      - class: App\Entity\OrderLine
                        follow_association: false
            tables:
                - doctrine_migration_versions
            options:
                follow_many_to_many: owning
            anonymization: gdpr
            incremental:
                default_mode: changes
```

`output_dir` and `output_file` cannot appear together in one dump. If no output destination is configured, an export fails. `format` can be one format or a list; `output_file` is only available with one selected format. `entity_manager` defaults to `default`.

An entity selection can be written as a class-name string or a map with a required `class` and optional `ids`, `ids_file`, `selector`, `selector_options`, `where`, `limit`, `referencing`, `change_detection`, and `version_field`. `where` uses Doctrine criteria and entity field names, not SQL. The entity `limit` applies to seed rows only. See [select records](selecting-records.md).

`change_detection` is `hash` by default, or `timestamp` / `both` with a mapped `version_field`. `referencing` accepts class-name strings or maps with `class`, optional `referenced` and `property` association paths, and `follow_association` (default `false`). See [related records](related-records.md) and [incremental dumps](incremental-dumps.md).

A dump may also set `output_file` instead of `output_dir`, `allow_plain: true` to permit an explicitly plain export, `anonymization_overrides` to change global or profile rules for that dump, and `incremental.default_mode` to `new`, `changes`, or `report`. Per-dump option values override matching global options. Anonymization may be a profile name, `none`, or a map containing `profile`, `secret`, `default_strategy`, and `entities`.

Table selections are described in [unmapped tables](unmapped-tables.md). They accept a table-name string or a map with `table`, `ids`, `ids_file`, raw SQL `where`, `limit`, and `linked` (a boolean or list of referenced table names).

### Anonymization settings

Rules can be set globally under `anonymization`, directly under a dump's `anonymization`, or in a named profile. Field rules support `fixed`, `field`, `template`, `null`, `hmac`, and `custom`. Profiles require a Doctrine `type` and exactly one of `strategy`, `keep: true`, or `rule: ~`. A dump can set `anonymization: profile_name`, `anonymization: none`, or a rule map; `anonymization_overrides` applies dump-specific field overrides. Plain exports require `allow_plain: true` or `--allow-plain`. See [anonymization and profile review](anonymization.md).

## Dump command

Command: `bin/console vagabit:subset:dump [dump ...] [options]`. With no dump name, it runs every configured dump. Important options:

| Option | Purpose |
| --- | --- |
| `--list` | List configured dumps without exporting. |
| `--dry-run` | Collect and report the selection without writing an export. |
| `--output-dir=PATH` | Override the output directory for this command. |
| `--format=NAME` | Select one or more formats; repeat the option or use comma-separated names. |
| `--schema` / `--involved-schema` | Add all mapped schema or only schema for tables in the dump. They cannot be combined. |
| `--header=none\|simple\|rich` | Override SQL comment header mode. |
| `--no-deterministic` | Preserve collection order instead of canonical record order. |
| `--entity=CLASS --ids=LIST` | Replace roots for one dump, or create a one-time dump. IDs are comma-separated; composite fields use semicolons. |
| `--autodiscovery` / `--no-autodiscovery` | Override reverse discovery for this run. |
| `--autodiscovery-depth=N` | Set a positive depth, or `null` / `unlimited`. |
| `--autodiscovery-exclude=CLASS` | Replace the exclusion list; repeat or comma-separate values. |
| `--summary` | Collect and summarize the selection without writing files. |
| `--check-cycles` | Report dependency cycles without writing files. |
| `--incremental[=new\|changes\|report]` | Export a delta or report. Bare option means `changes`. |
| `--no-manifest-update` / `--incremental-reset` | Keep the manifest unchanged, or ignore its previous state for this run. Reset requires `--incremental`. |
| `--delete` | Delete the selected records instead of exporting. |
| `--force` | Skip deletion confirmation. |
| `--disable-foreign-keys` | Disable checks during deletion; only available with `--delete`. |
| `--allow-plain` | Allow a dump explicitly configured for plain export. |
| `--full` | Stream every table through the anonymizer. |
| `--profile` | Print timings, query counts, row counts, and memory use. |
| `--quiet` | Suppress command output. |

Options for export cannot always be combined. For example, delete cannot be combined with format, output-directory, or schema options; summary cannot be combined with delete or dry-run; incremental mode cannot be combined with delete, summary, cycle checks, or list. See the relevant feature page before using destructive or full-database options.

## Other commands

| Command | Main options |
| --- | --- |
| `vagabit:subset:import DUMP` | `--input-dir=PATH`, `--force`, `--disable-foreign-keys` / `--no-disable-foreign-keys`. Imports SQL only. |
| `vagabit:subset:anonymize-database DUMP` | Requires `--connection=NAME`; supports `--copy-from=NAME`, `--profile=NAME`, `--dry-run`, `--batch-size=N`, `--sql-only[=PATH]`, `--force`, and `--allow-plain`. |
| `vagabit:subset:anonymization:scan [DUMP ...]` | `--profile=NAME`, `--target=config\|dir`, one of `--write`, `--check`, `--merge`, and `--format=text\|json\|github\|yaml`. |

See [import and delete](import-and-delete.md), [full database](full-database.md), and [anonymization and profile review](anonymization.md) for safety details and examples.

## Behavior and limits

- The bundle follows owning to-one dependencies recursively. Many-to-many traversal is controlled by `follow_many_to_many`; owning links can include their join-table rows.
- Entity inheritance and composite identifiers are supported. Database values and SQL identifiers are handled through the active Doctrine database platform.
- Cycles are reported in warnings and SQL comments. The bundle writes each record once; cyclic foreign keys may need disabled checks or platform-specific permissions.
- Schema export covers mapped tables and sequences, plus live schema for unmapped tables represented in the selection. It does not export triggers or stored procedures.
- Unmapped table rows are not recursively discovered. Unmapped values are not anonymized by entity field rules; profile table rules apply only to configured unmapped columns on mapped entity tables.
- Large graphs stay in memory while they are assembled. Use scoped selections and `max_records` to control size; automatic unmapped-table selection can also add substantial data.
- The built-in anonymization strategies do not provide Faker-based or format-preserving values, JSON-path edits, or date shifting. Use a custom field anonymizer for application-specific mapped-field transformations.